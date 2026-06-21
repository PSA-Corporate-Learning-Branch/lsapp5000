<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Drop dead columns from classes and courses.
 *
 * Phase I of database normalization — removes columns that are no longer
 * read or written by any application code.
 *
 * From classes:  course_category
 * From courses:  min_max, class_times, path_lan, path_staging, path_nik
 *
 * SQLite 3.51 supports ALTER TABLE DROP COLUMN, but columns referenced in
 * triggers cannot be dropped. So we drop audit triggers first, drop the
 * columns, then recreate the triggers without the removed columns.
 *
 * Run once:  php tools/migrate_drop_dead_columns.php
 */

require_once __DIR__ . '/../includes/db_connection.php';

// ── Idempotency check ────────────────────────────────────────────────
// Check courses.path_lan — this is the last dead column still in schema.sql
// (kept there so migrate_existing_links.php can read it during fresh setup).
$courseCols = $db->query("PRAGMA table_info(courses)")->fetchAll(PDO::FETCH_ASSOC);
$courseColNames = array_column($courseCols, 'name');

if (!in_array('path_lan', $courseColNames, true)) {
    echo "Already migrated (courses.path_lan is gone); nothing to do.\n";
    exit(0);
}

$cols = $db->query("PRAGMA table_info(classes)")->fetchAll(PDO::FETCH_ASSOC);
$classesColNames = array_column($cols, 'name');
$hasClassCourseCategory = in_array('course_category', $classesColNames, true);

$db->exec('PRAGMA foreign_keys = OFF');
$db->beginTransaction();

