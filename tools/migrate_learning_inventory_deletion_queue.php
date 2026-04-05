<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Add deletion queue table and queue_status column
 *
 * Adds the soft-delete pipeline tables to the content inventory database.
 *
 * Usage:
 *   php tools/migrate_learning_inventory_deletion_queue.php
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/content_inventory_db.php';

echo "Content Inventory Deletion Queue Migration\n";
echo "Database: " . CONTENT_INVENTORY_DB_PATH . "\n\n";

$db = getContentInventoryDb();

// Check if deletion_queue table already exists
$exists = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='deletion_queue'")->fetchColumn();
if ($exists) {
    echo "  Table deletion_queue already exists — skipping.\n";
} else {
    $db->exec("CREATE TABLE deletion_queue (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        file_id INTEGER NOT NULL,
        original_path TEXT NOT NULL,
        trash_path TEXT,
        size_bytes INTEGER NOT NULL DEFAULT 0,
        status TEXT NOT NULL DEFAULT 'pending'
            CHECK(status IN ('pending','approved','rejected','completed','failed')),
        reason TEXT,
        flagged_by TEXT NOT NULL,
        flagged_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
        reviewed_by TEXT,
        reviewed_at TEXT,
        completed_at TEXT,
        error_message TEXT,
        batch_id TEXT,
        FOREIGN KEY (file_id) REFERENCES files(id)
    )");
    echo "  Created table: deletion_queue\n";

    $db->exec("CREATE INDEX idx_dq_status ON deletion_queue(status)");
    $db->exec("CREATE INDEX idx_dq_file_id ON deletion_queue(file_id)");
    $db->exec("CREATE INDEX idx_dq_batch_id ON deletion_queue(batch_id)");
    $db->exec("CREATE INDEX idx_dq_original_path ON deletion_queue(original_path)");
    echo "  Created indexes on deletion_queue\n";
}

// Check if queue_status column exists on files
$columns = $db->query("PRAGMA table_info(files)")->fetchAll(PDO::FETCH_ASSOC);
$columnNames = array_column($columns, 'name');
if (in_array('queue_status', $columnNames, true)) {
    echo "  Column files.queue_status already exists — skipping.\n";
} else {
    $db->exec("ALTER TABLE files ADD COLUMN queue_status TEXT");
    echo "  Added column: files.queue_status\n";
}

echo "\nMigration complete.\n";
