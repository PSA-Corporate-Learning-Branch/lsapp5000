<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;

/**
 * Tests for the async folder→repo conversion queue: enqueue (instant, local
 * validation), atomic claim, the worker (which pushes to a local bare repo in
 * tests), stale-job self-heal, and requestor notification.
 */
class CourseRepoConversionQueueTest extends TestCase
{
    private string $scanRoot;
    private string $workspace;

    protected function setUp(): void
    {
        parent::setUp();

        if (!defined('APP_ENCRYPTION_KEY')) {
            define('APP_ENCRYPTION_KEY', base64_encode(str_repeat('k', SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
        }

        require_once __DIR__ . '/../../includes/config.php';
        require_once __DIR__ . '/../../includes/app_settings.php';
        require_once __DIR__ . '/../../includes/github_client.php';
        require_once __DIR__ . '/../../includes/course_repo_convert_service.php';

        $GLOBALS['db'] = $this->db;
        $GLOBALS['__github_http_hook'] = null;

        $this->scanRoot = __DIR__ . '/../tmp/convq-' . bin2hex(random_bytes(6));
        $this->workspace = __DIR__ . '/../tmp/convq-ws-' . bin2hex(random_bytes(6));
        mkdir($this->scanRoot, 0777, true);
        mkdir($this->workspace, 0777, true);
    }

    protected function tearDown(): void
    {
        $GLOBALS['__github_http_hook'] = null;
        courseConvertRrmdir($this->scanRoot);
        courseConvertRrmdir($this->workspace);
        parent::tearDown();
    }

    // --- enqueue --------------------------------------------------------

    public function testEnqueueInsertsPendingJob(): void
    {
        $this->makeFolder('BRIW', ['index.html' => 'x', 'a/b.txt' => 'y']);
        $this->insertCourse('C1', 'BRIW', null);

        $result = $this->enqueue('C1', 'briw-course', 'Desc', 'ahaggett');

        $this->assertSame('success', $result['type'], $result['message']);
        $job = $this->db->query("SELECT * FROM course_repo_conversion_jobs WHERE course_id = 'C1'")->fetch();
        $this->assertSame('pending', $job['status']);
        $this->assertSame('briw-course', $job['repo_name']);
        $this->assertSame('Desc', $job['description']);
        $this->assertSame('ahaggett', $job['requested_by']);
    }

    public function testEnqueueRejectsCourseWithRepo(): void
    {
        $this->makeFolder('BRIW', ['index.html' => 'x']);
        $this->insertCourse('C1', 'BRIW', 'https://github.com/org/existing');
        $this->assertSame('danger', $this->enqueue('C1', 'briw-course', null, null)['type']);
        $this->assertJobCount('C1', 0);
    }

    public function testEnqueueRejectsWithoutFolder(): void
    {
        $this->insertCourse('C1', null, null);
        $this->assertSame('danger', $this->enqueue('C1', 'briw-course', null, null)['type']);
        $this->assertJobCount('C1', 0);
    }

    public function testEnqueueDefersUnreadableFolderToWorker(): void
    {
        // The folder doesn't resolve from this (web-tier) process. Rather than
        // hard-fail — which wrongly blocks public/NonSSO courses whose content
        // the IIS app pool can't traverse — the job is queued so the worker
        // (which can reach it) decides. See enqueueCourseRepoConversion().
        $this->insertCourse('C1', 'NOPE', null);
        $result = $this->enqueue('C1', 'briw-course', null, null);
        $this->assertSame('success', $result['type'], $result['message']);
        $this->assertJobCount('C1', 1);
        $job = $this->db->query("SELECT status FROM course_repo_conversion_jobs WHERE course_id = 'C1'")->fetch();
        $this->assertSame('pending', $job['status']);
    }

    public function testEnqueueStillRejectsUnconfiguredSource(): void
    {
        // 'public' is a defined source but ships with an empty scan_root — a
        // config problem the web tier CAN judge, so it must still fail fast and
        // not queue a doomed job. (No scan_root override → uses the registry.)
        $this->db->prepare(
            "INSERT INTO courses (course_id, course_name, legacy_content_folder, legacy_content_source)
             VALUES ('C2', 'Course C2', 'whatever', 'public')"
        )->execute();
        $result = enqueueCourseRepoConversion($this->db, 'C2', 'c2-course', null, null);
        $this->assertSame('danger', $result['type']);
        $this->assertJobCount('C2', 0);
    }

    public function testDeferredMissingFolderEndsAsErrorInWorker(): void
    {
        // A genuinely-missing folder that gets deferred at enqueue must still be
        // reported clearly: the worker hard-fails it and marks the job 'error'.
        $this->insertCourse('C1', 'NOPE', null);
        $this->assertSame('success', $this->enqueue('C1', 'briw-course', null, null)['type']);

        $stats = processCourseRepoConversions($this->db, 5, ['scan_root' => $this->scanRoot]);
        $this->assertSame(0, $stats['done']);
        $this->assertSame(1, $stats['error']);

        $job = $this->db->query("SELECT status, message FROM course_repo_conversion_jobs WHERE course_id = 'C1'")->fetch();
        $this->assertSame('error', $job['status']);
        $this->assertStringContainsString('was not found', $job['message']);
    }

    public function testEnqueueRejectsTooManyFiles(): void
    {
        $this->makeFolder('BRIW', ['a.txt' => '1', 'b.txt' => '2', 'c.txt' => '3']);
        $this->insertCourse('C1', 'BRIW', null);
        $result = enqueueCourseRepoConversion($this->db, 'C1', 'briw-course', null, null, [
            'scan_root' => $this->scanRoot,
            'max_files' => 2,
        ]);
        $this->assertSame('danger', $result['type']);
        $this->assertJobCount('C1', 0);
    }

    public function testEnqueueRejectsDuplicate(): void
    {
        $this->makeFolder('BRIW', ['index.html' => 'x']);
        $this->insertCourse('C1', 'BRIW', null);

        $this->assertSame('success', $this->enqueue('C1', 'briw-course', null, null)['type']);
        $this->assertSame('warning', $this->enqueue('C1', 'briw-course', null, null)['type']);
        $this->assertJobCount('C1', 1);
    }

    // --- claim ----------------------------------------------------------

    public function testClaimMarksRunningAndDrainsQueue(): void
    {
        $this->makeFolder('BRIW', ['index.html' => 'x']);
        $this->insertCourse('C1', 'BRIW', null);
        $this->enqueue('C1', 'briw-course', null, null);

        $job = claimNextCourseRepoConversion($this->db);
        $this->assertNotNull($job);
        $this->assertSame('running', $job['status']);
        $this->assertNotEmpty($job['started_at']);
        $this->assertNull(claimNextCourseRepoConversion($this->db));
    }

    // --- worker ---------------------------------------------------------

    public function testProcessRunsJobAndLinksCourse(): void
    {
        $this->makeFolder('BRIW', ['index.html' => '<h1>Hi</h1>', 'sub/p.html' => 'p']);
        $this->insertCourse('C1', 'BRIW', null);
        $this->enqueue('C1', 'briw-course', 'Desc', null);
        $bare = $this->makeBareRepo('briw.git');

        $stats = processCourseRepoConversions($this->db, 5, [
            'scan_root' => $this->scanRoot,
            'remote_url' => $bare,
            'repo_html_url' => 'https://github.com/PSA-Corporate-Learning-Branch/briw-course',
        ]);

        $this->assertSame(1, $stats['done']);
        $this->assertSame(0, $stats['error']);

        $job = $this->db->query("SELECT * FROM course_repo_conversion_jobs WHERE course_id = 'C1'")->fetch();
        $this->assertSame('done', $job['status']);
        $this->assertSame('https://github.com/PSA-Corporate-Learning-Branch/briw-course', $job['repo_url']);
        $this->assertNotEmpty($job['finished_at']);

        $url = $this->db->query("SELECT repository_url FROM courses WHERE course_id = 'C1'")->fetchColumn();
        $this->assertSame('https://github.com/PSA-Corporate-Learning-Branch/briw-course', $url);
    }

    public function testWorkerAttributesConvertCommitToRequestor(): void
    {
        // requested_by is persisted at enqueue time; the worker resolves it into
        // the git author so the import commit is credited to the human. No
        // GitHub API is reachable here (token unset), so the id lookup falls
        // back to the legacy login-only noreply form. Committer stays LSApp.
        $this->db->exec(
            "INSERT INTO people (idir, name, github_handle) VALUES ('JDOE', 'Jane Doe', 'jdoe-conv')"
        );
        $this->makeFolder('BRIW', ['index.html' => '<h1>Hi</h1>']);
        $this->insertCourse('C1', 'BRIW', null);
        $this->enqueue('C1', 'briw-course', 'Desc', 'JDOE');
        $bare = $this->makeBareRepo('attributed.git');

        $stats = processCourseRepoConversions($this->db, 5, [
            'scan_root' => $this->scanRoot,
            'remote_url' => $bare,
            'repo_html_url' => 'https://github.com/PSA-Corporate-Learning-Branch/briw-course',
        ]);

        $this->assertSame(1, $stats['done'], implode('; ', $stats['errors']));

        $log = courseConvertRunGit('git', ['--git-dir=' . $bare, 'log', '-1', '--format=%an|%ae|%cn|%ce', 'main']);
        $this->assertSame(0, $log['code'], $log['err']);
        $this->assertSame(
            'Jane Doe|jdoe-conv@users.noreply.github.com|LSApp|corporate.learning.noreply@gov.bc.ca',
            trim($log['out'])
        );
    }

    public function testProcessMarksErrorOnPushFailure(): void
    {
        $this->makeFolder('BRIW', ['index.html' => 'x']);
        $this->insertCourse('C1', 'BRIW', null);
        $this->enqueue('C1', 'briw-course', null, null);

        $stats = processCourseRepoConversions($this->db, 5, [
            'scan_root' => $this->scanRoot,
            'remote_url' => 'https://x-access-token:tok@example.invalid/o/r.git',
            'repo_html_url' => 'https://github.com/o/briw-course',
        ]);

        $this->assertSame(0, $stats['done']);
        $this->assertSame(1, $stats['error']);

        $job = $this->db->query("SELECT status FROM course_repo_conversion_jobs WHERE course_id = 'C1'")->fetch();
        $this->assertSame('error', $job['status']);
        $url = $this->db->query("SELECT repository_url FROM courses WHERE course_id = 'C1'")->fetchColumn();
        $this->assertNull($url);
    }

    public function testProcessHealsStaleRunningJob(): void
    {
        $this->insertCourse('C1', 'BRIW', null);
        // A job stuck 'running' since well before the stale threshold.
        $this->db->exec(
            "INSERT INTO course_repo_conversion_jobs (course_id, repo_name, status, started_at)
             VALUES ('C1', 'briw-course', 'running', datetime('now','localtime','-45 minutes'))"
        );

        $stats = processCourseRepoConversions($this->db, 5, ['scan_root' => $this->scanRoot, 'stale_minutes' => 30]);

        $this->assertSame(1, $stats['healed']);
        $job = $this->db->query("SELECT status, message FROM course_repo_conversion_jobs WHERE course_id = 'C1'")->fetch();
        $this->assertSame('error', $job['status']);
        $this->assertStringContainsString('did not finish', $job['message']);
    }

    public function testProcessQueuesEmailToRequestorOnSuccess(): void
    {
        $this->db->prepare("INSERT INTO people (idir, name, email, status) VALUES (?, ?, ?, 'Active')")
            ->execute(['ahaggett', 'Allan', 'allan@gov.bc.ca']);
        $this->makeFolder('BRIW', ['index.html' => 'x']);
        $this->insertCourse('C1', 'BRIW', null);
        $this->enqueue('C1', 'briw-course', null, 'ahaggett');
        $bare = $this->makeBareRepo('briw.git');

        processCourseRepoConversions($this->db, 5, [
            'scan_root' => $this->scanRoot,
            'remote_url' => $bare,
            'repo_html_url' => 'https://github.com/x/briw-course',
        ]);

        $stmt = $this->db->prepare("SELECT COUNT(*) FROM email_queue WHERE recipient_email = ?");
        $stmt->execute(['allan@gov.bc.ca']);
        $this->assertGreaterThanOrEqual(1, (int)$stmt->fetchColumn());
    }

    public function testProcessSkipsEmailWhenNoRequestor(): void
    {
        $this->makeFolder('BRIW', ['index.html' => 'x']);
        $this->insertCourse('C1', 'BRIW', null);
        $this->enqueue('C1', 'briw-course', null, null);
        $bare = $this->makeBareRepo('briw.git');

        processCourseRepoConversions($this->db, 5, [
            'scan_root' => $this->scanRoot,
            'remote_url' => $bare,
            'repo_html_url' => 'https://github.com/x/briw-course',
        ]);

        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM email_queue")->fetchColumn());
    }

    public function testProcessEmptyQueueIsNoop(): void
    {
        $stats = processCourseRepoConversions($this->db, 5, ['scan_root' => $this->scanRoot]);
        $this->assertSame(0, $stats['done']);
        $this->assertSame(0, $stats['error']);
    }

    public function testLatestConversionReturnsMostRecent(): void
    {
        $this->makeFolder('BRIW', ['index.html' => 'x']);
        $this->insertCourse('C1', 'BRIW', null);
        $this->assertNull(latestCourseRepoConversion($this->db, 'C1'));
        $this->enqueue('C1', 'briw-course', null, null);
        $this->assertSame('pending', latestCourseRepoConversion($this->db, 'C1')['status']);
    }

    // --- helpers --------------------------------------------------------

    private function enqueue(string $courseId, string $repoName, ?string $desc, ?string $by): array
    {
        return enqueueCourseRepoConversion($this->db, $courseId, $repoName, $desc, $by, ['scan_root' => $this->scanRoot]);
    }

    private function assertJobCount(string $courseId, int $expected): void
    {
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM course_repo_conversion_jobs WHERE course_id = ?");
        $stmt->execute([$courseId]);
        $this->assertSame($expected, (int)$stmt->fetchColumn());
    }

    private function insertCourse(string $id, ?string $folder, ?string $repoUrl): void
    {
        $stmt = $this->db->prepare(
            "INSERT INTO courses (course_id, course_name, legacy_content_folder, legacy_content_source, repository_url)
             VALUES (?, ?, ?, 'learning', ?)"
        );
        $stmt->execute([$id, 'Course ' . $id, $folder, $repoUrl]);
    }

    /** @param array<string,string> $files */
    private function makeFolder(string $name, array $files): void
    {
        $base = $this->scanRoot . '/' . $name;
        foreach ($files as $rel => $contents) {
            $path = $base . '/' . $rel;
            $dir = dirname($path);
            if (!is_dir($dir)) {
                mkdir($dir, 0777, true);
            }
            file_put_contents($path, $contents);
        }
    }

    private function makeBareRepo(string $name): string
    {
        $dir = $this->workspace . '/' . $name;
        $r = courseConvertRunGit('git', ['init', '--bare', '-q', $dir]);
        $this->assertSame(0, $r['code'], 'bare init failed: ' . $r['err']);
        return $dir;
    }
}
