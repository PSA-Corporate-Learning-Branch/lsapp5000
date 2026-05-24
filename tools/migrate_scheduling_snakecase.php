<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Phase H — Rename PascalCase columns to snake_case in scheduling tables.
 *
 * Renames:
 *   course_scheduling_config.CourseID  -> course_id
 *   course_scheduling_notes.CourseID   -> course_id
 *   course_scheduling_notes.Note       -> note
 *   scheduling_classes.CourseID        -> course_id
 *
 * Uses ALTER TABLE ... RENAME COLUMN (SQLite 3.25+). Drops and recreates
 * audit triggers and indexes so they reference the new column names.
 */

require_once __DIR__ . '/../includes/db_connection.php';

function columnExists(PDO $db, string $table, string $col): bool
{
    $stmt = $db->query("PRAGMA table_info('$table')");
    foreach ($stmt as $row) {
        if ($row['name'] === $col) {
            return true;
        }
    }
    return false;
}

// Idempotency: if scheduling_classes already has course_id, we're done
if (columnExists($db, 'scheduling_classes', 'course_id')) {
    echo "Already migrated (scheduling_classes.course_id exists). Nothing to do.\n";
    exit(0);
}

$db->exec('PRAGMA foreign_keys = OFF');
$db->beginTransaction();

