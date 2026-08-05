<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

class DocumentationDeleteTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');

        $this->db->prepare(
            "INSERT INTO github_docs (path, name, directory, title, content, sha, size, synced_at)
             VALUES ('docs/guides/disposable.md', 'disposable.md', 'docs/guides',
                     'Disposable', '# Disposable\n\nGoes away.', 'cachedsha', 25, '2026-04-20 09:00:00')"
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

    public function testViewerHasNoDeleteUI(): void
    {
        $this->setWriteMode('direct-to-main');
        $response = $this->requestPage(
            'documentation/github-doc.php',
            ['path' => 'docs/guides/disposable.md'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002']
        );

        $this->assertStringNotContainsString('documentation/delete.php', $response['body']);
        $this->assertStringNotContainsString('Delete this page', $response['body']);
    }

    public function testEditFormShowsDeleteUI(): void
    {
        $this->setWriteMode('direct-to-main');
        $env = $this->githubQueueEnv([
            ['status' => 200, 'body' => [
                'content' => base64_encode("# Disposable\n\nGoes away."),
                'sha' => 'cachedsha',
                'size' => 25,
            ]],
        ]);

        $response = $this->requestPage(
            'documentation/github-doc.php',
            ['path' => 'docs/guides/disposable.md', 'edit' => '1'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            [],
            $env
        );

        $this->assertPageRenders($response);
        $this->assertStringContainsString('Delete this page', $response['body']);
        $this->assertStringContainsString('action="/lsapp/documentation/delete.php"', $response['body']);
        $this->assertStringContainsString('name="confirmed" value="1"', $response['body']);
    }

    public function testNonAdminPostReturns403(): void
    {
        $this->setWriteMode('direct-to-main');
        $response = $this->requestPage(
            'documentation/delete.php',
            [],
            [
                'csrf_token' => 'valid-csrf',
                'path' => 'docs/guides/disposable.md',
                'expected_sha' => 'cachedsha',
                'confirmed' => '1',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST001'],
            ['csrf_token' => 'valid-csrf']
        );

        $this->assertSame(403, $response['status']);
    }

    public function testUnconfirmedPostShortCircuits(): void
    {
        $this->setWriteMode('direct-to-main');
        $response = $this->requestPage(
            'documentation/delete.php',
            [],
            [
                'csrf_token' => 'valid-csrf',
                'path' => 'docs/guides/disposable.md',
                'expected_sha' => 'cachedsha',
                // confirmed missing
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'valid-csrf']
        );

        $this->assertSame(302, $response['status']);
        $this->assertStringContainsString(
            'must be confirmed',
            $response['session']['_flash']['message'] ?? ''
        );
        // Row still present.
        $row = $this->db->query(
            "SELECT path FROM github_docs WHERE path = 'docs/guides/disposable.md'"
        )->fetch();
        $this->assertNotFalse($row);
    }

    public function testHappyPathDeletesAndAuditsAndRedirectsToIndex(): void
    {
        $this->setWriteMode('direct-to-main');
        $env = $this->githubQueueEnv([
            ['status' => 200, 'body' => [
                'commit' => ['sha' => 'deletecommit', 'html_url' => ''],
            ]],
        ]);

        $response = $this->requestPage(
            'documentation/delete.php',
            [],
            [
                'csrf_token' => 'valid-csrf',
                'path' => 'docs/guides/disposable.md',
                'expected_sha' => 'cachedsha',
                'confirmed' => '1',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'valid-csrf'],
            $env
        );

        $this->assertSame(302, $response['status']);
        $this->assertStringContainsString(
            'Deleted: docs/guides/disposable.md',
            $response['session']['_flash']['message'] ?? ''
        );
        $this->assertSame('success', $response['session']['_flash']['type'] ?? '');

        // Row removed.
        $row = $this->db->query(
            "SELECT path FROM github_docs WHERE path = 'docs/guides/disposable.md'"
        )->fetch();
        $this->assertFalse($row);

        // Audit row from the trigger.
        $audit = $this->db->query(
            "SELECT action, entity_id FROM audit_log
             WHERE entity_type = 'github_docs' AND action = 'delete'
             ORDER BY id DESC LIMIT 1"
        )->fetch();
        $this->assertSame('docs/guides/disposable.md', $audit['entity_id']);
    }

    public function testGithubConflictSurfacedAsFlash(): void
    {
        $this->setWriteMode('direct-to-main');
        $env = $this->githubQueueEnv([
            ['status' => 409, 'body' => ['message' => 'is at A but expected B']],
        ]);

        $response = $this->requestPage(
            'documentation/delete.php',
            [],
            [
                'csrf_token' => 'valid-csrf',
                'path' => 'docs/guides/disposable.md',
                'expected_sha' => 'staleSha',
                'confirmed' => '1',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'valid-csrf'],
            $env
        );

        $this->assertSame(302, $response['status']);
        $this->assertStringContainsString(
            'changed upstream',
            $response['session']['_flash']['message'] ?? ''
        );
        // Row preserved on failure.
        $row = $this->db->query(
            "SELECT path FROM github_docs WHERE path = 'docs/guides/disposable.md'"
        )->fetch();
        $this->assertNotFalse($row);
    }
}
