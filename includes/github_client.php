<?php

/**
 * GitHub API Client
 *
 * Queries the GitHub REST API for repository stats and org info.
 * Credentials are stored encrypted in app_settings via the Settings page.
 */

require_once __DIR__ . '/app_settings.php';

/**
 * Committer identity for all app-made commits, and the author email for
 * people without a linked GitHub handle (their name still shows in the log).
 */
const GITHUB_COMMIT_FALLBACK_EMAIL = 'corporate.learning.noreply@gov.bc.ca';

/**
 * Check if the GitHub API is configured.
 *
 * @return array|null ['token' => string, 'org' => string] or null
 */
function getGitHubConfig(): ?array
{
    $token = getAppSetting('github_api_token_encrypted');
    $org = getAppSetting('github_org') ?: 'PSA-Corporate-Learning-Branch';

    if (!$token) {
        return null;
    }

    return ['token' => $token, 'org' => $org];
}

/**
 * Test hook. When set, replaces the real curl-based HTTP layer used by
 * `githubApiRequestRaw()`. Signature:
 *   fn(string $method, string $url, array $headers, ?string $body): array
 *     ['status' => int, 'body' => string|false, 'curl_errno' => int]
 * Production code never sets this.
 */
$GLOBALS['__github_http_hook'] = null;

/**
 * Integration tests run pages in a subprocess via proc_open, so an
 * in-process hook set in the test class doesn't reach the subprocess.
 * This helper installs the same hook in the subprocess by reading a
 * base64+JSON-encoded queue of canned responses from the
 * LSAPP_TEST_GITHUB_QUEUE env var.
 *
 * The env var carries a JSON array; each element is one response in
 * order: {"status": int, "body": array|string, "curl_errno": int}.
 * After the queue is exhausted, the last response is reused.
 *
 * Production never sets this env var.
 */
function githubLoadHttpHookFromEnvIfNeeded(): void
{
    if (isset($GLOBALS['__github_http_hook']) && is_callable($GLOBALS['__github_http_hook'])) {
        return;
    }
    $envQueue = getenv('LSAPP_TEST_GITHUB_QUEUE');
    if ($envQueue === false || $envQueue === '') {
        return;
    }
    $decoded = base64_decode($envQueue, true);
    if ($decoded === false) {
        return;
    }
    $responses = json_decode($decoded, true);
    if (!is_array($responses)) {
        return;
    }
    $i = 0;
    $GLOBALS['__github_http_hook'] = function (string $method, string $url, array $headers, ?string $body) use (&$i, $responses): array {
        $resp = $responses[$i] ?? end($responses);
        $i++;
        $val = $resp['body'] ?? '';
        if (is_array($val)) {
            $val = json_encode($val);
        }
        return [
            'status' => (int)($resp['status'] ?? 0),
            'body' => $val,
            'headers' => is_array($resp['headers'] ?? null) ? $resp['headers'] : [],
            'curl_errno' => (int)($resp['curl_errno'] ?? 0),
        ];
    };
}

/**
 * Low-level HTTP for the GitHub API. Returns the raw status and decoded body
 * regardless of success/failure so callers can map status codes themselves.
 *
 * Response headers are captured (lowercased names) and returned in the
 * envelope — rate-limit governance, Link pagination, and conditional requests
 * all depend on them (#307 Phase 3 keystone).
 *
 * @param string     $method   GET|POST|PUT|PATCH|DELETE
 * @param string     $endpoint e.g. '/repos/owner/repo/contents/path'
 * @param array|null $body     Request body to JSON-encode, or null
 * @return array ['status' => int, 'body' => array|null, 'headers' => array<string,string>, 'transport_error' => bool]
 */
function githubApiRequestRaw(string $method, string $endpoint, ?array $body = null): array
{
    githubLoadHttpHookFromEnvIfNeeded();
    $hookInstalled = isset($GLOBALS['__github_http_hook']) && is_callable($GLOBALS['__github_http_hook']);

    $config = $hookInstalled ? ['token' => 'test', 'org' => 'test'] : getGitHubConfig();
    if (!$config) {
        return ['status' => 0, 'body' => null, 'headers' => [], 'transport_error' => true, 'not_configured' => true];
    }

    $url = 'https://api.github.com' . $endpoint;
    $jsonBody = $body !== null ? json_encode($body) : null;
    $headers = [
        'Authorization: Bearer ' . $config['token'],
        'Accept: application/vnd.github+json',
        'X-GitHub-Api-Version: 2022-11-28',
        'User-Agent: LSApp/1.0',
    ];
    if ($jsonBody !== null) {
        $headers[] = 'Content-Type: application/json';
    }

    $responseHeaders = [];
    if ($hookInstalled) {
        $hookResult = ($GLOBALS['__github_http_hook'])($method, $url, $headers, $jsonBody);
        $status = (int)($hookResult['status'] ?? 0);
        $rawBody = $hookResult['body'] ?? false;
        $curlErr = (int)($hookResult['curl_errno'] ?? 0);
        foreach ((array)($hookResult['headers'] ?? []) as $name => $value) {
            $responseHeaders[strtolower((string)$name)] = (string)$value;
        }
    } else {
        $ch = curl_init($url);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => 15,
            // Collect response headers; reset on each status line so that
            // after a redirect only the FINAL response's headers remain.
            CURLOPT_HEADERFUNCTION => function ($ch, string $line) use (&$responseHeaders): int {
                $trimmed = trim($line);
                if ($trimmed !== '') {
                    if (str_starts_with($trimmed, 'HTTP/')) {
                        $responseHeaders = [];
                    } elseif (($pos = strpos($trimmed, ':')) !== false) {
                        $responseHeaders[strtolower(substr($trimmed, 0, $pos))] = trim(substr($trimmed, $pos + 1));
                    }
                }
                return strlen($line);
            },
        ];
        if ($jsonBody !== null) {
            $opts[CURLOPT_POSTFIELDS] = $jsonBody;
        }
        curl_setopt_array($ch, $opts);
        $rawBody = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_errno($ch);
        curl_close($ch);
    }

    if ($curlErr !== 0 || $rawBody === false) {
        return ['status' => $status, 'body' => null, 'headers' => $responseHeaders, 'transport_error' => true];
    }

    $decoded = is_string($rawBody) ? json_decode($rawBody, true) : null;
    return ['status' => $status, 'body' => is_array($decoded) ? $decoded : null, 'headers' => $responseHeaders, 'transport_error' => false];
}

/**
 * Parse an RFC 5988 Link header into its pagination rels.
 *
 * @return array{next:?string, prev:?string, first:?string, last:?string}
 */
