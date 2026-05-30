<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;

/**
 * Tests for the async folder→repo conversion queue: enqueue (instant, local
 * validation), atomic claim, and the worker that runs the upload in the
 * background and links the course.
 */
class CourseRepoConversionQueueTest extends TestCase
{
    private string $scanRoot;

    /** @var array<int, array{method:string,url:string,body:?string}> */
    private array $captured = [];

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

        setAppSetting('github_api_token_encrypted', 'fake-test-token');
        setAppSetting('github_org', 'PSA-Corporate-Learning-Branch');

        $this->captured = [];
        $this->scanRoot = __DIR__ . '/../tmp/convq-' . bin2hex(random_bytes(6));
        mkdir($this->scanRoot, 0777, true);
    }

    protected function tearDown(): void
    {
        $GLOBALS['__github_http_hook'] = null;
        $this->rrmdir($this->scanRoot);
        parent::tearDown();
    }

    // --- enqueue --------------------------------------------------------

    public function testEnqueueInsertsPendingJob(): void
    {
        $this->makeFolder('BRIW', ['index.html' => 'x', 'a/b.txt' => 'y']);
        $this->insertCourse('C1', 'BRIW', null);

        $result = $this->enqueue('C1', 'briw-course', 'Desc', 'IDIR\\me');

        $this->assertSame('success', $result['type'], $result['message']);
        $job = $this->db->query("SELECT * FROM course_repo_conversion_jobs WHERE course_id = 'C1'")->fetch();
        $this->assertSame('pending', $job['status']);
        $this->assertSame('briw-course', $job['repo_name']);
        $this->assertSame('Desc', $job['description']);
        $this->assertSame('IDIR\\me', $job['requested_by']);
        $this->assertEmpty($this->captured, 'Enqueue must not call GitHub');
    }

    public function testEnqueueRejectsCourseWithRepo(): void
    {
        $this->makeFolder('BRIW', ['index.html' => 'x']);
        $this->insertCourse('C1', 'BRIW', 'https://github.com/org/existing');
        $result = $this->enqueue('C1', 'briw-course', null, null);
        $this->assertSame('danger', $result['type']);
        $this->assertJobCount('C1', 0);
    }

    public function testEnqueueRejectsWithoutFolder(): void
    {
        $this->insertCourse('C1', null, null);
        $result = $this->enqueue('C1', 'briw-course', null, null);
        $this->assertSame('danger', $result['type']);
        $this->assertJobCount('C1', 0);
    }

    public function testEnqueueRejectsMissingFolderOnDisk(): void
    {
        $this->insertCourse('C1', 'NOPE', null);
        $result = $this->enqueue('C1', 'briw-course', null, null);
        $this->assertSame('danger', $result['type']);
        $this->assertJobCount('C1', 0);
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

        $first = $this->enqueue('C1', 'briw-course', null, null);
        $this->assertSame('success', $first['type']);
        $second = $this->enqueue('C1', 'briw-course', null, null);
        $this->assertSame('warning', $second['type']);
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

        // No more pending → next claim is null.
        $this->assertNull(claimNextCourseRepoConversion($this->db));
    }

    // --- worker ---------------------------------------------------------

    public function testProcessRunsJobAndLinksCourse(): void
    {
        $this->makeFolder('BRIW', ['index.html' => '<h1>Hi</h1>', 'sub/p.html' => 'p']);
        $this->insertCourse('C1', 'BRIW', null);
        $this->enqueue('C1', 'briw-course', 'Desc', null);
        $this->installRoutingHook(['exists' => false]);

        $stats = processCourseRepoConversions($this->db, 5, ['scan_root' => $this->scanRoot]);

        $this->assertSame(1, $stats['done']);
        $this->assertSame(0, $stats['error']);

        $job = $this->db->query("SELECT * FROM course_repo_conversion_jobs WHERE course_id = 'C1'")->fetch();
        $this->assertSame('done', $job['status']);
        $this->assertSame('https://github.com/PSA-Corporate-Learning-Branch/briw-course', $job['repo_url']);
        $this->assertNotEmpty($job['finished_at']);

        $url = $this->db->query("SELECT repository_url FROM courses WHERE course_id = 'C1'")->fetchColumn();
        $this->assertSame('https://github.com/PSA-Corporate-Learning-Branch/briw-course', $url);
    }

    public function testProcessMarksErrorWhenRepoNameTaken(): void
    {
        $this->makeFolder('BRIW', ['index.html' => 'x']);
        $this->insertCourse('C1', 'BRIW', null);
        $this->enqueue('C1', 'briw-course', null, null);
        $this->installRoutingHook(['exists' => true]); // name collision

        $stats = processCourseRepoConversions($this->db, 5, ['scan_root' => $this->scanRoot]);

        $this->assertSame(0, $stats['done']);
        $this->assertSame(1, $stats['error']);

        $job = $this->db->query("SELECT * FROM course_repo_conversion_jobs WHERE course_id = 'C1'")->fetch();
        $this->assertSame('error', $job['status']);
        $this->assertStringContainsString('already exists', (string)$job['message']);

        $url = $this->db->query("SELECT repository_url FROM courses WHERE course_id = 'C1'")->fetchColumn();
        $this->assertNull($url);
    }

    public function testProcessQueuesEmailToRequestorOnSuccess(): void
    {
        $this->db->prepare("INSERT INTO people (idir, name, email, status) VALUES (?, ?, ?, 'Active')")
            ->execute(['IDIR\\me', 'Me', 'me@gov.bc.ca']);
        $this->makeFolder('BRIW', ['index.html' => 'x']);
        $this->insertCourse('C1', 'BRIW', null);
        $this->enqueue('C1', 'briw-course', null, 'IDIR\\me');
        $this->installRoutingHook(['exists' => false]);

        processCourseRepoConversions($this->db, 5, ['scan_root' => $this->scanRoot]);

        $stmt = $this->db->prepare("SELECT COUNT(*) FROM email_queue WHERE recipient_email = ?");
        $stmt->execute(['me@gov.bc.ca']);
        $this->assertGreaterThanOrEqual(1, (int)$stmt->fetchColumn());
    }

    public function testProcessSkipsEmailWhenNoRequestor(): void
    {
        $this->makeFolder('BRIW', ['index.html' => 'x']);
        $this->insertCourse('C1', 'BRIW', null);
        $this->enqueue('C1', 'briw-course', null, null);
        $this->installRoutingHook(['exists' => false]);

        processCourseRepoConversions($this->db, 5, ['scan_root' => $this->scanRoot]);

        $count = (int)$this->db->query("SELECT COUNT(*) FROM email_queue")->fetchColumn();
        $this->assertSame(0, $count);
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
        $latest = latestCourseRepoConversion($this->db, 'C1');
        $this->assertSame('pending', $latest['status']);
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

    /** @param array{exists:bool} $opts */
    private function installRoutingHook(array $opts): void
    {
        $repoExists = $opts['exists'] ?? false;
        $captured = &$this->captured;
        $GLOBALS['__github_http_hook'] = function (string $method, string $url, array $headers, ?string $body) use (&$captured, $repoExists): array {
            $captured[] = ['method' => $method, 'url' => $url, 'body' => $body];
            $path = parse_url($url, PHP_URL_PATH) ?? '';
            $ok = fn (array $b) => ['status' => 201, 'body' => json_encode($b), 'curl_errno' => 0];

            if ($method === 'GET' && preg_match('#/repos/[^/]+/[^/]+$#', $path)) {
                return $repoExists
                    ? ['status' => 200, 'body' => json_encode(['full_name' => 'x']), 'curl_errno' => 0]
                    : ['status' => 404, 'body' => json_encode(['message' => 'Not Found']), 'curl_errno' => 0];
            }
            if ($method === 'POST' && str_ends_with($path, '/repos')) {
                return $ok([
                    'full_name' => 'PSA-Corporate-Learning-Branch/briw-course',
                    'html_url' => 'https://github.com/PSA-Corporate-Learning-Branch/briw-course',
                    'default_branch' => 'main',
                    'owner' => ['login' => 'PSA-Corporate-Learning-Branch'],
                ]);
            }
            if (str_contains($path, '/git/blobs')) {
                return $ok(['sha' => 'blob-' . bin2hex(random_bytes(4))]);
            }
            if (str_contains($path, '/git/trees')) {
                return $ok(['sha' => 'tree-sha']);
            }
            if (str_contains($path, '/git/commits')) {
                return $ok(['sha' => 'commit-sha']);
            }
            if (str_contains($path, '/git/refs')) {
                return ['status' => 200, 'body' => json_encode(['ref' => 'refs/heads/main']), 'curl_errno' => 0];
            }
            return ['status' => 404, 'body' => json_encode(['message' => 'unexpected']), 'curl_errno' => 0];
        };
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }
}