try {
    // ── course_scheduling_config ──
    echo "Renaming course_scheduling_config.CourseID -> course_id...\n";

    $db->exec("DROP TRIGGER IF EXISTS audit_course_scheduling_config_ins");
    $db->exec("DROP TRIGGER IF EXISTS audit_course_scheduling_config_upd");
    $db->exec("DROP TRIGGER IF EXISTS audit_course_scheduling_config_del");

    $db->exec("ALTER TABLE course_scheduling_config RENAME COLUMN CourseID TO course_id");

    $db->exec("CREATE TRIGGER audit_course_scheduling_config_ins AFTER INSERT ON course_scheduling_config BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
        VALUES ('course_scheduling_config.inserted', 'course_scheduling_config', NEW.course_id, 'insert', audit_actor(), audit_ip(),
            json_object('course_id', NEW.course_id,
                'frequency_id', NEW.frequency_id, 'webinar_platform', NEW.webinar_platform,
                'tech_support', NEW.tech_support, 'facilitator_signup', NEW.facilitator_signup,
                'updated_at', NEW.updated_at));
    END");
    $db->exec("CREATE TRIGGER audit_course_scheduling_config_upd AFTER UPDATE ON course_scheduling_config BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
        VALUES ('course_scheduling_config.updated', 'course_scheduling_config', NEW.course_id, 'update', audit_actor(), audit_ip(),
            audit_diff(
                json_object('course_id', OLD.course_id,
                    'frequency_id', OLD.frequency_id, 'webinar_platform', OLD.webinar_platform,
                    'tech_support', OLD.tech_support, 'facilitator_signup', OLD.facilitator_signup,
                    'updated_at', OLD.updated_at),
                json_object('course_id', NEW.course_id,
                    'frequency_id', NEW.frequency_id, 'webinar_platform', NEW.webinar_platform,
                    'tech_support', NEW.tech_support, 'facilitator_signup', NEW.facilitator_signup,
                    'updated_at', NEW.updated_at)));
    END");
    $db->exec("CREATE TRIGGER audit_course_scheduling_config_del AFTER DELETE ON course_scheduling_config BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
        VALUES ('course_scheduling_config.deleted', 'course_scheduling_config', OLD.course_id, 'delete', audit_actor(), audit_ip(),
            json_object('course_id', OLD.course_id,
                'frequency_id', OLD.frequency_id, 'webinar_platform', OLD.webinar_platform,
                'tech_support', OLD.tech_support, 'facilitator_signup', OLD.facilitator_signup,
                'updated_at', OLD.updated_at));
    END");

    echo "  done.\n";

    // ── course_scheduling_notes ──
    echo "Renaming course_scheduling_notes.CourseID -> course_id, Note -> note...\n";

    $db->exec("DROP TRIGGER IF EXISTS audit_course_scheduling_notes_ins");
    $db->exec("DROP TRIGGER IF EXISTS audit_course_scheduling_notes_upd");
    $db->exec("DROP TRIGGER IF EXISTS audit_course_scheduling_notes_del");
    $db->exec("DROP INDEX IF EXISTS idx_course_scheduling_notes_courseid");

    $db->exec("ALTER TABLE course_scheduling_notes RENAME COLUMN CourseID TO course_id");
    $db->exec("ALTER TABLE course_scheduling_notes RENAME COLUMN Note TO note");

    $db->exec("CREATE INDEX idx_course_scheduling_notes_course_id ON course_scheduling_notes(course_id)");

    $db->exec("CREATE TRIGGER audit_course_scheduling_notes_ins AFTER INSERT ON course_scheduling_notes BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
        VALUES ('course_scheduling_notes.inserted', 'course_scheduling_notes', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
            json_object('id', NEW.id, 'course_id', NEW.course_id, 'note', NEW.note,
                'created_by_id', NEW.created_by_id, 'created_at', NEW.created_at, 'updated_at', NEW.updated_at));
    END");
    $db->exec("CREATE TRIGGER audit_course_scheduling_notes_upd AFTER UPDATE ON course_scheduling_notes BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
        VALUES ('course_scheduling_notes.updated', 'course_scheduling_notes', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
            audit_diff(
                json_object('id', OLD.id, 'course_id', OLD.course_id, 'note', OLD.note,
                    'created_by_id', OLD.created_by_id, 'created_at', OLD.created_at, 'updated_at', OLD.updated_at),
                json_object('id', NEW.id, 'course_id', NEW.course_id, 'note', NEW.note,
                    'created_by_id', NEW.created_by_id, 'created_at', NEW.created_at, 'updated_at', NEW.updated_at)));
    END");
    $db->exec("CREATE TRIGGER audit_course_scheduling_notes_del AFTER DELETE ON course_scheduling_notes BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
        VALUES ('course_scheduling_notes.deleted', 'course_scheduling_notes', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
            json_object('id', OLD.id, 'course_id', OLD.course_id, 'note', OLD.note,
                'created_by_id', OLD.created_by_id, 'created_at', OLD.created_at, 'updated_at', OLD.updated_at));
    END");

    echo "  done.\n";

    // ── scheduling_classes ──
    echo "Renaming scheduling_classes.CourseID -> course_id...\n";

    $db->exec("DROP TRIGGER IF EXISTS audit_scheduling_classes_ins");
    $db->exec("DROP TRIGGER IF EXISTS audit_scheduling_classes_upd");
    $db->exec("DROP TRIGGER IF EXISTS audit_scheduling_classes_del");

    $db->exec("ALTER TABLE scheduling_classes RENAME COLUMN CourseID TO course_id");

    $db->exec("CREATE TRIGGER audit_scheduling_classes_ins AFTER INSERT ON scheduling_classes BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
        VALUES ('scheduling_classes.inserted', 'scheduling_classes', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
            json_object('id', NEW.id, 'term_id', NEW.term_id, 'course_id', NEW.course_id,
                'start_date', NEW.start_date, 'start_time', NEW.start_time, 'end_time', NEW.end_time,
                'time_slot', NEW.time_slot, 'delivery_method', NEW.delivery_method,
                'dedicated', NEW.dedicated, 'venue_city', NEW.venue_city,
                'webinar_link', NEW.webinar_link, 'platform', NEW.platform,
                'min_enroll', NEW.min_enroll, 'max_enroll', NEW.max_enroll,
                'notes', NEW.notes, 'series_id', NEW.series_id,
                'created_by', NEW.created_by, 'created_at', NEW.created_at, 'updated_at', NEW.updated_at));
    END");
    $db->exec("CREATE TRIGGER audit_scheduling_classes_upd AFTER UPDATE ON scheduling_classes BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
        VALUES ('scheduling_classes.updated', 'scheduling_classes', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
            audit_diff(
                json_object('id', OLD.id, 'term_id', OLD.term_id, 'course_id', OLD.course_id,
                    'start_date', OLD.start_date, 'start_time', OLD.start_time, 'end_time', OLD.end_time,
                    'time_slot', OLD.time_slot, 'delivery_method', OLD.delivery_method,
                    'dedicated', OLD.dedicated, 'venue_city', OLD.venue_city,
                    'webinar_link', OLD.webinar_link, 'platform', OLD.platform,
                    'min_enroll', OLD.min_enroll, 'max_enroll', OLD.max_enroll,
                    'notes', OLD.notes, 'series_id', OLD.series_id,
                    'created_by', OLD.created_by, 'created_at', OLD.created_at, 'updated_at', OLD.updated_at),
                json_object('id', NEW.id, 'term_id', NEW.term_id, 'course_id', NEW.course_id,
                    'start_date', NEW.start_date, 'start_time', NEW.start_time, 'end_time', NEW.end_time,
                    'time_slot', NEW.time_slot, 'delivery_method', NEW.delivery_method,
                    'dedicated', NEW.dedicated, 'venue_city', NEW.venue_city,
                    'webinar_link', NEW.webinar_link, 'platform', NEW.platform,
                    'min_enroll', NEW.min_enroll, 'max_enroll', NEW.max_enroll,
                    'notes', NEW.notes, 'series_id', NEW.series_id,
                    'created_by', NEW.created_by, 'created_at', NEW.created_at, 'updated_at', NEW.updated_at)));
    END");
    $db->exec("CREATE TRIGGER audit_scheduling_classes_del AFTER DELETE ON scheduling_classes BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
        VALUES ('scheduling_classes.deleted', 'scheduling_classes', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
            json_object('id', OLD.id, 'term_id', OLD.term_id, 'course_id', OLD.course_id,
                'start_date', OLD.start_date, 'start_time', OLD.start_time, 'end_time', OLD.end_time,
                'time_slot', OLD.time_slot, 'delivery_method', OLD.delivery_method,
                'dedicated', OLD.dedicated, 'venue_city', OLD.venue_city,
                'webinar_link', OLD.webinar_link, 'platform', OLD.platform,
                'min_enroll', OLD.min_enroll, 'max_enroll', OLD.max_enroll,
                'notes', OLD.notes, 'series_id', OLD.series_id,
                'created_by', OLD.created_by, 'created_at', OLD.created_at, 'updated_at', OLD.updated_at));
    END");

    echo "  done.\n";

    $db->commit();
} catch (\Throwable $e) {
    $db->rollBack();
    fwrite(STDERR, "Migration failed: " . $e->getMessage() . "\n");
    exit(1);
}

$db->exec('PRAGMA foreign_keys = ON');

// Verify
echo "\nVerification:\n";
echo "  scheduling_classes.course_id exists: " . (columnExists($db, 'scheduling_classes', 'course_id') ? 'yes' : 'NO') . "\n";
echo "  course_scheduling_config.course_id exists: " . (columnExists($db, 'course_scheduling_config', 'course_id') ? 'yes' : 'NO') . "\n";
echo "  course_scheduling_notes.course_id exists: " . (columnExists($db, 'course_scheduling_notes', 'course_id') ? 'yes' : 'NO') . "\n";
echo "  course_scheduling_notes.note exists: " . (columnExists($db, 'course_scheduling_notes', 'note') ? 'yes' : 'NO') . "\n";

$violations = $db->query("PRAGMA foreign_key_check")->fetchAll();
echo "  FK violations: " . count($violations) . "\n";

echo "Done.\n";
