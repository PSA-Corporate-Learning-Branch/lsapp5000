<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

class DocumentationRenameTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');

        $this->db->prepare(
            "INSERT INTO github_docs (path, name, directory, title, content, sha, size, synced_at)
             VALUES ('docs/guides/old-name.md', 'old-name.md', 'docs/guides',
                     'Old Name', '# Old Name\n\nBody.', 'cachedsha', 18, '2026-04-20 09:00:00')"
        )->execute();

        $this->db->exec("INSERT INTO app_settings (key, value) VALUES ('documentation_write_repo', 'lsapp5000')");
        $this->db->exec("INSERT INTO app_settings (key, value) VALUES ('documentation_write_rate_limit_per_hour', '30')");
    }

    private function setWriteMode(string $mode): void
    {
        $this->db->prepare("INSERT INTO app_settings (key, value) VALUES ('documentation_write_mode', :v)
                            ON CONFLICT(key) DO UPDATE SET value = :v")
            ->execute([':v' => $mode]);
    }

    /**
     * @param array<int, array{status:int,body:array|string,curl_errno?:int}> $responses
     */
    private function githubQueueEnv(array $responses): array
    {
        return ['LSAPP_TEST_GITHUB_QUEUE' => base64_encode(json_encode($responses))];
    }

    public function testNonAdminPostReturns403(): void
    {
        $this->setWriteMode('direct-to-main');
        $response = $this->requestPage(
            'documentation/rename.php',
            [],
            [
                'csrf_token' => 'valid-csrf',
                'path' => 'docs/guides/old-name.md',
                'new_path' => 'docs/guides/new-name.md',
                'expected_sha' => 'cachedsha',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST001'],
            ['csrf_token' => 'valid-csrf']
        );

        $this->assertSame(403, $response['status']);
    }

    public function testBadCsrfReturns403(): void
    {
        $this->setWriteMode('direct-to-main');
        $response = $this->requestPage(
            'documentation/rename.php',
            [],
            [
                'csrf_token' => 'wrong',
                'path' => 'docs/guides/old-name.md',
                'new_path' => 'docs/guides/new-name.md',
                'expected_sha' => 'cachedsha',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'valid-csrf']
        );

        $this->assertSame(403, $response['status']);
    }

    public function testSamePathRejectedWithFlash(): void
    {
        $this->setWriteMode('direct-to-main');
        $response = $this->requestPage(
            'documentation/rename.php',
            [],
            [
                'csrf_token' => 'valid-csrf',
                'path' => 'docs/guides/old-name.md',
                'new_path' => 'docs/guides/old-name.md',
                'expected_sha' => 'cachedsha',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'valid-csrf']
        );

        $this->assertSame(302, $response['status']);
        $this->assertStringContainsString(
            'same as old path',
            $response['session']['_flash']['message'] ?? ''
        );
    }

    public function testInvalidNewPathRejected(): void
    {
        $this->setWriteMode('direct-to-main');
        $response = $this->requestPage(
            'documentation/rename.php',
            [],
            [
                'csrf_token' => 'valid-csrf',
                'path' => 'docs/guides/old-name.md',
                'new_path' => 'other/foo.md',
                'expected_sha' => 'cachedsha',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'valid-csrf']
        );

        $this->assertSame(302, $response['status']);
        $this->assertStringContainsString(
            'Invalid new path',
            $response['session']['_flash']['message'] ?? ''
        );
    }

    public function testCollisionOnNewPathRejected(): void
    {
        $this->setWriteMode('direct-to-main');
        $env = $this->githubQueueEnv([
            ['status' => 200, 'body' => [
                'content' => base64_encode('existing'),
                'sha' => 'existsha',
                'size' => 8,
            ]],
        ]);

        $response = $this->requestPage(
            'documentation/rename.php',
            [],
            [
                'csrf_token' => 'valid-csrf',
                'path' => 'docs/guides/old-name.md',
                'new_path' => 'docs/guides/new-name.md',
                'expected_sha' => 'cachedsha',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'valid-csrf'],
            $env
        );

        $this->assertSame(302, $response['status']);
        $this->assertStringContainsString(
            'A page already exists at the new path',
            $response['session']['_flash']['message'] ?? ''
        );
    }

    public function testHappyPathSwapsRowsAndProducesAuditEntries(): void
    {
        $this->setWriteMode('direct-to-main');
        $env = $this->githubQueueEnv([
            // Collision check: 404 = path is free.
            ['status' => 404, 'body' => ['message' => 'Not Found']],
            // githubRenameFile: GET old.
            ['status' => 200, 'body' => [
                'content' => base64_encode("# Old Name\n\nBody."),
                'sha' => 'cachedsha',
                'size' => 18,
            ]],
            // PUT new.
            ['status' => 201, 'body' => [
                'content' => ['sha' => 'renamesha', 'html_url' => ''],
                'commit' => ['sha' => 'createcommit', 'html_url' => ''],
            ]],
            // DELETE old.
            ['status' => 200, 'body' => [
                'commit' => ['sha' => 'deletecommit', 'html_url' => ''],
            ]],
        ]);

        $response = $this->requestPage(
            'documentation/rename.php',
            [],
            [
                'csrf_token' => 'valid-csrf',
                'path' => 'docs/guides/old-name.md',
                'new_path' => 'docs/guides/new-name.md',
                'expected_sha' => 'cachedsha',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'valid-csrf'],
            $env
        );

        $this->assertSame(302, $response['status']);
        $this->assertStringContainsString(
            'Moved to docs/guides/new-name.md',
            $response['session']['_flash']['message'] ?? ''
        );

        // Old row gone, new row present.
        $this->assertFalse(
            $this->db->query("SELECT path FROM github_docs WHERE path = 'docs/guides/old-name.md'")->fetch()
        );
        $newRow = $this->db->query(
            "SELECT path, content, sha FROM github_docs WHERE path = 'docs/guides/new-name.md'"
        )->fetch();
        $this->assertNotFalse($newRow);
        $this->assertSame("# Old Name\n\nBody.", $newRow['content']);
        $this->assertSame('renamesha', $newRow['sha']);

        // Audit insert at new path + delete at old path (order may vary).
        $auditEntities = $this->db->query(
            "SELECT action, entity_id FROM audit_log
             WHERE entity_type = 'github_docs'
               AND entity_id IN ('docs/guides/old-name.md', 'docs/guides/new-name.md')
             ORDER BY id"
        )->fetchAll();

        $actions = array_column($auditEntities, 'action');
        $this->assertContains('insert', $actions);
        $this->assertContains('delete', $actions);
    }

    public function testPartialRenameSurfacedWithRecoveryFlash(): void
    {
        $this->setWriteMode('direct-to-main');
        $env = $this->githubQueueEnv([
            ['status' => 404, 'body' => ['message' => 'Not Found']],
            ['status' => 200, 'body' => [
                'content' => base64_encode("# Old"),
                'sha' => 'cachedsha',
                'size' => 5,
            ]],
            ['status' => 201, 'body' => [
                'content' => ['sha' => 'newsha', 'html_url' => ''],
                'commit' => ['sha' => 'cc', 'html_url' => ''],
            ]],
            // DELETE on old fails.
            ['status' => 409, 'body' => ['message' => 'is at X but expected Y']],
        ]);

        $response = $this->requestPage(
            'documentation/rename.php',
            [],
            [
                'csrf_token' => 'valid-csrf',
                'path' => 'docs/guides/old-name.md',
                'new_path' => 'docs/guides/new-name.md',
                'expected_sha' => 'cachedsha',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'valid-csrf'],
            $env
        );

        $this->assertSame(302, $response['status']);
        $this->assertStringContainsString(
            'New file was created but the old file could not be deleted',
            $response['session']['_flash']['message'] ?? ''
        );
    }

    public function testEditFormShowsRenameDetailsBlock(): void
    {
        $this->setWriteMode('direct-to-main');
        $env = $this->githubQueueEnv([
            ['status' => 200, 'body' => [
                'content' => base64_encode("# Old Name\n\nBody."),
                'sha' => 'cachedsha',
                'size' => 18,
            ]],
        ]);

        $response = $this->requestPage(
            'documentation/github-doc.php',
            ['path' => 'docs/guides/old-name.md', 'edit' => '1'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            [],
            $env
        );

        $this->assertPageRenders($response);
        $this->assertStringContainsString('Move or rename this page', $response['body']);
        $this->assertStringContainsString('action="/lsapp/documentation/rename.php"', $response['body']);
        $this->assertStringContainsString('name="new_path"', $response['body']);
    }
}
