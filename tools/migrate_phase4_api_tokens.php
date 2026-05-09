<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Phase 4 migration (issue #78): drop api_tokens.idir.
 *
 * Rebuilds api_tokens to:
 *   - drop the legacy idir TEXT column
 *   - make person_id NOT NULL (was nullable through Phase 2)
 *   - drop idx_api_tokens_idir
 *   - recreate audit triggers without the idir field
 *
 * Idempotent. Safe to re-run.
 *
 * Prerequisite: migrate_api_tokens_person_id.php (Phase 2a) must have
 * run, AND tools/phase4_preflight.php must report no orphans for
 * api_tokens.person_id.
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$cols = array_column($db->query("PRAGMA table_info(api_tokens)")->fetchAll(PDO::FETCH_ASSOC), 'name');
if (!in_array('idir', $cols, true)) {
    echo "api_tokens.idir already dropped — nothing to do.\n";
    exit(0);
}
if (!in_array('person_id', $cols, true)) {
    echo "api_tokens.person_id missing — run migrate_api_tokens_person_id.php first.\n";
    exit(1);
}

$orphans = (int)$db->query(
    "SELECT COUNT(*) FROM api_tokens WHERE person_id IS NULL"
)->fetchColumn();
if ($orphans > 0) {
    echo "ABORT: $orphans api_tokens row(s) have NULL person_id.\n";
    echo "Run tools/phase4_preflight.php and resolve orphans first.\n";
    exit(1);
}

echo "Rebuilding api_tokens (drop idir, person_id NOT NULL)...\n";

$db->exec('PRAGMA foreign_keys = OFF');
$db->beginTransaction();

$db->exec("DROP TRIGGER IF EXISTS audit_api_tokens_ins");
$db->exec("DROP TRIGGER IF EXISTS audit_api_tokens_del");
$db->exec("DROP INDEX IF EXISTS idx_api_tokens_idir");
$db->exec("DROP INDEX IF EXISTS idx_api_tokens_hash");
$db->exec("DROP INDEX IF EXISTS idx_api_tokens_person_id");

$db->exec("
    CREATE TABLE api_tokens_new (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        token_hash TEXT NOT NULL UNIQUE,
        person_id INTEGER NOT NULL REFERENCES people(id),
        name TEXT NOT NULL,
        created_at DATETIME DEFAULT (datetime('now', 'localtime')),
        last_used_at DATETIME,
        expires_at DATETIME,
        rate_limit INTEGER DEFAULT 60
    )
");

$db->exec("
    INSERT INTO api_tokens_new (id, token_hash, person_id, name, created_at, last_used_at, expires_at, rate_limit)
    SELECT id, token_hash, person_id, name, created_at, last_used_at, expires_at, rate_limit
    FROM api_tokens
");

$db->exec("DROP TABLE api_tokens");
$db->exec("ALTER TABLE api_tokens_new RENAME TO api_tokens");

$db->exec("CREATE INDEX idx_api_tokens_hash ON api_tokens(token_hash)");
$db->exec("CREATE INDEX idx_api_tokens_person_id ON api_tokens(person_id)");

$db->exec("
    CREATE TRIGGER audit_api_tokens_ins AFTER INSERT ON api_tokens BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
        VALUES ('api_tokens.inserted', 'api_tokens', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
            json_object('id', NEW.id, 'person_id', NEW.person_id, 'name', NEW.name,
                'expires_at', NEW.expires_at, 'rate_limit', NEW.rate_limit));
    END
");
$db->exec("
    CREATE TRIGGER audit_api_tokens_del AFTER DELETE ON api_tokens BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
        VALUES ('api_tokens.deleted', 'api_tokens', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
            json_object('id', OLD.id, 'person_id', OLD.person_id, 'name', OLD.name));
    END
");

$db->commit();
$db->exec('PRAGMA foreign_keys = ON');

$total = (int)$db->query("SELECT COUNT(*) FROM api_tokens")->fetchColumn();
echo "  api_tokens rebuilt. Total rows: $total\n";
echo "Done.\n";
