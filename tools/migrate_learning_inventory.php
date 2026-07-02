<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Create content inventory database tables
 *
 * Creates the content inventory database with tables for file metadata,
 * scan run history, and pre-computed summary aggregations.
 *
 * Usage:
 *   php tools/migrate_learning_inventory.php
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/content_inventory_db.php';

echo "Content Inventory Migration\n";
echo "Database: " . CONTENT_INVENTORY_DB_PATH . "\n\n";

$db = getContentInventoryDb();

// Files table — one row per file discovered during scan
$db->exec("CREATE TABLE IF NOT EXISTS files (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    full_path TEXT NOT NULL UNIQUE,
    directory TEXT NOT NULL,
    name TEXT NOT NULL,
    extension TEXT,
    size_bytes INTEGER NOT NULL DEFAULT 0,
    created_at TEXT,
    modified_at TEXT,
    accessed_at TEXT,
    root_folder TEXT,
    depth INTEGER NOT NULL DEFAULT 0,
    is_junk INTEGER NOT NULL DEFAULT 0,
    is_dead_tech INTEGER NOT NULL DEFAULT 0,
    first_seen_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    last_scanned_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
)");
echo "  Created table: files\n";

// Indexes for common query patterns
$db->exec("CREATE INDEX IF NOT EXISTS idx_files_directory ON files(directory)");
$db->exec("CREATE INDEX IF NOT EXISTS idx_files_extension ON files(extension)");
$db->exec("CREATE INDEX IF NOT EXISTS idx_files_root_folder ON files(root_folder)");
$db->exec("CREATE INDEX IF NOT EXISTS idx_files_size ON files(size_bytes DESC)");
$db->exec("CREATE INDEX IF NOT EXISTS idx_files_modified ON files(modified_at)");
$db->exec("CREATE INDEX IF NOT EXISTS idx_files_junk ON files(is_junk) WHERE is_junk = 1");
$db->exec("CREATE INDEX IF NOT EXISTS idx_files_dead_tech ON files(is_dead_tech) WHERE is_dead_tech = 1");
echo "  Created indexes on files\n";

// Scan runs — audit trail of each scanner execution
$db->exec("CREATE TABLE IF NOT EXISTS scan_runs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    started_at TEXT NOT NULL,
    completed_at TEXT,
    scan_type TEXT NOT NULL DEFAULT 'incremental',
    files_scanned INTEGER DEFAULT 0,
    files_added INTEGER DEFAULT 0,
    files_updated INTEGER DEFAULT 0,
    files_removed INTEGER DEFAULT 0,
    total_files INTEGER DEFAULT 0,
    total_size_bytes INTEGER DEFAULT 0,
    status TEXT NOT NULL DEFAULT 'running',
    error_message TEXT,
    scan_root TEXT,
    phase TEXT,
    last_progress_at TEXT
)");
echo "  Created table: scan_runs\n";

// Directory worklist for the resumable, crash-safe scanner. Seeded with the
// scan root per run; processing a directory enqueues its subdirectories.
$db->exec("CREATE TABLE IF NOT EXISTS scan_dirs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    run_id INTEGER NOT NULL,
    source TEXT NOT NULL,
    directory TEXT NOT NULL,
    done INTEGER NOT NULL DEFAULT 0,
    files_seen INTEGER NOT NULL DEFAULT 0,
    error TEXT,
    UNIQUE (run_id, directory)
)");
$db->exec("CREATE INDEX IF NOT EXISTS idx_scan_dirs_pending ON scan_dirs(run_id, done)");
echo "  Created table: scan_dirs\n";

// Pre-computed summary tables (rebuilt after each scan)
$db->exec("CREATE TABLE IF NOT EXISTS summary_by_extension (
    extension TEXT PRIMARY KEY,
    file_count INTEGER NOT NULL,
    total_size_bytes INTEGER NOT NULL
)");
echo "  Created table: summary_by_extension\n";

$db->exec("CREATE TABLE IF NOT EXISTS summary_by_folder (
    root_folder TEXT PRIMARY KEY,
    file_count INTEGER NOT NULL,
    total_size_bytes INTEGER NOT NULL
)");
echo "  Created table: summary_by_folder\n";

$db->exec("CREATE TABLE IF NOT EXISTS summary_by_modified_year (
    modified_year TEXT PRIMARY KEY,
    file_count INTEGER NOT NULL,
    total_size_bytes INTEGER NOT NULL
)");
echo "  Created table: summary_by_modified_year\n";

$db->exec("CREATE TABLE IF NOT EXISTS summary_by_accessed_year (
    accessed_year TEXT PRIMARY KEY,
    file_count INTEGER NOT NULL,
    total_size_bytes INTEGER NOT NULL
)");
echo "  Created table: summary_by_accessed_year\n";

echo "\nMigration complete.\n";