function githubParseLinkHeader(?string $link): array
{
    $rels = ['next' => null, 'prev' => null, 'first' => null, 'last' => null];
    if ($link === null || $link === '') {
        return $rels;
    }
    foreach (explode(',', $link) as $part) {
        if (preg_match('/<([^>]+)>\s*;\s*rel="?([a-z]+)"?/i', trim($part), $m)) {
            $rel = strtolower($m[2]);
            if (array_key_exists($rel, $rels)) {
                $rels[$rel] = $m[1];
            }
        }
    }
    return $rels;
}

/**
 * Extract the rate-limit signals from captured response headers.
 *
 * @param array<string,string> $headers lowercased response headers
 * @return array{remaining:?int, reset:?int, retry_after:?int}
 */
function githubRateLimitFromHeaders(array $headers): array
{
    return [
        'remaining'   => isset($headers['x-ratelimit-remaining']) ? (int)$headers['x-ratelimit-remaining'] : null,
        'reset'       => isset($headers['x-ratelimit-reset']) ? (int)$headers['x-ratelimit-reset'] : null,
        'retry_after' => isset($headers['retry-after']) ? (int)$headers['retry-after'] : null,
    ];
}

/**
 * How long a polite client should wait before its next request. 0 = go.
 *
 * Retry-After always wins (GitHub's secondary-limit signal). Otherwise, once
 * the remaining quota dips to the reserve, wait out the reset window — the
 * reserve keeps headroom for interactive features that share the PAT.
 *
 * @param array{remaining:?int, reset:?int, retry_after:?int} $rate
 */
function githubRateLimitDelaySeconds(array $rate, int $reserve = 100, ?int $now = null): int
{
    $now ??= time();
    if ($rate['retry_after'] !== null) {
        return max(1, $rate['retry_after']);
    }
    if ($rate['remaining'] === null || $rate['remaining'] > $reserve) {
        return 0;
    }
    if ($rate['reset'] !== null && $rate['reset'] > $now) {
        return ($rate['reset'] - $now) + 5;
    }
    return 60;
}

/**
 * Whether a response is a RATE-LIMIT rejection, as opposed to a permissions
 * 403 — retrying a permissions failure forever would mask a real problem.
 *
 * @param array<string,string> $headers lowercased response headers
 */
function githubIsRateLimitedResponse(int $status, array $headers): bool
{
    if ($status === 429) {
        return true;
    }
    if ($status !== 403) {
        return false;
    }
    if (isset($headers['retry-after'])) {
        return true;
    }
    return isset($headers['x-ratelimit-remaining']) && (int)$headers['x-ratelimit-remaining'] === 0;
}

/**
 * List every repository in the configured org, following Link pagination.
 *
 * Returns the raw repo objects GitHub sends (the caller maps the fields it
 * stores), or null when ANY page fails — a partial enumeration must never be
 * treated as the full universe, or the inventory sync would wrongly remove
 * the repos on the missing pages.
 *
 * @return list<array<string,mixed>>|null
 */
function githubListOrgRepos(int $perPage = 100, int $maxPages = 50): ?array
{
    githubLoadHttpHookFromEnvIfNeeded();
    $hookInstalled = isset($GLOBALS['__github_http_hook']) && is_callable($GLOBALS['__github_http_hook']);
    $config = $hookInstalled ? ['token' => 'test', 'org' => 'test'] : getGitHubConfig();
    if (!$config) {
        return null;
    }

    $endpoint = '/orgs/' . rawurlencode($config['org']) . '/repos?type=all&per_page=' . max(1, min(100, $perPage));
    $repos = [];

    for ($page = 0; $page < max(1, $maxPages); $page++) {
        $result = githubApiRequestRaw('GET', $endpoint);
        if ($result['status'] !== 200 || !is_array($result['body'])) {
            app_log('error', 'GitHub org repo listing failed', ['status' => $result['status'], 'page' => $page + 1]);
            return null;
        }
        foreach ($result['body'] as $repo) {
            if (is_array($repo)) {
                $repos[] = $repo;
            }
        }

        $next = githubParseLinkHeader($result['headers']['link'] ?? null)['next'];
        if ($next === null) {
            return $repos;
        }
        if (!str_starts_with($next, 'https://api.github.com/')) {
            app_log('error', 'GitHub org repo listing: unexpected Link target', ['next' => $next]);
            return null;
        }
        $endpoint = substr($next, strlen('https://api.github.com'));

        // Stay polite between pages; a long wait mid-enumeration means the
        // quota is gone — bail and let the next scheduled run redo it.
        $delay = githubRateLimitDelaySeconds(githubRateLimitFromHeaders($result['headers']), 50);
        if ($delay > 60) {
            app_log('warning', 'GitHub org repo listing: rate limited mid-enumeration; aborting', ['delay' => $delay]);
            return null;
        }
        if ($delay > 0) {
            sleep($delay);
        }
    }

    app_log('error', 'GitHub org repo listing: page cap reached', ['max_pages' => $maxPages]);
    return null;
}

/**
 * POST a GraphQL query to GitHub's /graphql endpoint.
 *
 * Returns the same envelope shape as githubApiRequestRaw():
 *   ['status' => int, 'body' => array|null, 'transport_error' => bool]
 * with one addition: 'graphql_errors' => array (the body's `errors`
 * key, or [] when absent). GitHub returns HTTP 200 even when the
 * GraphQL query fails — callers must check `graphql_errors` to know.
 */
function githubGraphQLRequest(string $query, array $variables = []): array
{
    $body = ['query' => $query];
    if ($variables !== []) {
        $body['variables'] = $variables;
    }
    $raw = githubApiRequestRaw('POST', '/graphql', $body);
    $errors = [];
    if (is_array($raw['body'] ?? null) && isset($raw['body']['errors']) && is_array($raw['body']['errors'])) {
        $errors = $raw['body']['errors'];
    }
    $raw['graphql_errors'] = $errors;
    return $raw;
}

/**
 * Make an authenticated GET request to the GitHub REST API.
 *
 * @param string $endpoint e.g. '/repos/owner/repo' or '/orgs/orgname'
 * @return array|null Decoded JSON or null on failure
 */
function githubApiRequest(string $endpoint): ?array
{
    $result = githubApiRequestRaw('GET', $endpoint, null);
    if ($result['status'] !== 200 || $result['body'] === null) {
        return null;
    }
    return $result['body'];
}

/**
 * Get stats for a GitHub repository.
 *
 * @param string $owner Repository owner (org or user)
 * @param string $repo Repository name
 * @return array|null Repo data or null
 */
