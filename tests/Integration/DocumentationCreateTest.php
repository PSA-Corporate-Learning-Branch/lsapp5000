<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

class DocumentationCreateTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');

        $this->db->prepare(
            "INSERT INTO github_docs (path, name, directory, title, content, sha, size, synced_at)
             VALUES ('docs/guides/leave-calendar.md', 'leave-calendar.md', 'docs/guides',
                     'Leave Calendar', '# Leave Calendar', 'cachedsha', 16, '2026-04-20 09:00:00')"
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

    public function testNonAdminGets403(): void
    {
        $this->setWriteMode('direct-to-main');
        $response = $this->requestPage(
            'documentation/new.php',
            [],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST001']
        );

        $this->assertSame(403, $response['status']);
    }

    public function testAdminGetsFormWithTypeDropdown(): void
    {
        $this->setWriteMode('direct-to-main');
        $response = $this->requestPage(
            'documentation/new.php',
            [],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002']
        );

        $this->assertPageRenders($response);
        // The New-page form carries the shared docs sidebar (#370), with its
        // "New page" menu item highlighted as the current page.
        $this->assertStringContainsString('id="docsSidebar"', $response['body']);
        $this->assertStringContainsString('new.php" class="list-group-item list-group-item-action active"', $response['body']);
        // Type dropdown (#367) — the folder is derived from the type, and the old
        // free-form "New folder…" option is gone.
        $this->assertStringContainsString('name="type"', $response['body']);
        $this->assertStringContainsString('value="guides"', $response['body']);
        $this->assertStringContainsString('value="reference"', $response['body']);
        $this->assertStringContainsString('value="general"', $response['body']);
        $this->assertStringNotContainsString('value="__new__"', $response['body']);
        // The doc-create markdown editor specifically — not the bare
        // `data-easymde` attribute, which now also appears via the
        // page-feedback modal present on every page.
        $this->assertStringContainsString('id="body" name="body"', $response['body']);
        // Paste-to-Markdown is wired on the create editor too (#343), not just edit.
        $this->assertStringContainsString('data-easymde-html-paste=', $response['body']);
    }

    public function testDirQueryParamPreFillsType(): void
    {
        $this->setWriteMode('direct-to-main');
        $response = $this->requestPage(
            'documentation/new.php',
            ['dir' => 'docs/guides'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002']
        );

        // ?dir maps to its top-level folder → the matching type is pre-selected.
        $this->assertMatchesRegularExpression(
            '/value="guides"\s+selected/',
            $response['body']
        );
    }

    public function testDirQueryParamWithUnknownFolderFallsBackToDefaultType(): void
    {
        $this->setWriteMode('direct-to-main');
        $response = $this->requestPage(
            'documentation/new.php',
            ['dir' => '../etc'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002']
        );

        // A non-docs / unknown dir falls back to the first type (Guide).
        $this->assertMatchesRegularExpression(
            '/value="guides"\s+selected/',
            $response['body']
        );
    }

    public function testHappyPathCreatesPage(): void
    {
        $this->setWriteMode('direct-to-main');
        $env = $this->githubQueueEnv([
            // Phase 1's createDocumentationPage first checks for an existing file
            // via githubGetFileFresh — return 404 to indicate "free path".
            ['status' => 404, 'body' => ['message' => 'Not Found']],
            // Then the actual create.
            ['status' => 201, 'body' => [
                'content' => ['sha' => 'createdsha', 'html_url' => ''],
                'commit' => ['sha' => 'cc', 'html_url' => ''],
            ]],
        ]);

        $response = $this->requestPage(
            'documentation/new.php',
            [],
            [
                'csrf_token' => 'valid-csrf',
                'type' => 'guides',
                'filename' => 'fresh-page.md',
                'title' => 'Fresh Page',
                'body' => 'New body content.',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'valid-csrf'],
            $env
        );

        $this->assertSame(302, $response['status']);
        $this->assertSame('Page created.', $response['session']['_flash']['message'] ?? '');
        $this->assertSame('success', $response['session']['_flash']['type'] ?? '');

        $row = $this->db->query(
            "SELECT path, content, sha FROM github_docs WHERE path = 'docs/guides/fresh-page.md'"
        )->fetch();
        $this->assertNotFalse($row);
        $this->assertSame("# Fresh Page\n\nNew body content.\n", $row['content']);
        $this->assertSame('createdsha', $row['sha']);

        // Audit insert row from the trigger.
        $audit = $this->db->query(
            "SELECT action, entity_id FROM audit_log
             WHERE entity_type = 'github_docs' AND action = 'insert'
             ORDER BY id DESC LIMIT 1"
        )->fetch();
        $this->assertSame('docs/guides/fresh-page.md', $audit['entity_id']);
    }

    public function testFilenameAutoSlugifiesFromTitleWhenBlank(): void
    {
        $this->setWriteMode('direct-to-main');
        $env = $this->githubQueueEnv([
            ['status' => 404, 'body' => ['message' => 'Not Found']],
            ['status' => 201, 'body' => [
                'content' => ['sha' => 's', 'html_url' => ''],
                'commit' => ['sha' => 'c', 'html_url' => ''],
            ]],
        ]);

        $this->requestPage(
            'documentation/new.php',
            [],
            [
                'csrf_token' => 'valid-csrf',
                'type' => 'guides',
                'filename' => '',
                'title' => 'My Brand New Guide',
                'body' => '',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'valid-csrf'],
            $env
        );

        $row = $this->db->query(
            "SELECT path FROM github_docs WHERE path LIKE 'docs/guides/my-brand%'"
        )->fetch();
        $this->assertSame('docs/guides/my-brand-new-guide.md', $row['path']);
    }

    public function testBodyWithExistingHeadingNotPrepended(): void
    {
        $this->setWriteMode('direct-to-main');
        $env = $this->githubQueueEnv([
            ['status' => 404, 'body' => ['message' => 'Not Found']],
            ['status' => 201, 'body' => [
                'content' => ['sha' => 's', 'html_url' => ''],
                'commit' => ['sha' => 'c', 'html_url' => ''],
            ]],
        ]);

        $this->requestPage(
            'documentation/new.php',
            [],
            [
                'csrf_token' => 'valid-csrf',
                'type' => 'guides',
                'filename' => 'preheaded.md',
                'title' => 'Ignored',
                'body' => "# Already has heading\n\nBody.",
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'valid-csrf'],
            $env
        );

        $row = $this->db->query(
            "SELECT content FROM github_docs WHERE path = 'docs/guides/preheaded.md'"
        )->fetch();
        $this->assertStringStartsWith("# Already has heading", $row['content']);
        $this->assertStringNotContainsString('# Ignored', $row['content']);
    }

    public function testCollisionRendersFormWithFlash(): void
    {
        $this->setWriteMode('direct-to-main');
        $env = $this->githubQueueEnv([
            // Existing-file check returns 200 → already exists.
            ['status' => 200, 'body' => [
                'content' => base64_encode('existing'),
                'sha' => 'existsha',
                'size' => 8,
            ]],
        ]);

        $response = $this->requestPage(
            'documentation/new.php',
            [],
            [
                'csrf_token' => 'valid-csrf',
                'type' => 'guides',
                'filename' => 'leave-calendar.md',
                'title' => 'Override',
                'body' => 'My body',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'valid-csrf'],
            $env
        );

        $this->assertPageRenders($response);
        $this->assertStringContainsString('A page already exists at that path.', $response['body']);
        // User's input preserved
        $this->assertStringContainsString('value="Override"', $response['body']);
        $this->assertStringContainsString('My body', $response['body']);
    }

    public function testBadCsrfReturns403(): void
    {
        $this->setWriteMode('direct-to-main');
        $response = $this->requestPage(
            'documentation/new.php',
            [],
            [
                'csrf_token' => 'wrong-token',
                'type' => 'guides',
                'filename' => 'foo.md',
                'title' => 'Foo',
                'body' => 'body',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'valid-csrf']
        );

        $this->assertSame(403, $response['status']);
    }

    public function testWritesDisabledRedirectsWithFlash(): void
    {
        $this->setWriteMode('disabled');
        $response = $this->requestPage(
            'documentation/new.php',
            [],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002']
        );

        $this->assertSame(302, $response['status']);
        $this->assertStringContainsString('disabled', $response['session']['_flash']['message'] ?? '');
    }

    public function testTypeDeterminesTheFolder(): void
    {
        $this->setWriteMode('direct-to-main');
        $env = $this->githubQueueEnv([
            ['status' => 404, 'body' => ['message' => 'Not Found']],
            ['status' => 201, 'body' => [
                'content' => ['sha' => 's', 'html_url' => ''],
                'commit' => ['sha' => 'c', 'html_url' => ''],
            ]],
        ]);

        $this->requestPage(
            'documentation/new.php',
            [],
            [
                'csrf_token' => 'valid-csrf',
                'type' => 'reference',
                'filename' => 'first-page.md',
                'title' => 'First Page',
                'body' => '',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'valid-csrf'],
            $env
        );

        // The chosen type files the page under docs/<type>/.
        $row = $this->db->query(
            "SELECT path FROM github_docs WHERE path = 'docs/reference/first-page.md'"
        )->fetch();
        $this->assertNotFalse($row);
    }

    public function testUnknownTypeFallsBackToTheGeneralFolder(): void
    {
        // The type <select> is `required` with valid options, so this is the
        // defensive path: an unknown/crafted type files under docs/general/,
        // never the bare docs/ root (#367).
        $this->setWriteMode('direct-to-main');
        $env = $this->githubQueueEnv([
            ['status' => 404, 'body' => ['message' => 'Not Found']],
            ['status' => 201, 'body' => [
                'content' => ['sha' => 's', 'html_url' => ''],
                'commit' => ['sha' => 'c', 'html_url' => ''],
            ]],
        ]);

        $this->requestPage(
            'documentation/new.php',
            [],
            [
                'csrf_token' => 'valid-csrf',
                'type' => 'bogus',
                'filename' => 'x.md',
                'title' => 'X',
                'body' => '',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'valid-csrf'],
            $env
        );

        $row = $this->db->query(
            "SELECT path FROM github_docs WHERE path = 'docs/general/x.md'"
        )->fetch();
        $this->assertNotFalse($row);
    }

    public function testIndexShowsNewPageButtonForAdminWhenWritesEnabled(): void
    {
        $this->setWriteMode('direct-to-main');
        $response = $this->requestPage(
            'documentation/index.php',
            [],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002']
        );

        $this->assertStringContainsString('documentation/new.php', $response['body']);
        $this->assertStringContainsString('New page', $response['body']);
    }

    public function testIndexHidesNewPageButtonForNonAdmins(): void
    {
        $this->setWriteMode('direct-to-main');
        $response = $this->requestPage(
            'documentation/index.php',
            [],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST001']
        );

        $this->assertStringNotContainsString('documentation/new.php', $response['body']);
    }
}