try {
    // ═══════════════════════════════════════════════════════════════════
    // CLASSES — drop course_category (skip on fresh builds where schema
    // already omits it)
    // ═══════════════════════════════════════════════════════════════════
    if ($hasClassCourseCategory) {
        echo "--- classes: dropping course_category ---\n";

        echo "  Dropping audit triggers on classes...\n";
        $db->exec("DROP TRIGGER IF EXISTS audit_classes_ins");
        $db->exec("DROP TRIGGER IF EXISTS audit_classes_upd");
        $db->exec("DROP TRIGGER IF EXISTS audit_classes_del");

        echo "  ALTER TABLE classes DROP COLUMN course_category\n";
        $db->exec("ALTER TABLE classes DROP COLUMN course_category");

        echo "  Recreating audit triggers on classes (without course_category)...\n";

        // ── audit_classes_ins ─────────────────────────────────────────────
        $db->exec(<<<'SQL'
CREATE TRIGGER audit_classes_ins AFTER INSERT ON classes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('classes.inserted', 'classes', NEW.class_id, 'insert', audit_actor(), audit_ip(),
        json_patch(json_patch(
            json_object('class_id', NEW.class_id, 'status', NEW.status, 'requested', NEW.requested,
                'requested_by_person_id', NEW.requested_by_person_id, 'dedicated', NEW.dedicated, 'course_id', NEW.course_id,
                'course_name', NEW.course_name, 'item_code', NEW.item_code, 'start_date', NEW.start_date,
                'end_date', NEW.end_date, 'times', NEW.times, 'min_enroll', NEW.min_enroll,
                'max_enroll', NEW.max_enroll, 'ship_date', NEW.ship_date,
                'webinar_link', NEW.webinar_link, 'webinar_date', NEW.webinar_date, 'course_days', NEW.course_days,
                'enrolled', NEW.enrolled),
            json_object('reserved_seats', NEW.reserved_seats,
                'pending_approval', NEW.pending_approval, 'waitlisted', NEW.waitlisted,
                'dropped', NEW.dropped, 'venue_id', NEW.venue_id, 'venue_name', NEW.venue_name,
                'venue_city', NEW.venue_city, 'venue_address', NEW.venue_address,
                'venue_postal_code', NEW.venue_postal_code, 'venue_contact_name', NEW.venue_contact_name,
                'venue_phone', NEW.venue_phone, 'venue_email', NEW.venue_email,
                'venue_attention', NEW.venue_attention, 'request_notes', NEW.request_notes,
                'boxes', NEW.boxes, 'weight', NEW.weight,
                'courier', NEW.courier, 'tracking_out', NEW.tracking_out)),
            json_object('tracking_in', NEW.tracking_in,
                'attendance_returned', NEW.attendance_returned, 'evaluations_returned', NEW.evaluations_returned,
                'venue_notified', NEW.venue_notified, 'modified', NEW.modified, 'modified_by_person_id', NEW.modified_by_person_id,
                'assigned_person_id', NEW.assigned_person_id, 'delivery_method', NEW.delivery_method,
                'region', NEW.region, 'shipping_status', NEW.shipping_status, 'pickup_in', NEW.pickup_in,
                'venue_cost', NEW.venue_cost, 'venue_beo', NEW.venue_beo,
                'start_time', NEW.start_time, 'end_time', NEW.end_time, 'course_color', NEW.course_color,
                'evaluations_sent', NEW.evaluations_sent, 'evaluations_link', NEW.evaluations_link)));
END
SQL);

        // ── audit_classes_upd ─────────────────────────────────────────────
        $db->exec(<<<'SQL'
CREATE TRIGGER audit_classes_upd AFTER UPDATE ON classes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('classes.updated', 'classes', NEW.class_id, 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_patch(json_patch(
                json_object('class_id', OLD.class_id, 'status', OLD.status, 'requested', OLD.requested,
                    'requested_by_person_id', OLD.requested_by_person_id, 'dedicated', OLD.dedicated, 'course_id', OLD.course_id,
                    'course_name', OLD.course_name, 'item_code', OLD.item_code, 'start_date', OLD.start_date,
                    'end_date', OLD.end_date, 'times', OLD.times, 'min_enroll', OLD.min_enroll,
                    'max_enroll', OLD.max_enroll, 'ship_date', OLD.ship_date,
                    'webinar_link', OLD.webinar_link, 'webinar_date', OLD.webinar_date, 'course_days', OLD.course_days,
                    'enrolled', OLD.enrolled),
                json_object('reserved_seats', OLD.reserved_seats,
                    'pending_approval', OLD.pending_approval, 'waitlisted', OLD.waitlisted,
                    'dropped', OLD.dropped, 'venue_id', OLD.venue_id, 'venue_name', OLD.venue_name,
                    'venue_city', OLD.venue_city, 'venue_address', OLD.venue_address,
                    'venue_postal_code', OLD.venue_postal_code, 'venue_contact_name', OLD.venue_contact_name,
                    'venue_phone', OLD.venue_phone, 'venue_email', OLD.venue_email,
                    'venue_attention', OLD.venue_attention, 'request_notes', OLD.request_notes,
                    'boxes', OLD.boxes, 'weight', OLD.weight,
                    'courier', OLD.courier, 'tracking_out', OLD.tracking_out)),
                json_object('tracking_in', OLD.tracking_in,
                    'attendance_returned', OLD.attendance_returned, 'evaluations_returned', OLD.evaluations_returned,
                    'venue_notified', OLD.venue_notified, 'modified', OLD.modified, 'modified_by_person_id', OLD.modified_by_person_id,
                    'assigned_person_id', OLD.assigned_person_id, 'delivery_method', OLD.delivery_method,
                    'region', OLD.region, 'shipping_status', OLD.shipping_status, 'pickup_in', OLD.pickup_in,
                    'venue_cost', OLD.venue_cost, 'venue_beo', OLD.venue_beo,
                    'start_time', OLD.start_time, 'end_time', OLD.end_time, 'course_color', OLD.course_color,
                    'evaluations_sent', OLD.evaluations_sent, 'evaluations_link', OLD.evaluations_link)),
            json_patch(json_patch(
                json_object('class_id', NEW.class_id, 'status', NEW.status, 'requested', NEW.requested,
                    'requested_by_person_id', NEW.requested_by_person_id, 'dedicated', NEW.dedicated, 'course_id', NEW.course_id,
                    'course_name', NEW.course_name, 'item_code', NEW.item_code, 'start_date', NEW.start_date,
                    'end_date', NEW.end_date, 'times', NEW.times, 'min_enroll', NEW.min_enroll,
                    'max_enroll', NEW.max_enroll, 'ship_date', NEW.ship_date,
                    'webinar_link', NEW.webinar_link, 'webinar_date', NEW.webinar_date, 'course_days', NEW.course_days,
                    'enrolled', NEW.enrolled),
                json_object('reserved_seats', NEW.reserved_seats,
                    'pending_approval', NEW.pending_approval, 'waitlisted', NEW.waitlisted,
                    'dropped', NEW.dropped, 'venue_id', NEW.venue_id, 'venue_name', NEW.venue_name,
                    'venue_city', NEW.venue_city, 'venue_address', NEW.venue_address,
                    'venue_postal_code', NEW.venue_postal_code, 'venue_contact_name', NEW.venue_contact_name,
                    'venue_phone', NEW.venue_phone, 'venue_email', NEW.venue_email,
                    'venue_attention', NEW.venue_attention, 'request_notes', NEW.request_notes,
                    'boxes', NEW.boxes, 'weight', NEW.weight,
                    'courier', NEW.courier, 'tracking_out', NEW.tracking_out)),
                json_object('tracking_in', NEW.tracking_in,
                    'attendance_returned', NEW.attendance_returned, 'evaluations_returned', NEW.evaluations_returned,
                    'venue_notified', NEW.venue_notified, 'modified', NEW.modified, 'modified_by_person_id', NEW.modified_by_person_id,
                    'assigned_person_id', NEW.assigned_person_id, 'delivery_method', NEW.delivery_method,
                    'region', NEW.region, 'shipping_status', NEW.shipping_status, 'pickup_in', NEW.pickup_in,
                    'venue_cost', NEW.venue_cost, 'venue_beo', NEW.venue_beo,
                    'start_time', NEW.start_time, 'end_time', NEW.end_time, 'course_color', NEW.course_color,
                    'evaluations_sent', NEW.evaluations_sent, 'evaluations_link', NEW.evaluations_link))));
END
SQL);

        // ── audit_classes_del ─────────────────────────────────────────────
        $db->exec(<<<'SQL'
CREATE TRIGGER audit_classes_del AFTER DELETE ON classes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('classes.deleted', 'classes', OLD.class_id, 'delete', audit_actor(), audit_ip(),
        json_patch(json_patch(
            json_object('class_id', OLD.class_id, 'status', OLD.status, 'requested', OLD.requested,
                'requested_by_person_id', OLD.requested_by_person_id, 'dedicated', OLD.dedicated, 'course_id', OLD.course_id,
                'course_name', OLD.course_name, 'item_code', OLD.item_code, 'start_date', OLD.start_date,
                'end_date', OLD.end_date, 'times', OLD.times, 'min_enroll', OLD.min_enroll,
                'max_enroll', OLD.max_enroll, 'ship_date', OLD.ship_date,
                'webinar_link', OLD.webinar_link, 'webinar_date', OLD.webinar_date, 'course_days', OLD.course_days,
                'enrolled', OLD.enrolled),
            json_object('reserved_seats', OLD.reserved_seats,
                'pending_approval', OLD.pending_approval, 'waitlisted', OLD.waitlisted,
                'dropped', OLD.dropped, 'venue_id', OLD.venue_id, 'venue_name', OLD.venue_name,
                'venue_city', OLD.venue_city, 'venue_address', OLD.venue_address,
                'venue_postal_code', OLD.venue_postal_code, 'venue_contact_name', OLD.venue_contact_name,
                'venue_phone', OLD.venue_phone, 'venue_email', OLD.venue_email,
                'venue_attention', OLD.venue_attention, 'request_notes', OLD.request_notes,
                'boxes', OLD.boxes, 'weight', OLD.weight,
                'courier', OLD.courier, 'tracking_out', OLD.tracking_out)),
            json_object('tracking_in', OLD.tracking_in,
                'attendance_returned', OLD.attendance_returned, 'evaluations_returned', OLD.evaluations_returned,
                'venue_notified', OLD.venue_notified, 'modified', OLD.modified, 'modified_by_person_id', OLD.modified_by_person_id,
                'assigned_person_id', OLD.assigned_person_id, 'delivery_method', OLD.delivery_method,
                'region', OLD.region, 'shipping_status', OLD.shipping_status, 'pickup_in', OLD.pickup_in,
                'venue_cost', OLD.venue_cost, 'venue_beo', OLD.venue_beo,
                'start_time', OLD.start_time, 'end_time', OLD.end_time, 'course_color', OLD.course_color,
                'evaluations_sent', OLD.evaluations_sent, 'evaluations_link', OLD.evaluations_link)));
END
SQL);
    } else {
        echo "--- classes: course_category already absent (fresh schema), skipping ---\n";
    }

    // ═══════════════════════════════════════════════════════════════════
    // COURSES — drop path_lan, path_staging, path_nik (and min_max,
    // class_times if still present on legacy databases)
    // ═══════════════════════════════════════════════════════════════════
    echo "\n--- courses: dropping dead columns ---\n";

    echo "  Dropping audit triggers on courses...\n";
    $db->exec("DROP TRIGGER IF EXISTS audit_courses_ins");
    $db->exec("DROP TRIGGER IF EXISTS audit_courses_upd");
    $db->exec("DROP TRIGGER IF EXISTS audit_courses_del");

    $deadCols = ['min_max', 'class_times', 'path_lan', 'path_staging', 'path_nik'];
    foreach ($deadCols as $col) {
        if (in_array($col, $courseColNames, true)) {
            echo "  ALTER TABLE courses DROP COLUMN $col\n";
            $db->exec("ALTER TABLE courses DROP COLUMN $col");
        }
    }

    echo "  Recreating audit triggers on courses (from database/schema.sql)...\n";
    // Recreate the courses audit triggers from the canonical schema.sql so this
    // migration never drifts from the live courses columns (it predated the
    // completion_model rename and the is_moodle retirement).
    $schemaForTriggers = file_get_contents(__DIR__ . '/../database/schema.sql');
    if ($schemaForTriggers === false) {
        throw new RuntimeException('Could not read database/schema.sql to recreate courses audit triggers.');
    }
    foreach (['ins', 'upd', 'del'] as $auditKind) {
        if (!preg_match('/CREATE TRIGGER audit_courses_' . $auditKind . '\b.*?\nEND;/s', $schemaForTriggers, $auditMatch)) {
            throw new RuntimeException("Could not locate audit_courses_{$auditKind} in schema.sql");
        }
        $db->exec($auditMatch[0]);
    }

    $db->commit();
    echo "\nCommitted.\n";
} catch (\Throwable $e) {
    $db->rollBack();
    $db->exec('PRAGMA foreign_keys = ON');
    fwrite(STDERR, "Migration failed: " . $e->getMessage() . "\n");
    exit(1);
}

