<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

/**
 * Tests for the Git Data API helpers used to create a brand-new repo and push
 * an initial commit (create repo -> blob -> tree -> commit -> ref). These back
 * the "convert legacy content folder to GitHub repo" feature.
 */
class GithubClientCreateRepoTest extends TestCase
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

        $GLOBALS['db'] = $this->db;

        setAppSetting('github_api_token_encrypted', 'fake-test-token');
        setAppSetting('github_org', 'PSA-Corporate-Learning-Branch');

        $this->capturedRequests = [];
        $GLOBALS['__github_http_hook'] = null;
    }

    protected function tearDown(): void
    {
        $GLOBALS['__github_http_hook'] = null;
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
            $captured[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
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

    // --- create repo ----------------------------------------------------

    public function testCreateOrgRepoSendsCorrectEndpointAndBody(): void
    {
        $this->installHook([
            ['status' => 201, 'body' => [
                'full_name' => 'PSA-Corporate-Learning-Branch/finance-foundations',
                'html_url' => 'https://github.com/PSA-Corporate-Learning-Branch/finance-foundations',
                'default_branch' => 'main',
                'owner' => ['login' => 'PSA-Corporate-Learning-Branch'],
            ]],
        ]);

        $result = githubCreateOrgRepo('PSA-Corporate-Learning-Branch', 'finance-foundations', 'A course', true, false);

        $this->assertTrue($result['ok']);
        $this->assertSame('https://github.com/PSA-Corporate-Learning-Branch/finance-foundations', $result['data']['html_url']);
        $this->assertSame('PSA-Corporate-Learning-Branch', $result['data']['owner']);
        $this->assertSame('main', $result['data']['default_branch']);

        $this->assertSame('POST', $this->capturedRequests[0]['method']);
        $this->assertStringContainsString('/orgs/PSA-Corporate-Learning-Branch/repos', $this->capturedRequests[0]['url']);
        $sent = json_decode($this->capturedRequests[0]['body'], true);
        $this->assertSame('finance-foundations', $sent['name']);
        $this->assertSame('A course', $sent['description']);
        $this->assertTrue($sent['private']);
        $this->assertFalse($sent['auto_init']);
    }

    public function testCreateOrgRepoRejectsEmptyName(): void
    {
        $result = githubCreateOrgRepo('org', '', null);
        $this->assertFalse($result['ok']);
        $this->assertSame('invalid_argument', $result['error']);
    }

    public function testCreateOrgRepoMaps422ToValidation(): void
    {
        $this->installHook([
            ['status' => 422, 'body' => ['message' => 'name already exists on this account']],
        ]);

        $result = githubCreateOrgRepo('org', 'taken-name', null);
        $this->assertFalse($result['ok']);
        $this->assertSame('validation', $result['error']);
        $this->assertStringContainsString('already exists', $result['message']);
    }

    // --- blob / tree / commit / ref ------------------------------------

    public function testCreateBlobSendsBase64Encoding(): void
    {
        $this->installHook([
            ['status' => 201, 'body' => ['sha' => 'blobsha123', 'url' => 'https://api.github.com/...']],
        ]);

        $result = githubCreateBlob('org', 'repo', base64_encode("binary\x00content"));

        $this->assertTrue($result['ok']);
        $this->assertSame('blobsha123', $result['data']['sha']);
        $this->assertStringContainsString('/repos/org/repo/git/blobs', $this->capturedRequests[0]['url']);
        $sent = json_decode($this->capturedRequests[0]['body'], true);
        $this->assertSame('base64', $sent['encoding']);
        $this->assertSame(base64_encode("binary\x00content"), $sent['content']);
    }

    public function testCreateTreeSendsEntries(): void
    {
        $this->installHook([
            ['status' => 201, 'body' => ['sha' => 'treesha456']],
        ]);

        $entries = [
            ['path' => 'index.html', 'mode' => '100644', 'type' => 'blob', 'sha' => 'b1'],
            ['path' => 'sub/page.html', 'mode' => '100644', 'type' => 'blob', 'sha' => 'b2'],
        ];
        $result = githubCreateTree('org', 'repo', $entries);

        $this->assertTrue($result['ok']);
        $this->assertSame('treesha456', $result['data']['sha']);
        $this->assertStringContainsString('/repos/org/repo/git/trees', $this->capturedRequests[0]['url']);
        $sent = json_decode($this->capturedRequests[0]['body'], true);
        $this->assertCount(2, $sent['tree']);
        $this->assertSame('sub/page.html', $sent['tree'][1]['path']);
        $this->assertSame('b2', $sent['tree'][1]['sha']);
    }

    public function testCreateCommitSendsTreeAndParents(): void
    {
        $this->installHook([
            ['status' => 201, 'body' => ['sha' => 'commitsha789']],
        ]);

        $result = githubCreateCommit('org', 'repo', 'Import legacy content', 'treesha456', []);

        $this->assertTrue($result['ok']);
        $this->assertSame('commitsha789', $result['data']['sha']);
        $sent = json_decode($this->capturedRequests[0]['body'], true);
        $this->assertSame('Import legacy content', $sent['message']);
        $this->assertSame('treesha456', $sent['tree']);
        $this->assertSame([], $sent['parents']);
    }

    public function testCreateRefSendsRefAndSha(): void
    {
        $this->installHook([
            ['status' => 201, 'body' => ['ref' => 'refs/heads/main', 'object' => ['sha' => 'commitsha789']]],
        ]);

        $result = githubCreateRef('org', 'repo', 'refs/heads/main', 'commitsha789');

        $this->assertTrue($result['ok']);
        $this->assertSame('refs/heads/main', $result['data']['ref']);
        $this->assertStringContainsString('/repos/org/repo/git/refs', $this->capturedRequests[0]['url']);
        $sent = json_decode($this->capturedRequests[0]['body'], true);
        $this->assertSame('refs/heads/main', $sent['ref']);
        $this->assertSame('commitsha789', $sent['sha']);
    }

    public function testUpdateRefPatchesWithForce(): void
    {
        $this->installHook([
            ['status' => 200, 'body' => ['ref' => 'refs/heads/main', 'object' => ['sha' => 'commitsha789']]],
        ]);

        $result = githubUpdateRef('org', 'repo', 'refs/heads/main', 'commitsha789', true);

        $this->assertTrue($result['ok']);
        $this->assertSame('refs/heads/main', $result['data']['ref']);
        $this->assertSame('PATCH', $this->capturedRequests[0]['method']);
        // The 'refs/' prefix is stripped from the endpoint path.
        $this->assertStringContainsString('/repos/org/repo/git/refs/heads/main', $this->capturedRequests[0]['url']);
        $this->assertStringNotContainsString('/git/refs/refs/', $this->capturedRequests[0]['url']);
        $sent = json_decode($this->capturedRequests[0]['body'], true);
        $this->assertSame('commitsha789', $sent['sha']);
        $this->assertTrue($sent['force']);
    }

    // --- existence check ------------------------------------------------

    public function testRepoExistsTrueOn200(): void
    {
        $this->installHook([['status' => 200, 'body' => ['full_name' => 'org/repo']]]);
        $this->assertTrue(githubRepoExists('org', 'repo'));
    }

    public function testRepoExistsFalseOn404(): void
    {
        $this->installHook([['status' => 404, 'body' => ['message' => 'Not Found']]]);
        $this->assertFalse(githubRepoExists('org', 'repo'));
    }
}
