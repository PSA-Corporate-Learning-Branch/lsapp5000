<?php

/**
 * Migration: Add GitHub activity stats columns to people table.
 *
 * Stores cached org-scoped commit/PR/issue counts from the GitHub API
 * so they're queryable without hitting the API on every page load.
 *
 * Usage: php tools/migrate_github_stats.php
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

$columns = [
    'github_commits' => 'INTEGER DEFAULT 0',
    'github_prs' => 'INTEGER DEFAULT 0',
    'github_issues' => 'INTEGER DEFAULT 0',
    'github_last_synced' => 'TEXT',
];

$existing = [];
foreach ($db->query("PRAGMA table_info(people)") as $col) {
    $existing[] = $col['name'];
}

$added = 0;
foreach ($columns as $name => $type) {
    if (!in_array($name, $existing)) {
        $db->exec("ALTER TABLE people ADD COLUMN $name $type");
        echo "Added column: people.$name ($type)\n";
        $added++;
    } else {
        echo "Column already exists: people.$name\n";
    }
}

if ($added > 0) {
    echo "\nDone. $added column(s) added.\n";
    echo "Note: Update audit triggers to include new columns if needed.\n";
} else {
    echo "\nNothing to do — all columns already exist.\n";
}
