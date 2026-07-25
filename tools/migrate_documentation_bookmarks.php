<?php

/**
 * Create the documentation_bookmarks table (per-user docs bookmarks, #326).
 * Personal-preference data, so no audit triggers. Idempotent.
 */

require_once __DIR__ . '/../includes/runtime_guard.php';
require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$exists = $db->query(
    "SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'documentation_bookmarks'"
)->fetchColumn();

if ($exists !== false) {
    echo "documentation_bookmarks already exists — nothing to do.\n";
    exit(0);
}

echo "Creating documentation_bookmarks table...\n";
$db->exec("
    CREATE TABLE documentation_bookmarks (
        person_id INTEGER NOT NULL REFERENCES people(id) ON DELETE CASCADE,
        doc_path TEXT NOT NULL,
        created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
        PRIMARY KEY (person_id, doc_path)
    )
");
$db->exec(
    "CREATE INDEX IF NOT EXISTS idx_documentation_bookmarks_person " .
    "ON documentation_bookmarks(person_id, created_at)"
);

echo "Migration complete.\n";
