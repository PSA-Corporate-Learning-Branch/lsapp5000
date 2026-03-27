<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Create api_tokens and api_rate_limits tables.
 *
 * Run once:  php tools/migrate_api_tokens.php
 *
 * API tokens enable programmatic access to the API. Tokens are stored as
 * SHA-256 hashes — the plaintext is shown once at creation and never stored.
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// api_tokens
$tables = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='api_tokens'")->fetchColumn();
if (!$tables) {
    echo "Creating api_tokens table...\n";
    $db->exec("
        CREATE TABLE api_tokens (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            token_hash TEXT NOT NULL UNIQUE,
            idir TEXT NOT NULL REFERENCES people(IDIR),
            name TEXT NOT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            last_used_at DATETIME,
            expires_at DATETIME,
            rate_limit INTEGER DEFAULT 60
        )
    ");
    $db->exec("CREATE INDEX idx_api_tokens_hash ON api_tokens(token_hash)");
    $db->exec("CREATE INDEX idx_api_tokens_idir ON api_tokens(idir)");
    echo "  api_tokens table created.\n";
} else {
    echo "api_tokens already exists.\n";
}

// api_rate_limits
$tables = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='api_rate_limits'")->fetchColumn();
if (!$tables) {
    echo "Creating api_rate_limits table...\n";
    $db->exec("
        CREATE TABLE api_rate_limits (
            token_id INTEGER NOT NULL REFERENCES api_tokens(id) ON DELETE CASCADE,
            window_start DATETIME NOT NULL,
            request_count INTEGER DEFAULT 1,
            PRIMARY KEY (token_id, window_start)
        )
    ");
    echo "  api_rate_limits table created.\n";
} else {
    echo "api_rate_limits already exists.\n";
}

echo "\nMigration complete.\n";
