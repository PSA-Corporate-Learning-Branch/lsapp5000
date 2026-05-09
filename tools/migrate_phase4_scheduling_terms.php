<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Phase 4 migration (issue #78): drop scheduling_terms.created_by.
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$cols = array_column($db->query("PRAGMA table_info(scheduling_terms)")->fetchAll(PDO::FETCH_ASSOC), 'name');
if (!in_array('created_by', $cols, true)) {
    echo "scheduling_terms.created_by already dropped — nothing to do.\n";
    exit(0);
}
if (!in_array('created_by_id', $cols, true)) {
    echo "scheduling_terms.created_by_id missing — run migrate_scheduling_terms_created_by_id.php first.\n";
    exit(1);
}

$orphans = (int)$db->query("SELECT COUNT(*) FROM scheduling_terms WHERE created_by_id IS NULL")->fetchColumn();
if ($orphans > 0) {
    echo "ABORT: $orphans scheduling_terms row(s) have NULL created_by_id.\n";
    exit(1);
}

echo "Rebuilding scheduling_terms (drop created_by, created_by_id NOT NULL)...\n";

$db->exec('PRAGMA foreign_keys = OFF');
$db->beginTransaction();

$db->exec("DROP TRIGGER IF EXISTS audit_scheduling_terms_ins");
$db->exec("DROP TRIGGER IF EXISTS audit_scheduling_terms_upd");
$db->exec("DROP TRIGGER IF EXISTS audit_scheduling_terms_del");
$db->exec("DROP INDEX IF EXISTS idx_scheduling_terms_created_by_id");

$db->exec("
    CREATE TABLE scheduling_terms_new (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        start_date TEXT NOT NULL,
        end_date TEXT NOT NULL,
        status TEXT NOT NULL DEFAULT 'draft' CHECK(status IN ('draft', 'open', 'finalized', 'submitted')),
        notes TEXT,
        created_by_id INTEGER NOT NULL REFERENCES people(id),
        created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
        updated_at TEXT
    )
");

$db->exec("
    INSERT INTO scheduling_terms_new (id, name, start_date, end_date, status, notes, created_by_id, created_at, updated_at)
    SELECT id, name, start_date, end_date, status, notes, created_by_id, created_at, updated_at FROM scheduling_terms
");

$db->exec("DROP TABLE scheduling_terms");
$db->exec("ALTER TABLE scheduling_terms_new RENAME TO scheduling_terms");

$db->exec("CREATE INDEX idx_scheduling_terms_created_by_id ON scheduling_terms(created_by_id)");

$db->exec("
    CREATE TRIGGER audit_scheduling_terms_ins AFTER INSERT ON scheduling_terms BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
        VALUES ('scheduling_terms.inserted', 'scheduling_terms', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
            json_object('id', NEW.id, 'name', NEW.name, 'start_date', NEW.start_date,
                'end_date', NEW.end_date, 'status', NEW.status, 'created_by_id', NEW.created_by_id));
    END
");
$db->exec("
    CREATE TRIGGER audit_scheduling_terms_upd AFTER UPDATE ON scheduling_terms BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
        VALUES ('scheduling_terms.updated', 'scheduling_terms', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
            audit_diff(
                json_object('id', OLD.id, 'name', OLD.name, 'start_date', OLD.start_date,
                    'end_date', OLD.end_date, 'status', OLD.status, 'notes', OLD.notes),
                json_object('id', NEW.id, 'name', NEW.name, 'start_date', NEW.start_date,
                    'end_date', NEW.end_date, 'status', NEW.status, 'notes', NEW.notes)));
    END
");
$db->exec("
    CREATE TRIGGER audit_scheduling_terms_del AFTER DELETE ON scheduling_terms BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
        VALUES ('scheduling_terms.deleted', 'scheduling_terms', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
            json_object('id', OLD.id, 'name', OLD.name, 'status', OLD.status));
    END
");

$db->commit();
$db->exec('PRAGMA foreign_keys = ON');

$total = (int)$db->query("SELECT COUNT(*) FROM scheduling_terms")->fetchColumn();
echo "  scheduling_terms rebuilt. Total rows: $total\n";
echo "Done.\n";
