<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Create github_docs table and github_docs_fts virtual table.
 *
 * Run once:  php tools/migrate_github_docs.php
 *
 * Stores a local mirror of markdown documentation from the GitHub repository.
 * The github-docs-sync.php CLI tool populates this table on a cron schedule.
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// Check if table already exists
$tables = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='github_docs'")->fetchColumn();
if ($tables) {
    echo "github_docs table already exists — skipping.\n";
} else {
    $db->exec("
        CREATE TABLE github_docs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            path TEXT NOT NULL UNIQUE,
            name TEXT NOT NULL,
            directory TEXT NOT NULL,
            title TEXT NOT NULL,
            content TEXT,
            sha TEXT,
            size INTEGER DEFAULT 0,
            synced_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
        )
    ");
    $db->exec("CREATE INDEX idx_github_docs_directory ON github_docs(directory)");
    echo "Created github_docs table.\n";
}

// Check if FTS table already exists
$fts = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='github_docs_fts'")->fetchColumn();
if ($fts) {
    echo "github_docs_fts virtual table already exists — skipping.\n";
} else {
    $db->exec("
        CREATE VIRTUAL TABLE github_docs_fts USING fts5(
            path UNINDEXED,
            title,
            content
        )
    ");
    echo "Created github_docs_fts virtual table.\n";
}

echo "Done.\n";
