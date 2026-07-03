<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: fix the content scanner's per-directory preload query plan.
 *
 * The resumable scanner preloads a directory's known files once per directory
 * (contentScanProcessDirectory: WHERE directory = ? AND source = ?). With only a
 * low-cardinality source index present and no ANALYZE stats, SQLite chose
 * idx_files_source and rescanned the ENTIRE source on every one of the ~11k
 * directories — turning a ~1-minute tree walk into hours.
 *
 * The permanent fix is a (directory, source) composite index, which the planner
 * prefers even without stats (it resolves both equality predicates).
 * contentScanEnsureSchema now creates it, so the scanner self-heals on its next
 * run; this migration applies it immediately and also runs ANALYZE so every
 * other planner decision on this DB has real statistics.
 *
 * Safe to run multiple times.
 *
 * Usage:
 *   php tools/migrate_content_scan_directory_index.php
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/content_inventory_db.php';
require_once __DIR__ . '/../includes/content_scan_service.php';

$db = getContentInventoryDb();

echo "=== Content scan directory-index migration ===\n\n";

$hasFiles = (bool)$db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='files'")->fetchColumn();
if (!$hasFiles) {
    echo "No files table found in the content inventory DB. Run the base migrations first.\n";
    exit(1);
}

$before = array_column($db->query("PRAGMA index_list(files)")->fetchAll(PDO::FETCH_ASSOC), 'name');
$had = in_array('idx_files_directory_source', $before, true);

// Idempotent: creates idx_files_directory_source (and the other engine indexes).
contentScanEnsureSchema($db);

echo "Index:\n";
echo '  - idx_files_directory_source (directory, source) ... ' . ($had ? "already present\n" : "created\n");

echo "\nStatistics:\n";
echo "  - running ANALYZE (gives the planner real selectivity stats) ... ";
$db->exec('ANALYZE');
echo "done\n";

// Show the resulting plan for the hot query so the fix is visible.
$sampleDir = $db->query("SELECT directory FROM files LIMIT 1")->fetchColumn();
if ($sampleDir !== false) {
    $stmt = $db->prepare("EXPLAIN QUERY PLAN SELECT full_path, modified_at, size_bytes FROM files WHERE directory = ? AND source = ?");
    $stmt->execute([$sampleDir, 'learning']);
    echo "\nPer-directory preload plan now:\n";
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        echo '  ' . ($r['detail'] ?? '') . "\n";
    }
}

echo "\nDone. The next scan invocation will preload each directory via the index instead of rescanning the whole source.\n";