function getGitHubRepoStats(string $owner, string $repo): ?array
{
    $data = githubApiRequest('/repos/' . urlencode($owner) . '/' . urlencode($repo));
    if (!$data || !isset($data['full_name'])) {
        return null;
    }

    return [
        'full_name' => $data['full_name'],
        'description' => $data['description'] ?? '',
        'html_url' => $data['html_url'],
        'language' => $data['language'] ?? '',
        'stargazers_count' => $data['stargazers_count'] ?? 0,
        'forks_count' => $data['forks_count'] ?? 0,
        'open_issues_count' => $data['open_issues_count'] ?? 0,
        'pushed_at' => $data['pushed_at'] ?? '',
        'updated_at' => $data['updated_at'] ?? '',
        'visibility' => $data['visibility'] ?? 'public',
        'default_branch' => $data['default_branch'] ?? 'main',
    ];
}

/**
 * Get cached repo stats, fetching from API if cache is stale.
 * Cache TTL: 1 hour.
 *
 * @param string $owner Repository owner
 * @param string $repo Repository name
 * @return array|null Repo data or null
 */
function getCachedRepoStats(string $owner, string $repo): ?array
{
    $cacheDir = STORAGE_DIR . 'cache' . DIRECTORY_SEPARATOR . 'github' . DIRECTORY_SEPARATOR;
    $cacheFile = $cacheDir . preg_replace('/[^a-zA-Z0-9._-]/', '_', $owner . '-' . $repo) . '.json';

    // Check cache (1 hour TTL)
    if (file_exists($cacheFile) && (time() - filemtime($cacheFile)) < 3600) {
        $cached = json_decode(file_get_contents($cacheFile), true);
        if ($cached) {
            return $cached;
        }
    }

    // Fetch from API
    $stats = getGitHubRepoStats($owner, $repo);
    if (!$stats) {
        return null;
    }

    // Write cache
    if (!is_dir($cacheDir)) {
        mkdir($cacheDir, 0755, true);
    }
    file_put_contents($cacheFile, json_encode($stats));

    return $stats;
}

/**
 * Parse owner and repo from a GitHub URL.
 *
 * @param string $url e.g. "https://github.com/PSA-Corporate-Learning-Branch/lsapp5000"
 * @return array|null ['owner' => string, 'repo' => string] or null
 */
function parseGitHubRepoUrl(string $url): ?array
{
    if (preg_match('/github\.com\/([^\/]+)\/([^\/?.#]+)/i', $url, $matches)) {
        return ['owner' => $matches[1], 'repo' => rtrim($matches[2], '.git')];
    }
    return null;
}

/**
 * Stream a repo zipball (the GitHub /zipball endpoint) straight to $destPath
 * without ever holding the archive in memory.
 *
 * A converted legacy-content repo can be hundreds of MB; loading the whole
 * archive into a PHP string would blow the web request's memory_limit, so the
 * curl response is written directly to a file via CURLOPT_FILE. The zipball
 * endpoint 302-redirects to codeload, so redirects are followed. Honours the
 * test HTTP hook (which returns raw bytes, not JSON) by writing those bytes to
 * the file, so callers behave identically in tests and production.
 *
 * @param string      $owner    Repository owner (org or user)
 * @param string      $repo     Repository name
 * @param string      $destPath Local file path to write the zip to
 * @param string|null $ref      Branch/tag/sha, or null for the default branch
 * @return bool True on success (file written), false otherwise.
 */
function githubDownloadRepoZipToFile(string $owner, string $repo, string $destPath, ?string $ref = null): bool
{
    githubLoadHttpHookFromEnvIfNeeded();
    $hookInstalled = isset($GLOBALS['__github_http_hook']) && is_callable($GLOBALS['__github_http_hook']);

    $config = $hookInstalled ? ['token' => 'test', 'org' => 'test'] : getGitHubConfig();
    if (!$config) {
        return false;
    }

    $endpoint = '/repos/' . urlencode($owner) . '/' . urlencode($repo) . '/zipball';
    if ($ref !== null && $ref !== '') {
        $endpoint .= '/' . rawurlencode($ref);
    }
    $url = 'https://api.github.com' . $endpoint;
    $headers = [
        'Authorization: Bearer ' . $config['token'],
        'Accept: application/vnd.github+json',
        'X-GitHub-Api-Version: 2022-11-28',
        'User-Agent: LSApp/1.0',
    ];

    // Test hook returns the bytes in-process; write them to the file so callers
    // are identical in tests and production.
    if ($hookInstalled) {
        $result = ($GLOBALS['__github_http_hook'])('GET', $url, $headers, null);
        $status = (int)($result['status'] ?? 0);
        $body = $result['body'] ?? false;
        $curlErr = (int)($result['curl_errno'] ?? 0);
        if ($curlErr !== 0 || !is_string($body) || $status < 200 || $status >= 300) {
            app_log('error', "GitHub zipball download failed for $owner/$repo", ['status' => $status]);
            return false;
        }
        return file_put_contents($destPath, $body) !== false;
    }

    $fh = @fopen($destPath, 'wb');
    if ($fh === false) {
        app_log('error', "GitHub zipball download: cannot open $destPath for writing");
        return false;
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_FILE => $fh,            // stream response straight to disk
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_FOLLOWLOCATION => true, // GitHub 302s to codeload
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_TIMEOUT => 600,         // large repos over a slow link
    ]);
    $ok = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_errno($ch);
    curl_close($ch);
    fclose($fh);

    if ($ok === false || $curlErr !== 0 || $status < 200 || $status >= 300) {
        app_log('error', "GitHub zipball stream download failed for $owner/$repo", ['status' => $status, 'curl_errno' => $curlErr]);
        @unlink($destPath);
        return false;
    }
    return true;
}

/**
 * Make an authenticated POST or PATCH request to the GitHub REST API.
 *
 * @param string $endpoint e.g. '/repos/owner/repo/issues'
 * @param array  $data     Request body (will be JSON-encoded)
 * @param string $method   HTTP method ('POST' or 'PATCH')
 * @return array|null Decoded JSON response or null on failure
 */
function githubApiWrite(string $endpoint, array $data, string $method = 'POST'): ?array
{
    $result = githubApiRequestRaw($method, $endpoint, $data);
    if ($result['status'] < 200 || $result['status'] >= 300 || $result['body'] === null) {
        app_log('error', "GitHub API $method $endpoint failed", ['status' => $result['status']]);
        return null;
    }
    return $result['body'];
}

/**
 * Create a GitHub issue on a repository.
 *
 * @param string $owner  Repository owner
 * @param string $repo   Repository name
 * @param string $title  Issue title
 * @param string $body   Issue body (Markdown)
 * @param array  $labels Optional labels
 * @return array|null ['number' => int, 'html_url' => string] or null
 */
