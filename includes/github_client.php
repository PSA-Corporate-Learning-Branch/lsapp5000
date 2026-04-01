<?php

/**
 * GitHub API Client
 *
 * Queries the GitHub REST API for repository stats and org info.
 * Credentials are stored encrypted in app_settings via the Settings page.
 */

require_once __DIR__ . '/app_settings.php';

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
 * Make an authenticated GET request to the GitHub REST API.
 *
 * @param string $endpoint e.g. '/repos/owner/repo' or '/orgs/orgname'
 * @return array|null Decoded JSON or null on failure
 */
function githubApiRequest(string $endpoint): ?array
{
    $config = getGitHubConfig();
    if (!$config) {
        return null;
    }

    $url = 'https://api.github.com' . $endpoint;

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $config['token'],
            'Accept: application/vnd.github+json',
            'X-GitHub-Api-Version: 2022-11-28',
            'User-Agent: LSApp/1.0',
        ],
        CURLOPT_TIMEOUT => 10,
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode !== 200 || !$response) {
        return null;
    }

    return json_decode($response, true);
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
 * Make an authenticated POST or PATCH request to the GitHub REST API.
 *
 * @param string $endpoint e.g. '/repos/owner/repo/issues'
 * @param array  $data     Request body (will be JSON-encoded)
 * @param string $method   HTTP method ('POST' or 'PATCH')
 * @return array|null Decoded JSON response or null on failure
 */
function githubApiWrite(string $endpoint, array $data, string $method = 'POST'): ?array
{
    $config = getGitHubConfig();
    if (!$config) {
        return null;
    }

    $url = 'https://api.github.com' . $endpoint;
    $jsonBody = json_encode($data);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_POSTFIELDS => $jsonBody,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $config['token'],
            'Accept: application/vnd.github+json',
            'X-GitHub-Api-Version: 2022-11-28',
            'Content-Type: application/json',
            'User-Agent: LSApp/1.0',
        ],
        CURLOPT_TIMEOUT => 15,
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode < 200 || $httpCode >= 300 || !$response) {
        error_log("GitHub API $method $endpoint returned HTTP $httpCode: " . ($response ?: '(empty)'));
        return null;
    }

    return json_decode($response, true);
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
        WHERE IDIR = ?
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
