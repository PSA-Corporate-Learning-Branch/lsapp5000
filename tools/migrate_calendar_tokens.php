<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: add the calendar_tokens table + audit triggers.
 *
 * Per-user, revocable bearer tokens for the public iCal class feed (see
 * includes/calendar_token_service.php). Replaces the old practice of embedding
 * IDIR/network credentials in the subscription URL.
 *
 * Idempotent — safe to re-run. No backfill (there were no prior per-user feed
 * tokens). Run against the real database, e.g.:
 *   php tools/migrate_calendar_tokens.php
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

echo "Adding calendar_tokens table + audit triggers...\n";

$db->beginTransaction();

$db->exec("
    CREATE TABLE IF NOT EXISTS calendar_tokens (
        id           INTEGER PRIMARY KEY AUTOINCREMENT,
        token_hash   TEXT NOT NULL UNIQUE,
        person_id    INTEGER NOT NULL REFERENCES people(id) ON DELETE CASCADE,
        scope        TEXT NOT NULL DEFAULT 'firehose'
            CHECK(scope = 'firehose' OR scope LIKE 'course:%' OR scope LIKE 'team:%'),
        label        TEXT,
        created_at   TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
        revoked_at   TEXT,
        expires_at   TEXT
    )
");

$db->exec("CREATE INDEX IF NOT EXISTS idx_calendar_tokens_hash ON calendar_tokens(token_hash)");
$db->exec("CREATE INDEX IF NOT EXISTS idx_calendar_tokens_person ON calendar_tokens(person_id)");

// Audit triggers. token_hash is a secret and is intentionally OMITTED.
$db->exec("DROP TRIGGER IF EXISTS audit_calendar_tokens_ins");
$db->exec("DROP TRIGGER IF EXISTS audit_calendar_tokens_upd");
$db->exec("DROP TRIGGER IF EXISTS audit_calendar_tokens_del");

$db->exec("
    CREATE TRIGGER audit_calendar_tokens_ins AFTER INSERT ON calendar_tokens BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
        VALUES ('calendar_tokens.inserted', 'calendar_tokens', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
            json_object('id', NEW.id, 'person_id', NEW.person_id, 'scope', NEW.scope, 'label', NEW.label, 'expires_at', NEW.expires_at));
    END
");
$db->exec("
    CREATE TRIGGER audit_calendar_tokens_upd AFTER UPDATE ON calendar_tokens BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
        VALUES ('calendar_tokens.updated', 'calendar_tokens', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
            audit_diff(
                json_object('id', OLD.id, 'person_id', OLD.person_id, 'scope', OLD.scope, 'label', OLD.label, 'revoked_at', OLD.revoked_at, 'expires_at', OLD.expires_at),
                json_object('id', NEW.id, 'person_id', NEW.person_id, 'scope', NEW.scope, 'label', NEW.label, 'revoked_at', NEW.revoked_at, 'expires_at', NEW.expires_at)));
    END
");
$db->exec("
    CREATE TRIGGER audit_calendar_tokens_del AFTER DELETE ON calendar_tokens BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
        VALUES ('calendar_tokens.deleted', 'calendar_tokens', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
            json_object('id', OLD.id, 'person_id', OLD.person_id, 'scope', OLD.scope));
    END
");

$db->commit();

echo "  calendar_tokens ready.\n";
echo "Done.\n";