function createGitHubIssue(string $owner, string $repo, string $title, string $body, array $labels = []): ?array
{
    $payload = ['title' => $title, 'body' => $body];
    if ($labels) {
        $payload['labels'] = $labels;
    }

    $result = githubApiWrite('/repos/' . urlencode($owner) . '/' . urlencode($repo) . '/issues', $payload);
    if (!$result || !isset($result['number'])) {
        return null;
    }

    return [
        'number' => $result['number'],
        'html_url' => $result['html_url'],
    ];
}

/**
 * Close a GitHub issue.
 *
 * @param string $owner       Repository owner
 * @param string $repo        Repository name
 * @param int    $issueNumber Issue number
 * @return bool True on success
 */
function closeGitHubIssue(string $owner, string $repo, int $issueNumber): bool
{
    $result = githubApiWrite(
        '/repos/' . urlencode($owner) . '/' . urlencode($repo) . '/issues/' . $issueNumber,
        ['state' => 'closed'],
        'PATCH'
    );
    return $result !== null && ($result['state'] ?? '') === 'closed';
}

/**
 * Get the contents of a directory in a GitHub repository (cached, 1 hour TTL).
 *
 * @param string $owner Repository owner
 * @param string $repo  Repository name
 * @param string $path  Directory path (e.g. 'docs')
 * @return array|null Array of file entries or null on failure
 */
function getCachedRepoContents(string $owner, string $repo, string $path): ?array
{
    $cacheDir = STORAGE_DIR . 'cache' . DIRECTORY_SEPARATOR . 'github' . DIRECTORY_SEPARATOR;
    $cacheFile = $cacheDir . preg_replace('/[^a-zA-Z0-9._-]/', '_', "$owner-$repo-contents-$path") . '.json';

    if (file_exists($cacheFile) && (time() - filemtime($cacheFile)) < 3600) {
        $cached = json_decode(file_get_contents($cacheFile), true);
        if ($cached !== null) {
            return $cached;
        }
    }

    $data = githubApiRequest('/repos/' . urlencode($owner) . '/' . urlencode($repo) . '/contents/' . $path);
    if (!$data || !is_array($data)) {
        return null;
    }

    if (!is_dir($cacheDir)) {
        mkdir($cacheDir, 0755, true);
    }
    file_put_contents($cacheFile, json_encode($data));

    return $data;
}

/**
 * Get a single file's raw content from a GitHub repository (cached, 1 hour TTL).
 *
 * @param string $owner Repository owner
 * @param string $repo  Repository name
 * @param string $path  File path (e.g. 'docs/README.md')
 * @return string|null File content or null on failure
 */
function getCachedRepoFile(string $owner, string $repo, string $path): ?string
{
    $cacheDir = STORAGE_DIR . 'cache' . DIRECTORY_SEPARATOR . 'github' . DIRECTORY_SEPARATOR;
    $cacheFile = $cacheDir . preg_replace('/[^a-zA-Z0-9._-]/', '_', "$owner-$repo-file-$path") . '.txt';

    if (file_exists($cacheFile) && (time() - filemtime($cacheFile)) < 3600) {
        return file_get_contents($cacheFile);
    }

    $data = githubApiRequest('/repos/' . urlencode($owner) . '/' . urlencode($repo) . '/contents/' . $path);
    if (!$data || !isset($data['content'])) {
        return null;
    }

    $content = base64_decode($data['content']);
    if ($content === false) {
        return null;
    }

    if (!is_dir($cacheDir)) {
        mkdir($cacheDir, 0755, true);
    }
    file_put_contents($cacheFile, $content);

    return $content;
}

/**
 * Fetch GitHub activity stats for a user from the API and write them to the database.
 * Uses the search API for commits, PRs, and issues scoped to the configured org.
 *
 * @param PDO    $db     Database connection
 * @param string $idir   Person's IDIR (for the database update)
 * @param string $handle GitHub username
 * @return array|null Stats array or null if API not configured
 */
