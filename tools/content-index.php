<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

set_time_limit(0);
ini_set('memory_limit', '-1');

/**
 * Content Index (thin dispatcher)
 *
 * Reads the text files the content scanner has inventoried and stores their
 * content (FTS-searchable) and outbound links (with byte offsets) in the
 * content inventory database. Budgeted and resumable by construction: each
 * invocation processes worklist files for up to --max-seconds, then exits
 * cleanly; the scheduled task re-invokes until the worklist drains. All logic
 * lives in includes/content_index_service.php. See issue #307.
 *
 * Indexing a source is gated on that source having at least one COMPLETED
 * scan run — the indexer trusts the scanner's inventory, never the disk.
 *
 * Usage:
 *   php tools/content-index.php                          # Budgeted pass over every configured source
 *   php tools/content-index.php --source=learning        # One source only
 *   php tools/content-index.php --full                   # Reindex everything, ignoring the mtime cursor
 *   php tools/content-index.php --loop                   # Keep going until the worklist drains (manual)
 *   php tools/content-index.php --max-seconds=40         # Soft per-invocation time budget (default 40)
 *   php tools/content-index.php --batch=100              # Worklist chunk size (default 100)
 *   php tools/content-index.php --max-size=10485760      # Per-file size cap in bytes (default 10 MB)
 *   php tools/content-index.php --extensions=.html,.css  # Override the candidate extension set
 *   php tools/content-index.php --js-mode=links_only     # links_only (default) | full | skip
 *   php tools/content-index.php --dry-run                # Report what is due without writing
 *   php tools/content-index.php --probe                  # Phase-0 preflight: one content READ per source root
 *   php tools/content-index.php --verify-fts             # FTS integrity-check (+rebuild if needed) and exit
 *
 * Scheduled via the unified task scheduler every 10 minutes (Windows).
 */

$options = getopt('', [
    'full', 'loop', 'dry-run', 'probe', 'verify-fts',
    'source:', 'batch:', 'max-seconds:', 'max-size:', 'extensions:', 'js-mode:',
]);

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/content_inventory_db.php';
require_once __DIR__ . '/../includes/content_index_service.php';

$contentDb = getContentInventoryDb();

// ----- --verify-fts: maintenance mode, no indexing -----
if (isset($options['verify-fts'])) {
    contentIndexEnsureSchema($contentDb);
    $verify = contentIndexVerifyFts($contentDb, true);
    echo 'FTS integrity: ' . ($verify['ok'] ? 'OK' : 'FAILED')
        . ($verify['rebuilt'] ? ' (index rebuilt)' : '')
        . ($verify['error'] !== null ? " — {$verify['error']}" : '') . "\n";
    exit($verify['ok'] ? 0 : 1);
}

// ----- Resolve which sources to work on -----
$requested = $options['source'] ?? 'all';
$sourceKeys = $requested === 'all' ? getContentInventorySourceKeys() : [$requested];

$sourcesRegistry = [];
foreach (getContentInventorySourceKeys() as $key) {
    $cfg = getContentInventorySource($key);
    if (($cfg['scan_root'] ?? '') !== '' && ($cfg['base_url'] ?? '') !== '') {
        $sourcesRegistry[$key] = ['scan_root' => $cfg['scan_root'], 'base_url' => $cfg['base_url']];
    }
}

$timestamp = date('Y-m-d H:i:s');
echo "=== Content Index — $timestamp ===\n";

$exitCode = 0;
$maxSeconds = isset($options['max-seconds']) ? max(1, (int)$options['max-seconds']) : 40;
$overallDeadline = microtime(true) + $maxSeconds;

