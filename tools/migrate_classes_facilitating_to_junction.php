<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: move classes.Facilitating into a classes_people junction table.
 *
 * Mirrors the courses_people pattern. classes.Facilitating held one or more
 * IDIRs in a single text column (mostly single IDIR; 6 rows used comma/space
 * separation). The new shape is one row per facilitator per class with
 * Role='Facilitator', preserving FK integrity to people.id and matching the
 * courses_people junction.
 *
 * Backfill semantics:
 *   - Split the text on /[\s,]+/.
 *   - Look up person_id by IDIR (case-insensitive).
 *   - Skip values that don't resolve to a known person (the legacy text column
 *     accepted free-text, so some rows reference IDIRs that are no longer in
 *     `people`; those are silently dropped — the historical text payload is
 *     preserved in audit_log).
 *   - Date is set to empty string for backfilled rows (we don't know when the
 *     assignment was originally made; the composite PK still works).
 *
 * Steps:
 *   1. Create classes_people table + indexes (if missing).
 *   2. Create classes_people audit triggers (if missing).
 *   3. Backfill from classes.Facilitating.
 *   4. Drop the three classes audit triggers (they reference Facilitating).
 *   5. Drop classes.Facilitating column.
 *   6. Recreate the audit triggers without Facilitating.
 *
 * Run once:  php tools/migrate_classes_facilitating_to_junction.php
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    fwrite(STDERR, "Database not found at $dbFile\n");
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$columns = $db->query("PRAGMA table_info(classes)")->fetchAll(PDO::FETCH_ASSOC);
$columnNames = array_column($columns, 'name');

if (!in_array('Facilitating', $columnNames, true)) {
    echo "Column already removed; nothing to do.\n";
    exit(0);
}

$tables = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='classes_people'")->fetchAll();
$hasJunction = !empty($tables);

$db->beginTransaction();

