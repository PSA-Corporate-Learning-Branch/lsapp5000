<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Create sessions table for database-backed PHP sessions.
 *
 * Run once:  php tools/migrate_sessions_table.php
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$tables = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='sessions'")->fetchColumn();
if ($tables) {
    echo "sessions table already exists — skipping.\n";
} else {
    $db->exec("
        CREATE TABLE sessions (
            id TEXT PRIMARY KEY,
            data TEXT NOT NULL DEFAULT '',
            expires_at TEXT NOT NULL,
            updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
        )
    ");
    $db->exec("CREATE INDEX idx_sessions_expires ON sessions(expires_at)");
    echo "Created sessions table.\n";
}

echo "Done.\n";
