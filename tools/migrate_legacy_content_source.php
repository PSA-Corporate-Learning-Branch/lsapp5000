<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Add legacy_content_source column to courses.
 *
 * Run once:  php tools/migrate_legacy_content_source.php
 *
 * Stores which content inventory source ('learning' or 'public') a course's
 * legacy content folder belongs to. Defaults to 'learning' (intranet).
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

echo "Adding legacy_content_source column to courses...\n";

$columns = array_column(
    $db->query("PRAGMA table_info(courses)")->fetchAll(),
    'name'
);

if (!in_array('legacy_content_source', $columns)) {
    $db->exec("ALTER TABLE courses ADD COLUMN legacy_content_source TEXT NOT NULL DEFAULT 'learning'");
    echo "  Added legacy_content_source (default: 'learning')\n";
} else {
    echo "  legacy_content_source already exists\n";
}

echo "\nMigration complete.\n";
