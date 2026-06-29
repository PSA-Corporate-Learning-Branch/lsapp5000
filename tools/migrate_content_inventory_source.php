<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Add multi-source support to content inventory
 *
 * This migration:
 * 1. Copies learning_inventory.db to content_inventory.db (if needed)
 * 2. Adds `source` column to files, scan_runs, deletion_queue
 * 3. Rebuilds summary tables with source as part of the composite key
 *
 * Safe to run multiple times — skips steps already completed.
 *
 * Usage:
 *   php tools/migrate_content_inventory_source.php
 */

require_once __DIR__ . '/../includes/config.php';

echo "=== Content Inventory Source Migration ===\n\n";

// Step 1: Copy database file if needed
$oldDbPath = normalizePath(STORAGE_DIR . 'learning_inventory.db');
$newDbPath = CONTENT_INVENTORY_DB_PATH;

if ($oldDbPath !== $newDbPath && file_exists($oldDbPath) && !file_exists($newDbPath)) {
    echo "Copying {$oldDbPath} → {$newDbPath}...\n";
    if (!copy($oldDbPath, $newDbPath)) {
        echo "ERROR: Failed to copy database file.\n";
        exit(1);
    }
    echo "Done. The old file can be removed after verifying the migration.\n\n";
} elseif (file_exists($newDbPath)) {
    echo "Database already exists at {$newDbPath}.\n\n";
} elseif (!file_exists($oldDbPath) && !file_exists($newDbPath)) {
    echo "No existing database found. Creating fresh at {$newDbPath}.\n";
    // Touch the file so PDO can open it
    touch($newDbPath);
    echo "\n";
}

// Open the database
$db = new PDO('sqlite:' . $newDbPath);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('PRAGMA journal_mode = WAL');
$db->exec('PRAGMA foreign_keys = ON');

// Check if files table exists (fresh DB vs existing)
$hasFiles = (bool) $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='files'")->fetchColumn();
if (!$hasFiles) {
    echo "No files table found — this is a fresh database.\n";
    echo "Run the base migration first: php tools/migrate_learning_inventory.php\n";
    echo "Then run: php tools/migrate_learning_inventory_deletion_queue.php\n";
    echo "Then re-run this migration.\n";
    exit(1);
}

// Step 2: Add source column to files
$columns = $db->query("PRAGMA table_info(files)")->fetchAll(PDO::FETCH_ASSOC);
$columnNames = array_column($columns, 'name');

if (!in_array('source', $columnNames, true)) {
    echo "Adding 'source' column to files table...\n";
    $db->exec("ALTER TABLE files ADD COLUMN source TEXT NOT NULL DEFAULT 'learning'");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_files_source ON files(source)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_files_source_root ON files(source, root_folder)");
    echo "Done.\n";
} else {
    echo "'source' column already exists on files table.\n";
}

// Duplicate-detection index — groups files by (source, name, size_bytes).
$fileIndexes = array_column($db->query("PRAGMA index_list(files)")->fetchAll(PDO::FETCH_ASSOC), 'name');
if (!in_array('idx_files_dup', $fileIndexes, true)) {
    echo "Adding duplicate-detection index idx_files_dup...\n";
    $db->exec("CREATE INDEX IF NOT EXISTS idx_files_dup ON files(source, name, size_bytes)");
    echo "Done.\n";
} else {
    echo "Duplicate-detection index idx_files_dup already exists.\n";
}

// Step 3: Add source column to scan_runs
$columns = $db->query("PRAGMA table_info(scan_runs)")->fetchAll(PDO::FETCH_ASSOC);
$columnNames = array_column($columns, 'name');

if (!in_array('source', $columnNames, true)) {
    echo "Adding 'source' column to scan_runs table...\n";
    $db->exec("ALTER TABLE scan_runs ADD COLUMN source TEXT");
    $db->exec("UPDATE scan_runs SET source = 'learning' WHERE source IS NULL");
    echo "Done.\n";
} else {
    echo "'source' column already exists on scan_runs table.\n";
}

