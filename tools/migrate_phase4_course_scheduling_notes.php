<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Phase 4 migration (issue #78): drop course_scheduling_notes.created_by.
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$cols = array_column($db->query("PRAGMA table_info(course_scheduling_notes)")->fetchAll(PDO::FETCH_ASSOC), 'name');
if (!in_array('created_by', $cols, true)) {
    echo "course_scheduling_notes.created_by already dropped — nothing to do.\n";
    exit(0);
}
if (!in_array('created_by_id', $cols, true)) {
    echo "course_scheduling_notes.created_by_id missing — run migrate_course_scheduling_notes_created_by_id.php first.\n";
    exit(1);
}

$orphans = (int)$db->query("SELECT COUNT(*) FROM course_scheduling_notes WHERE created_by_id IS NULL")->fetchColumn();
if ($orphans > 0) {
    echo "ABORT: $orphans course_scheduling_notes row(s) have NULL created_by_id.\n";
    exit(1);
}

echo "Rebuilding course_scheduling_notes (drop created_by, created_by_id NOT NULL)...\n";

$db->exec('PRAGMA foreign_keys = OFF');
$db->beginTransaction();

$db->exec("DROP TRIGGER IF EXISTS audit_course_scheduling_notes_ins");
$db->exec("DROP TRIGGER IF EXISTS audit_course_scheduling_notes_upd");
$db->exec("DROP TRIGGER IF EXISTS audit_course_scheduling_notes_del");
$db->exec("DROP INDEX IF EXISTS idx_course_scheduling_notes_courseid");
$db->exec("DROP INDEX IF EXISTS idx_course_scheduling_notes_created_by_id");

$db->exec("
    CREATE TABLE course_scheduling_notes_new (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        CourseID TEXT NOT NULL,
        Note TEXT NOT NULL,
        created_by_id INTEGER NOT NULL REFERENCES people(id),
        created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
        updated_at TEXT,
        FOREIGN KEY (CourseID) REFERENCES courses(CourseID)
    )
");

$db->exec("
    INSERT INTO course_scheduling_notes_new (id, CourseID, Note, created_by_id, created_at, updated_at)
    SELECT id, CourseID, Note, created_by_id, created_at, updated_at FROM course_scheduling_notes
");

$db->exec("DROP TABLE course_scheduling_notes");
$db->exec("ALTER TABLE course_scheduling_notes_new RENAME TO course_scheduling_notes");

$db->exec("CREATE INDEX idx_course_scheduling_notes_courseid ON course_scheduling_notes(CourseID)");
$db->exec("CREATE INDEX idx_course_scheduling_notes_created_by_id ON course_scheduling_notes(created_by_id)");

$db->exec("
    CREATE TRIGGER audit_course_scheduling_notes_ins AFTER INSERT ON course_scheduling_notes BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
        VALUES ('course_scheduling_notes.inserted', 'course_scheduling_notes', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
            json_object('id', NEW.id, 'CourseID', NEW.CourseID, 'Note', NEW.Note,
                'created_by_id', NEW.created_by_id, 'created_at', NEW.created_at));
    END
");
$db->exec("
    CREATE TRIGGER audit_course_scheduling_notes_upd AFTER UPDATE ON course_scheduling_notes BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
        VALUES ('course_scheduling_notes.updated', 'course_scheduling_notes', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
            audit_diff(
                json_object('id', OLD.id, 'CourseID', OLD.CourseID, 'Note', OLD.Note,
                    'created_by_id', OLD.created_by_id, 'updated_at', OLD.updated_at),
                json_object('id', NEW.id, 'CourseID', NEW.CourseID, 'Note', NEW.Note,
                    'created_by_id', NEW.created_by_id, 'updated_at', NEW.updated_at)));
    END
");
$db->exec("
    CREATE TRIGGER audit_course_scheduling_notes_del AFTER DELETE ON course_scheduling_notes BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
        VALUES ('course_scheduling_notes.deleted', 'course_scheduling_notes', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
            json_object('id', OLD.id, 'CourseID', OLD.CourseID, 'Note', OLD.Note,
                'created_by_id', OLD.created_by_id, 'created_at', OLD.created_at));
    END
");

$db->commit();
$db->exec('PRAGMA foreign_keys = ON');

$total = (int)$db->query("SELECT COUNT(*) FROM course_scheduling_notes")->fetchColumn();
echo "  course_scheduling_notes rebuilt. Total rows: $total\n";
echo "Done.\n";
