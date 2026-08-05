<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;

/**
 * Tests for converting a course's legacy on-disk content folder into a new
 * GitHub repo via `git push`. The push target is a local bare repo so the git
 * plumbing is exercised for real without touching GitHub; the GitHub API
 * (create repo) is bypassed via the remote_url/repo_html_url opts.
 */
class CourseRepoConvertServiceTest extends TestCase
{
    /** Opens the database by path (CLI tool or second connection), so needs a file (#387). */
    protected bool $usesFileDatabase = true;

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

        $this->scanRoot = __DIR__ . '/../tmp/conv-' . bin2hex(random_bytes(6));
        $this->workspace = __DIR__ . '/../tmp/conv-ws-' . bin2hex(random_bytes(6));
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

    // --- courseConvertWriteWithRetry ------------------------------------

    public function testWriteRetryRecoversFromTransientLock(): void
    {
        $calls = 0;
        $result = courseConvertWriteWithRetry(function () use (&$calls) {
            $calls++;
            if ($calls < 3) {
                throw new \PDOException('SQLSTATE[HY000]: General error: 5 database is locked');
            }
            return 'ok';
        }, 5, 1);

        $this->assertSame('ok', $result);
        $this->assertSame(3, $calls);
    }

    public function testWriteRetryRethrowsNonLockErrorImmediately(): void
    {
        $calls = 0;
        try {
            courseConvertWriteWithRetry(function () use (&$calls) {
                $calls++;
                throw new \PDOException('near "FOO": syntax error');
            }, 5, 1);
            $this->fail('expected PDOException');
        } catch (\PDOException $e) {
            $this->assertSame(1, $calls, 'non-lock errors must not retry');
        }
    }

    public function testWriteRetryGivesUpAfterTries(): void
    {
        $calls = 0;
        try {
            courseConvertWriteWithRetry(function () use (&$calls) {
                $calls++;
                throw new \PDOException('database is locked');
            }, 3, 1);
            $this->fail('expected PDOException');
        } catch (\PDOException $e) {
            $this->assertSame(3, $calls);
        }
    }

    // --- courseConvertDiagnoseFolder ------------------------------------

    public function testDiagnoseOkResolvesFolderUnderScanRoot(): void
    {
        $this->writeFiles($this->scanRoot . '/BRIW', ['index.html' => 'x']);
        $d = courseConvertDiagnoseFolder('learning', 'BRIW', $this->scanRoot);
        $this->assertSame('ok', $d['status']);
        $this->assertSame(realpath($this->scanRoot . '/BRIW'), $d['path']);
    }

    public function testDiagnoseInvalidFolderRejectsTraversal(): void
    {
        $d = courseConvertDiagnoseFolder('learning', '../BRIW', $this->scanRoot);
        $this->assertSame('invalid_folder', $d['status']);
        $this->assertNull($d['path']);
    }

    public function testDiagnoseUnknownSourceWhenNotInRegistry(): void
    {
        // No scan_root override → falls through to CONTENT_INVENTORY_SOURCES,
        // which has no such key. This is the "config.local.php dropped the
        // source entirely" case.
        $d = courseConvertDiagnoseFolder('does-not-exist', 'BRIW');
        $this->assertSame('unknown_source', $d['status']);
        $this->assertNull($d['path']);
    }

    public function testDiagnoseScanRootNotConfiguredForDefinedSource(): void
    {
        // 'public' is defined in the default registry but ships with an empty
        // scan_root — exactly the prod symptom this work targets.
        $d = courseConvertDiagnoseFolder('public', 'BRIW');
        $this->assertSame('scan_root_not_configured', $d['status']);
        $this->assertNull($d['path']);
    }

    public function testDiagnoseScanRootUnreadableWhenPathMissing(): void
    {
        $d = courseConvertDiagnoseFolder('learning', 'BRIW', $this->scanRoot . '/nope-not-here');
        $this->assertSame('scan_root_unreadable', $d['status']);
        $this->assertNull($d['path']);
    }

