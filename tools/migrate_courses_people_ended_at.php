<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Add ended_at column to courses_people for retire-in-place semantics.
 *
 * Before: "current team" was determined by MAX(Date) per (CourseID, Role),
 * which silently hid multi-person roles.
 * After:  ended_at IS NULL means "currently on the team"; ended_at set
 * records when the member stepped off.
 *
 * Also rebuilds the courses_people audit triggers so INSERT/UPDATE/DELETE
 * events carry ended_at in the JSON.
 *
 * Safe to re-run.
 *
 * Usage: php tools/migrate_courses_people_ended_at.php
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';

echo "=== courses_people.ended_at Migration ===\n\n";

$columns = $db->query("PRAGMA table_info(courses_people)")->fetchAll(PDO::FETCH_ASSOC);
$existing = array_column($columns, 'name');

// Post-PR-#144 short-circuit: courses_people has been renamed to
// snake_case (course_id / role / date). The PascalCase trigger DDL
// below references NEW.CourseID / NEW.Role / NEW.Date which no longer
// exist, so blindly running it produces broken triggers that error on
// every insert/update/delete. schema.sql already defines the canonical
// snake_case triggers AND the ended_at column on a fresh setup.
if (in_array('course_id', $existing, true)) {
    echo "Post-Phase-E courses_people schema detected (course_id column present). "
       . "Schema.sql already provides the canonical triggers — skipping rebuild.\n";
    exit(0);
}

if (!in_array('ended_at', $existing, true)) {
    $db->exec("ALTER TABLE courses_people ADD COLUMN ended_at TEXT");
    echo "Added ended_at column.\n";
} else {
    echo "ended_at column already present.\n";
}

$db->exec("CREATE INDEX IF NOT EXISTS idx_courses_people_active
    ON courses_people(CourseID, Role) WHERE ended_at IS NULL");
echo "Partial index idx_courses_people_active ensured.\n";

echo "Rebuilding audit_courses_people_* triggers...\n";
$db->exec("DROP TRIGGER IF EXISTS audit_courses_people_ins");
$db->exec("DROP TRIGGER IF EXISTS audit_courses_people_upd");
$db->exec("DROP TRIGGER IF EXISTS audit_courses_people_del");

// Phase 4 (issue #78): triggers reference person_id, not the legacy IDIR
// column. After the Phase 4 rebuild the IDIR column is gone, so triggers
// that read NEW.IDIR / OLD.IDIR raise a runtime error on every audited
// write. Keep this migration's trigger DDL in sync with the post-Phase-4
// schema in database/schema.sql.
$db->exec(<<<'SQL'
CREATE TRIGGER audit_courses_people_ins AFTER INSERT ON courses_people BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_people.inserted', 'courses_people', NEW.CourseID || ':' || CAST(NEW.person_id AS TEXT), 'insert',
        audit_actor(), audit_ip(),
        json_object('CourseID', NEW.CourseID, 'Role', NEW.Role, 'person_id', NEW.person_id,
            'Date', NEW.Date, 'ended_at', NEW.ended_at));
END
SQL);

$db->exec(<<<'SQL'
CREATE TRIGGER audit_courses_people_upd AFTER UPDATE ON courses_people BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('courses_people.updated', 'courses_people', NEW.CourseID || ':' || CAST(NEW.person_id AS TEXT), 'update',
        audit_actor(), audit_ip(),
        audit_diff(
            json_object('CourseID', OLD.CourseID, 'Role', OLD.Role, 'person_id', OLD.person_id,
                'Date', OLD.Date, 'ended_at', OLD.ended_at),
            json_object('CourseID', NEW.CourseID, 'Role', NEW.Role, 'person_id', NEW.person_id,
                'Date', NEW.Date, 'ended_at', NEW.ended_at)));
END
SQL);

$db->exec(<<<'SQL'
CREATE TRIGGER audit_courses_people_del AFTER DELETE ON courses_people BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_people.deleted', 'courses_people', OLD.CourseID || ':' || CAST(OLD.person_id AS TEXT), 'delete',
        audit_actor(), audit_ip(),
        json_object('CourseID', OLD.CourseID, 'Role', OLD.Role, 'person_id', OLD.person_id,
            'Date', OLD.Date, 'ended_at', OLD.ended_at));
END
SQL);

echo "Triggers rebuilt.\n";
echo "\nMigration complete.\n";
