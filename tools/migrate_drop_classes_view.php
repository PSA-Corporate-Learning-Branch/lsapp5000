<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Phase E.2 closeout migration: drop the `classes` compatibility view and
 * rename `_classes` -> `classes`.
 *
 * Tracking: #83 (database normalization cleanup) — see
 * docs/assessments/overall-technical/database-normalization-review-addendum-2026-05-19.md
 *
 * This is the final step of Phase E.2. After this runs, the schema is in
 * its end state: a single `classes` table with snake_case columns and no
 * compatibility view.
 *
 * Sequence (in one transaction):
 *   1. Drop INSTEAD OF triggers on the `classes` view
 *   2. Drop audit triggers (fire on `_classes`)
 *   3. Drop the `classes` view
 *   4. ALTER TABLE _classes RENAME TO classes
 *      (SQLite >=3.25 auto-updates FK references in classes_changes,
 *      classes_notes, classes_people that referenced `_classes(class_id)`;
 *      we're on 3.43+)
 *   5. Recreate audit triggers on `classes` with snake_case JSON keys
 *
 * Run once: php tools/migrate_drop_classes_view.php
 */

require_once __DIR__ . '/../includes/db_connection.php';

// ---------------------------------------------------------------------------
// Idempotency check
// ---------------------------------------------------------------------------
$viewExists = $db->query("SELECT type FROM sqlite_master WHERE name='classes'")->fetchColumn();
if ($viewExists === 'table') {
    echo "classes is already a table; closeout appears complete.\n";
    exit(0);
}
if ($viewExists !== 'view') {
    fwrite(STDERR, "Expected `classes` to be a view; found: " . var_export($viewExists, true) . "\n");
    exit(1);
}

$storageExists = $db->query("SELECT type FROM sqlite_master WHERE name='_classes'")->fetchColumn();
if ($storageExists !== 'table') {
    fwrite(STDERR, "Expected `_classes` storage table; found: " . var_export($storageExists, true) . "\n");
    exit(1);
}

$db->beginTransaction();

try {
    echo "Dropping INSTEAD OF triggers on classes view...\n";
    $db->exec("DROP TRIGGER IF EXISTS classes_view_insert");
    $db->exec("DROP TRIGGER IF EXISTS classes_view_update");
    $db->exec("DROP TRIGGER IF EXISTS classes_view_delete");

    echo "Dropping audit triggers on _classes...\n";
    $db->exec("DROP TRIGGER IF EXISTS audit_classes_ins");
    $db->exec("DROP TRIGGER IF EXISTS audit_classes_upd");
    $db->exec("DROP TRIGGER IF EXISTS audit_classes_del");

    echo "Dropping compatibility view `classes`...\n";
    $db->exec("DROP VIEW IF EXISTS classes");

    echo "Renaming _classes -> classes...\n";
    $db->exec("ALTER TABLE _classes RENAME TO classes");

    echo "Recreating audit triggers on `classes` with snake_case JSON keys...\n";
    recreateClassesAuditTriggers($db);

    $db->commit();
    echo "\nDone.\n";
} catch (Throwable $e) {
    $db->rollBack();
    fwrite(STDERR, "Migration failed: " . $e->getMessage() . "\n");
    exit(1);
}

/**
 * Recreate the three audit triggers on the renamed `classes` table.
 * JSON payloads are batched through json_patch to stay under SQLite's
 * 100-argument limit on json_object.
 */
function recreateClassesAuditTriggers(PDO $db): void
{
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
                'course_category', NEW.course_category, 'region', NEW.region, 'shipping_status', NEW.shipping_status, 'pickup_in', NEW.pickup_in,
                'venue_cost', NEW.venue_cost, 'venue_beo', NEW.venue_beo,
                'start_time', NEW.start_time, 'end_time', NEW.end_time, 'course_color', NEW.course_color,
                'evaluations_sent', NEW.evaluations_sent, 'evaluations_link', NEW.evaluations_link)));
END
SQL);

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
                    'course_category', OLD.course_category, 'region', OLD.region, 'shipping_status', OLD.shipping_status, 'pickup_in', OLD.pickup_in,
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
                    'course_category', NEW.course_category, 'region', NEW.region, 'shipping_status', NEW.shipping_status, 'pickup_in', NEW.pickup_in,
                    'venue_cost', NEW.venue_cost, 'venue_beo', NEW.venue_beo,
                    'start_time', NEW.start_time, 'end_time', NEW.end_time, 'course_color', NEW.course_color,
                    'evaluations_sent', NEW.evaluations_sent, 'evaluations_link', NEW.evaluations_link))));
END
SQL);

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
                'course_category', OLD.course_category, 'region', OLD.region, 'shipping_status', OLD.shipping_status, 'pickup_in', OLD.pickup_in,
                'venue_cost', OLD.venue_cost, 'venue_beo', OLD.venue_beo,
                'start_time', OLD.start_time, 'end_time', OLD.end_time, 'course_color', OLD.course_color,
                'evaluations_sent', OLD.evaluations_sent, 'evaluations_link', OLD.evaluations_link)));
END
SQL);
}
