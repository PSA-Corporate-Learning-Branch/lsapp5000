<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Phase 4 migration (issue #78): drop scheduling_assignments.IDIR.
 *
 * The IDIR column is part of the UNIQUE constraint, so this requires
 * a table rebuild. Replaces the unique with (scheduling_class_id,
 * person_id, role) and makes person_id NOT NULL.
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$cols = array_column($db->query("PRAGMA table_info(scheduling_assignments)")->fetchAll(PDO::FETCH_ASSOC), 'name');
if (!in_array('IDIR', $cols, true)) {
    echo "scheduling_assignments.IDIR already dropped — nothing to do.\n";
    exit(0);
}

$orphans = (int)$db->query("SELECT COUNT(*) FROM scheduling_assignments WHERE person_id IS NULL")->fetchColumn();
if ($orphans > 0) {
    echo "ABORT: $orphans scheduling_assignments row(s) have NULL person_id.\n";
    exit(1);
}

echo "Rebuilding scheduling_assignments (drop IDIR, person_id NOT NULL, new UNIQUE)...\n";

$db->exec('PRAGMA foreign_keys = OFF');
$db->beginTransaction();

$db->exec("DROP TRIGGER IF EXISTS audit_scheduling_assign_ins");
$db->exec("DROP TRIGGER IF EXISTS audit_scheduling_assign_upd");
$db->exec("DROP TRIGGER IF EXISTS audit_scheduling_assign_del");
$db->exec("DROP INDEX IF EXISTS idx_scheduling_assignments_idir");
$db->exec("DROP INDEX IF EXISTS idx_scheduling_assignments_person_id");
$db->exec("DROP INDEX IF EXISTS idx_scheduling_assignments_class");

$db->exec("
    CREATE TABLE scheduling_assignments_new (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        scheduling_class_id INTEGER NOT NULL,
        person_id INTEGER NOT NULL REFERENCES people(id),
        role TEXT NOT NULL DEFAULT 'facilitator' CHECK(role IN ('facilitator', 'tech', 'onboard')),
        status TEXT NOT NULL DEFAULT 'pending' CHECK(status IN ('pending', 'confirmed', 'declined')),
        responded_at TEXT,
        response_note TEXT,
        tech_type TEXT CHECK(tech_type IS NULL OR tech_type IN ('full', 'start')),
        tech_hours REAL,
        assigned_by TEXT NOT NULL,
        assigned_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
        UNIQUE(scheduling_class_id, person_id, role),
        FOREIGN KEY (scheduling_class_id) REFERENCES scheduling_classes(id) ON DELETE CASCADE
    )
");

$db->exec("
    INSERT INTO scheduling_assignments_new
        (id, scheduling_class_id, person_id, role, status, responded_at, response_note,
         tech_type, tech_hours, assigned_by, assigned_at)
    SELECT id, scheduling_class_id, person_id, role, status, responded_at, response_note,
           tech_type, tech_hours, assigned_by, assigned_at
    FROM scheduling_assignments
");

$db->exec("DROP TABLE scheduling_assignments");
$db->exec("ALTER TABLE scheduling_assignments_new RENAME TO scheduling_assignments");

$db->exec("CREATE INDEX idx_scheduling_assignments_person_id ON scheduling_assignments(person_id)");
$db->exec("CREATE INDEX idx_scheduling_assignments_class ON scheduling_assignments(scheduling_class_id)");

$db->exec("
    CREATE TRIGGER audit_scheduling_assign_ins AFTER INSERT ON scheduling_assignments BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
        VALUES ('scheduling_assignments.inserted', 'scheduling_assignments', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
            json_object('id', NEW.id, 'scheduling_class_id', NEW.scheduling_class_id,
                'person_id', NEW.person_id, 'role', NEW.role, 'status', NEW.status,
                'tech_type', NEW.tech_type, 'tech_hours', NEW.tech_hours, 'assigned_by', NEW.assigned_by));
    END
");
$db->exec("
    CREATE TRIGGER audit_scheduling_assign_upd AFTER UPDATE ON scheduling_assignments BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
        VALUES ('scheduling_assignments.updated', 'scheduling_assignments', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
            audit_diff(
                json_object('id', OLD.id, 'scheduling_class_id', OLD.scheduling_class_id,
                    'person_id', OLD.person_id, 'role', OLD.role, 'status', OLD.status, 'response_note', OLD.response_note,
                    'tech_type', OLD.tech_type, 'tech_hours', OLD.tech_hours),
                json_object('id', NEW.id, 'scheduling_class_id', NEW.scheduling_class_id,
                    'person_id', NEW.person_id, 'role', NEW.role, 'status', NEW.status, 'response_note', NEW.response_note,
                    'tech_type', NEW.tech_type, 'tech_hours', NEW.tech_hours)));
    END
");
$db->exec("
    CREATE TRIGGER audit_scheduling_assign_del AFTER DELETE ON scheduling_assignments BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
        VALUES ('scheduling_assignments.deleted', 'scheduling_assignments', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
            json_object('id', OLD.id, 'scheduling_class_id', OLD.scheduling_class_id,
                'person_id', OLD.person_id, 'role', OLD.role, 'status', OLD.status,
                'tech_type', OLD.tech_type, 'tech_hours', OLD.tech_hours));
    END
");

$db->commit();
$db->exec('PRAGMA foreign_keys = ON');

$total = (int)$db->query("SELECT COUNT(*) FROM scheduling_assignments")->fetchColumn();
echo "  scheduling_assignments rebuilt. Total rows: $total\n";
echo "Done.\n";
