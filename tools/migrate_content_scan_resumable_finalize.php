<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: resumable, per-source finalize for the content folder scanner.
 *
 * The June 30 resumable rewrite made the SCANNING phase budgeted/resumable but
 * left FINALIZE as one monolithic, unbudgeted transaction that also rebuilt the
 * summary tables GLOBALLY (all sources). On the full Learning + Public dataset
 * (~600k rows) that transaction could not commit inside the host's process-kill
 * window, so every Learning run wedged in finalize and was abandoned at the same
 * file count. See includes/content_scan_service.php contentScanFinalize().
 *
 * This migration brings an existing content_inventory.db up to what the new
 * per-source, budgeted, resumable, collision-proof finalize needs:
 *
 *   - scan_runs.finalize_step        resume cursor for the sub-step finalize
 *   - idx_files_source_extension     serves the per-source extension summary
 *   - idx_files_source_root_folder   serves the per-source folder summary
 *   - files.extension NULL -> ''     legacy CSV rows can carry NULL; the live
 *                                    scanner writes ''. Both collapse to '(none)'
 *                                    in the summary, but normalising avoids the
 *                                    (source, extension) collision at the source.
 *
 * The schema additions are done by contentScanEnsureSchema (idempotent), which
 * the scanner also self-heals on every run; the NULL-extension backfill is the
 * only data change and is what this migration is really for.
 *
 * Safe to run multiple times.
 *
 * Usage:
 *   php tools/migrate_content_scan_resumable_finalize.php
 *   php tools/migrate_content_scan_resumable_finalize.php --dry-run
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/content_inventory_db.php';
require_once __DIR__ . '/../includes/content_scan_service.php';

$options = getopt('', ['dry-run']);
$dryRun  = isset($options['dry-run']);

$db = getContentInventoryDb();

echo "=== Resumable per-source finalize migration ===\n";
echo $dryRun ? "Mode: DRY RUN (no changes)\n\n" : "\n";

$hasFiles = (bool)$db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='files'")->fetchColumn();
if (!$hasFiles) {
    echo "No files table found in the content inventory DB. Run the base migrations first.\n";
    exit(1);
}

// ----- Schema (columns + indexes) -----
$before = array_column($db->query("PRAGMA table_info(scan_runs)")->fetchAll(PDO::FETCH_ASSOC), 'name');
$hadFinalizeStep = in_array('finalize_step', $before, true);

if (!$dryRun) {
    // Idempotent: adds finalize_step + the composite indexes if missing.
    contentScanEnsureSchema($db);
}

echo "Schema:\n";
echo '  - scan_runs.finalize_step ...... ' . ($hadFinalizeStep ? "already present\n" : ($dryRun ? "would add\n" : "added\n"));
echo '  - idx_files_source_extension ... ' . ($dryRun ? "would ensure\n" : "ensured\n");
echo '  - idx_files_source_root_folder . ' . ($dryRun ? "would ensure\n" : "ensured\n");

// ----- Data: normalise legacy NULL extensions -----
$nullExt = (int)$db->query("SELECT COUNT(*) FROM files WHERE extension IS NULL")->fetchColumn();
echo "\nData:\n";
if ($nullExt === 0) {
    echo "  - files.extension NULL -> '' ... none found\n";
} elseif ($dryRun) {
    echo "  - files.extension NULL -> '' ... would update " . number_format($nullExt) . " row(s)\n";
} else {
    $db->prepare("UPDATE files SET extension = '' WHERE extension IS NULL")->execute();
    echo "  - files.extension NULL -> '' ... updated " . number_format($nullExt) . " row(s)\n";
}

// ----- Heads-up on any run currently wedged in finalize -----
$wedged = $db->query("SELECT id, source, files_scanned FROM scan_runs WHERE status = 'running' AND phase = 'finalizing' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
if ($wedged) {
    echo "\nRuns currently in the finalizing phase (the next scan invocation will resume and complete them):\n";
    foreach ($wedged as $w) {
        echo sprintf("  - run #%d (source=%s, %s scanned)\n", $w['id'], $w['source'], number_format((int)$w['files_scanned']));
    }
}

echo "\nDone.\n";
