<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Add the duplicate-detection index to the content inventory database.
 *
 * Duplicate detection groups files by (source, name, size_bytes). A covering index
 * on that tuple lets the duplicates report group via the index (no separate sort)
 * and accelerates the per-file copy-count lookups used by the file browser badges.
 *
 * Safe to run multiple times.
 *
 * Usage:
 *   php tools/migrate_content_inventory_duplicate_index.php
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/content_inventory_db.php';

echo "Content Inventory Duplicate-Index Migration\n";
echo "Database: " . CONTENT_INVENTORY_DB_PATH . "\n\n";

$db = getContentInventoryDb();

$hasFiles = (bool) $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='files'")->fetchColumn();
if (!$hasFiles) {
    echo "No files table found — run the base content-inventory migrations first.\n";
    exit(1);
}

echo "Creating index idx_files_dup on files(source, name, size_bytes)...\n";
$db->exec("CREATE INDEX IF NOT EXISTS idx_files_dup ON files(source, name, size_bytes)");
echo "Done.\n";

$indexes = $db->query("PRAGMA index_list(files)")->fetchAll(PDO::FETCH_ASSOC);
$names = array_column($indexes, 'name');
echo "\nIndexes on files: " . implode(', ', $names) . "\n";
echo (in_array('idx_files_dup', $names, true) ? "Migration complete.\n" : "WARNING: index not found after creation.\n");