    public function testDiagnoseFolderMissingUnderConfiguredRoot(): void
    {
        $d = courseConvertDiagnoseFolder('learning', 'NOT-PRESENT', $this->scanRoot);
        $this->assertSame('folder_missing', $d['status']);
        $this->assertSame($this->scanRoot . DIRECTORY_SEPARATOR . 'NOT-PRESENT', $d['candidate']);
        $this->assertNull($d['path']);
    }

    public function testResolveFolderStillReturnsPathForBackwardCompat(): void
    {
        $this->writeFiles($this->scanRoot . '/BRIW', ['index.html' => 'x']);
        $this->assertSame(
            realpath($this->scanRoot . '/BRIW'),
            courseConvertResolveFolder('learning', 'BRIW', $this->scanRoot)
        );
        $this->assertNull(courseConvertResolveFolder('learning', 'GONE', $this->scanRoot));
    }

    // --- courseConvertRemoteUrl -----------------------------------------

    public function testRemoteUrlEmbedsTokenAndAddsGitSuffix(): void
    {
        $this->assertSame(
            'https://x-access-token:secret@github.com/org/repo.git',
            courseConvertRemoteUrl('https://github.com/org/repo', 'secret')
        );
        // Already has .git, trailing slash trimmed.
        $this->assertSame(
            'https://x-access-token:tok@github.com/org/repo.git',
            courseConvertRemoteUrl('https://github.com/org/repo.git/', 'tok')
        );
    }

    // --- courseConvertGitPush (against a local bare repo) ---------------

    public function testGitPushPublishesFolderAndExcludesJunk(): void
    {
        $src = $this->scanRoot . '/SRC';
        $this->writeFiles($src, [
            'index.html' => '<h1>Hi</h1>',
            'sub/page.html' => 'inner',
            '.DS_Store' => 'junk',
            'Thumbs.db' => 'junk',
        ]);
        $bare = $this->makeBareRepo('target.git');

        $result = courseConvertGitPush($src, $bare, 'main', 'Import content');

        $this->assertTrue($result['ok'], $result['message']);
        $this->assertNotEmpty($result['ref']);

        $tracked = $this->bareTree($bare);
        sort($tracked);
        $this->assertSame(['index.html', 'sub/page.html'], $tracked, 'junk must be excluded');
    }

    public function testGitPushSetsAuthorWhenProvided(): void
    {
        $src = $this->scanRoot . '/SRC';
        $this->writeFiles($src, ['index.html' => '<h1>Hi</h1>']);
        $bare = $this->makeBareRepo('attributed.git');

        $result = courseConvertGitPush($src, $bare, 'main', 'Import content', [
            'author' => ['name' => 'Jane Doe', 'email' => '9+jdoe@users.noreply.github.com'],
        ]);

        $this->assertTrue($result['ok'], $result['message']);
        // Author = the requesting human; committer stays the service identity.
        $log = courseConvertRunGit('git', ['--git-dir=' . $bare, 'log', '-1', '--format=%an|%ae|%cn|%ce', 'main']);
        $this->assertSame(0, $log['code'], $log['err']);
        $this->assertSame(
            'Jane Doe|9+jdoe@users.noreply.github.com|LSApp|corporate.learning.noreply@gov.bc.ca',
            trim($log['out'])
        );
    }

    public function testGitPushDefaultsToServiceIdentityWithoutAuthor(): void
    {
        $src = $this->scanRoot . '/SRC';
        $this->writeFiles($src, ['index.html' => 'x']);
        $bare = $this->makeBareRepo('unattributed.git');

        $result = courseConvertGitPush($src, $bare, 'main', 'Import content');

        $this->assertTrue($result['ok'], $result['message']);
        $log = courseConvertRunGit('git', ['--git-dir=' . $bare, 'log', '-1', '--format=%an|%ae|%cn|%ce', 'main']);
        $this->assertSame(0, $log['code'], $log['err']);
        $this->assertSame(
            'LSApp|corporate.learning.noreply@gov.bc.ca|LSApp|corporate.learning.noreply@gov.bc.ca',
            trim($log['out'])
        );
    }