// Step 4: Add source column to deletion_queue (if table exists)
$hasDQ = (bool) $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='deletion_queue'")->fetchColumn();
if ($hasDQ) {
    $columns = $db->query("PRAGMA table_info(deletion_queue)")->fetchAll(PDO::FETCH_ASSOC);
    $columnNames = array_column($columns, 'name');

    if (!in_array('source', $columnNames, true)) {
        echo "Adding 'source' column to deletion_queue table...\n";
        $db->exec("ALTER TABLE deletion_queue ADD COLUMN source TEXT");
        $db->exec("UPDATE deletion_queue SET source = 'learning' WHERE source IS NULL");
        echo "Done.\n";
    } else {
        echo "'source' column already exists on deletion_queue table.\n";
    }
}

// Step 5: Rebuild summary tables with source dimension
echo "\nRebuilding summary tables with source dimension...\n";

// Check if summary tables already have source column
$extCols = $db->query("PRAGMA table_info(summary_by_extension)")->fetchAll(PDO::FETCH_ASSOC);
$extColNames = array_column($extCols, 'name');

if (!in_array('source', $extColNames, true)) {
    $db->exec("DROP TABLE IF EXISTS summary_by_extension");
    $db->exec("CREATE TABLE summary_by_extension (
        source TEXT NOT NULL,
        extension TEXT NOT NULL,
        file_count INTEGER NOT NULL,
        total_size_bytes INTEGER NOT NULL,
        PRIMARY KEY (source, extension)
    )");

    $db->exec("DROP TABLE IF EXISTS summary_by_folder");
    $db->exec("CREATE TABLE summary_by_folder (
        source TEXT NOT NULL,
        root_folder TEXT NOT NULL,
        file_count INTEGER NOT NULL,
        total_size_bytes INTEGER NOT NULL,
        PRIMARY KEY (source, root_folder)
    )");

    $db->exec("DROP TABLE IF EXISTS summary_by_modified_year");
    $db->exec("CREATE TABLE summary_by_modified_year (
        source TEXT NOT NULL,
        modified_year TEXT NOT NULL,
        file_count INTEGER NOT NULL,
        total_size_bytes INTEGER NOT NULL,
        PRIMARY KEY (source, modified_year)
    )");

    $db->exec("DROP TABLE IF EXISTS summary_by_accessed_year");
    $db->exec("CREATE TABLE summary_by_accessed_year (
        source TEXT NOT NULL,
        accessed_year TEXT NOT NULL,
        file_count INTEGER NOT NULL,
        total_size_bytes INTEGER NOT NULL,
        PRIMARY KEY (source, accessed_year)
    )");

    // Repopulate from files table
    $db->exec("INSERT INTO summary_by_extension (source, extension, file_count, total_size_bytes)
        SELECT source, COALESCE(NULLIF(extension, ''), '(none)'), COUNT(*), COALESCE(SUM(size_bytes), 0)
        FROM files GROUP BY source, extension");

    $db->exec("INSERT INTO summary_by_folder (source, root_folder, file_count, total_size_bytes)
        SELECT source, COALESCE(root_folder, '(root)'), COUNT(*), COALESCE(SUM(size_bytes), 0)
        FROM files GROUP BY source, root_folder");

    $db->exec("INSERT INTO summary_by_modified_year (source, modified_year, file_count, total_size_bytes)
        SELECT source, COALESCE(substr(modified_at, 1, 4), 'Unknown'), COUNT(*), COALESCE(SUM(size_bytes), 0)
        FROM files GROUP BY source, substr(modified_at, 1, 4)");

    $db->exec("INSERT INTO summary_by_accessed_year (source, accessed_year, file_count, total_size_bytes)
        SELECT source, COALESCE(substr(accessed_at, 1, 4), 'Unknown'), COUNT(*), COALESCE(SUM(size_bytes), 0)
        FROM files GROUP BY source, substr(accessed_at, 1, 4)");

    echo "Summary tables rebuilt.\n";
} else {
    echo "Summary tables already have source dimension.\n";
}

// Report
$totalFiles = (int) $db->query("SELECT COUNT(*) FROM files")->fetchColumn();
$sources = $db->query("SELECT source, COUNT(*) as cnt FROM files GROUP BY source")->fetchAll(PDO::FETCH_ASSOC);

echo "\n=== Migration Complete ===\n";
echo "Database: {$newDbPath}\n";
echo "Total files: " . number_format($totalFiles) . "\n";
foreach ($sources as $s) {
    echo "  {$s['source']}: " . number_format($s['cnt']) . " files\n";
}
echo "\nDone.\n";
