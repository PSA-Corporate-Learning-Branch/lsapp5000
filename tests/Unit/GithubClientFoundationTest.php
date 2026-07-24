<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

/**
 * Tests for the Git-plane foundation (#307 Phase 3, assessment A0):
 * response-header capture in the HTTP envelope, Link-header pagination,
 * the rate-limit governor primitives, and the org repo lister.
 */
class GithubClientFoundationTest extends TestCase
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
        $this->capturedRequests = [];
        $GLOBALS['__github_http_hook'] = null;
    }

    protected function tearDown(): void
    {
        $GLOBALS['__github_http_hook'] = null;
        parent::tearDown();
    }

    /**
     * @param array<int, array{status:int, body:array|string|null, headers?:array<string,string>, curl_errno?:int}> $responses
     */
    private function installHook(array $responses): void
    {
        $i = 0;
        $captured = &$this->capturedRequests;
        $GLOBALS['__github_http_hook'] = function (string $method, string $url, array $headers, ?string $body) use (&$i, $responses, &$captured): array {
            $captured[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
            $resp = $responses[$i] ?? end($responses);
            $i++;
            $val = $resp['body'] ?? '';
            if (is_array($val)) {
                $val = json_encode($val);
            }
            return [
                'status' => (int)($resp['status'] ?? 0),
                'body' => $val,
                'headers' => $resp['headers'] ?? [],
                'curl_errno' => (int)($resp['curl_errno'] ?? 0),
            ];
        };
    }

    // ----- Header capture --------------------------------------------------

    public function testEnvelopeCarriesLowercasedResponseHeaders(): void
    {
        $this->installHook([[
            'status' => 200,
            'body' => ['ok' => true],
            'headers' => [
                'X-RateLimit-Remaining' => '4998',
                'Link' => '<https://api.github.com/x?page=2>; rel="next"',
                'ETag' => '"abc"',
            ],
        ]]);

        $result = githubApiRequestRaw('GET', '/orgs/test');
        $this->assertSame(200, $result['status']);
        $this->assertSame('4998', $result['headers']['x-ratelimit-remaining']);
        $this->assertSame('"abc"', $result['headers']['etag']);
        $this->assertArrayHasKey('link', $result['headers']);
    }

    public function testEnvelopeHeadersDefaultToEmptyArray(): void
    {
        $this->installHook([['status' => 200, 'body' => ['ok' => true]]]);
        $result = githubApiRequestRaw('GET', '/orgs/test');
        $this->assertSame([], $result['headers']);

        $this->installHook([['status' => 0, 'body' => null, 'curl_errno' => 7]]);
        $result = githubApiRequestRaw('GET', '/orgs/test');
        $this->assertTrue($result['transport_error']);
        $this->assertSame([], $result['headers'], 'error paths still carry the headers key');
    }

    // ----- Link header pagination -------------------------------------------

    public function testParseLinkHeader(): void
    {
        $link = '<https://api.github.com/organizations/1/repos?page=2>; rel="next", '
            . '<https://api.github.com/organizations/1/repos?page=7>; rel="last"';
        $rels = githubParseLinkHeader($link);
        $this->assertSame('https://api.github.com/organizations/1/repos?page=2', $rels['next']);
        $this->assertSame('https://api.github.com/organizations/1/repos?page=7', $rels['last']);
        $this->assertNull($rels['prev']);

        $this->assertSame(['next' => null, 'prev' => null, 'first' => null, 'last' => null], githubParseLinkHeader(null));
        $this->assertSame(['next' => null, 'prev' => null, 'first' => null, 'last' => null], githubParseLinkHeader(''));
        $this->assertNull(githubParseLinkHeader('garbage')['next']);
    }

    // ----- Rate governor ------------------------------------------------------

    public function testRateLimitFromHeaders(): void
    {
        $rate = githubRateLimitFromHeaders([
            'x-ratelimit-remaining' => '42',
            'x-ratelimit-reset' => '1790000000',
            'retry-after' => '30',
        ]);
        $this->assertSame(42, $rate['remaining']);
        $this->assertSame(1790000000, $rate['reset']);
        $this->assertSame(30, $rate['retry_after']);

        $rate = githubRateLimitFromHeaders([]);
        $this->assertNull($rate['remaining']);
        $this->assertNull($rate['reset']);
        $this->assertNull($rate['retry_after']);
    }

    public function testRateLimitDelaySeconds(): void
    {
        $now = 1790000000;

        // Plenty of quota: go.
        $this->assertSame(0, githubRateLimitDelaySeconds(['remaining' => 4000, 'reset' => $now + 100, 'retry_after' => null], 100, $now));
        // Unknown quota: go (headers absent on some endpoints).
        $this->assertSame(0, githubRateLimitDelaySeconds(['remaining' => null, 'reset' => null, 'retry_after' => null], 100, $now));
        // Retry-After always wins.
        $this->assertSame(30, githubRateLimitDelaySeconds(['remaining' => 4000, 'reset' => null, 'retry_after' => 30], 100, $now));
        // Quota at/below the reserve: wait for the reset (plus a safety beat).
        $delay = githubRateLimitDelaySeconds(['remaining' => 50, 'reset' => $now + 120, 'retry_after' => null], 100, $now);
        $this->assertGreaterThanOrEqual(120, $delay);
        // Reserve breached but reset unknown/past: a modest default pause.
        $this->assertGreaterThan(0, githubRateLimitDelaySeconds(['remaining' => 0, 'reset' => $now - 5, 'retry_after' => null], 100, $now));
    }

    public function testRateLimited403IsDistinguishedFromPermissions403(): void
    {
        $this->assertTrue(githubIsRateLimitedResponse(429, []));
        $this->assertTrue(githubIsRateLimitedResponse(403, ['x-ratelimit-remaining' => '0']));
        $this->assertTrue(githubIsRateLimitedResponse(403, ['retry-after' => '60']));
        $this->assertFalse(githubIsRateLimitedResponse(403, ['x-ratelimit-remaining' => '4000']), 'a permissions 403 is not a rate limit');
        $this->assertFalse(githubIsRateLimitedResponse(403, []));
        $this->assertFalse(githubIsRateLimitedResponse(200, ['x-ratelimit-remaining' => '0']));
    }

    // ----- Org repo lister -------------------------------------------------------

    public function testListOrgReposFollowsLinkPagination(): void
    {
        $this->installHook([
            [
                'status' => 200,
                'body' => [
                    ['id' => 1, 'name' => 'repo-a', 'full_name' => 'test/repo-a', 'default_branch' => 'main', 'archived' => false, 'size' => 120, 'visibility' => 'private', 'pushed_at' => '2026-07-20T10:00:00Z'],
                    ['id' => 2, 'name' => 'repo-b', 'full_name' => 'test/repo-b', 'default_branch' => 'main', 'archived' => true, 'size' => 5, 'visibility' => 'public', 'pushed_at' => '2026-01-01T00:00:00Z'],
                ],
                'headers' => ['Link' => '<https://api.github.com/organizations/9/repos?page=2&per_page=100>; rel="next"'],
            ],
            [
                'status' => 200,
                'body' => [
                    ['id' => 3, 'name' => 'repo-c', 'full_name' => 'test/repo-c', 'default_branch' => 'master', 'archived' => false, 'size' => 900, 'visibility' => 'private', 'pushed_at' => '2026-07-22T08:00:00Z'],
                ],
                'headers' => [],
            ],
        ]);

        $repos = githubListOrgRepos();
        $this->assertNotNull($repos);
        $this->assertCount(3, $repos);
        $this->assertSame('test/repo-c', $repos[2]['full_name']);

        $this->assertCount(2, $this->capturedRequests);
        $this->assertStringContainsString('/orgs/test/repos', $this->capturedRequests[0]['url']);
        $this->assertStringContainsString('per_page=100', $this->capturedRequests[0]['url']);
        $this->assertSame('https://api.github.com/organizations/9/repos?page=2&per_page=100', $this->capturedRequests[1]['url']);
    }

    public function testListOrgReposReturnsNullOnFailure(): void
    {
        $this->installHook([
            ['status' => 200, 'body' => [['id' => 1, 'full_name' => 'test/a', 'name' => 'a']], 'headers' => ['Link' => '<https://api.github.com/organizations/9/repos?page=2>; rel="next"']],
            ['status' => 500, 'body' => ['message' => 'boom']],
        ]);
        $this->assertNull(githubListOrgRepos(), 'a failed page fails the whole enumeration — a partial inventory would orphan-delete repos');
    }
}