    public function testGitPushReportsFailureWithoutLeakingToken(): void
    {
        $src = $this->scanRoot . '/SRC';
        $this->writeFiles($src, ['a.txt' => 'x']);
        // A remote that is not a valid repo path → push fails.
        $bogus = 'https://x-access-token:supersecret@example.invalid/org/repo.git';

        $result = courseConvertGitPush($src, $bogus, 'main', 'msg');

        $this->assertFalse($result['ok']);
        $this->assertStringNotContainsString('supersecret', $result['message']);
    }

    // --- convertLegacyFolderToRepo (push path via bare repo) -----------

    public function testConvertPushesAndLinksCourse(): void
    {
        $this->writeFiles($this->scanRoot . '/BRIW', [
            'index.html' => '<h1>Hello</h1>',
            'assets/logo.bin' => random_bytes(48),
        ]);
        $this->insertCourse('C1', 'BRIW', null);
        $bare = $this->makeBareRepo('briw.git');

        $result = convertLegacyFolderToRepo($this->db, 'C1', 'briw-course', 'Desc', [
            'scan_root' => $this->scanRoot,
            'remote_url' => $bare,
            'repo_html_url' => 'https://github.com/PSA-Corporate-Learning-Branch/briw-course',
        ]);

        $this->assertSame('success', $result['type'], $result['message']);
        $this->assertSame('https://github.com/PSA-Corporate-Learning-Branch/briw-course', $result['repo_url']);

        $url = $this->db->query("SELECT repository_url FROM courses WHERE course_id = 'C1'")->fetchColumn();
        $this->assertSame('https://github.com/PSA-Corporate-Learning-Branch/briw-course', $url);

        $tracked = $this->bareTree($bare);
        sort($tracked);
        $this->assertSame(['assets/logo.bin', 'index.html'], $tracked);

        // The repository_url UPDATE must fire the courses audit trigger cleanly
        // (the worker connection needs audit_actor/audit_diff registered).
        $audit = $this->db->query("SELECT COUNT(*) FROM audit_log WHERE entity_type = 'courses' AND entity_id = 'C1' AND action = 'update'")->fetchColumn();
        $this->assertGreaterThanOrEqual(1, (int)$audit);
    }

    public function testConvertReturnsPartialFailureWhenPushFails(): void
    {
        $this->writeFiles($this->scanRoot . '/BRIW', ['index.html' => 'x']);
        $this->insertCourse('C1', 'BRIW', null);

        $result = convertLegacyFolderToRepo($this->db, 'C1', 'briw-course', null, [
            'scan_root' => $this->scanRoot,
            'remote_url' => 'https://x-access-token:tok@example.invalid/o/r.git',
            'repo_html_url' => 'https://github.com/o/briw-course',
        ]);

        $this->assertSame('danger', $result['type']);
        // Course must NOT be linked on push failure.
        $url = $this->db->query("SELECT repository_url FROM courses WHERE course_id = 'C1'")->fetchColumn();
        $this->assertNull($url);
    }

    // --- validation (returns before any push / GitHub call) ------------

    public function testRejectsCourseThatAlreadyHasRepo(): void
    {
        $this->writeFiles($this->scanRoot . '/BRIW', ['index.html' => 'x']);
        $this->insertCourse('C1', 'BRIW', 'https://github.com/org/existing');
        $result = convertLegacyFolderToRepo($this->db, 'C1', 'briw-course', null, ['scan_root' => $this->scanRoot]);
        $this->assertSame('danger', $result['type']);
    }

    public function testRejectsCourseWithoutLegacyFolder(): void
    {
        $this->insertCourse('C1', null, null);
        $result = convertLegacyFolderToRepo($this->db, 'C1', 'briw-course', null, ['scan_root' => $this->scanRoot]);
        $this->assertSame('danger', $result['type']);
    }

