<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Add person_id INTEGER column to api_tokens, alongside the
 * existing idir TEXT column.
 *
 * Phase 2a pilot of the people.id migration (issue #78). Backfills
 * person_id from people.id via case-insensitive IDIR match. The legacy
 * idir column and its FK to people(IDIR) are kept; Phase 4 will drop them.
 *
 * Idempotent. Safe to re-run.
 *
 * Run once:  php tools/migrate_api_tokens_person_id.php
 *
 * Prerequisite: tools/migrate_people_id_surrogate.php must have run.
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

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

// Sanity check: people.id must exist
$peopleCols = array_column($db->query("PRAGMA table_info(people)")->fetchAll(PDO::FETCH_ASSOC), 'name');
if (!in_array('id', $peopleCols, true)) {
    echo "people.id is missing — run tools/migrate_people_id_surrogate.php first.\n";
    exit(1);
}

$cols = array_column($db->query("PRAGMA table_info(api_tokens)")->fetchAll(PDO::FETCH_ASSOC), 'name');

if (!in_array('person_id', $cols, true)) {
    echo "Adding person_id column to api_tokens...\n";
    $db->exec("ALTER TABLE api_tokens ADD COLUMN person_id INTEGER REFERENCES people(id)");
} else {
    echo "person_id column already exists.\n";
}

$nullCount = (int)$db->query("SELECT COUNT(*) FROM api_tokens WHERE person_id IS NULL")->fetchColumn();
if ($nullCount > 0) {
    echo "Backfilling person_id for $nullCount row(s)...\n";
    $db->exec("
        UPDATE api_tokens
        SET person_id = (
            SELECT p.id FROM people p WHERE LOWER(p.IDIR) = LOWER(api_tokens.idir)
        )
        WHERE person_id IS NULL
    ");

    $orphans = (int)$db->query("SELECT COUNT(*) FROM api_tokens WHERE person_id IS NULL")->fetchColumn();
    if ($orphans > 0) {
        echo "  WARNING: $orphans api_tokens row(s) reference an idir that does not exist in people.\n";
        $rows = $db->query("SELECT id, idir, name FROM api_tokens WHERE person_id IS NULL")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            echo "    token id={$r['id']} idir={$r['idir']} name={$r['name']}\n";
        }
    }
} else {
    echo "All api_tokens rows already have person_id.\n";
}

$indexes = array_column($db->query("PRAGMA index_list(api_tokens)")->fetchAll(PDO::FETCH_ASSOC), 'name');
if (!in_array('idx_api_tokens_person_id', $indexes, true)) {
    echo "Creating idx_api_tokens_person_id...\n";
    $db->exec("CREATE INDEX idx_api_tokens_person_id ON api_tokens(person_id)");
} else {
    echo "Index idx_api_tokens_person_id already exists.\n";
}

echo "Updating api_tokens audit triggers to include person_id...\n";
$db->exec("DROP TRIGGER IF EXISTS audit_api_tokens_ins");
$db->exec("DROP TRIGGER IF EXISTS audit_api_tokens_del");

$db->exec("
CREATE TRIGGER audit_api_tokens_ins AFTER INSERT ON api_tokens BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('api_tokens.inserted', 'api_tokens', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'idir', NEW.idir, 'person_id', NEW.person_id, 'name', NEW.name,
            'expires_at', NEW.expires_at, 'rate_limit', NEW.rate_limit));
END
");

$db->exec("
CREATE TRIGGER audit_api_tokens_del AFTER DELETE ON api_tokens BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('api_tokens.deleted', 'api_tokens', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'idir', OLD.idir, 'person_id', OLD.person_id, 'name', OLD.name));
END
");

$total = (int)$db->query("SELECT COUNT(*) FROM api_tokens")->fetchColumn();
$linked = (int)$db->query("SELECT COUNT(*) FROM api_tokens WHERE person_id IS NOT NULL")->fetchColumn();

echo "\nMigration complete.\n";
echo "  api_tokens rows total : $total\n";
echo "  api_tokens with person_id : $linked\n";
