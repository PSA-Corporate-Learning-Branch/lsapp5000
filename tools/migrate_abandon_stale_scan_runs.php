<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration / cleanup: abandon stale 'running' content scan runs.
 *
 * The pre-resumable scanner left runs stuck in status='running' when it crashed
 * (exit 255) — and old runs for a source that is no longer actively scanned are
 * never auto-cleared. This marks any 'running' run that has made no progress for
 * longer than the cutoff (default 6h) as 'abandoned' and drops its worklist
 * rows, so the dashboard history is clean. Genuinely in-progress runs (progress
 * within the cutoff) are left alone.
 *
 * Safe to run multiple times.
 *
 * Usage:
 *   php tools/migrate_abandon_stale_scan_runs.php            # cutoff 6 hours
 *   php tools/migrate_abandon_stale_scan_runs.php --hours=12 # custom cutoff
 *   php tools/migrate_abandon_stale_scan_runs.php --dry-run  # preview only
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/content_inventory_db.php';
require_once __DIR__ . '/../includes/content_scan_service.php';

$options = getopt('', ['hours:', 'dry-run']);
$hours   = isset($options['hours']) ? max(1, (int)$options['hours']) : 6;
$dryRun  = isset($options['dry-run']);

$db = getContentInventoryDb();

$hasScanRuns = (bool)$db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='scan_runs'")->fetchColumn();
if (!$hasScanRuns) {
    echo "No scan_runs table found — nothing to clean up.\n";
    exit(0);
}

// Make sure last_progress_at exists so the idle check works on older DBs.
contentScanEnsureSchema($db);

$cutoff = (new DateTimeImmutable("-{$hours} hours"))->format('Y-m-d H:i:s');

echo "=== Abandon Stale Scan Runs ===\n";
echo "Cutoff: no progress since {$cutoff} ({$hours}h)\n";
echo $dryRun ? "Mode: DRY RUN\n\n" : "\n";

$sel = $db->prepare(
    "SELECT id, source, started_at, last_progress_at, files_scanned
     FROM scan_runs
     WHERE status = 'running' AND COALESCE(last_progress_at, started_at) < ?
     ORDER BY id"
);
$sel->execute([$cutoff]);
$stale = $sel->fetchAll(PDO::FETCH_ASSOC);

if (!$stale) {
    echo "No stale running runs found.\n";
    exit(0);
}

foreach ($stale as $run) {
    echo sprintf(
        "  run #%d (source=%s, started %s, %s scanned)\n",
        $run['id'],
        $run['source'] ?? 'unknown',
        $run['started_at'],
        number_format((int)$run['files_scanned'])
    );
}

if ($dryRun) {
    echo "\n" . count($stale) . " run(s) would be abandoned (dry run — no changes).\n";
    exit(0);
}

$db->beginTransaction();
try {
    $upd = $db->prepare(
        "UPDATE scan_runs
         SET status = 'abandoned',
             error_message = 'cleaned up: stale running scan (no progress > {$hours}h)',
             completed_at = datetime('now', 'localtime')
         WHERE status = 'running' AND COALESCE(last_progress_at, started_at) < ?"
    );
    $upd->execute([$cutoff]);
    $count = $upd->rowCount();

    // Drop worklist rows for any run that is no longer running.
    if ((bool)$db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='scan_dirs'")->fetchColumn()) {
        $db->exec("DELETE FROM scan_dirs WHERE run_id NOT IN (SELECT id FROM scan_runs WHERE status = 'running')");
    }

    $db->commit();
    echo "\nAbandoned {$count} stale run(s).\n";
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    echo "\nERROR: " . $e->getMessage() . "\n";
    exit(1);
}
