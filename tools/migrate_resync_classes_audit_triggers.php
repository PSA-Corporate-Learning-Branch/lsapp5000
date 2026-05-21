<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Corrective migration: resync the three classes audit triggers to the current schema.
 *
 * The migrations that dropped/renamed legacy classes columns (Facilitating,
 * avAssigned, CheckedBy, Shipper, plus the Phase C person-FK conversions —
 * RequestedBy -> requested_by_person_id, Assigned -> assigned_person_id,
 * ModifiedBy -> modified_by_person_id) each recreated the audit triggers
 * with the right shape. On some databases those trigger recreations did not
 * actually land — the triggers still reference dropped/renamed columns.
 *
 * The drift is silent until something tries to validate triggers
 * (e.g. ALTER TABLE RENAME COLUMN on any FK-referenced table). Then SQLite
 * re-parses the stale trigger and errors out with "no such column: NEW.X".
 *
 * This script drops and recreates the three classes audit triggers from
 * the current canonical schema.sql definitions. It is a no-op on databases
 * that are already in sync.
 *
 * Trigger bodies must be kept in lockstep with database/schema.sql
 * lines around `CREATE TRIGGER audit_classes_ins|upd|del`. Whenever the
 * canonical triggers change, regenerate this file.
 *
 * Run once:  php tools/migrate_resync_classes_audit_triggers.php
 */

require_once __DIR__ . '/../includes/db_connection.php';

$current = $db->query("SELECT sql FROM sqlite_master WHERE type='trigger' AND name='audit_classes_ins'")->fetchColumn();

// Detect any reference to a dropped/renamed column. Each `NEW.<name>` or
// `OLD.<name>` token below corresponds to a column that the canonical
// schema no longer has on the classes table.
$staleMarkers = [
    'NEW.Facilitating', 'OLD.Facilitating',
    'NEW.avAssigned',   'OLD.avAssigned',
    'NEW.CheckedBy',    'OLD.CheckedBy',
    'NEW.Shipper',      'OLD.Shipper',
    'NEW.RequestedBy',  'OLD.RequestedBy',
    'NEW.Assigned',     'OLD.Assigned',
    'NEW.ModifiedBy',   'OLD.ModifiedBy',
];
$needsResync = false;
if ($current !== false) {
    foreach ($staleMarkers as $marker) {
        if (str_contains($current, $marker)) {
            $needsResync = true;
            break;
        }
    }
}

if (!$needsResync) {
    echo "Classes audit triggers already in sync; nothing to do.\n";
    exit(0);
}

$db->beginTransaction();

