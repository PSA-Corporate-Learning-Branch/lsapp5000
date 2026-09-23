<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

set_time_limit(0);
ini_set('memory_limit', '-1');

/**
 * Analytics Ingest (thin dispatcher, #424)
 *
 * Tails each configured IIS site's W3C access logs into the analytics
 * database: parse, filter (assets/bots/ignored/status), normalize, attribute
 * to a course, and key visitors. Budgeted and resumable: each invocation reads
 * for up to --max-seconds, commits per batch with its byte cursor, and exits;
 * the scheduled task re-invokes every 5 minutes. All logic lives in
 * includes/analytics_service.php.
 *
 * Usage:
 *   php tools/analytics-ingest.php                       # Budgeted pass over every enabled source
 *   php tools/analytics-ingest.php --source=public       # One source only
 *   php tools/analytics-ingest.php --loop                # Keep going until every file is caught up (backfill)
 *   php tools/analytics-ingest.php --max-seconds=45      # Soft per-invocation budget (default 45)
 *   php tools/analytics-ingest.php --batch=500           # Lines per transaction (default 500)
 *   php tools/analytics-ingest.php --ignore-before=2026-01-01  # Skip files last modified before (default: 400 days ago)
 *   php tools/analytics-ingest.php --no-sync-rules       # Skip the auto attribution-rule refresh
 *   php tools/analytics-ingest.php --status              # Print per-source status and exit
 *
 * Scheduled via the unified task scheduler every 5 minutes. Takes the same
 * per-task lock the scheduler uses, so a hand-run backfill and the scheduled
 * pass can never ingest concurrently — see the lock note below.
 */

$options = getopt('', ['loop', 'status', 'no-sync-rules', 'source:', 'batch:', 'max-seconds:', 'ignore-before:']);

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/analytics_db.php';
require_once __DIR__ . '/../includes/scheduler.php';

// Two ingests running at once double-count silently. The byte cursor is read
// outside the write transaction and written inside it, so both processes start
// from the same offset and both insert; `hits` has no unique constraint, and
// WAL just serializes the writes rather than erroring. The duplicates are
// indistinguishable afterwards and get frozen into rollups.
//
// The scheduler's per-task flock() does not cover this: a hand-run CLI never
// acquires it. The documented first backfill (`--loop`) is exactly the case —
// the scheduled task is seeded enabled at */5 while the operator runs it. So
// take the same lock here, under the same key, and exit quietly if the
// scheduled pass already holds it.
$ingestLock = acquireScheduledTaskLock(STORAGE_DIR . 'scheduler/locks/', 'analytics_ingest');
if ($ingestLock === false) {
    echo "Another analytics ingest is already running (scheduled task or a second CLI run); exiting.\n";
    exit(0);
}

$aDb = getAnalyticsDb();
$sources = analyticsLogSources();

if (isset($options['source'])) {
    $key = (string)$options['source'];
    if (!isset($sources[$key])) {
        fwrite(STDERR, "Unknown source '$key'. Configured: " . implode(', ', array_keys($sources)) . "\n");
        exit(2);
    }
    $sources = [$key => $sources[$key]];
}

if (isset($options['status'])) {
    foreach (analyticsSourceStatus($aDb, $sources) as $key => $s) {
        echo "[$key] {$s['label']} ({$s['host']})\n";
        echo '  log_dir:      ' . ($s['log_dir'] !== '' ? $s['log_dir'] : '(not set — disabled)') . "\n";
        echo '  readable:     ' . ($s['readable'] ? 'yes' : 'NO') . "\n";
        echo '  files:        ' . $s['file_count'] . ($s['newest_file'] ? " (newest {$s['newest_file']}, modified {$s['newest_mtime']} UTC)" : '') . "\n";
        echo '  ingested to:  ' . ($s['last_ingested_ts'] ?? '—') . " UTC\n";
        echo '  hits stored:  ' . number_format($s['hits']) . "\n";
        if ($s['last_run']) {
            $r = $s['last_run'];
            echo "  last run:     {$r['finished_at']} UTC — {$r['lines_read']} lines, {$r['hits_stored']} hits"
                . ($r['error'] ? " — ERROR: {$r['error']}" : '') . "\n";
        }
    }
    exit(0);
}

$enabled = array_filter($sources, fn($s) => $s['log_dir'] !== '');
if ($enabled === []) {
    echo "No log sources enabled (set log_dir in ANALYTICS_LOG_SOURCES via config.local.php). Nothing to do.\n";
    exit(0);
}

try {
    $pepper = analyticsPepper();
} catch (Throwable $e) {
    fwrite(STDERR, 'Cannot start: ' . $e->getMessage() . "\n");
    exit(1);
}

$settings = analyticsLoadSettings();
$config = [
    'sources' => $sources,
    'pepper' => $pepper,
    'options' => analyticsIngestOptionsFromSettings($settings),
    'retention_days' => $settings['retention_days'],
    'max_seconds' => isset($options['max-seconds']) ? (float)$options['max-seconds'] : 45,
    'batch_size' => isset($options['batch']) ? (int)$options['batch'] : 500,
    'sync_rules' => !isset($options['no-sync-rules']),
];
if (isset($options['ignore-before'])) {
    $config['ignore_before'] = (string)$options['ignore-before'];
}
$loop = isset($options['loop']);

$pass = 0;
$exitCode = 0;
do {
    $pass++;
    $res = analyticsIngestRunOnce($aDb, $db, $config);
    foreach ($res['sources'] as $key => $s) {
        if (!empty($s['error'])) {
            $exitCode = 1;
        }
        if ($s['lines_read'] === 0 && $s['files_touched'] === 0 && empty($s['error']) && empty($s['files_skipped_old'])) {
            continue; // quiet no-op
        }
        printf(
            "[%s] %s lines → %s hits (dropped: status %d, method %d, asset %d, bot %d, ignored %d, beacon %d, malformed %d%s) in %d file(s)%s%s\n",
            $key,
            number_format($s['lines_read']),
            number_format($s['hits_stored']),
            $s['dropped_status'],
            $s['dropped_method'],
            $s['dropped_asset'],
            $s['dropped_bot'],
            $s['dropped_ignored'],
            $s['dropped_beacon'],
            $s['dropped_malformed'],
            $s['partial_206'] > 0 ? "; 206 partial {$s['partial_206']}" : '',
            $s['files_touched'],
            !empty($s['files_skipped_old']) ? "; {$s['files_skipped_old']} old file(s) skipped" : '',
            !empty($s['error']) ? " — ERROR: {$s['error']}" : ''
        );
    }
    if (isset($res['auto_rules']) && $pass === 1) {
        echo "Attribution rules: {$res['auto_rules']} auto-derived from course records.\n";
    }
    if ($res['budget_exhausted']) {
        echo "Budget reached after {$res['elapsed']}s" . ($loop ? ' — continuing (--loop)' : ' — will resume next run') . ".\n";
    } else {
        echo "Caught up ({$res['elapsed']}s).\n";
    }
    // The rule sync only needs to happen once per --loop session.
    $config['sync_rules'] = false;
} while ($loop && $res['budget_exhausted']);

exit($exitCode);
