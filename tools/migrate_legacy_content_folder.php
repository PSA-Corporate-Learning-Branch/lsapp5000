<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Add legacy_content_folder column to courses.
 *
 * Run once:  php tools/migrate_legacy_content_folder.php
 *
 * Stores the path to a course's content in the production /Learning folder,
 * linking to the learning inventory for browsing and cleanup tracking.
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

echo "Adding legacy_content_folder column to courses...\n";

$columns = array_column(
    $db->query("PRAGMA table_info(courses)")->fetchAll(),
    'name'
);

if (!in_array('legacy_content_folder', $columns)) {
    $db->exec("ALTER TABLE courses ADD COLUMN legacy_content_folder TEXT");
    echo "  Added legacy_content_folder\n";
} else {
    echo "  legacy_content_folder already exists\n";
}

echo "\nMigration complete.\n";