try {
    echo "Dropping stale classes audit triggers...\n";
    $db->exec("DROP TRIGGER IF EXISTS audit_classes_ins");
    $db->exec("DROP TRIGGER IF EXISTS audit_classes_upd");
    $db->exec("DROP TRIGGER IF EXISTS audit_classes_del");

    echo "Recreating classes audit triggers from canonical schema...\n";

    $db->exec(<<<'SQL'
CREATE TRIGGER audit_classes_ins AFTER INSERT ON classes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('classes.inserted', 'classes', NEW.ClassID, 'insert', audit_actor(), audit_ip(),
        json_patch(json_patch(
            json_object('ClassID', NEW.ClassID, 'Status', NEW.Status, 'Requested', NEW.Requested,
                'requested_by_person_id', NEW.requested_by_person_id, 'Dedicated', NEW.Dedicated, 'CourseID', NEW.CourseID,
                'CourseName', NEW.CourseName, 'ItemCode', NEW.ItemCode, 'StartDate', NEW.StartDate,
                'EndDate', NEW.EndDate, 'Times', NEW.Times, 'MinEnroll', NEW.MinEnroll,
                'MaxEnroll', NEW.MaxEnroll, 'ShipDate', NEW.ShipDate,
                'WebinarLink', NEW.WebinarLink, 'WebinarDate', NEW.WebinarDate, 'CourseDays', NEW.CourseDays,
                'Enrolled', NEW.Enrolled),
            json_object('ReservedSeats', NEW.ReservedSeats,
                'PendingApproval', NEW.PendingApproval, 'Waitlisted', NEW.Waitlisted,
                'Dropped', NEW.Dropped, 'VenueID', NEW.VenueID, 'VenueName', NEW.VenueName,
                'VenueCity', NEW.VenueCity, 'VenueAddress', NEW.VenueAddress,
                'VenuePostalCode', NEW.VenuePostalCode, 'VenueContactName', NEW.VenueContactName,
                'VenuePhone', NEW.VenuePhone, 'VenueEmail', NEW.VenueEmail,
                'VenueAttention', NEW.VenueAttention, 'RequestNotes', NEW.RequestNotes,
                'Boxes', NEW.Boxes, 'Weight', NEW.Weight,
                'Courier', NEW.Courier, 'TrackingOut', NEW.TrackingOut)),
            json_object('TrackingIn', NEW.TrackingIn,
                'AttendanceReturned', NEW.AttendanceReturned, 'EvaluationsReturned', NEW.EvaluationsReturned,
                'VenueNotified', NEW.VenueNotified, 'Modified', NEW.Modified, 'modified_by_person_id', NEW.modified_by_person_id,
                'assigned_person_id', NEW.assigned_person_id, 'DeliveryMethod', NEW.DeliveryMethod,
                'CourseCategory', NEW.CourseCategory, 'Region', NEW.Region,                'ShippingStatus', NEW.ShippingStatus, 'PickupIn', NEW.PickupIn,
                'venueCost', NEW.venueCost, 'venueBEO', NEW.venueBEO,
                'StartTime', NEW.StartTime, 'EndTime', NEW.EndTime, 'CourseColor', NEW.CourseColor,
                'EvaluationsSent', NEW.EvaluationsSent, 'EvaluationsLink', NEW.EvaluationsLink)));
END
SQL);

    $db->exec(<<<'SQL'
CREATE TRIGGER audit_classes_upd AFTER UPDATE ON classes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('classes.updated', 'classes', NEW.ClassID, 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_patch(json_patch(
                json_object('ClassID', OLD.ClassID, 'Status', OLD.Status, 'Requested', OLD.Requested,
                    'requested_by_person_id', OLD.requested_by_person_id, 'Dedicated', OLD.Dedicated, 'CourseID', OLD.CourseID,
                    'CourseName', OLD.CourseName, 'ItemCode', OLD.ItemCode, 'StartDate', OLD.StartDate,
                    'EndDate', OLD.EndDate, 'Times', OLD.Times, 'MinEnroll', OLD.MinEnroll,
                    'MaxEnroll', OLD.MaxEnroll, 'ShipDate', OLD.ShipDate,
                    'WebinarLink', OLD.WebinarLink, 'WebinarDate', OLD.WebinarDate, 'CourseDays', OLD.CourseDays,
                    'Enrolled', OLD.Enrolled),
                json_object('ReservedSeats', OLD.ReservedSeats,
                    'PendingApproval', OLD.PendingApproval, 'Waitlisted', OLD.Waitlisted,
                    'Dropped', OLD.Dropped, 'VenueID', OLD.VenueID, 'VenueName', OLD.VenueName,
                    'VenueCity', OLD.VenueCity, 'VenueAddress', OLD.VenueAddress,
                    'VenuePostalCode', OLD.VenuePostalCode, 'VenueContactName', OLD.VenueContactName,
                    'VenuePhone', OLD.VenuePhone, 'VenueEmail', OLD.VenueEmail,
                    'VenueAttention', OLD.VenueAttention, 'RequestNotes', OLD.RequestNotes,
                    'Boxes', OLD.Boxes, 'Weight', OLD.Weight,
                    'Courier', OLD.Courier, 'TrackingOut', OLD.TrackingOut)),
                json_object('TrackingIn', OLD.TrackingIn,
                    'AttendanceReturned', OLD.AttendanceReturned, 'EvaluationsReturned', OLD.EvaluationsReturned,
                    'VenueNotified', OLD.VenueNotified, 'Modified', OLD.Modified, 'modified_by_person_id', OLD.modified_by_person_id,
                    'assigned_person_id', OLD.assigned_person_id, 'DeliveryMethod', OLD.DeliveryMethod,
                    'CourseCategory', OLD.CourseCategory, 'Region', OLD.Region,                    'ShippingStatus', OLD.ShippingStatus, 'PickupIn', OLD.PickupIn,
                    'venueCost', OLD.venueCost, 'venueBEO', OLD.venueBEO,
                    'StartTime', OLD.StartTime, 'EndTime', OLD.EndTime, 'CourseColor', OLD.CourseColor,
                    'EvaluationsSent', OLD.EvaluationsSent, 'EvaluationsLink', OLD.EvaluationsLink)),
            json_patch(json_patch(
                json_object('ClassID', NEW.ClassID, 'Status', NEW.Status, 'Requested', NEW.Requested,
                    'requested_by_person_id', NEW.requested_by_person_id, 'Dedicated', NEW.Dedicated, 'CourseID', NEW.CourseID,
                    'CourseName', NEW.CourseName, 'ItemCode', NEW.ItemCode, 'StartDate', NEW.StartDate,
                    'EndDate', NEW.EndDate, 'Times', NEW.Times, 'MinEnroll', NEW.MinEnroll,
                    'MaxEnroll', NEW.MaxEnroll, 'ShipDate', NEW.ShipDate,
                    'WebinarLink', NEW.WebinarLink, 'WebinarDate', NEW.WebinarDate, 'CourseDays', NEW.CourseDays,
                    'Enrolled', NEW.Enrolled),
                json_object('ReservedSeats', NEW.ReservedSeats,
                    'PendingApproval', NEW.PendingApproval, 'Waitlisted', NEW.Waitlisted,
                    'Dropped', NEW.Dropped, 'VenueID', NEW.VenueID, 'VenueName', NEW.VenueName,
                    'VenueCity', NEW.VenueCity, 'VenueAddress', NEW.VenueAddress,
                    'VenuePostalCode', NEW.VenuePostalCode, 'VenueContactName', NEW.VenueContactName,
                    'VenuePhone', NEW.VenuePhone, 'VenueEmail', NEW.VenueEmail,
                    'VenueAttention', NEW.VenueAttention, 'RequestNotes', NEW.RequestNotes,
                    'Boxes', NEW.Boxes, 'Weight', NEW.Weight,
                    'Courier', NEW.Courier, 'TrackingOut', NEW.TrackingOut)),
                json_object('TrackingIn', NEW.TrackingIn,
                    'AttendanceReturned', NEW.AttendanceReturned, 'EvaluationsReturned', NEW.EvaluationsReturned,
                    'VenueNotified', NEW.VenueNotified, 'Modified', NEW.Modified, 'modified_by_person_id', NEW.modified_by_person_id,
                    'assigned_person_id', NEW.assigned_person_id, 'DeliveryMethod', NEW.DeliveryMethod,
                    'CourseCategory', NEW.CourseCategory, 'Region', NEW.Region,                    'ShippingStatus', NEW.ShippingStatus, 'PickupIn', NEW.PickupIn,
                    'venueCost', NEW.venueCost, 'venueBEO', NEW.venueBEO,
                    'StartTime', NEW.StartTime, 'EndTime', NEW.EndTime, 'CourseColor', NEW.CourseColor,
                    'EvaluationsSent', NEW.EvaluationsSent, 'EvaluationsLink', NEW.EvaluationsLink))));
END
SQL);

    $db->exec(<<<'SQL'
CREATE TRIGGER audit_classes_del AFTER DELETE ON classes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('classes.deleted', 'classes', OLD.ClassID, 'delete', audit_actor(), audit_ip(),
        json_patch(json_patch(
            json_object('ClassID', OLD.ClassID, 'Status', OLD.Status, 'Requested', OLD.Requested,
                'requested_by_person_id', OLD.requested_by_person_id, 'Dedicated', OLD.Dedicated, 'CourseID', OLD.CourseID,
                'CourseName', OLD.CourseName, 'ItemCode', OLD.ItemCode, 'StartDate', OLD.StartDate,
                'EndDate', OLD.EndDate, 'Times', OLD.Times, 'MinEnroll', OLD.MinEnroll,
                'MaxEnroll', OLD.MaxEnroll, 'ShipDate', OLD.ShipDate,
                'WebinarLink', OLD.WebinarLink, 'WebinarDate', OLD.WebinarDate, 'CourseDays', OLD.CourseDays,
                'Enrolled', OLD.Enrolled),
            json_object('ReservedSeats', OLD.ReservedSeats,
                'PendingApproval', OLD.PendingApproval, 'Waitlisted', OLD.Waitlisted,
                'Dropped', OLD.Dropped, 'VenueID', OLD.VenueID, 'VenueName', OLD.VenueName,
                'VenueCity', OLD.VenueCity, 'VenueAddress', OLD.VenueAddress,
                'VenuePostalCode', OLD.VenuePostalCode, 'VenueContactName', OLD.VenueContactName,
                'VenuePhone', OLD.VenuePhone, 'VenueEmail', OLD.VenueEmail,
                'VenueAttention', OLD.VenueAttention, 'RequestNotes', OLD.RequestNotes,
                'Boxes', OLD.Boxes, 'Weight', OLD.Weight,
                'Courier', OLD.Courier, 'TrackingOut', OLD.TrackingOut)),
            json_object('TrackingIn', OLD.TrackingIn,
                'AttendanceReturned', OLD.AttendanceReturned, 'EvaluationsReturned', OLD.EvaluationsReturned,
                'VenueNotified', OLD.VenueNotified, 'Modified', OLD.Modified, 'modified_by_person_id', OLD.modified_by_person_id,
                'assigned_person_id', OLD.assigned_person_id, 'DeliveryMethod', OLD.DeliveryMethod,
                'CourseCategory', OLD.CourseCategory, 'Region', OLD.Region,                'ShippingStatus', OLD.ShippingStatus, 'PickupIn', OLD.PickupIn,
                'venueCost', OLD.venueCost, 'venueBEO', OLD.venueBEO,
                'StartTime', OLD.StartTime, 'EndTime', OLD.EndTime, 'CourseColor', OLD.CourseColor,
                'EvaluationsSent', OLD.EvaluationsSent, 'EvaluationsLink', OLD.EvaluationsLink)));
END
SQL);

    $db->commit();
    echo "Done.\n";
} catch (\Throwable $e) {
    $db->rollBack();
    fwrite(STDERR, "Resync failed: " . $e->getMessage() . "\n");
    exit(1);
}