try {
    if (!$hasJunction) {
        echo "Creating classes_people table...\n";
        $db->exec(<<<'SQL'
CREATE TABLE classes_people (
    ClassID TEXT,
    Role TEXT,
    person_id INTEGER NOT NULL REFERENCES people(id),
    Date TEXT,
    ended_at TEXT,
    PRIMARY KEY (ClassID, person_id, Role, Date),
    FOREIGN KEY (ClassID) REFERENCES classes(ClassID)
)
SQL);
        $db->exec("CREATE INDEX idx_classes_people_active ON classes_people(ClassID, Role) WHERE ended_at IS NULL");
        $db->exec("CREATE INDEX idx_classes_people_person_id ON classes_people(person_id)");
        $db->exec("CREATE INDEX idx_classes_people_classid ON classes_people(ClassID)");
    }

    // Audit triggers for classes_people reference audit_actor()/audit_ip(), which
    // are registered on the live PDO connection but not in this CLI script. We
    // create the triggers AFTER the backfill (and after the classes audit
    // triggers are recreated below) so they don't fire during this migration.
    echo "Backfilling classes_people from classes.Facilitating...\n";

    $rows = $db->query(
        "SELECT ClassID, Facilitating FROM classes WHERE Facilitating IS NOT NULL AND TRIM(Facilitating) != ''"
    )->fetchAll(PDO::FETCH_ASSOC);

    $lookup = $db->prepare("SELECT id FROM people WHERE IDIR = ? COLLATE NOCASE");
    $insert = $db->prepare(
        "INSERT OR IGNORE INTO classes_people (ClassID, person_id, Role, Date) VALUES (?, ?, 'Facilitator', '')"
    );

    $migrated = 0;
    $unknown = 0;
    foreach ($rows as $row) {
        $idirs = preg_split('/[\s,]+/', trim($row['Facilitating'])) ?: [];
        foreach ($idirs as $idir) {
            $idir = trim($idir);
            if ($idir === '') {
                continue;
            }
            $lookup->execute([$idir]);
            $personId = $lookup->fetchColumn();
            if ($personId === false) {
                $unknown++;
                continue;
            }
            $insert->execute([$row['ClassID'], (int)$personId]);
            $migrated++;
        }
    }
    echo "  Migrated $migrated facilitator rows; $unknown unresolved IDIRs skipped.\n";

    echo "Dropping classes audit triggers...\n";
    $db->exec("DROP TRIGGER IF EXISTS audit_classes_ins");
    $db->exec("DROP TRIGGER IF EXISTS audit_classes_upd");
    $db->exec("DROP TRIGGER IF EXISTS audit_classes_del");

    echo "Dropping classes.Facilitating...\n";
    $db->exec("ALTER TABLE classes DROP COLUMN Facilitating");

    echo "Recreating classes audit triggers...\n";

    $db->exec(<<<'SQL'
CREATE TRIGGER audit_classes_ins AFTER INSERT ON classes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('classes.inserted', 'classes', NEW.ClassID, 'insert', audit_actor(), audit_ip(),
        json_patch(json_patch(
            json_object('ClassID', NEW.ClassID, 'Status', NEW.Status, 'Requested', NEW.Requested,
                'RequestedBy', NEW.RequestedBy, 'Dedicated', NEW.Dedicated, 'CourseID', NEW.CourseID,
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
                'Shipper', NEW.Shipper, 'Boxes', NEW.Boxes, 'Weight', NEW.Weight,
                'Courier', NEW.Courier, 'TrackingOut', NEW.TrackingOut)),
            json_object('TrackingIn', NEW.TrackingIn,
                'AttendanceReturned', NEW.AttendanceReturned, 'EvaluationsReturned', NEW.EvaluationsReturned,
                'VenueNotified', NEW.VenueNotified, 'Modified', NEW.Modified, 'ModifiedBy', NEW.ModifiedBy,
                'Assigned', NEW.Assigned, 'DeliveryMethod', NEW.DeliveryMethod,
                'CourseCategory', NEW.CourseCategory, 'Region', NEW.Region, 'CheckedBy', NEW.CheckedBy,
                'ShippingStatus', NEW.ShippingStatus, 'PickupIn', NEW.PickupIn,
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
                    'RequestedBy', OLD.RequestedBy, 'Dedicated', OLD.Dedicated, 'CourseID', OLD.CourseID,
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
                    'Shipper', OLD.Shipper, 'Boxes', OLD.Boxes, 'Weight', OLD.Weight,
                    'Courier', OLD.Courier, 'TrackingOut', OLD.TrackingOut)),
                json_object('TrackingIn', OLD.TrackingIn,
                    'AttendanceReturned', OLD.AttendanceReturned, 'EvaluationsReturned', OLD.EvaluationsReturned,
                    'VenueNotified', OLD.VenueNotified, 'Modified', OLD.Modified, 'ModifiedBy', OLD.ModifiedBy,
                    'Assigned', OLD.Assigned, 'DeliveryMethod', OLD.DeliveryMethod,
                    'CourseCategory', OLD.CourseCategory, 'Region', OLD.Region, 'CheckedBy', OLD.CheckedBy,
                    'ShippingStatus', OLD.ShippingStatus, 'PickupIn', OLD.PickupIn,
                    'venueCost', OLD.venueCost, 'venueBEO', OLD.venueBEO,
                    'StartTime', OLD.StartTime, 'EndTime', OLD.EndTime, 'CourseColor', OLD.CourseColor,
                    'EvaluationsSent', OLD.EvaluationsSent, 'EvaluationsLink', OLD.EvaluationsLink)),
            json_patch(json_patch(
                json_object('ClassID', NEW.ClassID, 'Status', NEW.Status, 'Requested', NEW.Requested,
                    'RequestedBy', NEW.RequestedBy, 'Dedicated', NEW.Dedicated, 'CourseID', NEW.CourseID,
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
                    'Shipper', NEW.Shipper, 'Boxes', NEW.Boxes, 'Weight', NEW.Weight,
                    'Courier', NEW.Courier, 'TrackingOut', NEW.TrackingOut)),
                json_object('TrackingIn', NEW.TrackingIn,
                    'AttendanceReturned', NEW.AttendanceReturned, 'EvaluationsReturned', NEW.EvaluationsReturned,
                    'VenueNotified', NEW.VenueNotified, 'Modified', NEW.Modified, 'ModifiedBy', NEW.ModifiedBy,
                    'Assigned', NEW.Assigned, 'DeliveryMethod', NEW.DeliveryMethod,
                    'CourseCategory', NEW.CourseCategory, 'Region', NEW.Region, 'CheckedBy', NEW.CheckedBy,
                    'ShippingStatus', NEW.ShippingStatus, 'PickupIn', NEW.PickupIn,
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
                'RequestedBy', OLD.RequestedBy, 'Dedicated', OLD.Dedicated, 'CourseID', OLD.CourseID,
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
                'Shipper', OLD.Shipper, 'Boxes', OLD.Boxes, 'Weight', OLD.Weight,
                'Courier', OLD.Courier, 'TrackingOut', OLD.TrackingOut)),
            json_object('TrackingIn', OLD.TrackingIn,
                'AttendanceReturned', OLD.AttendanceReturned, 'EvaluationsReturned', OLD.EvaluationsReturned,
                'VenueNotified', OLD.VenueNotified, 'Modified', OLD.Modified, 'ModifiedBy', OLD.ModifiedBy,
                'Assigned', OLD.Assigned, 'DeliveryMethod', OLD.DeliveryMethod,
                'CourseCategory', OLD.CourseCategory, 'Region', OLD.Region, 'CheckedBy', OLD.CheckedBy,
                'ShippingStatus', OLD.ShippingStatus, 'PickupIn', OLD.PickupIn,
                'venueCost', OLD.venueCost, 'venueBEO', OLD.venueBEO,
                'StartTime', OLD.StartTime, 'EndTime', OLD.EndTime, 'CourseColor', OLD.CourseColor,
                'EvaluationsSent', OLD.EvaluationsSent, 'EvaluationsLink', OLD.EvaluationsLink)));
