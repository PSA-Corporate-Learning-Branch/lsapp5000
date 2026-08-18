<?php

/**
 * Migration: Create the front-end analytics database schema (#424).
 *
 * Creates analytics.db (ANALYTICS_DB_PATH) with the hits / visitors /
 * course_paths / log_files / ingest_runs tables. Idempotent — safe to re-run;
 * the engine's analyticsEnsureSchema() is CREATE IF NOT EXISTS throughout, and
 * getAnalyticsDb() runs it too, so this script mainly exists to create the
 * file up front and print where it landed and which sources are readable.
 *
 * Usage: php tools/migrate_analytics.php
 */

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/analytics_db.php';

echo "=== Analytics Database Migration ===\n\n";
echo 'Database: ' . ANALYTICS_DB_PATH . "\n";

$db = getAnalyticsDb();
$tables = $db->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
echo 'Tables: ' . implode(', ', $tables) . "\n";

// Frozen-month state: analyticsEnsureSchema() reconstructs this from the data
// for databases that rolled months up before month_state existed, so an
// operator can confirm the freeze facts survived the upgrade.
$frozen = (int)$db->query("SELECT COUNT(*) FROM month_state WHERE deidentified_at IS NOT NULL")->fetchColumn();
$tracked = (int)$db->query("SELECT COUNT(*) FROM month_state")->fetchColumn();
echo "Month state: $tracked month(s) tracked, $frozen frozen (de-identified — never recomputed)\n";
$unknown = (int)$db->query("SELECT COUNT(*) FROM rollups WHERE visitors_known = 0")->fetchColumn();
if ($unknown > 0) {
    echo "  note: $unknown rollup row(s) hold unique counts that could not be recomputed after their data changed; they render as unknown.\n";
}

$sources = analyticsLogSources();
$enabled = array_filter($sources, fn($s) => $s['log_dir'] !== '');
echo 'Log sources configured: ' . count($sources) . ' (' . count($enabled) . " with a log_dir set)\n";
foreach ($sources as $key => $s) {
    if ($s['log_dir'] === '') {
        $state = 'disabled — set log_dir in config.local.php (ANALYTICS_LOG_SOURCES)';
    } elseif (is_dir($s['log_dir']) && is_readable($s['log_dir'])) {
        $state = 'readable';
    } else {
        $state = 'NOT READABLE by this identity: ' . $s['log_dir'];
    }
    echo "  - $key ({$s['host']}): $state\n";
}
echo "\nDone. Next: php tools/analytics-ingest.php --loop   (first backfill), then let the scheduler take over.\n";