function syncGitHubUserStats(PDO $db, string $idir, string $handle): ?array
{
    $config = getGitHubConfig();
    if (!$config) {
        return null;
    }

    $org = $config['org'];

    // Commits in org (all time — search API has no time limit)
    $commits = githubApiRequest('/search/commits?q=' . urlencode("author:$handle org:$org") . '&per_page=1');
    $commitCount = $commits['total_count'] ?? 0;

    // PRs in org
    $prs = githubApiRequest('/search/issues?q=' . urlencode("author:$handle org:$org type:pr") . '&per_page=1');
    $prCount = $prs['total_count'] ?? 0;

    // Issues in org
    $issues = githubApiRequest('/search/issues?q=' . urlencode("author:$handle org:$org type:issue") . '&per_page=1');
    $issueCount = $issues['total_count'] ?? 0;

    $now = date('Y-m-d H:i:s');

    // Write to database
    $stmt = $db->prepare("
        UPDATE people SET github_commits = ?, github_prs = ?, github_issues = ?, github_last_synced = ?
        WHERE idir = ?
    ");
    $stmt->execute([$commitCount, $prCount, $issueCount, $now, $idir]);

    return [
        'commits' => $commitCount,
        'pull_requests' => $prCount,
        'issues' => $issueCount,
        'synced_at' => $now,
    ];
}

/**
 * Test the GitHub API connection by fetching org info.
 *
 * @return array ['success' => bool, 'message' => string]
 */
function testGitHubConnection(): array
{
    $config = getGitHubConfig();
    if (!$config) {
        return ['success' => false, 'message' => 'GitHub API not configured (missing token).'];
    }

    $data = githubApiRequest('/orgs/' . urlencode($config['org']));
    if (!$data) {
        // Try as user instead of org
        $data = githubApiRequest('/user');
        if (!$data) {
            return ['success' => false, 'message' => 'Could not connect to GitHub API. Check your token.'];
        }
        return [
            'success' => true,
            'message' => 'Connected as user: ' . ($data['login'] ?? 'unknown')
                . '. Org "' . $config['org'] . '" not accessible — check org name or token permissions.',
        ];
    }

    return [
        'success' => true,
        'message' => 'Connected to org: ' . ($data['login'] ?? $config['org'])
            . ' (' . ($data['description'] ?? 'no description') . ')'
            . '. Public repos: ' . ($data['public_repos'] ?? 0),
    ];
}

/* ------------------------------------------------------------------ */
/* Documentation mini-CMS write primitives (Phase 1)                   */
/*                                                                     */
/* All four return a structured envelope:                              */
/*   ['ok' => true,  'data' => [...]]                                  */
/*   ['ok' => false, 'error' => string, 'http_status' => ?int,         */
/*    'message' => string, 'github_response' => ?array]                */
/* ------------------------------------------------------------------ */

/**
 * Map an HTTP status to one of our error tags.
 */
function githubMapErrorTag(int $status, bool $transportError): string
{
    if ($status === 0 && $transportError) {
        return 'network';
    }
    if ($status === 404) {
        return 'not_found';
    }
    if ($status === 403) {
        return 'forbidden';
    }
    if ($status === 409) {
        return 'conflict';
    }
    if ($status === 422) {
        return 'validation';
    }
    if ($status >= 400 && $status < 500) {
        return 'client_error';
    }
    if ($status >= 500) {
        return 'server_error';
    }
    return 'unknown';
}

/**
 * Build a failure envelope from a raw HTTP result.
 */
function githubFailureEnvelope(array $raw, string $contextMessage): array
{
    $isTransport = !empty($raw['transport_error']);
    $status = (int)($raw['status'] ?? 0);
    if (!empty($raw['not_configured'])) {
        return [
            'ok' => false,
            'error' => 'not_configured',
            'http_status' => null,
            'message' => 'GitHub API not configured (missing token).',
            'github_response' => null,
        ];
    }
    $body = $raw['body'] ?? null;
    $message = $contextMessage;
    if (is_array($body) && isset($body['message'])) {
        $message .= ': ' . $body['message'];
    }
    return [
        'ok' => false,
        'error' => githubMapErrorTag($status, $isTransport),
        'http_status' => $status ?: null,
        'message' => $message,
        'github_response' => $body,
    ];
}

/**
 * Fetch the latest content + SHA of a file straight from GitHub, bypassing
 * the local file cache used by `getCachedRepoFile`.
 *
 * @return array Success: ['ok'=>true,'data'=>['content'=>string,'sha'=>string,'size'=>int,'html_url'=>string]]
 *               Failure: structured error envelope
 */
function githubGetFileFresh(string $owner, string $repo, string $path, string $branch = 'main'): array
{
    if ($owner === '' || $repo === '' || $path === '') {
        return [
            'ok' => false,
            'error' => 'invalid_argument',
            'http_status' => null,
            'message' => 'Owner, repo, and path are all required.',
            'github_response' => null,
        ];
    }

    $endpoint = '/repos/' . urlencode($owner) . '/' . urlencode($repo)
        . '/contents/' . githubEncodeContentPath($path)
        . '?ref=' . urlencode($branch);

    $raw = githubApiRequestRaw('GET', $endpoint, null);

    if ($raw['status'] !== 200 || !is_array($raw['body'])) {
        return githubFailureEnvelope($raw, 'GET ' . $path . ' failed');
    }

    $body = $raw['body'];
    if (!isset($body['content'], $body['sha'])) {
        return [
            'ok' => false,
            'error' => 'unexpected_response',
            'http_status' => 200,
            'message' => 'GitHub response missing content or sha.',
            'github_response' => $body,
        ];
    }

    $decoded = base64_decode(str_replace("\n", '', $body['content']), true);
    if ($decoded === false) {
        return [
            'ok' => false,
            'error' => 'unexpected_response',
            'http_status' => 200,
            'message' => 'Could not base64-decode file content.',
            'github_response' => $body,
        ];
    }

    return [
        'ok' => true,
        'data' => [
            'content' => $decoded,
            'sha' => (string)$body['sha'],
            'size' => (int)($body['size'] ?? strlen($decoded)),
            'html_url' => (string)($body['html_url'] ?? ''),
        ],
    ];
}

/**
 * Attach a commit author to a Contents-API request body when the identity is
 * complete (GitHub 422s on a partial author object). The committer is left to
 * default to the token identity — like web-flow commits, the author is the
 * human and the committer is the machinery.
 *
 * @param array<string, mixed>                    $body
 * @param array{name?: string, email?: string}|null $author
 * @return array<string, mixed>
 */
function githubApplyCommitAuthor(array $body, ?array $author): array
{
    if (
        is_array($author)
        && trim((string)($author['name'] ?? '')) !== ''
        && trim((string)($author['email'] ?? '')) !== ''
    ) {
        $body['author'] = [
            'name' => (string)$author['name'],
            'email' => (string)$author['email'],
        ];
    }
    return $body;
}

/**
 * Create or update a file in a GitHub repository.
 *
 * @param string|null $sha Existing file SHA when updating; null when creating.
 * @param array{name: string, email: string}|null $author Commit author to
 *        credit (see githubResolveCommitAuthor); null = token identity.
 */
function githubWriteFile(
    string $owner,
    string $repo,
    string $path,
    string $content,
    string $commitMessage,
    ?string $sha,
    string $branch = 'main',
    ?array $author = null
): array {
    if ($owner === '' || $repo === '' || $path === '' || $commitMessage === '') {
        return [
            'ok' => false,
            'error' => 'invalid_argument',
            'http_status' => null,
            'message' => 'Owner, repo, path, and commit message are all required.',
            'github_response' => null,
        ];
    }

    $endpoint = '/repos/' . urlencode($owner) . '/' . urlencode($repo)
        . '/contents/' . githubEncodeContentPath($path);

    $body = githubApplyCommitAuthor([
        'message' => $commitMessage,
        'content' => base64_encode($content),
        'branch' => $branch,
    ], $author);
    if ($sha !== null && $sha !== '') {
        $body['sha'] = $sha;
    }

    $raw = githubApiRequestRaw('PUT', $endpoint, $body);

    if ($raw['status'] === 200 || $raw['status'] === 201) {
        $resp = is_array($raw['body']) ? $raw['body'] : [];
        return [
            'ok' => true,
            'data' => [
                'sha' => (string)($resp['content']['sha'] ?? ''),
                'commit_sha' => (string)($resp['commit']['sha'] ?? ''),
                'html_url' => (string)($resp['content']['html_url'] ?? ''),
                'commit_html_url' => (string)($resp['commit']['html_url'] ?? ''),
            ],
        ];
    }

    return githubFailureEnvelope($raw, 'PUT ' . $path . ' failed');
}

/**
 * Delete a file from a GitHub repository. SHA is required.
 *
 * @param array{name: string, email: string}|null $author Commit author to
 *        credit; null = token identity.
 */
function githubDeleteFile(
    string $owner,
    string $repo,
    string $path,
    string $commitMessage,
    string $sha,
    string $branch = 'main',
    ?array $author = null
): array {
    if ($owner === '' || $repo === '' || $path === '' || $commitMessage === '' || $sha === '') {
        return [
            'ok' => false,
            'error' => 'invalid_argument',
            'http_status' => null,
            'message' => 'Owner, repo, path, commit message, and sha are all required.',
            'github_response' => null,
        ];
    }

    $endpoint = '/repos/' . urlencode($owner) . '/' . urlencode($repo)
        . '/contents/' . githubEncodeContentPath($path);

    $body = githubApplyCommitAuthor([
        'message' => $commitMessage,
        'sha' => $sha,
        'branch' => $branch,
    ], $author);

    $raw = githubApiRequestRaw('DELETE', $endpoint, $body);

    if ($raw['status'] === 200) {
        $resp = is_array($raw['body']) ? $raw['body'] : [];
        return [
            'ok' => true,
            'data' => [
                'commit_sha' => (string)($resp['commit']['sha'] ?? ''),
                'commit_html_url' => (string)($resp['commit']['html_url'] ?? ''),
            ],
        ];
    }

    return githubFailureEnvelope($raw, 'DELETE ' . $path . ' failed');
}

/**
 * Rename a file by creating the new path then deleting the old. If the delete
 * fails after the new file is created, returns ['error' => 'partial_rename']
 * with both SHAs so the caller can decide whether to retry or revert.
 *
 * @param array{name: string, email: string}|null $author Commit author for
 *        both commits; null = token identity.
 */
function githubRenameFile(
    string $owner,
    string $repo,
    string $oldPath,
    string $newPath,
    string $commitMessage,
    string $oldSha,
    string $branch = 'main',
    ?array $author = null
): array {
    if ($oldPath === $newPath) {
        return [
            'ok' => false,
            'error' => 'invalid_argument',
            'http_status' => null,
            'message' => 'Old and new paths are identical.',
            'github_response' => null,
        ];
    }

    $fetched = githubGetFileFresh($owner, $repo, $oldPath, $branch);
    if (!$fetched['ok']) {
        return $fetched;
    }
    $content = $fetched['data']['content'];

    $created = githubWriteFile($owner, $repo, $newPath, $content, $commitMessage, null, $branch, $author);
    if (!$created['ok']) {
        return $created;
    }

    $deleted = githubDeleteFile($owner, $repo, $oldPath, $commitMessage, $oldSha, $branch, $author);
    if (!$deleted['ok']) {
        return [
            'ok' => false,
            'error' => 'partial_rename',
            'http_status' => $deleted['http_status'] ?? null,
            'message' => 'New file was created but old file could not be deleted: ' . ($deleted['message'] ?? ''),
            'github_response' => $deleted['github_response'] ?? null,
            'new_sha' => $created['data']['sha'] ?? '',
            'old_sha' => $oldSha,
        ];
    }

    return $created;
}

/**
 * URL-encode each path segment for the Contents API while keeping slashes.
 */
function githubEncodeContentPath(string $path): string
{
    $parts = explode('/', $path);
    return implode('/', array_map('rawurlencode', $parts));
}

/* ------------------------------------------------------------------ */
/* Commit attribution                                                  */
/*                                                                     */
/* GitHub attributes issues/comments to the token identity — that      */
/* cannot be overridden. Commits CAN carry an arbitrary author, and    */
/* GitHub links the avatar/profile when the author email belongs to a  */
/* GitHub account. These helpers resolve a person into that author     */
/* identity via their people.github_handle.                            */
/* ------------------------------------------------------------------ */

/**
 * Normalize a stored GitHub handle: trim, strip a leading '@', and reject
 * anything that isn't a plausible GitHub username (alphanumerics and
 * hyphens, max 39 chars). Returns '' when unusable.
 */
function githubNormalizeHandle(string $handle): string
{
    $handle = ltrim(trim($handle), '@');
    return preg_match('/^[A-Za-z0-9][A-Za-z0-9-]{0,38}$/', $handle) === 1 ? $handle : '';
}

/**
 * Build the GitHub noreply email for a handle. The modern id+login form
 * links the commit to the account for every account age; without the id the
 * legacy login-only form is used (links only for pre-2017 accounts, renders
 * the author name harmlessly otherwise).
 */
function githubNoreplyEmail(string $handle, ?int $userId = null): string
{
    $handle = ltrim(trim($handle), '@');
    if ($userId !== null && $userId > 0) {
        return $userId . '+' . $handle . '@users.noreply.github.com';
    }
    return $handle . '@users.noreply.github.com';
}

/**
 * Look up a GitHub account's numeric id by login, memoized per process (the
 * CLI worker may resolve the same person for several jobs in one run). A
 * failed lookup is also memoized — transient API trouble then costs one
 * commit's linking, not a retry storm.
 */
function githubLookupUserId(string $handle): ?int
{
    static $cache = [];
    $key = strtolower($handle);
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    $user = githubApiRequest('/users/' . rawurlencode($handle));
    $id = is_array($user) && isset($user['id']) ? (int)$user['id'] : null;
    return $cache[$key] = ($id !== null && $id > 0) ? $id : null;
}

/**
 * Resolve a person (by IDIR) into a git author identity for Contents-API
 * `author` objects and `git commit --author`.
 *
 * Email tiers: github_handle + resolvable account id → id-linked noreply
 * (avatar/profile linked); handle but no id → legacy login noreply; no
 * usable handle → the generic service noreply (name still credited in the
 * log). Returns null when no people row matches — callers then omit the
 * author and GitHub falls back to the token identity, i.e. today's
 * behaviour.
 *
 * The display-name rule mirrors displayName() in auth.php, which cannot be
 * required from here (it drags in the web session stack and collides with
 * the sub-apps' own auth includes).
 *
 * @param callable|null $idLookup fn(string $handle): ?int — test seam;
 *                                defaults to githubLookupUserId().
 * @return array{name: string, email: string}|null
 */
function githubResolveCommitAuthor(PDO $db, string $idir, ?callable $idLookup = null): ?array
{
    $idir = trim($idir);
    if (stripos($idir, 'IDIR\\') === 0) {
        $idir = substr($idir, 5);
    }
    if ($idir === '') {
        return null;
    }

    $stmt = $db->prepare(
        "SELECT idir, name, preferred_name, last_name, github_handle
           FROM people WHERE idir = ? COLLATE NOCASE LIMIT 1"
    );
    $stmt->execute([$idir]);
    $person = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($person === false) {
        return null;
    }

    $preferred = trim((string)($person['preferred_name'] ?? ''));
    $lastName = trim((string)($person['last_name'] ?? ''));
    $fullName = trim((string)($person['name'] ?? ''));
    if ($lastName === '' && $fullName !== '' && str_contains($fullName, ' ')) {
        $parts = explode(' ', $fullName);
        $lastName = (string)array_pop($parts);
    }
    $name = ($preferred !== '' && $lastName !== '') ? $preferred . ' ' . $lastName : $fullName;

    // Git's author line and the API reject/garble angle brackets and newlines.
    $name = trim((string)preg_replace('/\s+/', ' ', str_replace(['<', '>', "\r", "\n"], ' ', $name)));
    if ($name === '') {
        $name = (string)$person['idir'];
    }

    $handle = githubNormalizeHandle((string)($person['github_handle'] ?? ''));
    if ($handle === '') {
        return ['name' => $name, 'email' => GITHUB_COMMIT_FALLBACK_EMAIL];
    }

    $userId = ($idLookup ?? 'githubLookupUserId')($handle);
    return ['name' => $name, 'email' => githubNoreplyEmail($handle, is_int($userId) ? $userId : null)];
}

/* ------------------------------------------------------------------ */
/* Issues + comments primitives (used by page feedback sync)          */
/*                                                                     */
/* All five return the same envelope as the docs CMS helpers:          */
/*   ['ok' => true,  'data' => [...]]                                  */
/*   ['ok' => false, 'error' => string, 'http_status' => ?int,         */
/*    'message' => string, 'github_response' => ?array]                */
/* ------------------------------------------------------------------ */

/**
 * Fetch a single issue by number.
 */
function getGitHubIssue(string $owner, string $repo, int $issueNumber): array
{
    if ($owner === '' || $repo === '' || $issueNumber <= 0) {
        return [
            'ok' => false,
            'error' => 'invalid_argument',
            'http_status' => null,
            'message' => 'Owner, repo, and a positive issue number are required.',
            'github_response' => null,
        ];
    }

    $endpoint = '/repos/' . urlencode($owner) . '/' . urlencode($repo) . '/issues/' . $issueNumber;
    $raw = githubApiRequestRaw('GET', $endpoint, null);

    if ($raw['status'] === 200 && is_array($raw['body'])) {
        return ['ok' => true, 'data' => $raw['body']];
    }

    return githubFailureEnvelope($raw, 'GET issue #' . $issueNumber . ' failed');
}

/**
 * Patch an existing issue (title, body, state, labels, assignees, milestone).
 */
function updateGitHubIssue(string $owner, string $repo, int $issueNumber, array $fields): array
{
    if ($owner === '' || $repo === '' || $issueNumber <= 0 || $fields === []) {
        return [
            'ok' => false,
            'error' => 'invalid_argument',
            'http_status' => null,
            'message' => 'Owner, repo, issue number, and at least one field are required.',
            'github_response' => null,
        ];
    }

    $endpoint = '/repos/' . urlencode($owner) . '/' . urlencode($repo) . '/issues/' . $issueNumber;
    $raw = githubApiRequestRaw('PATCH', $endpoint, $fields);

    if ($raw['status'] >= 200 && $raw['status'] < 300 && is_array($raw['body'])) {
        return ['ok' => true, 'data' => $raw['body']];
    }

    return githubFailureEnvelope($raw, 'PATCH issue #' . $issueNumber . ' failed');
}

/**
 * Create a new comment on an issue.
 */
function createGitHubIssueComment(string $owner, string $repo, int $issueNumber, string $body): array
{
    if ($owner === '' || $repo === '' || $issueNumber <= 0 || trim($body) === '') {
        return [
            'ok' => false,
            'error' => 'invalid_argument',
            'http_status' => null,
            'message' => 'Owner, repo, issue number, and non-empty body are required.',
            'github_response' => null,
        ];
    }

    $endpoint = '/repos/' . urlencode($owner) . '/' . urlencode($repo)
        . '/issues/' . $issueNumber . '/comments';
    $raw = githubApiRequestRaw('POST', $endpoint, ['body' => $body]);

    if (($raw['status'] === 201 || $raw['status'] === 200) && is_array($raw['body'])) {
        return ['ok' => true, 'data' => $raw['body']];
    }

    return githubFailureEnvelope($raw, 'POST comment on issue #' . $issueNumber . ' failed');
}

/**
 * List comments on an issue (newest API page only — pagination is not needed
 * for the page feedback workflow because comment volume per thread is small).
 */
function listGitHubIssueComments(string $owner, string $repo, int $issueNumber): array
{
    if ($owner === '' || $repo === '' || $issueNumber <= 0) {
        return [
            'ok' => false,
            'error' => 'invalid_argument',
            'http_status' => null,
            'message' => 'Owner, repo, and a positive issue number are required.',
            'github_response' => null,
        ];
    }

    $endpoint = '/repos/' . urlencode($owner) . '/' . urlencode($repo)
        . '/issues/' . $issueNumber . '/comments?per_page=100';
    $raw = githubApiRequestRaw('GET', $endpoint, null);

    if ($raw['status'] === 200 && is_array($raw['body'])) {
        return ['ok' => true, 'data' => $raw['body']];
    }

    return githubFailureEnvelope($raw, 'GET comments on issue #' . $issueNumber . ' failed');
}

/**
 * Reopen a previously closed issue. Wrapper around `updateGitHubIssue` that
 * returns a boolean-style envelope for callers that only care about success.
 */
function reopenGitHubIssue(string $owner, string $repo, int $issueNumber): array
{
    $result = updateGitHubIssue($owner, $repo, $issueNumber, ['state' => 'open']);
    if (!$result['ok']) {
        return $result;
    }

    $state = $result['data']['state'] ?? '';
    if ($state !== 'open') {
        return [
            'ok' => false,
            'error' => 'unexpected_response',
            'http_status' => 200,
            'message' => 'Issue did not return to open state after reopen request.',
            'github_response' => $result['data'],
        ];
    }

    return ['ok' => true, 'data' => $result['data']];
}

/* ------------------------------------------------------------------ */
/* Git Data API — create a new repo and push an initial commit.        */
/*                                                                     */
/* Used by the "convert legacy content folder to GitHub repo" feature  */
/* (course_repo_convert_service.php): create an empty repo, then build  */
/* the first commit out of blob -> tree -> commit -> ref. All return    */
/* the same structured envelope as the file-content helpers above.     */
/* ------------------------------------------------------------------ */

/**
 * Create a new repository inside an organization.
 *
 * @return array Success: ['ok'=>true,'data'=>['full_name'=>string,'html_url'=>string,'default_branch'=>string,'owner'=>string]]
 *               Failure: structured error envelope
 */
function githubCreateOrgRepo(
    string $org,
    string $name,
    ?string $description = null,
    bool $private = true,
    bool $autoInit = false
): array {
    if ($org === '' || $name === '') {
        return [
            'ok' => false,
            'error' => 'invalid_argument',
            'http_status' => null,
            'message' => 'Org and repo name are both required.',
            'github_response' => null,
        ];
    }

    $body = [
        'name' => $name,
        'private' => $private,
        'auto_init' => $autoInit,
    ];
    if ($description !== null && $description !== '') {
        $body['description'] = $description;
    }

    $raw = githubApiRequestRaw('POST', '/orgs/' . urlencode($org) . '/repos', $body);
    if ($raw['status'] === 201) {
        $resp = is_array($raw['body']) ? $raw['body'] : [];
        return [
            'ok' => true,
            'data' => [
                'full_name' => (string)($resp['full_name'] ?? ''),
                'html_url' => (string)($resp['html_url'] ?? ''),
                'default_branch' => (string)($resp['default_branch'] ?? 'main'),
                'owner' => (string)($resp['owner']['login'] ?? $org),
            ],
        ];
    }

    return githubFailureEnvelope($raw, 'Create repo ' . $name . ' failed');
}

/**
 * Create a blob (file content) in a repo. Content must be base64-encoded.
 *
 * @return array Success: ['ok'=>true,'data'=>['sha'=>string]]
 */
function githubCreateBlob(string $owner, string $repo, string $contentBase64): array
{
    if ($owner === '' || $repo === '') {
        return [
            'ok' => false,
            'error' => 'invalid_argument',
            'http_status' => null,
            'message' => 'Owner and repo are required.',
            'github_response' => null,
        ];
    }

    $endpoint = '/repos/' . urlencode($owner) . '/' . urlencode($repo) . '/git/blobs';
    $raw = githubApiRequestRaw('POST', $endpoint, [
        'content' => $contentBase64,
        'encoding' => 'base64',
    ]);
    if ($raw['status'] === 201) {
        $resp = is_array($raw['body']) ? $raw['body'] : [];
        return ['ok' => true, 'data' => ['sha' => (string)($resp['sha'] ?? '')]];
    }

    return githubFailureEnvelope($raw, 'Create blob failed');
}

/**
 * Create a tree from a list of entries. Each entry:
 *   ['path'=>string,'mode'=>'100644','type'=>'blob','sha'=>string]
 *
 * @param array<int,array{path:string,mode:string,type:string,sha:string}> $entries
 * @return array Success: ['ok'=>true,'data'=>['sha'=>string]]
 */
function githubCreateTree(string $owner, string $repo, array $entries): array
{
    if ($owner === '' || $repo === '' || $entries === []) {
        return [
            'ok' => false,
            'error' => 'invalid_argument',
            'http_status' => null,
            'message' => 'Owner, repo, and at least one tree entry are required.',
            'github_response' => null,
        ];
    }

    $endpoint = '/repos/' . urlencode($owner) . '/' . urlencode($repo) . '/git/trees';
    $raw = githubApiRequestRaw('POST', $endpoint, ['tree' => array_values($entries)]);
    if ($raw['status'] === 201) {
        $resp = is_array($raw['body']) ? $raw['body'] : [];
        return ['ok' => true, 'data' => ['sha' => (string)($resp['sha'] ?? '')]];
    }

    return githubFailureEnvelope($raw, 'Create tree failed');
}

/**
 * Create a commit pointing at a tree. Parents may be empty for a root commit.
 *
 * @param array<int,string> $parents
 * @return array Success: ['ok'=>true,'data'=>['sha'=>string]]
 */
function githubCreateCommit(string $owner, string $repo, string $message, string $treeSha, array $parents = []): array
{
    if ($owner === '' || $repo === '' || $message === '' || $treeSha === '') {
        return [
            'ok' => false,
            'error' => 'invalid_argument',
            'http_status' => null,
            'message' => 'Owner, repo, message, and tree are required.',
            'github_response' => null,
        ];
    }

    $endpoint = '/repos/' . urlencode($owner) . '/' . urlencode($repo) . '/git/commits';
    $raw = githubApiRequestRaw('POST', $endpoint, [
        'message' => $message,
        'tree' => $treeSha,
        'parents' => array_values($parents),
    ]);
    if ($raw['status'] === 201) {
        $resp = is_array($raw['body']) ? $raw['body'] : [];
        return ['ok' => true, 'data' => ['sha' => (string)($resp['sha'] ?? '')]];
    }

    return githubFailureEnvelope($raw, 'Create commit failed');
}

/**
 * Create a git ref (e.g. 'refs/heads/main') pointing at a commit SHA.
 *
 * @return array Success: ['ok'=>true,'data'=>['ref'=>string]]
 */
function githubCreateRef(string $owner, string $repo, string $ref, string $sha): array
{
    if ($owner === '' || $repo === '' || $ref === '' || $sha === '') {
        return [
            'ok' => false,
            'error' => 'invalid_argument',
            'http_status' => null,
            'message' => 'Owner, repo, ref, and sha are required.',
            'github_response' => null,
        ];
    }

    $endpoint = '/repos/' . urlencode($owner) . '/' . urlencode($repo) . '/git/refs';
    $raw = githubApiRequestRaw('POST', $endpoint, ['ref' => $ref, 'sha' => $sha]);
    if ($raw['status'] === 201) {
        $resp = is_array($raw['body']) ? $raw['body'] : [];
        return ['ok' => true, 'data' => ['ref' => (string)($resp['ref'] ?? $ref)]];
    }

    return githubFailureEnvelope($raw, 'Create ref failed');
}

/**
 * Move an existing git ref to a commit SHA. `$ref` is the full ref
 * (e.g. 'refs/heads/main'); the leading 'refs/' is stripped for the endpoint.
 * `$force` allows a non-fast-forward update (e.g. pointing the default branch
 * at a fresh root commit).
 *
 * @return array Success: ['ok'=>true,'data'=>['ref'=>string]]
 */
function githubUpdateRef(string $owner, string $repo, string $ref, string $sha, bool $force = false): array
{
    if ($owner === '' || $repo === '' || $ref === '' || $sha === '') {
        return [
            'ok' => false,
            'error' => 'invalid_argument',
            'http_status' => null,
            'message' => 'Owner, repo, ref, and sha are required.',
            'github_response' => null,
        ];
    }

    $refPath = preg_replace('#^refs/#', '', $ref);
    $endpoint = '/repos/' . urlencode($owner) . '/' . urlencode($repo) . '/git/refs/' . $refPath;
    $raw = githubApiRequestRaw('PATCH', $endpoint, ['sha' => $sha, 'force' => $force]);
    if ($raw['status'] === 200 || $raw['status'] === 201) {
        $resp = is_array($raw['body']) ? $raw['body'] : [];
        return ['ok' => true, 'data' => ['ref' => (string)($resp['ref'] ?? $ref)]];
    }

    return githubFailureEnvelope($raw, 'Update ref failed');
}

/**
 * Whether a repo already exists in the org. A transport error returns false
 * (callers should treat creation as best-effort and surface the API error).
 */
function githubRepoExists(string $owner, string $repo): bool
{
    if ($owner === '' || $repo === '') {
        return false;
    }
    $raw = githubApiRequestRaw('GET', '/repos/' . urlencode($owner) . '/' . urlencode($repo));
    return (int)($raw['status'] ?? 0) === 200;
}
