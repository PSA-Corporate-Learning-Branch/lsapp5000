<?php

/**
 * Migration: Add last_accessed_at column to people table.
 *
 * Tracks when each person last accessed the application. Updated once
 * per session during authentication. Used by the people audit to flag
 * accounts inactive for 6+ months.
 *
 * Usage: php tools/migrate_last_accessed.php
 */

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Error: Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$existing = array_column(
    $db->query("PRAGMA table_info(people)")->fetchAll(),
    'name'
);

if (!in_array('last_accessed_at', $existing)) {
    $db->exec("ALTER TABLE people ADD COLUMN last_accessed_at TEXT");
    echo "Added column: people.last_accessed_at\n";
} else {
    echo "Column already exists: people.last_accessed_at\n";
}

echo "Done.\n";