END
SQL);

    echo "Creating classes_people audit triggers...\n";
    $db->exec(<<<'SQL'
CREATE TRIGGER IF NOT EXISTS audit_classes_people_ins AFTER INSERT ON classes_people BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('classes_people.inserted', 'classes_people', NEW.ClassID || ':' || CAST(NEW.person_id AS TEXT), 'insert',
        audit_actor(), audit_ip(),
        json_object('ClassID', NEW.ClassID, 'Role', NEW.Role, 'person_id', NEW.person_id,
            'Date', NEW.Date, 'ended_at', NEW.ended_at));
END
SQL);
    $db->exec(<<<'SQL'
CREATE TRIGGER IF NOT EXISTS audit_classes_people_upd AFTER UPDATE ON classes_people BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('classes_people.updated', 'classes_people', NEW.ClassID || ':' || CAST(NEW.person_id AS TEXT), 'update',
        audit_actor(), audit_ip(),
        audit_diff(
            json_object('ClassID', OLD.ClassID, 'Role', OLD.Role, 'person_id', OLD.person_id,
                'Date', OLD.Date, 'ended_at', OLD.ended_at),
            json_object('ClassID', NEW.ClassID, 'Role', NEW.Role, 'person_id', NEW.person_id,
                'Date', NEW.Date, 'ended_at', NEW.ended_at)));
END
SQL);
    $db->exec(<<<'SQL'
CREATE TRIGGER IF NOT EXISTS audit_classes_people_del AFTER DELETE ON classes_people BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('classes_people.deleted', 'classes_people', OLD.ClassID || ':' || CAST(OLD.person_id AS TEXT), 'delete',
        audit_actor(), audit_ip(),
        json_object('ClassID', OLD.ClassID, 'Role', OLD.Role, 'person_id', OLD.person_id,
            'Date', OLD.Date, 'ended_at', OLD.ended_at));
END
SQL);

    $db->commit();
    echo "Done.\n";
} catch (\Throwable $e) {
    $db->rollBack();
    fwrite(STDERR, "Migration failed: " . $e->getMessage() . "\n");
    exit(1);
}
