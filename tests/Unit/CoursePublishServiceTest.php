<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;

class CoursePublishServiceTest extends TestCase
{
    private string $publishBase;

    protected function setUp(): void
    {
        parent::setUp();

        if (!defined('APP_ENCRYPTION_KEY')) {
            define('APP_ENCRYPTION_KEY', base64_encode(str_repeat('k', SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
        }

        require_once __DIR__ . '/../../includes/config.php';
        require_once __DIR__ . '/../../includes/github_client.php';
        require_once __DIR__ . '/../../includes/course_publish_service.php';

        $GLOBALS['db'] = $this->db;
        $GLOBALS['__github_http_hook'] = null;

        $this->publishBase = __DIR__ . '/../tmp/courses-' . bin2hex(random_bytes(6)) . '/';
    }

    protected function tearDown(): void
    {
        $GLOBALS['__github_http_hook'] = null;
        $this->rrmdir($this->publishBase);
        parent::tearDown();
    }

    // --- slug parsing ---------------------------------------------------

    public function testSlugFromFullUrl(): void
    {
        $this->assertSame(
            'finance-foundations',
            coursePublishSlug('https://github.com/PSA-Corporate-Learning-Branch/finance-foundations')
        );
    }

    public function testSlugRejectsUnparseableUrl(): void
    {
        $this->assertNull(coursePublishSlug('not a url'));
        $this->assertNull(coursePublishSlug(''));
    }

    // --- streaming download --------------------------------------------

    public function testStreamDownloadWritesZipToFile(): void
    {
        $zip = $this->makeRepoZip('org-repo-x', ['a.txt' => 'hi']);
        $this->installZipHook($zip);

        $dest = sys_get_temp_dir() . '/lsapp-zip-test-' . bin2hex(random_bytes(4)) . '.zip';
        $ok = githubDownloadRepoZipToFile('org', 'repo', $dest);

        $this->assertTrue($ok);
        $this->assertFileExists($dest);
        $this->assertSame($zip, file_get_contents($dest));
        @unlink($dest);
    }

    // --- publish happy path --------------------------------------------

    public function testPublishExtractsRepoStrippingTopDir(): void
    {
        $this->insertCourse('C1', 'https://github.com/org/finance-foundations');
        $this->installZipHook($this->makeRepoZip('org-finance-foundations-abc123', [
            'index.html' => '<h1>Hello</h1>',
            'sub/page.html' => 'inner',
        ]));

        $result = publishCourseRepo($this->db, 'C1', 'private', $this->publishBase);

        $this->assertSame('success', $result['type']);

        $slugDir = $this->publishBase . 'private/finance-foundations/';
        $this->assertFileExists($slugDir . 'index.html');
        $this->assertFileExists($slugDir . 'sub/page.html');
        $this->assertSame('<h1>Hello</h1>', file_get_contents($slugDir . 'index.html'));
        // top dir "org-finance-foundations-abc123" must not appear
        $this->assertDirectoryDoesNotExist($slugDir . 'org-finance-foundations-abc123');

        $row = $this->db->query("SELECT repo_publish_target, repo_published_at FROM courses WHERE course_id = 'C1'")->fetch();
        $this->assertSame('private', $row['repo_publish_target']);
        $this->assertNotEmpty($row['repo_published_at']);

        $audit = $this->db->query("SELECT COUNT(*) FROM audit_log WHERE entity_type = 'courses' AND entity_id = 'C1' AND action = 'update'")->fetchColumn();
        $this->assertGreaterThanOrEqual(1, (int)$audit);
    }

    public function testPublishFailsWithoutRepositoryUrl(): void
    {
        $this->insertCourse('C2', null);
        $result = publishCourseRepo($this->db, 'C2', 'private', $this->publishBase);
        $this->assertSame('danger', $result['type']);
        $this->assertDirectoryDoesNotExist($this->publishBase . 'private');
    }

    // --- switching sides ------------------------------------------------

    public function testSwitchingTargetMovesContentAndCleansOldSide(): void
    {
        $this->insertCourse('C3', 'https://github.com/org/finance-foundations');

        $this->installZipHook($this->makeRepoZip('org-repo-aaa', ['index.html' => 'v1']));
        publishCourseRepo($this->db, 'C3', 'private', $this->publishBase);
        $this->assertFileExists($this->publishBase . 'private/finance-foundations/index.html');

        $this->installZipHook($this->makeRepoZip('org-repo-bbb', ['index.html' => 'v2']));
        $result = publishCourseRepo($this->db, 'C3', 'public', $this->publishBase);

        $this->assertSame('success', $result['type']);
        $this->assertFileExists($this->publishBase . 'public/finance-foundations/index.html');
        $this->assertDirectoryDoesNotExist($this->publishBase . 'private/finance-foundations');

        $target = $this->db->query("SELECT repo_publish_target FROM courses WHERE course_id = 'C3'")->fetchColumn();
        $this->assertSame('public', $target);
    }

    // --- unpublish ------------------------------------------------------

    public function testUnpublishRemovesBothSidesAndClearsState(): void
    {
        $this->insertCourse('C4', 'https://github.com/org/finance-foundations');
        $this->installZipHook($this->makeRepoZip('org-repo-ccc', ['index.html' => 'x']));
        publishCourseRepo($this->db, 'C4', 'private', $this->publishBase);

        $result = unpublishCourseRepo($this->db, 'C4', $this->publishBase);
        $this->assertSame('success', $result['type']);

        $this->assertDirectoryDoesNotExist($this->publishBase . 'private/finance-foundations');
        $this->assertDirectoryDoesNotExist($this->publishBase . 'public/finance-foundations');

        $row = $this->db->query("SELECT repo_publish_target, repo_published_at, repo_published_ref FROM courses WHERE course_id = 'C4'")->fetch();
        $this->assertNull($row['repo_publish_target']);
        $this->assertNull($row['repo_published_at']);
        $this->assertNull($row['repo_published_ref']);
    }

    // --- path traversal guard ------------------------------------------

    public function testZipEntriesCannotEscapePublishDir(): void
    {
        $this->insertCourse('C5', 'https://github.com/org/finance-foundations');
        $this->installZipHook($this->makeRepoZip('org-repo-ddd', [
            'index.html' => 'safe',
            '../../escape.txt' => 'pwned',
        ]));

        publishCourseRepo($this->db, 'C5', 'private', $this->publishBase);

        // The malicious entry must not have escaped the publish base.
        $this->assertFileDoesNotExist(dirname(rtrim($this->publishBase, '/')) . '/escape.txt');
        $this->assertFileDoesNotExist($this->publishBase . 'escape.txt');
        // The safe file should still land.
        $this->assertFileExists($this->publishBase . 'private/finance-foundations/index.html');
    }

    // --- helpers --------------------------------------------------------

    private function insertCourse(string $id, ?string $repoUrl): void
    {
        $stmt = $this->db->prepare("INSERT INTO courses (course_id, course_name, repository_url) VALUES (?, ?, ?)");
        $stmt->execute([$id, 'Course ' . $id, $repoUrl]);
    }

    /** @param array<string,string> $files relative path => contents */
    private function makeRepoZip(string $topDir, array $files): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'repozip-') . '.zip';
        $zip = new \ZipArchive();
        $zip->open($tmp, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addEmptyDir($topDir);
        foreach ($files as $rel => $contents) {
            $zip->addFromString($topDir . '/' . $rel, $contents);
        }
        $zip->close();
        $bytes = file_get_contents($tmp);
        unlink($tmp);
        return $bytes;
    }

    private function installZipHook(string $zipBytes): void
    {
        $GLOBALS['__github_http_hook'] = function (string $method, string $url, array $headers, ?string $body) use ($zipBytes): array {
            return ['status' => 200, 'body' => $zipBytes, 'curl_errno' => 0];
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
