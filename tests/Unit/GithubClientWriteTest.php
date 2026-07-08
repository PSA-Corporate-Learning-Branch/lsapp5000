<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

class GithubClientWriteTest extends TestCase
{
    private string|false $previousErrorLog = false;
    private ?string $errorLogPath = null;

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

        // Re-bind the global $db AFTER the require chain — db_connection.php's
        // top-level code (run on first include only) overwrites $GLOBALS['db']
        // with a fresh PDO against TEST_DB_PATH, which has no tables.
        $GLOBALS['db'] = $this->db;

        setAppSetting('github_api_token_encrypted', 'fake-test-token');
        setAppSetting('github_org', 'PSA-Corporate-Learning-Branch');

        $this->capturedRequests = [];
        $GLOBALS['__github_http_hook'] = null;

        $this->previousErrorLog = ini_get('error_log');
        $this->errorLogPath = tempnam(sys_get_temp_dir(), 'lsapp-github-write-test-');
        if ($this->errorLogPath !== false) {
            ini_set('error_log', $this->errorLogPath);
        }
    }

    protected function tearDown(): void
    {
        $GLOBALS['__github_http_hook'] = null;
        if ($this->previousErrorLog !== false) {
            ini_set('error_log', $this->previousErrorLog);
        }
        if ($this->errorLogPath && file_exists($this->errorLogPath)) {
            unlink($this->errorLogPath);
        }
        parent::tearDown();
    }

    /**
     * @param array<int, array{status:int,body:array|string|null}> $responses
     */
    private function installHook(array $responses): void
    {
        $i = 0;
        $captured = &$this->capturedRequests;
        $GLOBALS['__github_http_hook'] = function (string $method, string $url, array $headers, ?string $body) use (&$i, $responses, &$captured): array {
            $captured[] = [
                'method' => $method,
                'url' => $url,
                'headers' => $headers,
                'body' => $body,
            ];
            $resp = $responses[$i] ?? end($responses);
            $i++;
            $bodyValue = $resp['body'];
            if (is_array($bodyValue)) {
                $bodyValue = json_encode($bodyValue);
            }
            return [
                'status' => (int)$resp['status'],
                'body' => $bodyValue ?? '',
                'curl_errno' => (int)($resp['curl_errno'] ?? 0),
            ];
        };
    }

    public function testGetFileFreshDecodesContent(): void
    {
        $this->installHook([
            ['status' => 200, 'body' => [
                'content' => base64_encode("# Hello\n\nWorld."),
                'sha' => 'abc123',
                'size' => 16,
                'html_url' => 'https://github.com/x/y/blob/main/docs/foo.md',
            ]],
        ]);

        $result = githubGetFileFresh('PSA-Corporate-Learning-Branch', 'lsapp-docs-test', 'docs/foo.md');

        $this->assertTrue($result['ok']);
        $this->assertSame("# Hello\n\nWorld.", $result['data']['content']);
        $this->assertSame('abc123', $result['data']['sha']);
        $this->assertStringContainsString('?ref=main', $this->capturedRequests[0]['url']);
    }

    public function testGetFileFreshReturnsNotFoundOn404(): void
    {
        $this->installHook([
            ['status' => 404, 'body' => ['message' => 'Not Found']],
        ]);

        $result = githubGetFileFresh('o', 'r', 'docs/missing.md');

        $this->assertFalse($result['ok']);
        $this->assertSame('not_found', $result['error']);
        $this->assertSame(404, $result['http_status']);
    }

    public function testGetFileFreshHandlesMultilineBase64(): void
    {
        $longContent = str_repeat("Line of repeated content.\n", 50);
        $this->installHook([
            ['status' => 200, 'body' => [
                'content' => chunk_split(base64_encode($longContent), 60, "\n"),
                'sha' => 'def456',
            ]],
        ]);

        $result = githubGetFileFresh('o', 'r', 'docs/big.md');

        $this->assertTrue($result['ok']);
        $this->assertSame($longContent, $result['data']['content']);
    }

    public function testGetFileFreshFlagsMissingFields(): void
    {
        $this->installHook([
            ['status' => 200, 'body' => ['size' => 0]],
        ]);

        $result = githubGetFileFresh('o', 'r', 'docs/foo.md');

        $this->assertFalse($result['ok']);
        $this->assertSame('unexpected_response', $result['error']);
    }

    public function testGetFileFreshRejectsEmptyArguments(): void
    {
        $result = githubGetFileFresh('', 'r', 'docs/foo.md');
        $this->assertFalse($result['ok']);
        $this->assertSame('invalid_argument', $result['error']);
    }

    public function testWriteFileSendsBase64ContentAndShaForUpdate(): void
    {
        $this->installHook([
            ['status' => 200, 'body' => [
                'content' => ['sha' => 'newsha123', 'html_url' => 'https://github.com/x/y/blob/main/docs/foo.md'],
                'commit' => ['sha' => 'commit789', 'html_url' => 'https://github.com/x/y/commit/commit789'],
            ]],
        ]);

        $content = "# New body\n";
        $result = githubWriteFile('o', 'r', 'docs/foo.md', $content, 'docs: update foo', 'oldsha');

        $this->assertTrue($result['ok']);
        $this->assertSame('newsha123', $result['data']['sha']);
        $this->assertSame('commit789', $result['data']['commit_sha']);

        $sent = json_decode($this->capturedRequests[0]['body'], true);
        $this->assertSame('PUT', $this->capturedRequests[0]['method']);
        $this->assertSame(base64_encode($content), $sent['content']);
        $this->assertSame('oldsha', $sent['sha']);
        $this->assertSame('main', $sent['branch']);
        $this->assertSame('docs: update foo', $sent['message']);
    }

    public function testWriteFileOmitsShaWhenCreating(): void
    {
        $this->installHook([
            ['status' => 201, 'body' => [
                'content' => ['sha' => 'createdsha', 'html_url' => ''],
                'commit' => ['sha' => 'commitsha', 'html_url' => ''],
            ]],
        ]);

        $result = githubWriteFile('o', 'r', 'docs/new.md', "body", 'docs: create new', null);

        $this->assertTrue($result['ok']);
        $sent = json_decode($this->capturedRequests[0]['body'], true);
        $this->assertArrayNotHasKey('sha', $sent);
    }

    public function testWriteFileMaps409ToConflict(): void
    {
        $this->installHook([
            ['status' => 409, 'body' => ['message' => 'is at abc but expected def']],
        ]);

        $result = githubWriteFile('o', 'r', 'docs/foo.md', 'body', 'msg', 'staleSha');

        $this->assertFalse($result['ok']);
        $this->assertSame('conflict', $result['error']);
        $this->assertSame(409, $result['http_status']);
        $this->assertStringContainsString('expected def', $result['message']);
    }

    public function testWriteFileMaps422ToValidation(): void
    {
        $this->installHook([
            ['status' => 422, 'body' => ['message' => 'Invalid request']],
        ]);

        $result = githubWriteFile('o', 'r', 'docs/foo.md', 'body', 'msg', null);

        $this->assertFalse($result['ok']);
        $this->assertSame('validation', $result['error']);
    }

    public function testWriteFileMaps403ToForbidden(): void
    {
        $this->installHook([
            ['status' => 403, 'body' => ['message' => 'Resource not accessible']],
        ]);

        $result = githubWriteFile('o', 'r', 'docs/foo.md', 'body', 'msg', null);

        $this->assertFalse($result['ok']);
        $this->assertSame('forbidden', $result['error']);
    }

    public function testWriteFileNetworkErrorMappedToNetwork(): void
    {
        $this->installHook([
            ['status' => 0, 'body' => null, 'curl_errno' => 7],
        ]);

        $result = githubWriteFile('o', 'r', 'docs/foo.md', 'body', 'msg', null);

        $this->assertFalse($result['ok']);
        $this->assertSame('network', $result['error']);
    }

    public function testWriteFileEncodesUtf8Content(): void
    {
        $this->installHook([
            ['status' => 201, 'body' => [
                'content' => ['sha' => 's', 'html_url' => ''],
                'commit' => ['sha' => 'c', 'html_url' => ''],
            ]],
        ]);

        $content = "# Café — résumé naïve\n\nEm dash → arrow.";
        $result = githubWriteFile('o', 'r', 'docs/utf.md', $content, 'msg', null);

        $this->assertTrue($result['ok']);
        $sent = json_decode($this->capturedRequests[0]['body'], true);
        $this->assertSame($content, base64_decode($sent['content']));
    }

    public function testWriteFileRejectsEmptyArguments(): void
    {
        $result = githubWriteFile('o', 'r', 'docs/foo.md', 'body', '', 'sha');
        $this->assertFalse($result['ok']);
        $this->assertSame('invalid_argument', $result['error']);
    }

    public function testDeleteFileRequiresSha(): void
    {
        $result = githubDeleteFile('o', 'r', 'docs/foo.md', 'docs: delete', '');
        $this->assertFalse($result['ok']);
        $this->assertSame('invalid_argument', $result['error']);
    }

    public function testDeleteFileSucceedsOn200(): void
    {
        $this->installHook([
            ['status' => 200, 'body' => [
                'commit' => ['sha' => 'delcommit', 'html_url' => 'https://x/y/commit/delcommit'],
            ]],
        ]);

        $result = githubDeleteFile('o', 'r', 'docs/foo.md', 'docs: delete foo', 'fileSha');

        $this->assertTrue($result['ok']);
        $this->assertSame('delcommit', $result['data']['commit_sha']);
        $this->assertSame('DELETE', $this->capturedRequests[0]['method']);
        $sent = json_decode($this->capturedRequests[0]['body'], true);
        $this->assertSame('fileSha', $sent['sha']);
    }

    public function testRenameFileFetchesCreatesAndDeletes(): void
    {
        $this->installHook([
            // GET old file
            ['status' => 200, 'body' => [
                'content' => base64_encode('old body'),
                'sha' => 'oldsha',
                'size' => 8,
            ]],
            // PUT new file
            ['status' => 201, 'body' => [
                'content' => ['sha' => 'newsha', 'html_url' => ''],
                'commit' => ['sha' => 'createcommit', 'html_url' => ''],
            ]],
            // DELETE old file
            ['status' => 200, 'body' => [
                'commit' => ['sha' => 'delcommit', 'html_url' => ''],
            ]],
        ]);

        $result = githubRenameFile('o', 'r', 'docs/old.md', 'docs/new.md', 'docs: rename', 'oldsha');

        $this->assertTrue($result['ok']);
        $this->assertSame('newsha', $result['data']['sha']);
        $this->assertCount(3, $this->capturedRequests);
    }

    public function testRenameFileReturnsPartialRenameOnDeleteFailure(): void
    {
        $this->installHook([
            ['status' => 200, 'body' => ['content' => base64_encode('body'), 'sha' => 'oldsha']],
            ['status' => 201, 'body' => [
                'content' => ['sha' => 'newsha', 'html_url' => ''],
                'commit' => ['sha' => 'cc', 'html_url' => ''],
            ]],
            ['status' => 409, 'body' => ['message' => 'conflict on delete']],
        ]);

        $result = githubRenameFile('o', 'r', 'docs/old.md', 'docs/new.md', 'docs: rename', 'oldsha');

        $this->assertFalse($result['ok']);
        $this->assertSame('partial_rename', $result['error']);
        $this->assertSame('newsha', $result['new_sha']);
        $this->assertSame('oldsha', $result['old_sha']);
    }

    public function testRenameFileRejectsIdenticalPaths(): void
    {
        $result = githubRenameFile('o', 'r', 'docs/foo.md', 'docs/foo.md', 'msg', 'sha');
        $this->assertFalse($result['ok']);
        $this->assertSame('invalid_argument', $result['error']);
    }

    public function testEncodeContentPathPreservesSlashes(): void
    {
        $this->assertSame('docs/sub-dir/file%20name.md', githubEncodeContentPath('docs/sub-dir/file name.md'));
        $this->assertSame('docs/foo.md', githubEncodeContentPath('docs/foo.md'));
    }

    public function testNotConfiguredWhenNoToken(): void
    {
        deleteAppSetting('github_api_token_encrypted');
        $result = githubGetFileFresh('o', 'r', 'docs/foo.md');
        $this->assertFalse($result['ok']);
        $this->assertSame('not_configured', $result['error']);
    }

    /* ------------------------------------------------------------------ */
    /* Commit attribution: the optional author on write/delete/rename      */
    /* ------------------------------------------------------------------ */

    public function testWriteFileIncludesAuthorWhenProvided(): void
    {
        $this->installHook([
            ['status' => 201, 'body' => [
                'content' => ['sha' => 's', 'html_url' => ''],
                'commit' => ['sha' => 'c', 'html_url' => ''],
            ]],
        ]);

        $author = ['name' => 'Jane Doe', 'email' => '1+jdoe@users.noreply.github.com'];
        $result = githubWriteFile('o', 'r', 'docs/foo.md', 'body', 'msg', null, 'main', $author);

        $this->assertTrue($result['ok']);
        $body = json_decode((string)$this->capturedRequests[0]['body'], true);
        $this->assertSame($author, $body['author']);
    }

    public function testWriteFileOmitsAuthorByDefault(): void
    {
        $this->installHook([
            ['status' => 201, 'body' => [
                'content' => ['sha' => 's', 'html_url' => ''],
                'commit' => ['sha' => 'c', 'html_url' => ''],
            ]],
        ]);

        $result = githubWriteFile('o', 'r', 'docs/foo.md', 'body', 'msg', null);

        $this->assertTrue($result['ok']);
        $body = json_decode((string)$this->capturedRequests[0]['body'], true);
        $this->assertArrayNotHasKey('author', $body);
    }

    public function testWriteFileIgnoresIncompleteAuthor(): void
    {
        // GitHub 422s when an author object is missing name or email — an
        // incomplete identity must be dropped, not sent.
        $this->installHook([
            ['status' => 201, 'body' => [
                'content' => ['sha' => 's', 'html_url' => ''],
                'commit' => ['sha' => 'c', 'html_url' => ''],
            ]],
        ]);

        $result = githubWriteFile('o', 'r', 'docs/foo.md', 'body', 'msg', null, 'main', ['name' => 'Jane Doe', 'email' => '']);

        $this->assertTrue($result['ok']);
        $body = json_decode((string)$this->capturedRequests[0]['body'], true);
        $this->assertArrayNotHasKey('author', $body);
    }

    public function testDeleteFileIncludesAuthorWhenProvided(): void
    {
        $this->installHook([
            ['status' => 200, 'body' => [
                'commit' => ['sha' => 'c', 'html_url' => ''],
            ]],
        ]);

        $author = ['name' => 'Jane Doe', 'email' => '1+jdoe@users.noreply.github.com'];
        $result = githubDeleteFile('o', 'r', 'docs/foo.md', 'msg', 'sha1', 'main', $author);

        $this->assertTrue($result['ok']);
        $body = json_decode((string)$this->capturedRequests[0]['body'], true);
        $this->assertSame($author, $body['author']);
    }

    public function testRenameFilePassesAuthorToBothCommits(): void
    {
        $this->installHook([
            ['status' => 200, 'body' => ['content' => base64_encode('body'), 'sha' => 'oldsha']],
            ['status' => 201, 'body' => [
                'content' => ['sha' => 'newsha', 'html_url' => ''],
                'commit' => ['sha' => 'cc', 'html_url' => ''],
            ]],
            ['status' => 200, 'body' => ['commit' => ['sha' => 'dd', 'html_url' => '']]],
        ]);

        $author = ['name' => 'Jane Doe', 'email' => '1+jdoe@users.noreply.github.com'];
        $result = githubRenameFile('o', 'r', 'docs/old.md', 'docs/new.md', 'docs: rename', 'oldsha', 'main', $author);

        $this->assertTrue($result['ok']);
        $putBody = json_decode((string)$this->capturedRequests[1]['body'], true);
        $deleteBody = json_decode((string)$this->capturedRequests[2]['body'], true);
        $this->assertSame($author, $putBody['author']);
        $this->assertSame($author, $deleteBody['author']);
    }
}
