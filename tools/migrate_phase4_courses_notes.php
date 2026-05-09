<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Phase 4 migration (issue #78): drop courses_notes.created_by.
 *
 * Rebuilds the table to drop the legacy created_by TEXT column and
 * make created_by_id NOT NULL. Updates audit triggers.
 *
 * Idempotent. Safe to re-run.
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$cols = array_column($db->query("PRAGMA table_info(courses_notes)")->fetchAll(PDO::FETCH_ASSOC), 'name');
if (!in_array('created_by', $cols, true)) {
    echo "courses_notes.created_by already dropped — nothing to do.\n";
    exit(0);
}
if (!in_array('created_by_id', $cols, true)) {
    echo "courses_notes.created_by_id missing — run migrate_courses_notes_created_by_id.php first.\n";
    exit(1);
}

$orphans = (int)$db->query(
    "SELECT COUNT(*) FROM courses_notes WHERE created_by_id IS NULL"
)->fetchColumn();
if ($orphans > 0) {
    echo "ABORT: $orphans courses_notes row(s) have NULL created_by_id.\n";
    echo "Run tools/phase4_preflight.php and resolve orphans first.\n";
    exit(1);
}

echo "Rebuilding courses_notes (drop created_by, created_by_id NOT NULL)...\n";

$db->exec('PRAGMA foreign_keys = OFF');
$db->beginTransaction();

$db->exec("DROP TRIGGER IF EXISTS audit_courses_notes_ins");
$db->exec("DROP TRIGGER IF EXISTS audit_courses_notes_upd");
$db->exec("DROP TRIGGER IF EXISTS audit_courses_notes_del");
$db->exec("DROP INDEX IF EXISTS idx_courses_notes_created_by_id");
$db->exec("DROP INDEX IF EXISTS idx_courses_notes_courseid");

$db->exec("
    CREATE TABLE courses_notes_new (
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
    INSERT INTO courses_notes_new (id, CourseID, Note, created_by_id, created_at, updated_at)
    SELECT id, CourseID, Note, created_by_id, created_at, updated_at FROM courses_notes
");

$db->exec("DROP TABLE courses_notes");
$db->exec("ALTER TABLE courses_notes_new RENAME TO courses_notes");

$db->exec("CREATE INDEX idx_courses_notes_created_by_id ON courses_notes(created_by_id)");
$db->exec("CREATE INDEX idx_courses_notes_courseid ON courses_notes(CourseID)");

$db->exec("
    CREATE TRIGGER audit_courses_notes_ins AFTER INSERT ON courses_notes BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
        VALUES ('courses_notes.inserted', 'courses_notes', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
            json_object('id', NEW.id, 'CourseID', NEW.CourseID, 'Note', NEW.Note,
                'created_by_id', NEW.created_by_id, 'created_at', NEW.created_at));
    END
");
$db->exec("
    CREATE TRIGGER audit_courses_notes_upd AFTER UPDATE ON courses_notes BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
        VALUES ('courses_notes.updated', 'courses_notes', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
            audit_diff(
                json_object('id', OLD.id, 'CourseID', OLD.CourseID, 'Note', OLD.Note,
                    'created_by_id', OLD.created_by_id, 'updated_at', OLD.updated_at),
                json_object('id', NEW.id, 'CourseID', NEW.CourseID, 'Note', NEW.Note,
                    'created_by_id', NEW.created_by_id, 'updated_at', NEW.updated_at)));
    END
");
$db->exec("
    CREATE TRIGGER audit_courses_notes_del AFTER DELETE ON courses_notes BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
        VALUES ('courses_notes.deleted', 'courses_notes', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
            json_object('id', OLD.id, 'CourseID', OLD.CourseID, 'Note', OLD.Note,
                'created_by_id', OLD.created_by_id, 'created_at', OLD.created_at));
    END
");

$db->commit();
$db->exec('PRAGMA foreign_keys = ON');

$total = (int)$db->query("SELECT COUNT(*) FROM courses_notes")->fetchColumn();
echo "  courses_notes rebuilt. Total rows: $total\n";
echo "Done.\n";
