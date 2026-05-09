<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Phase 4 migration (issue #78): drop courses_people.IDIR.
 *
 * The IDIR column is part of the PRIMARY KEY, so this requires a table
 * rebuild. Replaces PK (CourseID, IDIR, Role, Date) with
 * PK (CourseID, person_id, Role, Date) and makes person_id NOT NULL.
 *
 * Audit triggers' entity_id construction switches from
 * CourseID||':'||IDIR to CourseID||':'||person_id.
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$cols = array_column($db->query("PRAGMA table_info(courses_people)")->fetchAll(PDO::FETCH_ASSOC), 'name');
if (!in_array('IDIR', $cols, true)) {
    echo "courses_people.IDIR already dropped — nothing to do.\n";
    exit(0);
}

$orphans = (int)$db->query("SELECT COUNT(*) FROM courses_people WHERE person_id IS NULL")->fetchColumn();
if ($orphans > 0) {
    echo "ABORT: $orphans courses_people row(s) have NULL person_id.\n";
    exit(1);
}

echo "Rebuilding courses_people (drop IDIR, person_id NOT NULL, new PK)...\n";

$db->exec('PRAGMA foreign_keys = OFF');
$db->beginTransaction();

$db->exec("DROP TRIGGER IF EXISTS audit_courses_people_ins");
$db->exec("DROP TRIGGER IF EXISTS audit_courses_people_upd");
$db->exec("DROP TRIGGER IF EXISTS audit_courses_people_del");
$db->exec("DROP INDEX IF EXISTS idx_courses_people_courseid");
$db->exec("DROP INDEX IF EXISTS idx_courses_people_idir");
$db->exec("DROP INDEX IF EXISTS idx_courses_people_active");
$db->exec("DROP INDEX IF EXISTS idx_courses_people_person_id");

$db->exec("
    CREATE TABLE courses_people_new (
        CourseID TEXT,
        Role TEXT,
        person_id INTEGER NOT NULL REFERENCES people(id),
        Date TEXT,
        ended_at TEXT,
        PRIMARY KEY (CourseID, person_id, Role, Date),
        FOREIGN KEY (CourseID) REFERENCES courses(CourseID)
    )
");

$db->exec("
    INSERT INTO courses_people_new (CourseID, Role, person_id, Date, ended_at)
    SELECT CourseID, Role, person_id, Date, ended_at FROM courses_people
");

$db->exec("DROP TABLE courses_people");
$db->exec("ALTER TABLE courses_people_new RENAME TO courses_people");

$db->exec("CREATE INDEX idx_courses_people_courseid ON courses_people(CourseID)");
$db->exec("CREATE INDEX idx_courses_people_active ON courses_people(CourseID, Role) WHERE ended_at IS NULL");
$db->exec("CREATE INDEX idx_courses_people_person_id ON courses_people(person_id)");

$db->exec("
    CREATE TRIGGER audit_courses_people_ins AFTER INSERT ON courses_people BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
        VALUES ('courses_people.inserted', 'courses_people',
            NEW.CourseID || ':' || CAST(NEW.person_id AS TEXT), 'insert',
            audit_actor(), audit_ip(),
            json_object('CourseID', NEW.CourseID, 'Role', NEW.Role, 'person_id', NEW.person_id,
                'Date', NEW.Date, 'ended_at', NEW.ended_at));
    END
");
$db->exec("
    CREATE TRIGGER audit_courses_people_upd AFTER UPDATE ON courses_people BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
        VALUES ('courses_people.updated', 'courses_people',
            NEW.CourseID || ':' || CAST(NEW.person_id AS TEXT), 'update',
            audit_actor(), audit_ip(),
            audit_diff(
                json_object('CourseID', OLD.CourseID, 'Role', OLD.Role, 'person_id', OLD.person_id,
                    'Date', OLD.Date, 'ended_at', OLD.ended_at),
                json_object('CourseID', NEW.CourseID, 'Role', NEW.Role, 'person_id', NEW.person_id,
                    'Date', NEW.Date, 'ended_at', NEW.ended_at)));
    END
");
$db->exec("
    CREATE TRIGGER audit_courses_people_del AFTER DELETE ON courses_people BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
        VALUES ('courses_people.deleted', 'courses_people',
            OLD.CourseID || ':' || CAST(OLD.person_id AS TEXT), 'delete',
            audit_actor(), audit_ip(),
            json_object('CourseID', OLD.CourseID, 'Role', OLD.Role, 'person_id', OLD.person_id,
                'Date', OLD.Date, 'ended_at', OLD.ended_at));
    END
");

$db->commit();
$db->exec('PRAGMA foreign_keys = ON');

$total = (int)$db->query("SELECT COUNT(*) FROM courses_people")->fetchColumn();
echo "  courses_people rebuilt. Total rows: $total\n";
echo "Done.\n";
