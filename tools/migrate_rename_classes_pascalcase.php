<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Phase E.2 — rename `classes` PascalCase columns to snake_case
 * behind a compatibility view.
 *
 * Tracking: #83 (database normalization cleanup) — see
 * docs/assessments/overall-technical/database-normalization-review-addendum-2026-05-19.md
 *
 * Mirrors the Phase E.1 courses migration pattern (PR #109). What this does:
 *
 *   1. Renames the storage table `classes` -> `_classes`.
 *   2. Renames 52 PascalCase columns on `_classes` to snake_case (see
 *      $renames below). SQLite >=3.25 auto-updates the foreign keys in
 *      `classes_changes`, `classes_notes`, `classes_people` that reference
 *      them, so the child tables continue to FK into the renamed columns.
 *   3. Recreates the audit triggers (`audit_classes_ins/upd/del`) on
 *      `_classes` with snake_case JSON keys in the audit payload.
 *      Historical audit_log rows retain PascalCase keys.
 *   4. Creates a compatibility VIEW named `classes` that exposes the
 *      PascalCase column names existing PHP code expects.
 *   5. Creates `classes_view_insert/update/delete` INSTEAD OF triggers on
 *      that view so writes through `classes` route to `_classes`.
 *
 * Result: existing PHP that queries `SELECT ClassID FROM classes` or
 * writes to it continues to work unchanged. Readers/writers will be
 * migrated to `_classes` directly (snake_case columns) in follow-up
 * reader-batch PRs. Once everything is migrated, the view + INSTEAD OF
 * triggers can be dropped and `_classes` renamed back to `classes`.
 *
 * Run once: php tools/migrate_rename_classes_pascalcase.php
 */

require_once __DIR__ . '/../includes/db_connection.php';

// Idempotency check
$existingStorage = $db->query("SELECT type FROM sqlite_master WHERE name='_classes'")->fetchColumn();
if ($existingStorage === 'table') {
    echo "_classes already exists; migration appears complete.\n";
    exit(0);
}
$classesType = $db->query("SELECT type FROM sqlite_master WHERE name='classes'")->fetchColumn();
if ($classesType !== 'table') {
    fwrite(STDERR, "Expected `classes` to be a table; found: " . var_export($classesType, true) . "\n");
    exit(1);
}

// Column rename map. PascalCase columns only — three were already snake_cased
// by Phase C (#103/#104): requested_by_person_id, modified_by_person_id,
// assigned_person_id.
$renames = [
    'ClassID'             => 'class_id',
    'Status'              => 'status',
    'Requested'           => 'requested',
    'Dedicated'           => 'dedicated',
    'CourseID'            => 'course_id',
    'CourseName'          => 'course_name',
    'ItemCode'            => 'item_code',
    'StartDate'           => 'start_date',
    'EndDate'             => 'end_date',
    'Times'               => 'times',
    'MinEnroll'           => 'min_enroll',
    'MaxEnroll'           => 'max_enroll',
    'ShipDate'            => 'ship_date',
    'WebinarLink'         => 'webinar_link',
    'WebinarDate'         => 'webinar_date',
    'CourseDays'          => 'course_days',
    'Enrolled'            => 'enrolled',
    'ReservedSeats'       => 'reserved_seats',
    'PendingApproval'     => 'pending_approval',
    'Waitlisted'          => 'waitlisted',
    'Dropped'             => 'dropped',
    'VenueID'             => 'venue_id',
    'VenueName'           => 'venue_name',
    'VenueCity'           => 'venue_city',
    'VenueAddress'        => 'venue_address',
    'VenuePostalCode'     => 'venue_postal_code',
    'VenueContactName'    => 'venue_contact_name',
    'VenuePhone'          => 'venue_phone',
    'VenueEmail'          => 'venue_email',
    'VenueAttention'      => 'venue_attention',
    'RequestNotes'        => 'request_notes',
    'Boxes'               => 'boxes',
    'Weight'              => 'weight',
    'Courier'             => 'courier',
    'TrackingOut'         => 'tracking_out',
    'TrackingIn'          => 'tracking_in',
    'AttendanceReturned'  => 'attendance_returned',
    'EvaluationsReturned' => 'evaluations_returned',
    'VenueNotified'       => 'venue_notified',
    'Modified'            => 'modified',
    'DeliveryMethod'      => 'delivery_method',
    'CourseCategory'      => 'course_category',
    'Region'              => 'region',
    'ShippingStatus'      => 'shipping_status',
    'PickupIn'            => 'pickup_in',
    'venueCost'           => 'venue_cost',
    'venueBEO'            => 'venue_beo',
    'StartTime'           => 'start_time',
    'EndTime'             => 'end_time',
    'CourseColor'         => 'course_color',
    'EvaluationsSent'     => 'evaluations_sent',
    'EvaluationsLink'     => 'evaluations_link',
];

$db->beginTransaction();

try {
    echo "Dropping classes audit triggers...\n";
    $db->exec("DROP TRIGGER IF EXISTS audit_classes_ins");
    $db->exec("DROP TRIGGER IF EXISTS audit_classes_upd");
    $db->exec("DROP TRIGGER IF EXISTS audit_classes_del");

    echo "Renaming classes -> _classes (SQLite auto-rewrites FK refs in classes_changes/notes/people)...\n";
    $db->exec("ALTER TABLE classes RENAME TO _classes");

    echo "Renaming 52 columns on _classes...\n";
    foreach ($renames as $old => $new) {
        $db->exec("ALTER TABLE _classes RENAME COLUMN \"$old\" TO \"$new\"");
    }

    echo "Recreating audit triggers on _classes with snake_case JSON keys...\n";

    $db->exec(<<<'SQL'
CREATE TRIGGER audit_classes_ins AFTER INSERT ON _classes BEGIN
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
CREATE TRIGGER audit_classes_upd AFTER UPDATE ON _classes BEGIN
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
CREATE TRIGGER audit_classes_del AFTER DELETE ON _classes BEGIN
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

    echo "Creating compatibility VIEW classes -> _classes...\n";
    $db->exec(<<<'SQL'
CREATE VIEW classes AS
SELECT
    class_id AS ClassID,
    status AS Status,
    requested AS Requested,
    requested_by_person_id,
    dedicated AS Dedicated,
    course_id AS CourseID,
    course_name AS CourseName,
    item_code AS ItemCode,
    start_date AS StartDate,
    end_date AS EndDate,
    times AS Times,
    min_enroll AS MinEnroll,
    max_enroll AS MaxEnroll,
    ship_date AS ShipDate,
    webinar_link AS WebinarLink,
    webinar_date AS WebinarDate,
    course_days AS CourseDays,
    enrolled AS Enrolled,
    reserved_seats AS ReservedSeats,
    pending_approval AS PendingApproval,
    waitlisted AS Waitlisted,
    dropped AS Dropped,
    venue_id AS VenueID,
    venue_name AS VenueName,
    venue_city AS VenueCity,
    venue_address AS VenueAddress,
    venue_postal_code AS VenuePostalCode,
    venue_contact_name AS VenueContactName,
    venue_phone AS VenuePhone,
    venue_email AS VenueEmail,
    venue_attention AS VenueAttention,
    request_notes AS RequestNotes,
    boxes AS Boxes,
    weight AS Weight,
    courier AS Courier,
    tracking_out AS TrackingOut,
    tracking_in AS TrackingIn,
    attendance_returned AS AttendanceReturned,
    evaluations_returned AS EvaluationsReturned,
    venue_notified AS VenueNotified,
    modified AS Modified,
    modified_by_person_id,
    assigned_person_id,
    delivery_method AS DeliveryMethod,
    course_category AS CourseCategory,
    region AS Region,
    shipping_status AS ShippingStatus,
    pickup_in AS PickupIn,
    venue_cost AS venueCost,
    venue_beo AS venueBEO,
    start_time AS StartTime,
    end_time AS EndTime,
    course_color AS CourseColor,
    evaluations_sent AS EvaluationsSent,
    evaluations_link AS EvaluationsLink
FROM _classes
SQL);

    echo "Creating INSTEAD OF triggers on classes view...\n";
    $db->exec(<<<'SQL'
CREATE TRIGGER classes_view_insert INSTEAD OF INSERT ON classes
BEGIN
    INSERT INTO _classes (
        class_id, status, requested, requested_by_person_id, dedicated, course_id,
        course_name, item_code, start_date, end_date, times, min_enroll,
        max_enroll, ship_date, webinar_link, webinar_date, course_days, enrolled,
        reserved_seats, pending_approval, waitlisted, dropped, venue_id, venue_name,
        venue_city, venue_address, venue_postal_code, venue_contact_name, venue_phone,
        venue_email, venue_attention, request_notes, boxes, weight, courier,
        tracking_out, tracking_in, attendance_returned, evaluations_returned,
        venue_notified, modified, modified_by_person_id, assigned_person_id,
        delivery_method, course_category, region, shipping_status, pickup_in,
        venue_cost, venue_beo, start_time, end_time, course_color,
        evaluations_sent, evaluations_link
    ) VALUES (
        NEW.ClassID, NEW.Status, NEW.Requested, NEW.requested_by_person_id, NEW.Dedicated, NEW.CourseID,
        NEW.CourseName, NEW.ItemCode, NEW.StartDate, NEW.EndDate, NEW.Times, NEW.MinEnroll,
        NEW.MaxEnroll, NEW.ShipDate, NEW.WebinarLink, NEW.WebinarDate, NEW.CourseDays, NEW.Enrolled,
        NEW.ReservedSeats, NEW.PendingApproval, NEW.Waitlisted, NEW.Dropped, NEW.VenueID, NEW.VenueName,
        NEW.VenueCity, NEW.VenueAddress, NEW.VenuePostalCode, NEW.VenueContactName, NEW.VenuePhone,
        NEW.VenueEmail, NEW.VenueAttention, NEW.RequestNotes, NEW.Boxes, NEW.Weight, NEW.Courier,
        NEW.TrackingOut, NEW.TrackingIn, NEW.AttendanceReturned, NEW.EvaluationsReturned,
        NEW.VenueNotified, NEW.Modified, NEW.modified_by_person_id, NEW.assigned_person_id,
        NEW.DeliveryMethod, NEW.CourseCategory, NEW.Region, NEW.ShippingStatus, NEW.PickupIn,
        NEW.venueCost, NEW.venueBEO, NEW.StartTime, NEW.EndTime, NEW.CourseColor,
        NEW.EvaluationsSent, NEW.EvaluationsLink
    );
END
SQL);

    $db->exec(<<<'SQL'
CREATE TRIGGER classes_view_update INSTEAD OF UPDATE ON classes
BEGIN
    UPDATE _classes SET
        class_id = NEW.ClassID,
        status = NEW.Status,
        requested = NEW.Requested,
        requested_by_person_id = NEW.requested_by_person_id,
        dedicated = NEW.Dedicated,
        course_id = NEW.CourseID,
        course_name = NEW.CourseName,
        item_code = NEW.ItemCode,
        start_date = NEW.StartDate,
        end_date = NEW.EndDate,
        times = NEW.Times,
        min_enroll = NEW.MinEnroll,
        max_enroll = NEW.MaxEnroll,
        ship_date = NEW.ShipDate,
        webinar_link = NEW.WebinarLink,
        webinar_date = NEW.WebinarDate,
        course_days = NEW.CourseDays,
        enrolled = NEW.Enrolled,
        reserved_seats = NEW.ReservedSeats,
        pending_approval = NEW.PendingApproval,
        waitlisted = NEW.Waitlisted,
        dropped = NEW.Dropped,
        venue_id = NEW.VenueID,
        venue_name = NEW.VenueName,
        venue_city = NEW.VenueCity,
        venue_address = NEW.VenueAddress,
        venue_postal_code = NEW.VenuePostalCode,
        venue_contact_name = NEW.VenueContactName,
        venue_phone = NEW.VenuePhone,
        venue_email = NEW.VenueEmail,
        venue_attention = NEW.VenueAttention,
        request_notes = NEW.RequestNotes,
        boxes = NEW.Boxes,
        weight = NEW.Weight,
        courier = NEW.Courier,
        tracking_out = NEW.TrackingOut,
        tracking_in = NEW.TrackingIn,
        attendance_returned = NEW.AttendanceReturned,
        evaluations_returned = NEW.EvaluationsReturned,
        venue_notified = NEW.VenueNotified,
        modified = NEW.Modified,
        modified_by_person_id = NEW.modified_by_person_id,
        assigned_person_id = NEW.assigned_person_id,
        delivery_method = NEW.DeliveryMethod,
        course_category = NEW.CourseCategory,
        region = NEW.Region,
        shipping_status = NEW.ShippingStatus,
        pickup_in = NEW.PickupIn,
        venue_cost = NEW.venueCost,
        venue_beo = NEW.venueBEO,
        start_time = NEW.StartTime,
        end_time = NEW.EndTime,
        course_color = NEW.CourseColor,
        evaluations_sent = NEW.EvaluationsSent,
        evaluations_link = NEW.EvaluationsLink
    WHERE class_id = OLD.ClassID;
END
SQL);

    $db->exec(<<<'SQL'
CREATE TRIGGER classes_view_delete INSTEAD OF DELETE ON classes
BEGIN
    DELETE FROM _classes WHERE class_id = OLD.ClassID;
END
SQL);

    $db->commit();

    // Scope FK check to the child tables that reference _classes.class_id.
    // Unscoped PRAGMA foreign_key_check would surface pre-existing orphans
    // on unrelated tables (e.g., courses_people) that long predate FK
    // enforcement. Pre-existing orphans in classes_changes/notes/people are
    // reported as warnings (they predate this migration; the rename itself
    // succeeded) — they should be cleaned up via tools/cleanup_fk_orphans.php.
    echo "Running PRAGMA foreign_key_check(classes_changes/notes/people)...\n";
    $orphanCount = 0;
    foreach (['classes_changes', 'classes_notes', 'classes_people'] as $child) {
        $fkProblems = $db->query("PRAGMA foreign_key_check($child)")->fetchAll(PDO::FETCH_ASSOC);
        $classOrphans = array_filter($fkProblems, static fn($r) => ($r['parent'] ?? '') === '_classes');
        if (!empty($classOrphans)) {
            $count = count($classOrphans);
            $orphanCount += $count;
            fwrite(STDERR, "WARN: $count pre-existing $child orphan(s) point at deleted classes.\n");
        }
    }
    if ($orphanCount > 0) {
        fwrite(STDERR, "  Rename completed successfully. Clean up orphans separately with tools/cleanup_fk_orphans.php.\n");
    }

    echo "Done.\n";
} catch (\Throwable $e) {
    $db->rollBack();
    fwrite(STDERR, "Migration failed: " . $e->getMessage() . "\n");
    exit(1);
}
