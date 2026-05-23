<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Phase E (informal) — rename PascalCase columns on the
 * courses_* junction tables to snake_case.
 *
 * Tracking: #83 (database normalization cleanup) — parallel to PR #135
 * which did the same for the classes_* junction tables.
 *
 *   courses_people  CourseID -> course_id, Role -> role, Date -> date
 *   courses_notes   CourseID -> course_id, Note -> note
 *   courses_links   CourseID -> course_id
 *
 * The caller surface for these tables is narrow (~15 PHP files), so no
 * shadow+view dance is needed — straight ALTER TABLE ... RENAME COLUMN.
 * SQLite >=3.25 auto-updates references in:
 *   - composite primary keys
 *   - indexes (including partial-index expressions)
 *   - foreign-key clauses in other tables
 *   - trigger bodies
 *
 * Audit triggers are explicitly dropped and recreated with snake_case
 * JSON keys (memory rule: trigger payloads must match current column
 * names; historical audit_log rows retain PascalCase keys indefinitely).
 *
 * Run once: php tools/migrate_rename_courses_junction_snake_case.php
 */

require_once __DIR__ . '/../includes/db_connection.php';

// Idempotency check — if courses_people.course_id already exists, exit.
$cols = array_column(
    $db->query("PRAGMA table_info(courses_people)")->fetchAll(PDO::FETCH_ASSOC),
    'name'
);
if (in_array('course_id', $cols, true)) {
    echo "courses_people.course_id already exists; migration appears complete.\n";
    exit(0);
}

echo "Dropping audit triggers on courses_people, courses_notes, courses_links...\n";
foreach (['courses_people', 'courses_notes', 'courses_links'] as $t) {
    foreach (['ins', 'upd', 'del'] as $verb) {
        $db->exec("DROP TRIGGER IF EXISTS audit_{$t}_{$verb}");
    }
}

echo "Renaming columns on courses_people...\n";
$db->exec('ALTER TABLE courses_people RENAME COLUMN "CourseID" TO "course_id"');
$db->exec('ALTER TABLE courses_people RENAME COLUMN "Role"     TO "role"');
$db->exec('ALTER TABLE courses_people RENAME COLUMN "Date"     TO "date"');

echo "Renaming columns on courses_notes...\n";
$db->exec('ALTER TABLE courses_notes RENAME COLUMN "CourseID" TO "course_id"');
$db->exec('ALTER TABLE courses_notes RENAME COLUMN "Note"     TO "note"');

echo "Renaming columns on courses_links...\n";
$db->exec('ALTER TABLE courses_links RENAME COLUMN "CourseID" TO "course_id"');

echo "Recreating audit triggers (snake_case JSON keys)...\n";

// courses_links
$db->exec("
CREATE TRIGGER audit_courses_links_ins AFTER INSERT ON courses_links BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_links.inserted', 'courses_links', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'course_id', NEW.course_id, 'url', NEW.url, 'title', NEW.title,
            'description', NEW.description, 'created_by', NEW.created_by));
END
");
$db->exec("
CREATE TRIGGER audit_courses_links_upd AFTER UPDATE ON courses_links BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('courses_links.updated', 'courses_links', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'course_id', OLD.course_id, 'url', OLD.url, 'title', OLD.title,
                'description', OLD.description, 'sort_order', OLD.sort_order),
            json_object('id', NEW.id, 'course_id', NEW.course_id, 'url', NEW.url, 'title', NEW.title,
                'description', NEW.description, 'sort_order', NEW.sort_order)));
END
");
$db->exec("
CREATE TRIGGER audit_courses_links_del AFTER DELETE ON courses_links BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_links.deleted', 'courses_links', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'course_id', OLD.course_id, 'url', OLD.url, 'title', OLD.title,
            'description', OLD.description, 'created_by', OLD.created_by));
END
");

// courses_notes
$db->exec("
CREATE TRIGGER audit_courses_notes_ins AFTER INSERT ON courses_notes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_notes.inserted', 'courses_notes', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'course_id', NEW.course_id, 'note', NEW.note,
            'created_by_id', NEW.created_by_id, 'created_at', NEW.created_at));
END
");
$db->exec("
CREATE TRIGGER audit_courses_notes_upd AFTER UPDATE ON courses_notes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('courses_notes.updated', 'courses_notes', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'course_id', OLD.course_id, 'note', OLD.note,
                'created_by_id', OLD.created_by_id, 'updated_at', OLD.updated_at),
            json_object('id', NEW.id, 'course_id', NEW.course_id, 'note', NEW.note,
                'created_by_id', NEW.created_by_id, 'updated_at', NEW.updated_at)));
END
");
$db->exec("
CREATE TRIGGER audit_courses_notes_del AFTER DELETE ON courses_notes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_notes.deleted', 'courses_notes', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'course_id', OLD.course_id, 'note', OLD.note,
            'created_by_id', OLD.created_by_id, 'created_at', OLD.created_at));
END
");

// courses_people (composite PK; entity_id is course_id:person_id)
$db->exec("
CREATE TRIGGER audit_courses_people_ins AFTER INSERT ON courses_people BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_people.inserted', 'courses_people', NEW.course_id || ':' || CAST(NEW.person_id AS TEXT), 'insert',
        audit_actor(), audit_ip(),
        json_object('course_id', NEW.course_id, 'role', NEW.role, 'person_id', NEW.person_id,
            'date', NEW.date, 'ended_at', NEW.ended_at));
END
");
$db->exec("
CREATE TRIGGER audit_courses_people_upd AFTER UPDATE ON courses_people BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('courses_people.updated', 'courses_people', NEW.course_id || ':' || CAST(NEW.person_id AS TEXT), 'update',
        audit_actor(), audit_ip(),
        audit_diff(
            json_object('course_id', OLD.course_id, 'role', OLD.role, 'person_id', OLD.person_id,
                'date', OLD.date, 'ended_at', OLD.ended_at),
            json_object('course_id', NEW.course_id, 'role', NEW.role, 'person_id', NEW.person_id,
                'date', NEW.date, 'ended_at', NEW.ended_at)));
END
");
$db->exec("
CREATE TRIGGER audit_courses_people_del AFTER DELETE ON courses_people BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_people.deleted', 'courses_people', OLD.course_id || ':' || CAST(OLD.person_id AS TEXT), 'delete',
        audit_actor(), audit_ip(),
        json_object('course_id', OLD.course_id, 'role', OLD.role, 'person_id', OLD.person_id,
            'date', OLD.date, 'ended_at', OLD.ended_at));
END
");

echo "\nMigration complete. Verification:\n";
foreach (['courses_people', 'courses_notes', 'courses_links'] as $t) {
    $names = array_column(
        $db->query("PRAGMA table_info($t)")->fetchAll(PDO::FETCH_ASSOC),
        'name'
    );
    echo "  $t columns: " . implode(', ', $names) . "\n";
}
