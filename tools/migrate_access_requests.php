<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();


/**
 * Migration: Create access_requests table for user onboarding flow.
 *
 * Run once:  php tools/migrate_access_requests.php
 *
 * This table tracks access requests from users who authenticate via IDIR
 * but are not yet in the people table. Requests can be auto-approved
 * (for Corporate Learning division) or require manual approval.
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// Register custom SQLite functions required by audit triggers
$db->sqliteCreateFunction('audit_actor', fn () => 'cli', 0);
$db->sqliteCreateFunction('audit_ip', fn () => 'cli', 0);
$db->sqliteCreateFunction('audit_diff', function (?string $oldJson, ?string $newJson): ?string {
    if ($oldJson === null || $newJson === null) {
        return null;
    }
    $old = json_decode($oldJson, true) ?? [];
    $new = json_decode($newJson, true) ?? [];
    $diff = [];
    foreach ($old as $key => $val) {
        $newVal = $new[$key] ?? null;
        if ((string)($val ?? '') !== (string)($newVal ?? '')) {
            $diff[$key] = ['old' => $val, 'new' => $newVal];
        }
    }
    foreach ($new as $key => $val) {
        if (!array_key_exists($key, $old)) {
            $diff[$key] = ['old' => null, 'new' => $val];
        }
    }
    return $diff ? json_encode($diff) : null;
}, 2);

$db->exec('PRAGMA foreign_keys = ON');

echo "Creating access_requests table...\n";
$db->exec("
    CREATE TABLE IF NOT EXISTS access_requests (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        idir TEXT NOT NULL UNIQUE,
        name TEXT,
        email TEXT,
        title TEXT,
        phone TEXT,
        department TEXT,
        division TEXT,
        branch TEXT,
        api_response_json TEXT,
        status TEXT NOT NULL DEFAULT 'Pending'
            CHECK(status IN ('Pending', 'Approved', 'Denied')),
        reviewed_by TEXT,
        reviewed_at TEXT,
        created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
    )
");

echo "Creating indexes...\n";
$db->exec("CREATE INDEX IF NOT EXISTS idx_access_requests_status ON access_requests(status)");
$db->exec("CREATE INDEX IF NOT EXISTS idx_access_requests_idir ON access_requests(idir)");

echo "Creating audit triggers for access_requests...\n";

// Drop existing triggers first (idempotent)
$db->exec("DROP TRIGGER IF EXISTS audit_access_requests_ins");
$db->exec("DROP TRIGGER IF EXISTS audit_access_requests_upd");
$db->exec("DROP TRIGGER IF EXISTS audit_access_requests_del");

$db->exec("
    CREATE TRIGGER audit_access_requests_ins AFTER INSERT ON access_requests BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
        VALUES ('access_request.inserted', 'access_requests', NEW.id, 'insert', audit_actor(), audit_ip(),
            json_object('idir', NEW.idir, 'name', NEW.name, 'email', NEW.email,
                'division', NEW.division, 'status', NEW.status));
    END
");

$db->exec("
    CREATE TRIGGER audit_access_requests_upd AFTER UPDATE ON access_requests BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
        VALUES ('access_request.updated', 'access_requests', NEW.id, 'update', audit_actor(), audit_ip(),
            audit_diff(
                json_object('idir', OLD.idir, 'name', OLD.name, 'status', OLD.status,
                    'reviewed_by', OLD.reviewed_by, 'reviewed_at', OLD.reviewed_at),
                json_object('idir', NEW.idir, 'name', NEW.name, 'status', NEW.status,
                    'reviewed_by', NEW.reviewed_by, 'reviewed_at', NEW.reviewed_at)));
    END
");

$db->exec("
    CREATE TRIGGER audit_access_requests_del AFTER DELETE ON access_requests BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
        VALUES ('access_request.deleted', 'access_requests', OLD.id, 'delete', audit_actor(), audit_ip(),
            json_object('idir', OLD.idir, 'name', OLD.name, 'status', OLD.status));
    END
");

echo "Ensuring app_settings table exists...\n";
$db->exec("CREATE TABLE IF NOT EXISTS app_settings (key TEXT PRIMARY KEY, value TEXT)");

echo "\nMigration complete.\n";

if (!defined('APP_ENCRYPTION_KEY')) {
    $generatedKey = base64_encode(random_bytes(32));
    echo "\nTo use encrypted API token storage, add this line to config.local.php:\n\n";
    echo "  define('APP_ENCRYPTION_KEY', '$generatedKey');\n\n";
    echo "This key was just generated for you. Copy it now — it won't be shown again.\n";
}