// ── Verify columns are gone ──────────────────────────────────────────
echo "\nVerifying dropped columns...\n";

$classesColsAfter = array_column(
    $db->query("PRAGMA table_info(classes)")->fetchAll(PDO::FETCH_ASSOC),
    'name'
);
$coursesColsAfter = array_column(
    $db->query("PRAGMA table_info(courses)")->fetchAll(PDO::FETCH_ASSOC),
    'name'
);

$problems = [];
if (in_array('course_category', $classesColsAfter, true)) {
    $problems[] = 'classes.course_category still present';
}
foreach (['min_max', 'class_times', 'path_lan', 'path_staging', 'path_nik'] as $col) {
    if (in_array($col, $coursesColsAfter, true)) {
        $problems[] = "courses.$col still present";
    }
}

if (!empty($problems)) {
    fwrite(STDERR, "Verification FAILED:\n");
    foreach ($problems as $p) {
        fwrite(STDERR, "  - $p\n");
    }
    exit(1);
}

// ── Verify triggers exist ────────────────────────────────────────────
echo "Verifying triggers recreated...\n";
$triggers = $db->query(
    "SELECT name FROM sqlite_master WHERE type='trigger' AND (name LIKE 'audit_classes_%' OR name LIKE 'audit_courses_%') ORDER BY name"
)->fetchAll(PDO::FETCH_COLUMN);

$expected = ['audit_courses_del', 'audit_courses_ins', 'audit_courses_upd'];
if ($hasClassCourseCategory) {
    $expected = array_merge(
        ['audit_classes_del', 'audit_classes_ins', 'audit_classes_upd'],
        $expected
    );
}
$missing = array_diff($expected, $triggers);
if (!empty($missing)) {
    fwrite(STDERR, "Verification FAILED — missing triggers: " . implode(', ', $missing) . "\n");
    exit(1);
}

$db->exec('PRAGMA foreign_keys = ON');

echo "\nDone. Dropped 6 dead columns, recreated 6 audit triggers.\n";
echo "  classes:  -course_category\n";
echo "  courses:  -min_max, -class_times, -path_lan, -path_staging, -path_nik\n";
