<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;

/**
 * Tests for converting a course's legacy on-disk content folder into a new
 * GitHub repo: walk the folder, guard size/count, create repo + blobs + tree +
 * commit + ref, then write the new repository_url back onto the course.
 */
class CourseRepoConvertServiceTest extends TestCase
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
        $this->scanRoot = __DIR__ . '/../tmp/convert-' . bin2hex(random_bytes(6));
        mkdir($this->scanRoot, 0777, true);
    }

    protected function tearDown(): void
    {
        $GLOBALS['__github_http_hook'] = null;
        $this->rrmdir($this->scanRoot);
        parent::tearDown();
    }

    // --- happy path -----------------------------------------------------

    public function testConvertsFolderAndWritesRepositoryUrl(): void
    {
        $this->makeFolder('BRIW', [
            'index.html' => '<h1>Hello</h1>',
            'sub/page.html' => 'inner',
            'assets/logo.png' => "\x89PNG\x00binary",
        ]);
        $this->insertCourse('C1', 'BRIW', null);
        $this->installRoutingHook(['exists' => false]);

        $result = convertLegacyFolderToRepo($this->db, 'C1', 'briw-course', 'The BRIW course', [
            'scan_root' => $this->scanRoot,
        ]);

        $this->assertSame('success', $result['type'], $result['message']);

        $url = $this->db->query("SELECT repository_url FROM courses WHERE course_id = 'C1'")->fetchColumn();
        $this->assertSame('https://github.com/PSA-Corporate-Learning-Branch/briw-course', $url);

        // Verify the API call sequence: existence check, create repo, 3 blobs, tree, commit, ref.
        $blobCalls = array_filter($this->captured, fn ($c) => str_contains($c['url'], '/git/blobs'));
        $this->assertCount(3, $blobCalls);
        $this->assertCount(1, array_filter($this->captured, fn ($c) => str_ends_with(parse_url($c['url'], PHP_URL_PATH) ?? '', '/repos')));
        $this->assertCount(1, array_filter($this->captured, fn ($c) => str_contains($c['url'], '/git/trees')));
        $this->assertCount(1, array_filter($this->captured, fn ($c) => str_contains($c['url'], '/git/commits')));
        $this->assertCount(1, array_filter($this->captured, fn ($c) => str_contains($c['url'], '/git/refs')));

        // Tree should carry all three files with forward-slash paths.
        $treeCall = null;
        foreach ($this->captured as $c) {
            if (str_contains($c['url'], '/git/trees')) {
                $treeCall = json_decode($c['body'], true);
            }
        }
        $paths = array_column($treeCall['tree'], 'path');
        sort($paths);
        $this->assertSame(['assets/logo.png', 'index.html', 'sub/page.html'], $paths);

        // Audit trigger should record the repository_url change.
        $audit = $this->db->query("SELECT COUNT(*) FROM audit_log WHERE entity_type = 'courses' AND entity_id = 'C1' AND action = 'update'")->fetchColumn();
        $this->assertGreaterThanOrEqual(1, (int)$audit);
    }

    public function testBinaryFileSentAsBase64Blob(): void
    {
        $binary = random_bytes(64);
        $this->makeFolder('BRIW', ['scorm.zip' => $binary]);
        $this->insertCourse('C1', 'BRIW', null);
        $this->installRoutingHook(['exists' => false]);

        convertLegacyFolderToRepo($this->db, 'C1', 'briw-course', null, ['scan_root' => $this->scanRoot]);

        $blob = null;
        foreach ($this->captured as $c) {
            if (str_contains($c['url'], '/git/blobs')) {
                $blob = json_decode($c['body'], true);
            }
        }
        $this->assertSame('base64', $blob['encoding']);
        $this->assertSame($binary, base64_decode($blob['content']));
    }

    // --- guard rails ----------------------------------------------------

    public function testRejectsCourseThatAlreadyHasRepo(): void
    {
        $this->makeFolder('BRIW', ['index.html' => 'x']);
        $this->insertCourse('C1', 'BRIW', 'https://github.com/org/existing');

        $result = convertLegacyFolderToRepo($this->db, 'C1', 'briw-course', null, ['scan_root' => $this->scanRoot]);

        $this->assertSame('danger', $result['type']);
        $this->assertEmpty($this->captured, 'No GitHub calls should be made');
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
        $this->assertEmpty($this->captured);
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
        $this->makeFolder('BRIW', ['index.html' => 'x']);
        $this->insertCourse('C1', 'BRIW', null);
        $result = convertLegacyFolderToRepo($this->db, 'C1', 'bad name/with slash', null, ['scan_root' => $this->scanRoot]);
        $this->assertSame('danger', $result['type']);
        $this->assertEmpty($this->captured);
    }

    public function testRejectsWhenRepoNameAlreadyExists(): void
    {
        $this->makeFolder('BRIW', ['index.html' => 'x']);
        $this->insertCourse('C1', 'BRIW', null);
        $this->installRoutingHook(['exists' => true]);

        $result = convertLegacyFolderToRepo($this->db, 'C1', 'briw-course', null, ['scan_root' => $this->scanRoot]);

        $this->assertSame('danger', $result['type']);
        $this->assertStringContainsString('already exists', $result['message']);
        // Only the existence check should have run — no repo creation.
        $this->assertCount(0, array_filter($this->captured, fn ($c) => str_ends_with(parse_url($c['url'], PHP_URL_PATH) ?? '', '/repos')));
    }

    public function testRejectsFolderExceedingFileSizeCap(): void
    {
        $this->makeFolder('BRIW', ['big.bin' => str_repeat('A', 5000), 'small.txt' => 'ok']);
        $this->insertCourse('C1', 'BRIW', null);

        $result = convertLegacyFolderToRepo($this->db, 'C1', 'briw-course', null, [
            'scan_root' => $this->scanRoot,
            'max_file_bytes' => 1000,
        ]);

        $this->assertSame('danger', $result['type']);
        $this->assertStringContainsString('big.bin', $result['message']);
        $this->assertEmpty($this->captured);
    }

    public function testRejectsFolderExceedingFileCountCap(): void
    {
        $this->makeFolder('BRIW', ['a.txt' => '1', 'b.txt' => '2', 'c.txt' => '3']);
        $this->insertCourse('C1', 'BRIW', null);

        $result = convertLegacyFolderToRepo($this->db, 'C1', 'briw-course', null, [
            'scan_root' => $this->scanRoot,
            'max_files' => 2,
        ]);

        $this->assertSame('danger', $result['type']);
        $this->assertEmpty($this->captured);
    }

    public function testSkipsJunkFiles(): void
    {
        $this->makeFolder('BRIW', [
            'index.html' => 'x',
            '.DS_Store' => 'junk',
            'Thumbs.db' => 'junk',
            '.git/config' => 'junk',
        ]);
        $this->insertCourse('C1', 'BRIW', null);
        $this->installRoutingHook(['exists' => false]);

        convertLegacyFolderToRepo($this->db, 'C1', 'briw-course', null, ['scan_root' => $this->scanRoot]);

        $blobCalls = array_filter($this->captured, fn ($c) => str_contains($c['url'], '/git/blobs'));
        $this->assertCount(1, $blobCalls, 'Only index.html should be uploaded');
    }

    public function testPathTraversalInFolderNameRejected(): void
    {
        $this->makeFolder('BRIW', ['index.html' => 'x']);
        $this->insertCourse('C1', '../BRIW', null);
        $result = convertLegacyFolderToRepo($this->db, 'C1', 'briw-course', null, ['scan_root' => $this->scanRoot]);
        $this->assertSame('danger', $result['type']);
        $this->assertEmpty($this->captured);
    }

    public function testFolderResolvedFromContentSourceScanRoot(): void
    {
        // Default (no scan_root override) should report not-configured when the
        // source's scan_root is empty (the dev default).
        $this->makeFolder('BRIW', ['index.html' => 'x']);
        $this->insertCourse('C1', 'BRIW', null);
        $result = convertLegacyFolderToRepo($this->db, 'C1', 'briw-course', null);
        $this->assertSame('danger', $result['type']);
        $this->assertEmpty($this->captured);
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

    /** @param array<string,string> $files relative path => contents */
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
            $json = fn (array $b) => ['status' => 201, 'body' => json_encode($b), 'curl_errno' => 0];

            // Existence check: GET /repos/{org}/{repo}
            if ($method === 'GET' && preg_match('#/repos/[^/]+/[^/]+$#', $path)) {
                return $repoExists
                    ? ['status' => 200, 'body' => json_encode(['full_name' => 'x']), 'curl_errno' => 0]
                    : ['status' => 404, 'body' => json_encode(['message' => 'Not Found']), 'curl_errno' => 0];
            }
            if ($method === 'POST' && str_ends_with($path, '/repos')) {
                return $json([
                    'full_name' => 'PSA-Corporate-Learning-Branch/briw-course',
                    'html_url' => 'https://github.com/PSA-Corporate-Learning-Branch/briw-course',
                    'default_branch' => 'main',
                    'owner' => ['login' => 'PSA-Corporate-Learning-Branch'],
                ]);
            }
            if (str_contains($path, '/git/blobs')) {
                return $json(['sha' => 'blob-' . bin2hex(random_bytes(4))]);
            }
            if (str_contains($path, '/git/trees')) {
                return $json(['sha' => 'tree-sha']);
            }
            if (str_contains($path, '/git/commits')) {
                return $json(['sha' => 'commit-sha']);
            }
            if (str_contains($path, '/git/refs')) {
                return $json(['ref' => 'refs/heads/main', 'object' => ['sha' => 'commit-sha']]);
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
