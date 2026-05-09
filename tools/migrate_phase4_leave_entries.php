<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Phase 4 migration (issue #78): drop leave_entries.person_idir and
 * leave_entries.created_by.
 *
 * Rebuilds to make person_id NOT NULL. created_by_id stays nullable
 * because import rows (source='import') legitimately have no creator
 * (the legacy 'SYSTEM' sentinel maps to no people row).
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$cols = array_column($db->query("PRAGMA table_info(leave_entries)")->fetchAll(PDO::FETCH_ASSOC), 'name');
if (!in_array('person_idir', $cols, true) && !in_array('created_by', $cols, true)) {
    echo "leave_entries.person_idir and created_by already dropped — nothing to do.\n";
    exit(0);
}
if (!in_array('person_id', $cols, true) || !in_array('created_by_id', $cols, true)) {
    echo "leave_entries.person_id / created_by_id missing — run migrate_leave_entries_person_id.php first.\n";
    exit(1);
}

$orphans = (int)$db->query("SELECT COUNT(*) FROM leave_entries WHERE person_id IS NULL")->fetchColumn();
if ($orphans > 0) {
    echo "ABORT: $orphans leave_entries row(s) have NULL person_id.\n";
    exit(1);
}

echo "Rebuilding leave_entries (drop person_idir, drop created_by, person_id NOT NULL)...\n";

$db->exec('PRAGMA foreign_keys = OFF');
$db->beginTransaction();

$db->exec("DROP TRIGGER IF EXISTS audit_leave_entries_ins");
$db->exec("DROP TRIGGER IF EXISTS audit_leave_entries_upd");
$db->exec("DROP TRIGGER IF EXISTS audit_leave_entries_del");
$db->exec("DROP INDEX IF EXISTS idx_leave_entries_person");
$db->exec("DROP INDEX IF EXISTS idx_leave_entries_person_id");
$db->exec("DROP INDEX IF EXISTS idx_leave_entries_created_by_id");
$db->exec("DROP INDEX IF EXISTS idx_leave_entries_dates");
$db->exec("DROP INDEX IF EXISTS idx_leave_entries_type");

$db->exec("
    CREATE TABLE leave_entries_new (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        person_id INTEGER NOT NULL REFERENCES people(id),
        leave_type_id INTEGER NOT NULL,
        start_date TEXT NOT NULL,
        end_date TEXT NOT NULL,
        start_portion TEXT NOT NULL DEFAULT 'full'
            CHECK(start_portion IN ('full', 'am', 'pm')),
        end_portion TEXT NOT NULL DEFAULT 'full'
            CHECK(end_portion IN ('full', 'am', 'pm')),
        notes TEXT,
        source TEXT NOT NULL DEFAULT 'manual'
            CHECK(source IN ('manual', 'import')),
        created_by_id INTEGER REFERENCES people(id),
        created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
        updated_at TEXT,
        FOREIGN KEY (leave_type_id) REFERENCES leave_types(id)
    )
");

$db->exec("
    INSERT INTO leave_entries_new
        (id, person_id, leave_type_id, start_date, end_date,
         start_portion, end_portion, notes, source, created_by_id, created_at, updated_at)
    SELECT id, person_id, leave_type_id, start_date, end_date,
           start_portion, end_portion, notes, source, created_by_id, created_at, updated_at
    FROM leave_entries
");

$db->exec("DROP TABLE leave_entries");
$db->exec("ALTER TABLE leave_entries_new RENAME TO leave_entries");

$db->exec("CREATE INDEX idx_leave_entries_person_id ON leave_entries(person_id)");
$db->exec("CREATE INDEX idx_leave_entries_created_by_id ON leave_entries(created_by_id)");
$db->exec("CREATE INDEX idx_leave_entries_dates ON leave_entries(start_date, end_date)");
$db->exec("CREATE INDEX idx_leave_entries_type ON leave_entries(leave_type_id)");

$db->exec("
    CREATE TRIGGER audit_leave_entries_ins AFTER INSERT ON leave_entries BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
        VALUES ('leave_entries.inserted', 'leave_entries', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
            json_object('id', NEW.id, 'person_id', NEW.person_id, 'leave_type_id', NEW.leave_type_id,
                'start_date', NEW.start_date, 'end_date', NEW.end_date,
                'start_portion', NEW.start_portion, 'end_portion', NEW.end_portion,
                'source', NEW.source, 'created_by_id', NEW.created_by_id));
    END
");
$db->exec("
    CREATE TRIGGER audit_leave_entries_upd AFTER UPDATE ON leave_entries BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
        VALUES ('leave_entries.updated', 'leave_entries', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
            audit_diff(
                json_object('id', OLD.id, 'person_id', OLD.person_id, 'leave_type_id', OLD.leave_type_id,
                    'start_date', OLD.start_date, 'end_date', OLD.end_date,
                    'start_portion', OLD.start_portion, 'end_portion', OLD.end_portion,
                    'notes', OLD.notes, 'source', OLD.source),
                json_object('id', NEW.id, 'person_id', NEW.person_id, 'leave_type_id', NEW.leave_type_id,
                    'start_date', NEW.start_date, 'end_date', NEW.end_date,
                    'start_portion', NEW.start_portion, 'end_portion', NEW.end_portion,
                    'notes', NEW.notes, 'source', NEW.source)));
    END
");
$db->exec("
    CREATE TRIGGER audit_leave_entries_del AFTER DELETE ON leave_entries BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
        VALUES ('leave_entries.deleted', 'leave_entries', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
            json_object('id', OLD.id, 'person_id', OLD.person_id, 'leave_type_id', OLD.leave_type_id,
                'start_date', OLD.start_date, 'end_date', OLD.end_date));
    END
");

$db->commit();
$db->exec('PRAGMA foreign_keys = ON');

$total = (int)$db->query("SELECT COUNT(*) FROM leave_entries")->fetchColumn();
echo "  leave_entries rebuilt. Total rows: $total\n";
echo "Done.\n";
