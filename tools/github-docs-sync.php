<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * GitHub Documentation Sync
 *
 * Mirrors markdown files from the repository's docs/ directory into the
 * github_docs table for fast, database-backed browsing and full-text search.
 *
 * Uses SHA-based change detection to only fetch files that have changed.
 *
 * Usage:
 *   php tools/github-docs-sync.php
 *   php tools/github-docs-sync.php --dry-run
 *   php tools/github-docs-sync.php --force --delay=2
 *
 * Cron (every 6 hours):
 *   0 * /6 * * * cd /path/to/lsapp5000 && php tools/github-docs-sync.php >> storage/sync/logs/github-docs-sync.log 2>&1
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/github_client.php';

$options = getopt('', ['dry-run', 'delay:', 'force']);
$dryRun = isset($options['dry-run']);
$delaySeconds = isset($options['delay']) ? max(0.3, (float)$options['delay']) : 1.0;
$force = isset($options['force']);

$owner = 'PSA-Corporate-Learning-Branch';
$repo = 'lsapp5000';
$docsRoot = 'docs';

echo "=== GitHub Docs Sync ===\n";
echo 'Started: ' . date('Y-m-d H:i:s') . "\n";
echo "Options: delay={$delaySeconds}s" . ($dryRun ? ', dry-run' : '') . ($force ? ', force' : '') . "\n\n";

// Check GitHub API config
$config = getGitHubConfig();
if (!$config) {
    echo "ERROR: GitHub API not configured. Set up a token in Settings.\n";
    exit(1);
}

// Check database table exists
try {
    $db->query("SELECT 1 FROM github_docs LIMIT 1");
} catch (PDOException $e) {
    echo "ERROR: github_docs table not found. Run: php tools/migrate_github_docs.php\n";
    exit(1);
}

// Load existing docs from DB for SHA comparison
$existingDocs = [];
$stmt = $db->query("SELECT path, sha FROM github_docs");
while ($row = $stmt->fetch()) {
    $existingDocs[$row['path']] = $row['sha'];
}
echo 'Existing docs in DB: ' . count($existingDocs) . "\n";

// Walk the docs/ tree recursively via GitHub API
$foundFiles = [];
$apiCalls = 0;
$apiErrors = 0;

function walkDocsTree(string $owner, string $repo, string $path, array &$foundFiles, float $delay, int &$apiCalls, int &$apiErrors): void
{
    $apiCalls++;
    $items = githubApiRequest('/repos/' . urlencode($owner) . '/' . urlencode($repo) . '/contents/' . $path);

    if ($items === null) {
        echo "  WARNING: Could not list directory: $path\n";
        $apiErrors++;
        return;
    }

    foreach ($items as $item) {
        if ($item['type'] === 'dir') {
            usleep((int)($delay * 1_000_000));
            walkDocsTree($owner, $repo, $item['path'], $foundFiles, $delay, $apiCalls, $apiErrors);
        } elseif ($item['type'] === 'file' && str_ends_with($item['name'], '.md')) {
            $foundFiles[] = [
                'path' => $item['path'],
                'name' => $item['name'],
                'sha' => $item['sha'] ?? '',
                'size' => $item['size'] ?? 0,
                'directory' => dirname($item['path']),
            ];
        }
    }
}

echo "Walking $docsRoot/ tree...\n";
walkDocsTree($owner, $repo, $docsRoot, $foundFiles, $delaySeconds, $apiCalls, $apiErrors);
echo 'Found ' . count($foundFiles) . " markdown files in $apiCalls API calls.\n\n";

if (empty($foundFiles) && $apiErrors > 0) {
    echo "ERROR: No files found and API errors occurred. Aborting to avoid deleting all docs.\n";
    exit(1);
}

// Process each file
$stats = ['new' => 0, 'updated' => 0, 'unchanged' => 0, 'errors' => 0];
$foundPaths = [];