foreach ($sourceKeys as $source) {
    $sourceConfig = getContentInventorySource($source);
    if ($sourceConfig === null) {
        echo "ERROR: Unknown source '$source'. Valid sources: " . implode(', ', getContentInventorySourceKeys()) . "\n";
        $exitCode = 1;
        continue;
    }
    if (($sourceConfig['scan_root'] ?? '') === '') {
        // Unconfigured in this environment (e.g. dev) — skip quietly unless
        // the source was requested explicitly.
        if ($requested !== 'all') {
            echo "ERROR: No scan root configured for source '$source' (set it in config.local.php).\n";
            $exitCode = 1;
        }
        continue;
    }

    $indexConfig = [
        'source'      => $source,
        'scan_root'   => $sourceConfig['scan_root'],
        'base_url'    => $sourceConfig['base_url'],
        'sources'     => $sourcesRegistry,
        'full'        => isset($options['full']),
        'dry_run'     => isset($options['dry-run']),
        'batch'       => isset($options['batch']) ? (int)$options['batch'] : 100,
        'max_size'    => isset($options['max-size']) ? (int)$options['max-size'] : CONTENT_INDEX_DEFAULT_MAX_SIZE,
        'js_mode'     => $options['js-mode'] ?? 'links_only',
        'logger'      => static function (string $line): void {
            echo $line;
        },
    ];
    if (isset($options['extensions'])) {
        $indexConfig['extensions'] = array_filter(array_map('trim', explode(',', (string)$options['extensions'])));
    }

    // ----- --probe: Phase-0 preflight, one content read per source -----
    if (isset($options['probe'])) {
        $probe = contentIndexProbe($contentDb, contentIndexNormalizeConfig($indexConfig));
        if ($probe['ok']) {
            echo sprintf("PROBE %s: OK — read %s bytes in %.1f ms (%s)\n", $source, number_format($probe['bytes']), $probe['ms'], $probe['path']);
        } else {
            echo sprintf("PROBE %s: FAILED — %s%s\n", $source, $probe['error'], $probe['path'] !== null ? " ({$probe['path']})" : '');
            $exitCode = 1;
        }
        continue;
    }

    // Share the invocation budget across sources so the scheduled task stays
    // within one predictable window regardless of how many sources exist.
    $remainingBudget = (int)floor($overallDeadline - microtime(true));
    if ($remainingBudget < 1) {
        echo "$source: budget exhausted this invocation; next run continues.\n";
        break;
    }
    $indexConfig['max_seconds'] = $remainingBudget;

    // A full reindex tracks progress as "indexed at/after the run cursor";
    // pin the cursor across --loop iterations so every file is reindexed
    // exactly once (a fresh cursor each pass would restart the sweep).
    if (isset($options['full'])) {
        $indexConfig['now'] = new DateTimeImmutable('now');
    }

    $guard = 0;
    do {
        $result = contentIndexRunOnce($contentDb, $indexConfig);
        $action = $result['action'] ?? 'unknown';

        if ($action === 'noop' || $action === 'dry_run') {
            echo "$source: " . ($result['message'] ?? $action) . "\n";
            break;
        }

        $stats = $result['stats'] ?? [];
        echo sprintf(
            "%s (run #%d): indexed=%s updated=%s unchanged=%s skipped=%s errors=%s links=%s remaining=%s\n",
            $source,
            $result['run_id'] ?? 0,
            number_format((int)($stats['indexed'] ?? 0)),
            number_format((int)($stats['updated'] ?? 0)),
            number_format((int)($stats['unchanged'] ?? 0)),
            number_format((int)($stats['skipped'] ?? 0)),
            number_format((int)($stats['errors'] ?? 0)),
            number_format((int)($stats['links'] ?? 0)),
            number_format((int)($result['remaining'] ?? 0))
        );

        // In loop mode keep re-invoking until the worklist drains.
        $keepGoing = isset($options['loop']) && (int)($result['remaining'] ?? 0) > 0 && ++$guard < 10000;
        if ($keepGoing) {
            $indexConfig['max_seconds'] = $maxSeconds;
            $overallDeadline = microtime(true) + $maxSeconds;
        }
    } while ($keepGoing);
}

echo "\nDone.\n";
exit($exitCode);
