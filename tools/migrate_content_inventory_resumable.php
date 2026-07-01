<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Resumable content folder scanner
 *
 * Brings an existing installation up to the schema the resumable scanner needs:
 *
 *   Content inventory DB (content_inventory.db):
 *     - scan_dirs             directory worklist for resumable/crash-safe scans
 *     - scan_runs.phase       'scanning' | 'finalizing' | 'completed'
 *     - idx_files_source_scan supporting index for orphan removal
 *
 *   Main DB (scheduled_tasks):
 *     - content_folder_scan cadence flipped from the once-daily default
 *       (0 2 star star star) to hourly (0 star star star star) so the scan is
 *       re-invoked and resumes across invocations. A customized schedule is
 *       left untouched.
 *
 * Safe to run multiple times.
 *
 * Usage:
 *   php tools/migrate_content_inventory_resumable.php
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';           // $db = main DB (with audit functions)
require_once __DIR__ . '/../includes/content_inventory_db.php';
require_once __DIR__ . '/../includes/content_scan_service.php';

echo "=== Resumable Content Scanner Migration ===\n\n";

// ----- Content inventory schema -----
$ciDb = getContentInventoryDb();

$hasFiles = (bool)$ciDb->query("SELECT name FROM sqlite_master WHERE type='table' AND name='files'")->fetchColumn();
if (!$hasFiles) {
    echo "No files table found in the content inventory DB.\n";
    echo "Run the base migrations first:\n";
    echo "  php tools/migrate_learning_inventory.php\n";
    echo "  php tools/migrate_learning_inventory_deletion_queue.php\n";
    echo "  php tools/migrate_content_inventory_source.php\n";
    exit(1);
}

$before = array_column($ciDb->query("PRAGMA table_info(scan_runs)")->fetchAll(PDO::FETCH_ASSOC), 'name');

// contentScanEnsureSchema is idempotent: creates scan_dirs + its index, adds
// scan_runs.phase, creates idx_files_source_scan, and sets busy_timeout.
contentScanEnsureSchema($ciDb);

echo "Content inventory DB:\n";
echo "  - scan_dirs table + idx_scan_dirs_pending ...... ensured\n";
echo '  - scan_runs.phase column ....................... ' . (in_array('phase', $before, true) ? "already present\n" : "added\n");
echo "  - idx_files_source_scan ........................ ensured\n";

// ----- Scheduler cadence (main DB) -----
echo "\nMain DB (scheduled_tasks):\n";
$row = $db->query("SELECT schedule FROM scheduled_tasks WHERE key = 'content_folder_scan'")->fetch(PDO::FETCH_ASSOC);
if ($row === false) {
    echo "  - content_folder_scan task not found — skipping cadence update.\n";
} elseif ($row['schedule'] === '0 * * * *') {
    echo "  - cadence already hourly ('0 * * * *').\n";
} elseif ($row['schedule'] !== '0 2 * * *') {
    echo "  - cadence is a custom value ('{$row['schedule']}') — left untouched.\n";
    echo "    To enable resumption, set it to a recurring cadence (e.g. '0 * * * *') in /settings/scheduler.php.\n";
} else {
    $db->prepare("UPDATE scheduled_tasks SET schedule = '0 * * * *' WHERE key = 'content_folder_scan' AND schedule = '0 2 * * *'")
       ->execute();
    echo "  - cadence flipped '0 2 * * *' -> hourly '0 * * * *'.\n";
}

echo "\nDone.\n";
