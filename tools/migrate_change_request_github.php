<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Add GitHub issue tracking columns to courses_changes.
 *
 * Run once:  php tools/migrate_change_request_github.php
 *
 * Adds:
 *   - github_issue_number  INTEGER  — the issue number on the linked repo
 *   - github_issue_url     TEXT     — full URL to the GitHub issue
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

echo "Adding GitHub issue columns to courses_changes...\n";

// Check if columns already exist
$columns = array_column(
    $db->query("PRAGMA table_info(courses_changes)")->fetchAll(),
    'name'
);

if (!in_array('github_issue_number', $columns)) {
    $db->exec("ALTER TABLE courses_changes ADD COLUMN github_issue_number INTEGER");
    echo "  Added github_issue_number\n";
} else {
    echo "  github_issue_number already exists\n";
}

if (!in_array('github_issue_url', $columns)) {
    $db->exec("ALTER TABLE courses_changes ADD COLUMN github_issue_url TEXT");
    echo "  Added github_issue_url\n";
} else {
    echo "  github_issue_url already exists\n";
}

echo "\nMigration complete.\n";
