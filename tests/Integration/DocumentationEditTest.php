<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

class DocumentationEditTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');

        // TEST001 = level 0 (regular user); TEST002 = level 2 (super, also passes admin checks).
        // Insert one cached doc that we can render and edit.
        $this->db->prepare(
            "INSERT INTO github_docs (path, name, directory, title, content, sha, size, synced_at)
             VALUES ('docs/guides/leave-calendar.md', 'leave-calendar.md', 'docs/guides',
                     'Leave Calendar', '# Leave Calendar' || char(10) || char(10) || 'Cached body.',
                     'cachedsha', 32, '2026-04-20 09:00:00')"
        )->execute();

        // Seed app_settings the page reads. Encryption key is set by the
        // shared APP_ENCRYPTION_KEY constant defined in render_page.php's chain.
        $this->db->exec("INSERT INTO app_settings (key, value) VALUES ('github_org', 'PSA-Corporate-Learning-Branch')");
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

    /* ------------------------------------------------------------------ */
    /* Viewer affordances                                                  */
    /* ------------------------------------------------------------------ */

    public function testNonAdminDoesNotSeeEditButtonOnViewer(): void
    {
        $this->setWriteMode('direct-to-main');
        $response = $this->requestPage(
            'documentation/github-doc.php',
            ['path' => 'docs/guides/leave-calendar.md'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST001']
        );

        $this->assertPageRenders($response);
        $this->assertStringContainsString('Leave Calendar', $response['body']);
        $this->assertStringNotContainsString('?path=docs/guides/leave-calendar.md&amp;edit=1', $response['body']);
    }

    public function testAdminWithoutWritesEnabledDoesNotSeeEditButton(): void
    {
        $this->setWriteMode('disabled');
        $response = $this->requestPage(
            'documentation/github-doc.php',
            ['path' => 'docs/guides/leave-calendar.md'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002']
        );

        $this->assertPageRenders($response);
        $this->assertStringNotContainsString('?path=docs/guides/leave-calendar.md&amp;edit=1', $response['body']);
    }

    public function testAdminWithWritesEnabledSeesEditButton(): void
    {
        $this->setWriteMode('direct-to-main');
        $response = $this->requestPage(
            'documentation/github-doc.php',
            ['path' => 'docs/guides/leave-calendar.md'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002']
        );

        $this->assertPageRenders($response);
        $this->assertStringContainsString('edit=1', $response['body']);
        $this->assertStringContainsString('History', $response['body']);
    }

    public function testHistoryLinkVisibleEvenToNonAdmins(): void
    {
        $this->setWriteMode('direct-to-main');
        $response = $this->requestPage(
            'documentation/github-doc.php',
            ['path' => 'docs/guides/leave-calendar.md'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST001']
        );

        $this->assertStringContainsString('audit/?entity_type=github_docs', $response['body']);
        // Exact-match filter rather than the looser ?q= LIKE search.
        $this->assertStringContainsString(
            'entity_id=' . urlencode('docs/guides/leave-calendar.md'),
            $response['body']
        );
    }

    /* ------------------------------------------------------------------ */
    /* Edit form rendering                                                 */
    /* ------------------------------------------------------------------ */

    public function testNonAdminCannotEnterEditMode(): void
    {
        $this->setWriteMode('direct-to-main');
        $response = $this->requestPage(
            'documentation/github-doc.php',
            ['path' => 'docs/guides/leave-calendar.md', 'edit' => '1'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST001']
        );

        // Falls through to viewer (not the edit form). Assert on the doc
        // editor's own textarea id — `data-easymde` alone is no longer a valid
        // proxy now that the page-feedback modal (present on every page) also
        // carries a data-easymde field.
        $this->assertPageRenders($response);
        $this->assertStringNotContainsString('id="doc_content"', $response['body']);
        $this->assertStringNotContainsString('expected_sha', $response['body']);
    }

    public function testAdminEditFormRendersWithUpstreamContentAndSha(): void
    {
        $this->setWriteMode('direct-to-main');
        $upstream = "# Upstream version\n\nFresh content from GitHub.";
        $env = $this->githubQueueEnv([
            ['status' => 200, 'body' => [
                'content' => base64_encode($upstream),
                'sha' => 'upstreamsha999',
                'size' => strlen($upstream),
            ]],
        ]);

        $response = $this->requestPage(
            'documentation/github-doc.php',
            ['path' => 'docs/guides/leave-calendar.md', 'edit' => '1'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            [],
            $env
        );

        // Assert the doc editor specifically (its own textarea id), not the
        // bare `data-easymde` attribute — that now also appears via the
        // page-feedback modal and would pass even if the doc editor regressed.
        $this->assertPageRenders($response);
        $this->assertStringContainsString('id="doc_content"', $response['body']);
        $this->assertStringContainsString('value="upstreamsha999"', $response['body']);
        $this->assertStringContainsString('Fresh content from GitHub.', $response['body']);
        // Paste-to-Markdown is wired on the edit editor (#343).
        $this->assertStringContainsString('data-easymde-html-paste=', $response['body']);
    }

    public function testEditModeMovesPageSettingsToSidebar(): void
    {
        $this->setWriteMode('direct-to-main');
        $upstream = "# Upstream version\n\nFresh content from GitHub.";
        $env = $this->githubQueueEnv([
            ['status' => 200, 'body' => [
                'content' => base64_encode($upstream),
                'sha' => 'upstreamsha999',
                'size' => strlen($upstream),
            ]],
        ]);

        $response = $this->requestPage(
            'documentation/github-doc.php',
            ['path' => 'docs/guides/leave-calendar.md', 'edit' => '1'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            [],
            $env
        );

        $this->assertPageRenders($response);
        // Edit mode now carries a dedicated sidebar (#356) holding the page-settings
        // actions — the move/rename and delete controls moved out of the card body.
        $this->assertStringContainsString('id="docsEditSidebar"', $response['body']);
        $this->assertStringContainsString('Move or rename this page', $response['body']);
        $this->assertStringContainsString('Delete this page', $response['body']);
        // Both actions still post to their handlers.
        $this->assertStringContainsString('/documentation/rename.php', $response['body']);
        $this->assertStringContainsString('/documentation/delete.php', $response['body']);
        // The move/rename control sits inside the sidebar, ahead of the editor card.
        $sidebarPos = strpos($response['body'], 'id="docsEditSidebar"');
        $editorPos = strpos($response['body'], 'id="doc_content"');
        $renamePos = strpos($response['body'], 'Move or rename this page');
        $this->assertNotFalse($sidebarPos);
        $this->assertNotFalse($editorPos);
        $this->assertGreaterThan($sidebarPos, $renamePos);
        $this->assertLessThan($editorPos, $renamePos);
    }

    public function testEditFormShowsStaleBannerWhenUpstreamDiffersFromCache(): void
    {
        $this->setWriteMode('direct-to-main');
        $env = $this->githubQueueEnv([
            ['status' => 200, 'body' => [
                'content' => base64_encode('Different upstream content.'),
                'sha' => 'differentsha',
                'size' => 27,
            ]],
        ]);

        $response = $this->requestPage(
            'documentation/github-doc.php',
            ['path' => 'docs/guides/leave-calendar.md', 'edit' => '1'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            [],
            $env
        );

        $this->assertStringContainsString('Upstream is ahead of our cache', $response['body']);
    }

    /* ------------------------------------------------------------------ */
    /* save.php POST handler                                               */
    /* ------------------------------------------------------------------ */

    public function testSaveHappyPathRedirectsAndUpdatesRow(): void
    {
        $this->setWriteMode('direct-to-main');
        $env = $this->githubQueueEnv([
            ['status' => 200, 'body' => [
                'content' => ['sha' => 'newsha', 'html_url' => 'https://github.com/x/y/blob/main/docs/guides/leave-calendar.md'],
                'commit' => ['sha' => 'committed', 'html_url' => ''],
            ]],
        ]);

        $response = $this->requestPage(
            'documentation/save.php',
            [],
            [
                'csrf_token' => 'valid-csrf',
                'path' => 'docs/guides/leave-calendar.md',
                'expected_sha' => 'cachedsha',
                'content' => "# Leave Calendar\n\nUpdated body.",
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'valid-csrf'],
            $env
        );

        $this->assertSame(302, $response['status']);
        $this->assertSame('Page saved.', $response['session']['_flash']['message'] ?? '');
        $this->assertSame('success', $response['session']['_flash']['type'] ?? '');

        $row = $this->db->query(
            "SELECT content, sha FROM github_docs WHERE path = 'docs/guides/leave-calendar.md'"
        )->fetch();
        $this->assertSame("# Leave Calendar\n\nUpdated body.", $row['content']);
        $this->assertSame('newsha', $row['sha']);

        // Audit row from the trigger.
        $audit = $this->db->query(
            "SELECT action, entity_id FROM audit_log
             WHERE entity_type = 'github_docs' AND action = 'update'
             ORDER BY id DESC LIMIT 1"
        )->fetch();
        $this->assertNotFalse($audit);
        $this->assertSame('docs/guides/leave-calendar.md', $audit['entity_id']);
    }

    public function testSaveByNonAdminReturns403(): void
    {
        $this->setWriteMode('direct-to-main');
        $response = $this->requestPage(
            'documentation/save.php',
            [],
            [
                'csrf_token' => 'valid-csrf',
                'path' => 'docs/guides/leave-calendar.md',
                'expected_sha' => 'cachedsha',
                'content' => 'malicious',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST001'],
            ['csrf_token' => 'valid-csrf']
        );

        $this->assertSame(403, $response['status']);
    }

    public function testSaveWithBadCsrfReturns403(): void
    {
        $this->setWriteMode('direct-to-main');
        $response = $this->requestPage(
            'documentation/save.php',
            [],
            [
                'csrf_token' => 'wrong-token',
                'path' => 'docs/guides/leave-calendar.md',
                'expected_sha' => 'cachedsha',
                'content' => 'body',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'valid-csrf']
        );

        $this->assertSame(403, $response['status']);
    }

    public function testSaveWithStaleShaRendersConflictView(): void
    {
        $this->setWriteMode('direct-to-main');
        $env = $this->githubQueueEnv([
            // First call: githubWriteFile returns 409.
            ['status' => 409, 'body' => ['message' => 'is at upstreamSha but expected staleSha']],
            // Second call: saveDocumentationPage fetches fresh upstream for the conflict envelope.
            ['status' => 200, 'body' => [
                'content' => base64_encode("# Upstream\n\nNewer content."),
                'sha' => 'reallyfresh',
                'size' => 24,
            ]],
        ]);

        $response = $this->requestPage(
            'documentation/save.php',
            [],
            [
                'csrf_token' => 'valid-csrf',
                'path' => 'docs/guides/leave-calendar.md',
                'expected_sha' => 'staleSha',
                'content' => "My local edits.",
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'valid-csrf'],
            $env
        );

        $this->assertPageRenders($response);
        $this->assertStringContainsString('Latest on GitHub', $response['body']);
        $this->assertStringContainsString('Your attempted save', $response['body']);
        $this->assertStringContainsString('Newer content.', $response['body']);
        $this->assertStringContainsString('My local edits.', $response['body']);
        $this->assertStringContainsString('Reload upstream and re-edit', $response['body']);
    }

    public function testSaveWhenWritesDisabledFlashesError(): void
    {
        $this->setWriteMode('disabled');
        $response = $this->requestPage(
            'documentation/save.php',
            [],
            [
                'csrf_token' => 'valid-csrf',
                'path' => 'docs/guides/leave-calendar.md',
                'expected_sha' => 'cachedsha',
                'content' => 'body',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'valid-csrf']
        );

        $this->assertSame(302, $response['status']);
        $this->assertStringContainsString('disabled', $response['session']['_flash']['message'] ?? '');
        $this->assertSame('danger', $response['session']['_flash']['type'] ?? '');
    }

    public function testSaveRateLimitedFlashesError(): void
    {
        $this->setWriteMode('direct-to-main');
        $this->db->exec("UPDATE app_settings SET value = '1' WHERE key = 'documentation_write_rate_limit_per_hour'");
        // Pre-fill the bucket so the next save hits the ceiling. Note that
        // getAuthenticatedUser() strips the "IDIR\" prefix, so the IDIR seen
        // by the service is "TEST002", not "IDIR\TEST002".
        $bucket = gmdate('Y-m-d H');
        $this->db->prepare(
            "INSERT INTO documentation_write_limits (idir, bucket_hour, write_count) VALUES (?, ?, 1)"
        )->execute(['TEST002', $bucket]);

        $response = $this->requestPage(
            'documentation/save.php',
            [],
            [
                'csrf_token' => 'valid-csrf',
                'path' => 'docs/guides/leave-calendar.md',
                'expected_sha' => 'cachedsha',
                'content' => 'body',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'valid-csrf']
        );

        $this->assertSame(302, $response['status']);
        $this->assertStringContainsString('limit reached', $response['session']['_flash']['message'] ?? '');
    }
}