$upsertStmt = $dryRun ? null : $db->prepare("
    INSERT INTO github_docs (path, name, directory, title, content, sha, size, synced_at)
    VALUES (:path, :name, :directory, :title, :content, :sha, :size, datetime('now', 'localtime'))
    ON CONFLICT(path) DO UPDATE SET
        name = excluded.name,
        directory = excluded.directory,
        title = excluded.title,
        content = excluded.content,
        sha = excluded.sha,
        size = excluded.size,
        synced_at = datetime('now', 'localtime')
");

foreach ($foundFiles as $i => $file) {
    $foundPaths[] = $file['path'];
    $existingSha = $existingDocs[$file['path']] ?? null;

    // Skip if SHA matches (unless --force)
    if (!$force && $existingSha !== null && $existingSha === $file['sha']) {
        $stats['unchanged']++;
        continue;
    }

    $isNew = ($existingSha === null);
    echo ($isNew ? '  NEW: ' : '  UPD: ') . $file['path'];

    // Fetch file content
    usleep((int)($delaySeconds * 1_000_000));
    $apiCalls++;
    $contentData = githubApiRequest('/repos/' . urlencode($owner) . '/' . urlencode($repo) . '/contents/' . $file['path']);

    if ($contentData === null || !isset($contentData['content'])) {
        echo " — ERROR: could not fetch content\n";
        $stats['errors']++;
        $apiErrors++;
        continue;
    }

    $content = base64_decode($contentData['content']);
    if ($content === false) {
        echo " — ERROR: base64 decode failed\n";
        $stats['errors']++;
        continue;
    }

    $title = extractDocTitle($content, $file['name']);
    echo " — \"$title\"\n";

    if (!$dryRun) {
        $upsertStmt->execute([
            ':path' => $file['path'],
            ':name' => $file['name'],
            ':directory' => $file['directory'],
            ':title' => $title,
            ':content' => $content,
            ':sha' => $file['sha'],
            ':size' => $file['size'],
        ]);
    }

    $isNew ? $stats['new']++ : $stats['updated']++;
}

// Delete orphaned docs (in DB but no longer on GitHub)
$orphaned = array_diff(array_keys($existingDocs), $foundPaths);
if (!empty($orphaned)) {
    echo "\nRemoving " . count($orphaned) . " orphaned doc(s):\n";
    foreach ($orphaned as $orphanPath) {
        echo "  DEL: $orphanPath\n";
        if (!$dryRun) {
            $db->prepare("DELETE FROM github_docs WHERE path = ?")->execute([$orphanPath]);
        }
    }
}

// Rebuild FTS index
if (!$dryRun && ($stats['new'] > 0 || $stats['updated'] > 0 || !empty($orphaned))) {
    echo "\nRebuilding FTS index...\n";
    $db->exec("DELETE FROM github_docs_fts");
    $db->exec("INSERT INTO github_docs_fts(path, title, content) SELECT path, title, content FROM github_docs");
    $ftsCount = $db->query("SELECT COUNT(*) FROM github_docs_fts")->fetchColumn();
    echo "FTS index rebuilt with $ftsCount documents.\n";
} elseif (!$dryRun) {
    echo "\nNo changes — FTS index is up to date.\n";
}

// Summary
echo "\n=== Summary ===\n";
echo "New:       {$stats['new']}\n";
echo "Updated:   {$stats['updated']}\n";
echo "Unchanged: {$stats['unchanged']}\n";
echo "Errors:    {$stats['errors']}\n";
echo 'Deleted:   ' . count($orphaned) . "\n";
echo "API calls: $apiCalls\n";
if ($dryRun) {
    echo "\n(dry-run — no changes written)\n";
}
echo 'Finished: ' . date('Y-m-d H:i:s') . "\n";


/**
 * Extract the document title from markdown content.
 * Uses the first # heading, or derives from the filename.
 */
function extractDocTitle(string $content, string $filename): string
{
    if (preg_match('/^#\s+(.+)$/m', $content, $m)) {
        return trim($m[1]);
    }
    return ucwords(str_replace(['-', '_'], ' ', basename($filename, '.md')));
}