    public function testRejectsMissingFolderOnDisk(): void
    {
        $this->insertCourse('C1', 'DOES-NOT-EXIST', null);
        $result = convertLegacyFolderToRepo($this->db, 'C1', 'briw-course', null, ['scan_root' => $this->scanRoot]);
        $this->assertSame('danger', $result['type']);
    }

    public function testRejectsEmptyFolder(): void
    {
        mkdir($this->scanRoot . '/EMPTY', 0777, true);
        $this->insertCourse('C1', 'EMPTY', null);
        $result = convertLegacyFolderToRepo($this->db, 'C1', 'briw-course', null, ['scan_root' => $this->scanRoot]);
        $this->assertSame('danger', $result['type']);
    }

    public function testRejectsInvalidRepoName(): void
    {
        $this->writeFiles($this->scanRoot . '/BRIW', ['index.html' => 'x']);
        $this->insertCourse('C1', 'BRIW', null);
        $result = convertLegacyFolderToRepo($this->db, 'C1', 'bad name/slash', null, ['scan_root' => $this->scanRoot]);
        $this->assertSame('danger', $result['type']);
    }

    public function testRejectsFolderExceedingFileSizeCap(): void
    {
        $this->writeFiles($this->scanRoot . '/BRIW', ['big.bin' => str_repeat('A', 5000), 'ok.txt' => 'y']);
        $this->insertCourse('C1', 'BRIW', null);
        $result = convertLegacyFolderToRepo($this->db, 'C1', 'briw-course', null, [
            'scan_root' => $this->scanRoot,
            'max_file_bytes' => 1000,
        ]);
        $this->assertSame('danger', $result['type']);
        $this->assertStringContainsString('big.bin', $result['message']);
    }

    public function testPathTraversalInFolderNameRejected(): void
    {
        $this->writeFiles($this->scanRoot . '/BRIW', ['index.html' => 'x']);
        $this->insertCourse('C1', '../BRIW', null);
        $result = convertLegacyFolderToRepo($this->db, 'C1', 'briw-course', null, ['scan_root' => $this->scanRoot]);
        $this->assertSame('danger', $result['type']);
    }

    public function testRejectsWhenRepoNameAlreadyExistsViaApi(): void
    {
        $this->writeFiles($this->scanRoot . '/BRIW', ['index.html' => 'x']);
        $this->insertCourse('C1', 'BRIW', null);
        // No remote_url override → real API path; hook reports the repo exists.
        setAppSetting('github_api_token_encrypted', 'fake');
        setAppSetting('github_org', 'PSA-Corporate-Learning-Branch');
        $GLOBALS['__github_http_hook'] = fn ($m, $u, $h, $b): array =>
            ['status' => 200, 'body' => json_encode(['full_name' => 'x']), 'curl_errno' => 0];

        $result = convertLegacyFolderToRepo($this->db, 'C1', 'briw-course', null, ['scan_root' => $this->scanRoot]);

        $this->assertSame('danger', $result['type']);
        $this->assertStringContainsString('already exists', $result['message']);
    }

    // --- helpers --------------------------------------------------------

    private function insertCourse(string $id, ?string $folder, ?string $repoUrl): void
    {
        $stmt = $this->db->prepare(
            "INSERT INTO courses (course_id, course_name, legacy_content_folder, legacy_content_source, repository_url)
             VALUES (?, ?, ?, 'learning', ?)"
        );
        $stmt->execute([$id, 'Course ' . $id, $folder, $repoUrl]);
    }

    /** @param array<string,string> $files */
    private function writeFiles(string $base, array $files): void
    {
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

    /** @return array<int,string> tracked paths on the branch */
    private function bareTree(string $bare, string $branch = 'main'): array
    {
        $r = courseConvertRunGit('git', ['--git-dir=' . $bare, 'ls-tree', '-r', '--name-only', $branch]);
        $this->assertSame(0, $r['code'], 'ls-tree failed: ' . $r['err']);
        return array_values(array_filter(explode("\n", trim($r['out']))));
    }
}
