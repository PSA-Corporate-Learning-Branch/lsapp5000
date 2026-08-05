<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

class DocumentationServiceTest extends TestCase
{
    /** @var array<int, array{method:string,url:string,headers:array,body:?string}> */
    private array $capturedRequests = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (!defined('APP_ENCRYPTION_KEY')) {
            define('APP_ENCRYPTION_KEY', base64_encode(str_repeat('k', SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
        }

        require_once __DIR__ . '/../../includes/config.php';
        require_once __DIR__ . '/../../includes/app_settings.php';
        require_once __DIR__ . '/../../includes/github_client.php';
        require_once __DIR__ . '/../../includes/documentation_service.php';

        $GLOBALS['db'] = $this->db;

        setAppSetting('github_api_token_encrypted', 'fake-test-token');
        setAppSetting('github_org', 'PSA-Corporate-Learning-Branch');
        setAppSetting('documentation_write_mode', 'direct-to-main');
        setAppSetting('documentation_write_repo', 'lsapp-docs-test');
        setAppSetting('documentation_write_rate_limit_per_hour', '30');

        $this->capturedRequests = [];
        $GLOBALS['__github_http_hook'] = null;
    }

    protected function tearDown(): void
    {
        $GLOBALS['__github_http_hook'] = null;
        parent::tearDown();
    }

    /**
     * @param array<int, array{status:int,body:array|string|null,curl_errno?:int}> $responses
     */
    private function installHook(array $responses): void
    {
        $i = 0;
        $captured = &$this->capturedRequests;
        $GLOBALS['__github_http_hook'] = function (string $method, string $url, array $headers, ?string $body) use (&$i, $responses, &$captured): array {
            $captured[] = ['method' => $method, 'url' => $url, 'body' => $body];
            $resp = $responses[$i] ?? end($responses);
            $i++;
            $val = $resp['body'];
            if (is_array($val)) {
                $val = json_encode($val);
            }
            return [
                'status' => (int)$resp['status'],
                'body' => $val ?? '',
                'curl_errno' => (int)($resp['curl_errno'] ?? 0),
            ];
        };
    }

    private function adminUser(): array
    {
        return ['idir' => 'IDIR\\TEST001', 'displayName' => 'Test Admin', 'role_level' => 1];
    }

    /* ------------------------------------------------------------------ */
    /* Path validation                                                     */
    /* ------------------------------------------------------------------ */

    public function testValidPathAccepted(): void
    {
        $r = validateDocumentationPath('docs/guides/leave-calendar.md');
        $this->assertTrue($r['ok']);
    }

    public function testEmptyPathRejected(): void
    {
        $this->assertFalse(validateDocumentationPath('')['ok']);
    }

    public function testPathMustStartWithDocs(): void
    {
        $this->assertFalse(validateDocumentationPath('other/foo.md')['ok']);
    }

    public function testPathMustEndWithMd(): void
    {
        $this->assertFalse(validateDocumentationPath('docs/foo.txt')['ok']);
    }

    public function testPathRejectsDotDot(): void
    {
        $this->assertFalse(validateDocumentationPath('docs/../etc/passwd.md')['ok']);
    }

    public function testPathRejectsDoubleSlash(): void
    {
        $this->assertFalse(validateDocumentationPath('docs//foo.md')['ok']);
    }

    public function testPathRejectsLeadingSlash(): void
    {
        $this->assertFalse(validateDocumentationPath('/docs/foo.md')['ok']);
    }

    public function testPathRejectsBackslash(): void
    {
        $this->assertFalse(validateDocumentationPath('docs\\foo.md')['ok']);
    }

    public function testPathRejectsNullByte(): void
    {
        $this->assertFalse(validateDocumentationPath("docs/foo\0.md")['ok']);
    }

    public function testPathRejectsSpaces(): void
    {
        $this->assertFalse(validateDocumentationPath('docs/has space.md')['ok']);
    }

    public function testPathRejectsTooLong(): void
    {
        $longSegment = str_repeat('a', 250);
        $this->assertFalse(validateDocumentationPath('docs/' . $longSegment . '.md')['ok']);
    }

    /* ------------------------------------------------------------------ */
    /* Commit message                                                      */
    /* ------------------------------------------------------------------ */

    public function testCommitMessageFormatForUpdate(): void
    {
        $msg = composeDocumentationCommitMessage('update', 'docs/foo.md', [
            'idir' => 'IDIR\\AHAGGETT', 'displayName' => 'Allan Haggett',
        ]);
        $this->assertSame(
            "docs: update docs/foo.md [skip ci]\n\nEdited by Allan Haggett (IDIR\\AHAGGETT) via LSApp Documentation",
            $msg
        );
    }

    public function testCommitMessageFormatForCreate(): void
    {
        $msg = composeDocumentationCommitMessage('create', 'docs/new.md', [
            'idir' => 'IDIR\\X', 'displayName' => 'Pat',
        ]);
        $this->assertStringStartsWith("docs: create docs/new.md [skip ci]\n\nCreated by Pat", $msg);
    }

    public function testCommitMessageFormatForDelete(): void
    {
        $msg = composeDocumentationCommitMessage('delete', 'docs/old.md', [
            'idir' => 'IDIR\\X', 'displayName' => 'Pat',
        ]);
        $this->assertStringStartsWith("docs: delete docs/old.md [skip ci]\n\nDeleted by Pat", $msg);
    }

    public function testCommitMessageContainsSkipCiOnFirstLine(): void
    {
        $msg = composeDocumentationCommitMessage('update', 'docs/foo.md', [
            'idir' => 'IDIR\\X', 'displayName' => 'Pat',
        ]);
        $firstLine = strtok($msg, "\n");
        $this->assertStringContainsString('[skip ci]', $firstLine);
    }

    /* ------------------------------------------------------------------ */
    /* Rate limit                                                          */
    /* ------------------------------------------------------------------ */

    public function testRateLimitOkWhenNoRow(): void
    {
        $r = checkDocumentationRateLimit($this->db, 'IDIR\\NEW');
        $this->assertTrue($r['ok']);
        $this->assertSame(0, $r['used']);
    }

    public function testIncrementRateLimitUpserts(): void
    {
        incrementDocumentationRateLimit($this->db, 'IDIR\\X');
        incrementDocumentationRateLimit($this->db, 'IDIR\\X');
        $r = checkDocumentationRateLimit($this->db, 'IDIR\\X');
        $this->assertSame(2, $r['used']);
    }

    public function testRateLimitBlocksAtCeiling(): void
    {
        setAppSetting('documentation_write_rate_limit_per_hour', '3');
        $idir = 'IDIR\\Y';
        incrementDocumentationRateLimit($this->db, $idir);
        incrementDocumentationRateLimit($this->db, $idir);
        $this->assertTrue(checkDocumentationRateLimit($this->db, $idir)['ok']);
        incrementDocumentationRateLimit($this->db, $idir);
        $this->assertFalse(checkDocumentationRateLimit($this->db, $idir)['ok']);
    }

    public function testRateLimitPrunesOldBuckets(): void
    {
        $oldHour = gmdate('Y-m-d H', time() - 10 * 86400);
        $this->db->prepare(
            "INSERT INTO documentation_write_limits (idir, bucket_hour, write_count) VALUES (?, ?, 5)"
        )->execute(['IDIR\\OLD', $oldHour]);

        incrementDocumentationRateLimit($this->db, 'IDIR\\OTHER');

        $remaining = $this->db->query(
            "SELECT COUNT(*) FROM documentation_write_limits WHERE idir = 'IDIR\\OLD'"
        )->fetchColumn();
        $this->assertSame(0, (int)$remaining);
    }

    /* ------------------------------------------------------------------ */
    /* Save / create / delete                                              */
    /* ------------------------------------------------------------------ */

    public function testSaveShortCircuitsWhenDisabled(): void
    {
        setAppSetting('documentation_write_mode', 'disabled');
        $r = saveDocumentationPage($this->db, 'docs/foo.md', 'body', 'sha', $this->adminUser());
        $this->assertFalse($r['ok']);
        $this->assertSame('disabled', $r['error']);
    }

    public function testSaveShortCircuitsForNonAdmin(): void
    {
        $user = ['idir' => 'IDIR\\X', 'displayName' => 'X', 'role_level' => 0];
        $r = saveDocumentationPage($this->db, 'docs/foo.md', 'body', 'sha', $user);
        $this->assertFalse($r['ok']);
        $this->assertSame('forbidden', $r['error']);
    }

    public function testSaveShortCircuitsOnInvalidPath(): void
    {
        $r = saveDocumentationPage($this->db, 'other/foo.md', 'body', 'sha', $this->adminUser());
        $this->assertFalse($r['ok']);
        $this->assertSame('invalid_path', $r['error']);
    }

    public function testSaveShortCircuitsOnRateLimit(): void
    {
        setAppSetting('documentation_write_rate_limit_per_hour', '1');
        incrementDocumentationRateLimit($this->db, 'IDIR\\TEST001');

        $r = saveDocumentationPage($this->db, 'docs/foo.md', 'body', 'sha', $this->adminUser());
        $this->assertFalse($r['ok']);
        $this->assertSame('rate_limited', $r['error']);
    }

    public function testSaveHappyPathRefreshesRow(): void
    {
        // Pre-seed an existing github_docs row
        $this->db->prepare(
            "INSERT INTO github_docs (path, name, directory, title, content, sha, size)
             VALUES ('docs/foo.md', 'foo.md', 'docs', 'Foo', 'old body', 'oldsha', 8)"
        )->execute();

        $this->installHook([
            ['status' => 200, 'body' => [
                'content' => ['sha' => 'newsha', 'html_url' => 'https://github.com/x/y/blob/main/docs/foo.md'],
                'commit' => ['sha' => 'cc', 'html_url' => ''],
            ]],
        ]);

        $r = saveDocumentationPage($this->db, 'docs/foo.md', "# Foo\n\nNew body.", 'oldsha', $this->adminUser());

        $this->assertTrue($r['ok']);
        $this->assertSame('newsha', $r['sha']);

        $row = $this->db->query("SELECT content, sha FROM github_docs WHERE path = 'docs/foo.md'")->fetch();
        $this->assertSame("# Foo\n\nNew body.", $row['content']);
        $this->assertSame('newsha', $row['sha']);

        $usage = checkDocumentationRateLimit($this->db, 'IDIR\\TEST001');
        $this->assertSame(1, $usage['used']);
    }

    public function testSaveDoesNotRefreshRowOnFailure(): void
    {
        $this->db->prepare(
            "INSERT INTO github_docs (path, name, directory, title, content, sha, size)
             VALUES ('docs/foo.md', 'foo.md', 'docs', 'Foo', 'old body', 'oldsha', 8)"
        )->execute();

        $this->installHook([
            ['status' => 422, 'body' => ['message' => 'Invalid request']],
        ]);

        $r = saveDocumentationPage($this->db, 'docs/foo.md', 'new body', 'oldsha', $this->adminUser());
        $this->assertFalse($r['ok']);
        $this->assertSame('validation', $r['error']);

        $row = $this->db->query("SELECT content, sha FROM github_docs WHERE path = 'docs/foo.md'")->fetch();
        $this->assertSame('old body', $row['content']);
        $this->assertSame('oldsha', $row['sha']);

        $usage = checkDocumentationRateLimit($this->db, 'IDIR\\TEST001');
        $this->assertSame(0, $usage['used']);
    }

    public function testSaveAttributesCommitToActingUser(): void
    {
        // The acting user has a people row with a GitHub handle → the PUT must
        // carry an author object (their name + id-linked noreply email) so the
        // commit is credited to them instead of the global PAT owner.
        $this->db->exec(
            "INSERT INTO people (idir, name, github_handle) VALUES ('TEST001', 'Testy Admin', 'testadmin-docs')"
        );
        $this->db->prepare(
            "INSERT INTO github_docs (path, name, directory, title, content, sha, size)
             VALUES ('docs/foo.md', 'foo.md', 'docs', 'Foo', 'old body', 'oldsha', 8)"
        )->execute();

        $this->installHook([
            ['status' => 200, 'body' => ['id' => 77, 'login' => 'testadmin-docs']],
            ['status' => 200, 'body' => [
                'content' => ['sha' => 'newsha', 'html_url' => ''],
                'commit' => ['sha' => 'cc', 'html_url' => ''],
            ]],
        ]);

        $r = saveDocumentationPage($this->db, 'docs/foo.md', 'new body', 'oldsha', $this->adminUser());

        $this->assertTrue($r['ok']);
        $this->assertStringContainsString('/users/testadmin-docs', $this->capturedRequests[0]['url']);
        $put = json_decode((string)$this->capturedRequests[1]['body'], true);
        $this->assertSame(
            ['name' => 'Testy Admin', 'email' => '77+testadmin-docs@users.noreply.github.com'],
            $put['author']
        );
    }

    public function testSaveOmitsAuthorWhenActingUserHasNoPeopleRow(): void
    {
        $this->db->prepare(
            "INSERT INTO github_docs (path, name, directory, title, content, sha, size)
             VALUES ('docs/foo.md', 'foo.md', 'docs', 'Foo', 'old body', 'oldsha', 8)"
        )->execute();

        $this->installHook([
            ['status' => 200, 'body' => [
                'content' => ['sha' => 'newsha', 'html_url' => ''],
                'commit' => ['sha' => 'cc', 'html_url' => ''],
            ]],
        ]);

        $r = saveDocumentationPage($this->db, 'docs/foo.md', 'new body', 'oldsha', $this->adminUser());

        $this->assertTrue($r['ok']);
        // No person row → no /users lookup, and the PUT carries no author.
        $this->assertCount(1, $this->capturedRequests);
        $put = json_decode((string)$this->capturedRequests[0]['body'], true);
        $this->assertArrayNotHasKey('author', $put);
    }

    public function testSaveReturnsConflictEnvelopeWithUpstream(): void
    {
        $this->installHook([
            ['status' => 409, 'body' => ['message' => 'is at abc but expected def']],
            ['status' => 200, 'body' => [
                'content' => base64_encode("# Updated upstream\n"),
                'sha' => 'realfreshsha',
                'size' => 20,
            ]],
        ]);

        $r = saveDocumentationPage($this->db, 'docs/foo.md', 'my changes', 'staleSha', $this->adminUser());

        $this->assertFalse($r['ok']);
        $this->assertSame('conflict', $r['error']);
        $this->assertSame("# Updated upstream\n", $r['upstream']['content']);
        $this->assertSame('realfreshsha', $r['upstream']['sha']);
        $this->assertSame('my changes', $r['attempted']['content']);
        $this->assertSame('staleSha', $r['attempted']['sha']);
    }

    public function testCreateRejectsExistingPath(): void
    {
        $this->installHook([
            // Pre-existence check returns 200 → already exists
            ['status' => 200, 'body' => [
                'content' => base64_encode('existing'),
                'sha' => 's',
                'size' => 8,
            ]],
        ]);

        $r = createDocumentationPage($this->db, 'docs/already.md', 'body', $this->adminUser());
        $this->assertFalse($r['ok']);
        $this->assertSame('already_exists', $r['error']);
    }

    public function testCreateInsertsRowOnSuccess(): void
    {
        $this->installHook([
            ['status' => 404, 'body' => ['message' => 'Not Found']],
            ['status' => 201, 'body' => [
                'content' => ['sha' => 'createdsha', 'html_url' => ''],
                'commit' => ['sha' => 'cc', 'html_url' => ''],
            ]],
        ]);

        $r = createDocumentationPage($this->db, 'docs/new-page.md', "# New\n", $this->adminUser());

        $this->assertTrue($r['ok']);
        $row = $this->db->query("SELECT path, title, sha FROM github_docs WHERE path = 'docs/new-page.md'")->fetch();
        $this->assertSame('docs/new-page.md', $row['path']);
        $this->assertSame('New', $row['title']);
        $this->assertSame('createdsha', $row['sha']);
    }

    public function testDeleteRequiresSha(): void
    {
        $r = deleteDocumentationPage($this->db, 'docs/foo.md', '', $this->adminUser());
        $this->assertFalse($r['ok']);
        $this->assertSame('invalid_argument', $r['error']);
    }

    public function testDeleteRemovesRowOnSuccess(): void
    {
        $this->db->prepare(
            "INSERT INTO github_docs (path, name, directory, title, content, sha, size)
             VALUES ('docs/gone.md', 'gone.md', 'docs', 'Gone', 'body', 'sh', 4)"
        )->execute();

        $this->installHook([
            ['status' => 200, 'body' => ['commit' => ['sha' => 'dc', 'html_url' => '']]],
        ]);

        $r = deleteDocumentationPage($this->db, 'docs/gone.md', 'sh', $this->adminUser());

        $this->assertTrue($r['ok']);
        $count = $this->db->query("SELECT COUNT(*) FROM github_docs WHERE path = 'docs/gone.md'")->fetchColumn();
        $this->assertSame(0, (int)$count);
    }

    /* ------------------------------------------------------------------ */
    /* Phase 3: slug + content helpers                                     */
    /* ------------------------------------------------------------------ */

    public function testSlugifySpacesBecomeDashes(): void
    {
        $this->assertSame('with-spaces.md', slugifyDocumentationFilename('With Spaces'));
    }

    public function testSlugifyDropsPunctuation(): void
    {
        $this->assertSame('hello-world.md', slugifyDocumentationFilename("Hello, World!"));
    }

    public function testSlugifyLowercases(): void
    {
        $this->assertSame('mixed-case.md', slugifyDocumentationFilename('Mixed CASE'));
    }

    public function testSlugifyEmptyTitleReturnsEmpty(): void
    {
        $this->assertSame('', slugifyDocumentationFilename(''));
        $this->assertSame('', slugifyDocumentationFilename('   '));
        $this->assertSame('', slugifyDocumentationFilename('!!!'));
    }

    public function testSlugifyAlreadyEndingMdNotDoubled(): void
    {
        $this->assertSame('foo.md', slugifyDocumentationFilename('foo.md'));
    }

    public function testSlugifyNonAsciiBecomesDashes(): void
    {
        $slug = slugifyDocumentationFilename('Café résumé');
        $this->assertMatchesRegularExpression('/^[a-z0-9.-]+\.md$/', $slug);
    }

    public function testComposeContentLeavesBodyWithHeadingAlone(): void
    {
        $body = "# Existing\n\nA paragraph.";
        $this->assertSame("# Existing\n\nA paragraph.\n", composeDocumentationContent('Ignored Title', $body));
    }

    public function testComposeContentPrependsHeadingWhenBodyHasNone(): void
    {
        $this->assertSame("# Foo\n\nBody.\n", composeDocumentationContent('Foo', 'Body.'));
    }

    public function testComposeContentBareTitleWhenBodyEmpty(): void
    {
        $this->assertSame("# Foo\n", composeDocumentationContent('Foo', ''));
    }

    /* ------------------------------------------------------------------ */
    /* Phase 2: getDocumentationRow + loadDocumentationFromGithubAndCache  */
    /* ------------------------------------------------------------------ */

    public function testGetDocumentationRowReturnsNullForMissingPath(): void
    {
        $this->assertNull(getDocumentationRow($this->db, 'docs/nope.md'));
    }

    public function testGetDocumentationRowReturnsRowWhenPresent(): void
    {
        $this->db->prepare(
            "INSERT INTO github_docs (path, name, directory, title, content, sha, size)
             VALUES ('docs/foo.md', 'foo.md', 'docs', 'Foo', 'body', 'sha1', 4)"
        )->execute();

        $row = getDocumentationRow($this->db, 'docs/foo.md');
        $this->assertNotNull($row);
        $this->assertSame('Foo', $row['title']);
        $this->assertSame('sha1', $row['sha']);
    }

    public function testLoadFromGithubLeavesRowAloneWhenUpstreamMatches(): void
    {
        $this->db->prepare(
            "INSERT INTO github_docs (path, name, directory, title, content, sha, size, synced_at)
             VALUES ('docs/foo.md', 'foo.md', 'docs', 'Foo', 'identical body', 'oldsha', 14, '2026-04-01 00:00:00')"
        )->execute();

        $this->installHook([
            ['status' => 200, 'body' => [
                'content' => base64_encode('identical body'),
                'sha' => 'oldsha',
                'size' => 14,
            ]],
        ]);

        $r = loadDocumentationFromGithubAndCache($this->db, 'docs/foo.md');

        $this->assertTrue($r['ok']);
        $this->assertFalse($r['cached_differs']);

        // Row's synced_at should not have moved.
        $row = getDocumentationRow($this->db, 'docs/foo.md');
        $this->assertSame('2026-04-01 00:00:00', $row['synced_at']);
        $this->assertSame('oldsha', $row['sha']);
    }

    public function testLoadFromGithubRefreshesRowWhenUpstreamDiffers(): void
    {
        $this->db->prepare(
            "INSERT INTO github_docs (path, name, directory, title, content, sha, size, synced_at)
             VALUES ('docs/foo.md', 'foo.md', 'docs', 'Foo', 'old body', 'oldsha', 8, '2026-04-01 00:00:00')"
        )->execute();

        $this->installHook([
            ['status' => 200, 'body' => [
                'content' => base64_encode("# Updated\n\nNew body."),
                'sha' => 'newsha',
                'size' => 21,
            ]],
        ]);

        $r = loadDocumentationFromGithubAndCache($this->db, 'docs/foo.md');

        $this->assertTrue($r['ok']);
        $this->assertTrue($r['cached_differs']);

        $row = getDocumentationRow($this->db, 'docs/foo.md');
        $this->assertSame("# Updated\n\nNew body.", $row['content']);
        $this->assertSame('newsha', $row['sha']);
        $this->assertSame('Updated', $row['title']);
    }

    public function testLoadFromGithubReturnsNotFoundWithoutTouchingRow(): void
    {
        $this->db->prepare(
            "INSERT INTO github_docs (path, name, directory, title, content, sha, size)
             VALUES ('docs/foo.md', 'foo.md', 'docs', 'Foo', 'body', 'sha1', 4)"
        )->execute();

        $this->installHook([
            ['status' => 404, 'body' => ['message' => 'Not Found']],
        ]);

        $r = loadDocumentationFromGithubAndCache($this->db, 'docs/foo.md');

        $this->assertFalse($r['ok']);
        $this->assertSame('not_found', $r['error']);

        // Row should be untouched.
        $row = getDocumentationRow($this->db, 'docs/foo.md');
        $this->assertSame('body', $row['content']);
        $this->assertSame('sha1', $row['sha']);
    }

    /* ------------------------------------------------------------------ */
    /* Phase 3: renameDocumentationPage                                    */
    /* ------------------------------------------------------------------ */

    public function testRenameRejectsSamePath(): void
    {
        $r = renameDocumentationPage($this->db, 'docs/foo.md', 'docs/foo.md', 'sha', $this->adminUser());
        $this->assertFalse($r['ok']);
        $this->assertSame('invalid_argument', $r['error']);
    }

    public function testRenameRejectsEmptySha(): void
    {
        $r = renameDocumentationPage($this->db, 'docs/foo.md', 'docs/bar.md', '', $this->adminUser());
        $this->assertFalse($r['ok']);
        $this->assertSame('invalid_argument', $r['error']);
    }

    public function testRenameRejectsInvalidNewPath(): void
    {
        $r = renameDocumentationPage(
            $this->db,
            'docs/foo.md',
            'other/bar.md',
            'sha1',
            $this->adminUser()
        );
        $this->assertFalse($r['ok']);
        $this->assertSame('invalid_path', $r['error']);
    }

    public function testRenameRejectsCollisionOnNewPath(): void
    {
        $this->installHook([
            // Collision check on the new path returns 200 — already exists.
            ['status' => 200, 'body' => [
                'content' => base64_encode('existing'),
                'sha' => 'existsha',
                'size' => 8,
            ]],
        ]);

        $r = renameDocumentationPage(
            $this->db,
            'docs/foo.md',
            'docs/bar.md',
            'oldsha',
            $this->adminUser()
        );

        $this->assertFalse($r['ok']);
        $this->assertSame('already_exists', $r['error']);
    }

    public function testRenameHappyPathSwapsRowAndUpdatesRateLimit(): void
    {
        $this->db->prepare(
            "INSERT INTO github_docs (path, name, directory, title, content, sha, size, synced_at)
             VALUES ('docs/old.md', 'old.md', 'docs', 'Old', '# Old\n\nBody.', 'oldsha', 12, '2026-04-01 00:00:00')"
        )->execute();

        $this->installHook([
            // Collision check: 404 = path is free.
            ['status' => 404, 'body' => ['message' => 'Not Found']],
            // githubRenameFile internals: GET old, PUT new, DELETE old.
            ['status' => 200, 'body' => [
                'content' => base64_encode("# Old\n\nBody."),
                'sha' => 'oldsha',
                'size' => 12,
            ]],
            ['status' => 201, 'body' => [
                'content' => ['sha' => 'newsha', 'html_url' => ''],
                'commit' => ['sha' => 'createcommit', 'html_url' => ''],
            ]],
            ['status' => 200, 'body' => [
                'commit' => ['sha' => 'deletecommit', 'html_url' => ''],
            ]],
        ]);

        $r = renameDocumentationPage(
            $this->db,
            'docs/old.md',
            'docs/new.md',
            'oldsha',
            $this->adminUser()
        );

        $this->assertTrue($r['ok']);
        $this->assertSame('docs/new.md', $r['new_path']);

        // Old row gone, new row present.
        $oldRow = $this->db->query("SELECT path FROM github_docs WHERE path = 'docs/old.md'")->fetch();
        $this->assertFalse($oldRow);
        $newRow = $this->db->query("SELECT path, content, sha FROM github_docs WHERE path = 'docs/new.md'")->fetch();
        $this->assertNotFalse($newRow);
        $this->assertSame("# Old\n\nBody.", $newRow['content']);
        $this->assertSame('newsha', $newRow['sha']);

        // Rate limit incremented exactly once for the rename.
        $usage = checkDocumentationRateLimit($this->db, 'IDIR\\TEST001');
        $this->assertSame(1, $usage['used']);
    }

    public function testRenameSurfacesPartialRename(): void
    {
        $this->db->prepare(
            "INSERT INTO github_docs (path, name, directory, title, content, sha, size)
             VALUES ('docs/old.md', 'old.md', 'docs', 'Old', '# Old', 'oldsha', 5)"
        )->execute();

        $this->installHook([
            ['status' => 404, 'body' => ['message' => 'Not Found']],
            ['status' => 200, 'body' => [
                'content' => base64_encode("# Old"),
                'sha' => 'oldsha',
                'size' => 5,
            ]],
            ['status' => 201, 'body' => [
                'content' => ['sha' => 'newsha', 'html_url' => ''],
                'commit' => ['sha' => 'cc', 'html_url' => ''],
            ]],
            // DELETE on the old path fails with 409.
            ['status' => 409, 'body' => ['message' => 'is at X but expected Y']],
        ]);

        $r = renameDocumentationPage(
            $this->db,
            'docs/old.md',
            'docs/new.md',
            'oldsha',
            $this->adminUser()
        );

        $this->assertFalse($r['ok']);
        $this->assertSame('partial_rename', $r['error']);
        $this->assertSame('newsha', $r['new_sha']);
    }

    public function testRenameShortCircuitsWhenWritesDisabled(): void
    {
        setAppSetting('documentation_write_mode', 'disabled');
        $r = renameDocumentationPage(
            $this->db,
            'docs/foo.md',
            'docs/bar.md',
            'sha',
            $this->adminUser()
        );
        $this->assertFalse($r['ok']);
        $this->assertSame('disabled', $r['error']);
    }

    public function testCommitMessageIncludedInRequestBody(): void
    {
        $this->db->prepare(
            "INSERT INTO github_docs (path, name, directory, title, content, sha, size)
             VALUES ('docs/foo.md', 'foo.md', 'docs', 'Foo', 'old', 'oldsha', 3)"
        )->execute();

        $this->installHook([
            ['status' => 200, 'body' => [
                'content' => ['sha' => 'ns', 'html_url' => ''],
                'commit' => ['sha' => 'cs', 'html_url' => ''],
            ]],
        ]);

        saveDocumentationPage($this->db, 'docs/foo.md', 'new', 'oldsha', $this->adminUser());

        $sentBody = json_decode($this->capturedRequests[0]['body'], true);
        $this->assertStringContainsString('Edited by Test Admin (IDIR\\TEST001) via LSApp Documentation', $sentBody['message']);
        $this->assertSame('main', $sentBody['branch']);
    }

    /* ------------------------------------------------------------------ */
    /* Archive / restore                                                   */
    /* ------------------------------------------------------------------ */

    public function testIsArchivedDocPathTrueForArchive(): void
    {
        $this->assertTrue(isArchivedDocPath('docs/archive/guides/foo.md'));
        $this->assertTrue(isArchivedDocPath('docs/archive/foo.md'));
    }

    public function testIsArchivedDocPathFalseForActive(): void
    {
        $this->assertFalse(isArchivedDocPath('docs/guides/foo.md'));
        // A folder that merely starts with "archive" is not the archive.
        $this->assertFalse(isArchivedDocPath('docs/archived-notes/foo.md'));
    }

    public function testArchiveDestinationPreservesSubPath(): void
    {
        $this->assertSame('docs/archive/guides/foo.md', archiveDestinationPath('docs/guides/foo.md'));
    }

    public function testArchiveDestinationForRootDoc(): void
    {
        $this->assertSame('docs/archive/foo.md', archiveDestinationPath('docs/foo.md'));
    }

    public function testArchiveDestinationEmptyForAlreadyArchived(): void
    {
        $this->assertSame('', archiveDestinationPath('docs/archive/foo.md'));
    }

    public function testRestoreDestinationStripsArchivePrefix(): void
    {
        $this->assertSame('docs/guides/foo.md', restoreDestinationPath('docs/archive/guides/foo.md'));
    }

    public function testRestoreDestinationEmptyForNonArchived(): void
    {
        $this->assertSame('', restoreDestinationPath('docs/guides/foo.md'));
    }

    public function testCommitMessageFormatForArchive(): void
    {
        $msg = composeDocumentationCommitMessage('archive', 'docs/foo.md -> docs/archive/foo.md', [
            'idir' => 'IDIR\\X', 'displayName' => 'Pat',
        ]);
        $this->assertStringStartsWith("docs: archive docs/foo.md -> docs/archive/foo.md [skip ci]\n\nArchived by Pat", $msg);
    }

    public function testCommitMessageFormatForRestore(): void
    {
        $msg = composeDocumentationCommitMessage('restore', 'docs/archive/foo.md -> docs/foo.md', [
            'idir' => 'IDIR\\X', 'displayName' => 'Pat',
        ]);
        $this->assertStringStartsWith("docs: restore docs/archive/foo.md -> docs/foo.md [skip ci]\n\nRestored by Pat", $msg);
    }

    public function testArchiveShortCircuitsWhenDisabled(): void
    {
        setAppSetting('documentation_write_mode', 'disabled');
        $r = archiveDocumentationPage($this->db, 'docs/guides/foo.md', $this->adminUser());
        $this->assertFalse($r['ok']);
        $this->assertSame('disabled', $r['error']);
    }

    public function testArchiveRejectsAlreadyArchived(): void
    {
        // Guard fires before any GitHub call — no hook needed.
        $r = archiveDocumentationPage($this->db, 'docs/archive/foo.md', $this->adminUser());
        $this->assertFalse($r['ok']);
        $this->assertSame('already_archived', $r['error']);
    }

    public function testRestoreRejectsNonArchived(): void
    {
        $r = restoreDocumentationPage($this->db, 'docs/guides/foo.md', $this->adminUser());
        $this->assertFalse($r['ok']);
        $this->assertSame('not_archived', $r['error']);
    }

    public function testArchiveHappyPathMovesUnderArchive(): void
    {
        $this->db->prepare(
            "INSERT INTO github_docs (path, name, directory, title, content, sha, size, synced_at)
             VALUES ('docs/guides/foo.md', 'foo.md', 'docs/guides', 'Foo', '# Foo\n\nBody.', 'foosha', 12, '2026-04-01 00:00:00')"
        )->execute();

        $this->installHook([
            // 1. currentDocumentationSha(): GET the source path for its SHA.
            ['status' => 200, 'body' => ['content' => base64_encode("# Foo\n\nBody."), 'sha' => 'foosha', 'size' => 12]],
            // 2. Collision check on the archive destination: 404 = free.
            ['status' => 404, 'body' => ['message' => 'Not Found']],
            // 3. githubRenameFile internals: GET old, PUT new, DELETE old.
            ['status' => 200, 'body' => ['content' => base64_encode("# Foo\n\nBody."), 'sha' => 'foosha', 'size' => 12]],
            ['status' => 201, 'body' => [
                'content' => ['sha' => 'newsha', 'html_url' => ''],
                'commit' => ['sha' => 'createcommit', 'html_url' => ''],
            ]],
            ['status' => 200, 'body' => ['commit' => ['sha' => 'deletecommit', 'html_url' => '']]],
        ]);

        $r = archiveDocumentationPage($this->db, 'docs/guides/foo.md', $this->adminUser());

        $this->assertTrue($r['ok']);
        $this->assertSame('docs/archive/guides/foo.md', $r['new_path']);

        $oldRow = $this->db->query("SELECT path FROM github_docs WHERE path = 'docs/guides/foo.md'")->fetch();
        $this->assertFalse($oldRow);
        $newRow = $this->db->query("SELECT content, sha, directory FROM github_docs WHERE path = 'docs/archive/guides/foo.md'")->fetch();
        $this->assertNotFalse($newRow);
        $this->assertSame("# Foo\n\nBody.", $newRow['content']);
        $this->assertSame('newsha', $newRow['sha']);
        $this->assertSame('docs/archive/guides', $newRow['directory']);

        // Rate limit incremented exactly once.
        $usage = checkDocumentationRateLimit($this->db, 'IDIR\\TEST001');
        $this->assertSame(1, $usage['used']);
    }

    public function testRestoreHappyPathMovesOutOfArchive(): void
    {
        $this->db->prepare(
            "INSERT INTO github_docs (path, name, directory, title, content, sha, size, synced_at)
             VALUES ('docs/archive/guides/foo.md', 'foo.md', 'docs/archive/guides', 'Foo', '# Foo', 'foosha', 5, '2026-04-01 00:00:00')"
        )->execute();

        $this->installHook([
            ['status' => 200, 'body' => ['content' => base64_encode('# Foo'), 'sha' => 'foosha', 'size' => 5]],
            ['status' => 404, 'body' => ['message' => 'Not Found']],
            ['status' => 200, 'body' => ['content' => base64_encode('# Foo'), 'sha' => 'foosha', 'size' => 5]],
            ['status' => 201, 'body' => [
                'content' => ['sha' => 'newsha', 'html_url' => ''],
                'commit' => ['sha' => 'cc', 'html_url' => ''],
            ]],
            ['status' => 200, 'body' => ['commit' => ['sha' => 'dc', 'html_url' => '']]],
        ]);

        $r = restoreDocumentationPage($this->db, 'docs/archive/guides/foo.md', $this->adminUser());

        $this->assertTrue($r['ok']);
        $this->assertSame('docs/guides/foo.md', $r['new_path']);

        $oldRow = $this->db->query("SELECT path FROM github_docs WHERE path = 'docs/archive/guides/foo.md'")->fetch();
        $this->assertFalse($oldRow);
        $newRow = $this->db->query("SELECT directory FROM github_docs WHERE path = 'docs/guides/foo.md'")->fetch();
        $this->assertNotFalse($newRow);
        $this->assertSame('docs/guides', $newRow['directory']);
    }

    // --- wrapDocScreenshots() -------------------------------------------

    public function testScreenshotWrappedInFigureAndDialog(): void
    {
        $html = '<p><img class="img-fluid rounded" src="/documentation/github-image.php?path=docs%2Fscreenshots%2Fpeople%2Fpeople-list.png" alt="People directory" /></p>';
        $out = wrapDocScreenshots($html);

        $this->assertStringContainsString('<figure class="doc-shot"', $out);
        $this->assertStringContainsString('<dialog', $out);
        $this->assertStringContainsString('class="doc-shot__thumb"', $out);
        $this->assertStringContainsString('<figcaption class="doc-shot__caption">People directory</figcaption>', $out);
        // The wrapping <p> must be gone (a <figure> inside <p> is invalid HTML).
        $this->assertStringNotContainsString('<p><figure', $out);
        $this->assertStringNotContainsString('<p>', $out);
    }

    public function testThumbnailLinksToFullImageAsNoJsFallback(): void
    {
        $src = '/documentation/github-image.php?path=docs%2Fscreenshots%2Fx.png';
        $html = '<p><img class="img-fluid rounded" src="' . $src . '" alt="X" /></p>';
        $out = wrapDocScreenshots($html);

        // The thumbnail is a real link to the full image so it works without JS.
        $this->assertStringContainsString('href="' . $src . '"', $out);
    }

    public function testNonScreenshotImageUntouched(): void
    {
        $html = '<p><img class="img-fluid rounded" src="/documentation/github-image.php?path=docs%2Fdiagrams%2Fflow.png" alt="Flow" /></p>';
        $out = wrapDocScreenshots($html);

        $this->assertSame($html, $out);
        $this->assertStringNotContainsString('doc-shot', $out);
    }

    public function testMultipleScreenshotsGetUniqueDialogIds(): void
    {
        $html = '<p><img src="docs/screenshots/a.png" alt="A" /></p>'
              . "\n<p>Prose between.</p>\n"
              . '<p><img src="docs/screenshots/b.png" alt="B" /></p>';
        $out = wrapDocScreenshots($html);

        preg_match_all('/<dialog id="(doc-shot-\d+)"/', $out, $m);
        $this->assertCount(2, $m[1]);
        $this->assertSame($m[1], array_unique($m[1]), 'dialog ids must be unique');
        // Prose paragraph is left alone.
        $this->assertStringContainsString('<p>Prose between.</p>', $out);
    }

    public function testAltTextIsEscapedInCaptionAndLabel(): void
    {
        $html = '<p><img src="docs/screenshots/x.png" alt="Search &amp; filter" /></p>';
        $out = wrapDocScreenshots($html);

        // Parsedown-escaped alt is reused as-is; no raw ampersand leaks in.
        $this->assertStringContainsString('Search &amp; filter', $out);
        $this->assertStringNotContainsString('Search & filter', $out);
    }

    // --- findDocumentationInboundLinks() --------------------------------

    private function seedInboundLinkDocs(): void
    {
        $this->db->exec(
            "INSERT INTO github_docs (path, name, directory, title, content, sha) VALUES " .
            // The archive target.
            "('docs/reference/the-story.md', 'the-story.md', 'docs/reference', 'The Story', '# The Story', 't1')," .
            // Root README links to it with a directory-relative path.
            "('docs/README.md', 'README.md', 'docs', 'Docs Home', 'See [The Story](reference/the-story.md).', 't2')," .
            // A guide links to it with a ../ path (and to something else).
            "('docs/guides/foo.md', 'foo.md', 'docs/guides', 'Foo Guide', 'Read [the story](../reference/the-story.md) and [courses](courses.md).', 't3')," .
            // Unrelated doc — no link to the target.
            "('docs/guides/bar.md', 'bar.md', 'docs/guides', 'Bar Guide', 'Nothing relevant here.', 't4')," .
            // A doc that only references the title as an external URL — must NOT match.
            "('docs/guides/ext.md', 'ext.md', 'docs/guides', 'Ext', '[story](https://example.com/reference/the-story.md)', 't5')"
        );
    }

    public function testFindInboundLinksResolvesRelativePaths(): void
    {
        $this->seedInboundLinkDocs();
        $inbound = findDocumentationInboundLinks($this->db, 'docs/reference/the-story.md');
        $paths = array_column($inbound, 'path');
        sort($paths);
        $this->assertSame(['docs/README.md', 'docs/guides/foo.md'], $paths);
    }

    public function testFindInboundLinksExcludesExternalAndSelf(): void
    {
        $this->seedInboundLinkDocs();
        $inbound = findDocumentationInboundLinks($this->db, 'docs/reference/the-story.md');
        $paths = array_column($inbound, 'path');
        $this->assertNotContains('docs/guides/ext.md', $paths, 'external URL must not match');
        $this->assertNotContains('docs/reference/the-story.md', $paths, 'target must not match itself');
        $this->assertNotContains('docs/guides/bar.md', $paths);
    }

    public function testFindInboundLinksNoneWhenUnreferenced(): void
    {
        $this->seedInboundLinkDocs();
        $this->assertSame([], findDocumentationInboundLinks($this->db, 'docs/guides/bar.md'));
    }

    public function testResolveRelativePathCollapsesDotSegments(): void
    {
        $this->assertSame(
            'docs/reference/the-story.md',
            documentationResolveRelativePath('docs/guides', '../reference/the-story.md')
        );
        $this->assertSame(
            'docs/reference/the-story.md',
            documentationResolveRelativePath('docs', 'reference/the-story.md')
        );
    }

    // --- documentationRelativePath() / repointDocumentationLinks() -------

    public function testRelativePathAcrossSiblingFolders(): void
    {
        $this->assertSame(
            '../reference/new.md',
            documentationRelativePath('docs/guides', 'docs/reference/new.md')
        );
    }

    public function testRelativePathSameFolderAndFromRoot(): void
    {
        $this->assertSame('new.md', documentationRelativePath('docs/guides', 'docs/guides/new.md'));
        $this->assertSame('reference/new.md', documentationRelativePath('docs', 'docs/reference/new.md'));
    }

    public function testRelativePathIsInverseOfResolve(): void
    {
        $fromDir = 'docs/guides';
        $target = 'docs/reference/renamed.md';
        $rel = documentationRelativePath($fromDir, $target);
        $this->assertSame($target, documentationResolveRelativePath($fromDir, $rel));
    }

    public function testRepointRewritesMatchingLinkAndKeepsAnchor(): void
    {
        $content = 'See [the story](../reference/the-story.md#intro) and [courses](courses.md).';
        $out = repointDocumentationLinks(
            $content,
            'docs/guides',
            'docs/reference/the-story.md',
            'docs/reference/our-story.md'
        );
        $this->assertTrue($out['changed']);
        $this->assertStringContainsString('[the story](../reference/our-story.md#intro)', $out['content']);
        // Unrelated link untouched.
        $this->assertStringContainsString('[courses](courses.md)', $out['content']);
    }

    public function testRepointLeavesExternalAndNonMatchingLinks(): void
    {
        $content = '[ext](https://example.com/reference/the-story.md) [other](../reference/other.md)';
        $out = repointDocumentationLinks($content, 'docs/guides', 'docs/reference/the-story.md', 'docs/reference/our-story.md');
        $this->assertFalse($out['changed']);
        $this->assertSame($content, $out['content']);
    }

    // --- repointDocumentationInboundLinks() (GitHub-writing orchestrator) -

    public function testRepointInboundLinksRewritesAndCommits(): void
    {
        $this->db->exec(
            "INSERT INTO github_docs (path, name, directory, title, content, sha) VALUES " .
            "('docs/reference/the-story.md', 'the-story.md', 'docs/reference', 'The Story', '# The Story', 's1')," .
            "('docs/README.md', 'README.md', 'docs', 'Docs Home', 'See [The Story](reference/the-story.md).', 's2')"
        );
        // 1) fresh GET of README returns its content; 2) PUT returns a new sha.
        $this->installHook([
            ['status' => 200, 'body' => ['content' => base64_encode('See [The Story](reference/the-story.md).'), 'sha' => 'readmesha']],
            ['status' => 200, 'body' => ['content' => ['sha' => 'readmesha2', 'html_url' => ''], 'commit' => ['sha' => 'cc', 'html_url' => '']]],
        ]);

        $result = repointDocumentationInboundLinks(
            $this->db,
            'docs/reference/the-story.md',
            'docs/reference/our-story.md',
            $this->adminUser()
        );

        $this->assertSame(['docs/README.md'], $result['repointed']);
        $this->assertSame([], $result['failed']);
        $row = $this->db->query("SELECT content, sha FROM github_docs WHERE path = 'docs/README.md'")->fetch();
        $this->assertStringContainsString('[The Story](reference/our-story.md)', $row['content']);
        $this->assertSame('readmesha2', $row['sha']);
    }

    public function testRepointNoInboundIsNoOp(): void
    {
        $this->db->exec(
            "INSERT INTO github_docs (path, name, directory, title, content, sha) VALUES " .
            "('docs/reference/the-story.md', 'the-story.md', 'docs/reference', 'The Story', '# The Story', 's1')"
        );
        $result = repointDocumentationInboundLinks(
            $this->db,
            'docs/reference/the-story.md',
            'docs/reference/our-story.md',
            $this->adminUser()
        );
        $this->assertSame([], $result['repointed']);
        $this->assertSame([], $result['failed']);
    }

    // --- Doc "type" registry + path derivation (#367 Phase 1) ---

    public function testDocTypesRegistryHasTheSeededTypes(): void
    {
        $types = documentationDocTypes();

        $this->assertSame(['guides', 'reference', 'development', 'general'], array_keys($types));
        $this->assertSame('Guide', $types['guides']);
        $this->assertSame('General', $types['general']);
    }

    public function testPathForTypeBuildsUnderTheTypeFolder(): void
    {
        $this->assertSame('docs/guides/my-page.md', documentationPathForType('guides', 'my-page.md'));
        $this->assertSame('docs/reference/api.md', documentationPathForType('reference', 'api.md'));
    }

    public function testPathForTypeFallsBackToGeneralNeverRoot(): void
    {
        // Unknown or empty type must land in docs/general/, never bare docs/.
        $this->assertSame('docs/general/x.md', documentationPathForType('bogus', 'x.md'));
        $this->assertSame('docs/general/x.md', documentationPathForType('', 'x.md'));
    }

    public function testTypeFromPathReturnsTopLevelFolderOrGeneral(): void
    {
        $this->assertSame('guides', documentationTypeFromPath('docs/guides/x.md'));
        $this->assertSame('reference', documentationTypeFromPath('docs/reference/sub/x.md'));
        // Root-level and non-docs paths are "general".
        $this->assertSame('general', documentationTypeFromPath('docs/README.md'));
        $this->assertSame('general', documentationTypeFromPath('elsewhere/x.md'));
    }

    public function testGroupByTypeOrdersRegistryThenAlpha(): void
    {
        $groups = documentationGroupByType([
            ['path' => 'docs/reference/a.md', 'title' => 'A'],
            ['path' => 'docs/guides/b.md', 'title' => 'B'],
            ['path' => 'docs/zebra/c.md', 'title' => 'C'],   // unknown folder → after the registry, A–Z
            ['path' => 'docs/readme.md', 'title' => 'R'],    // root-level → General
        ]);

        // Registry order first (Guide, Reference, General — Development absent),
        // then the unknown folder labelled from its slug.
        $this->assertSame(['Guide', 'Reference', 'General', 'Zebra'], array_column($groups, 'name'));

        $byName = [];
        foreach ($groups as $g) {
            $byName[$g['name']] = array_column($g['pages'], 'path');
        }
        $this->assertSame(['docs/guides/b.md'], $byName['Guide']);
        $this->assertSame(['docs/readme.md'], $byName['General']);
    }
}
