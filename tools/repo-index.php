<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

set_time_limit(0);
ini_set('memory_limit', '-1');

/**
 * GitHub Repo Index (thin dispatcher)
 *
 * Enumerates the org's repositories and indexes their text content and
 * outbound links into the main database (github_repos, repo_files,
 * repo_links). Budgeted and resumable: each invocation refreshes the
 * inventory when due (daily), then indexes up to --batch repos within
 * --max-seconds; the scheduled task re-invokes until the worklist drains.
 * All logic lives in includes/repo_index_service.php. See issue #307.
 *
 * Usage:
 *   php tools/repo-index.php                       # Budgeted pass (enumerate if due, index due repos)
 *   php tools/repo-index.php --enumerate           # Force a fresh org enumeration first
 *   php tools/repo-index.php --repo=org/name       # Index one repo only (bypasses scope)
 *   php tools/repo-index.php --full                # Reindex everything, ignoring the pushed_at cursor
 *   php tools/repo-index.php --scope=all           # Index every repo, not just course-attached/tagged
 *   php tools/repo-index.php --topic=lsapp-index   # GitHub topic that opts a repo into indexing
 *
 * Content indexing is SCOPED by default: only repos referenced by a course
 * (courses.repository_url) or tagged with the index topic are downloaded.
 * The daily enumeration still inventories every org repo (metadata only).
 *   php tools/repo-index.php --loop                # Keep going until the worklist drains (manual backfill)
 *   php tools/repo-index.php --batch=10            # Repos per invocation (default 10)
 *   php tools/repo-index.php --max-seconds=40      # Soft time budget (default 40)
 *   php tools/repo-index.php --js-mode=links_only  # links_only (default) | full | skip
 *   php tools/repo-index.php --dry-run             # Report what is due without writing
 *
 * Scheduled via the unified task scheduler every 15 minutes.
 */

$options = getopt('', [
    'enumerate', 'full', 'loop', 'dry-run',
    'repo:', 'batch:', 'max-seconds:', 'max-size:', 'extensions:', 'js-mode:',
    'scope:', 'topic:',
]);

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/app_settings.php';
require_once __DIR__ . '/../includes/repo_index_service.php';

if (!getGitHubConfig()) {
    echo "GitHub API is not configured (settings/github.php) — nothing to index.\n";
    exit(0);
}

$maxSeconds = isset($options['max-seconds']) ? max(1, (int)$options['max-seconds']) : 40;
$runConfig = [
    'enumerate'   => isset($options['enumerate']),
    'full'        => isset($options['full']),
    'dry_run'     => isset($options['dry-run']),
    'only_repo'   => isset($options['repo']) ? (string)$options['repo'] : null,
    'batch'       => isset($options['batch']) ? (int)$options['batch'] : 10,
    'max_seconds' => $maxSeconds,
    'js_mode'     => $options['js-mode'] ?? 'links_only',
    'scope'       => $options['scope'] ?? 'course+topic',
    'logger'      => static function (string $line): void {
        echo $line;
    },
];
if (isset($options['topic'])) {
    $runConfig['topic'] = (string)$options['topic'];
}
if (isset($options['max-size'])) {
    $runConfig['max_size'] = (int)$options['max-size'];
}
if (isset($options['extensions'])) {
    $runConfig['extensions'] = array_filter(array_map('trim', explode(',', (string)$options['extensions'])));
}

$timestamp = date('Y-m-d H:i:s');
echo "=== GitHub Repo Index — $timestamp ===\n";

// A full reindex tracks progress as "indexed at/after the run cursor"; pin
// the cursor across --loop iterations so every repo is reindexed exactly once.
if (isset($options['full'])) {
    $runConfig['now'] = new DateTimeImmutable('now');
}

$guard = 0;
$exitCode = 0;
do {
    $result = repoIndexRunOnce($db, $runConfig);
    $action = $result['action'] ?? 'unknown';

    if ($action === 'dry_run') {
        echo ($result['message'] ?? 'dry run') . "\n";
        break;
    }

    $stats = $result['stats'] ?? [];
    echo sprintf(
        "run #%d: enumerated=%s indexed=%s failed=%s files=%s links=%s remaining=%s\n",
        $result['run_id'] ?? 0,
        number_format((int)($stats['enumerated'] ?? 0)),
        number_format((int)($stats['indexed'] ?? 0)),
        number_format((int)($stats['failed'] ?? 0)),
        number_format((int)($stats['files'] ?? 0)),
        number_format((int)($stats['links'] ?? 0)),
        number_format((int)($result['remaining'] ?? 0))
    );

    // Enumeration only needs forcing once per manual session.
    $runConfig['enumerate'] = false;
    $keepGoing = isset($options['loop']) && (int)($result['remaining'] ?? 0) > 0 && ++$guard < 10000;
} while ($keepGoing);

echo "\nDone.\n";
exit($exitCode);
