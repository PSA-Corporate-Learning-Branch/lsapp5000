<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: add CHECK constraint on classes.Region.
 *
 * Restricts values to 'LM', 'NBC', 'SBC', 'VI' (plus NULL). 536 of 3,545 rows
 * have a value; all conform. The remaining 3,009 are NULL.
 *
 * Note: `classes.Region` is a coarser taxonomy than `venues.Region`. Cross-table
 * data shows venue.Region values like HG/CBC/NVI/SVI get rolled up to the 4
 * coarse codes when stored on the class — by design, since classes.* fields are
 * point-in-time delivery snapshots.
 *
 * SQLite doesn't allow adding a CHECK constraint in place — this is the
 * 12-step table rebuild. FKs disabled around the rebuild per SQLite docs.
 *
 * Run once:  php tools/migrate_add_classes_region_check.php
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    fwrite(STDERR, "Database not found at $dbFile\n");
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$existingSql = $db->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='classes'")->fetchColumn();
if ($existingSql === false) {
    fwrite(STDERR, "classes table not found\n");
    exit(1);
}

if (preg_match('/Region\s+TEXT\s+CHECK/i', $existingSql)) {
    echo "CHECK constraint already present on classes.Region; nothing to do.\n";
    exit(0);
}

$allowed = "('LM', 'NBC', 'SBC', 'VI')";
$invalid = $db->query(
    "SELECT COUNT(*) FROM classes WHERE Region IS NOT NULL AND Region NOT IN $allowed"
)->fetchColumn();
if ($invalid > 0) {
    fwrite(STDERR, "Refusing to rebuild: $invalid rows have Region values outside the new enum.\n");
    fwrite(STDERR, "Inspect with: SELECT DISTINCT Region FROM classes WHERE Region NOT IN $allowed;\n");
    exit(1);
}

$db->exec('PRAGMA foreign_keys = OFF');
$db->beginTransaction();

try {
    echo "Dropping triggers on classes...\n";
    $db->exec("DROP TRIGGER IF EXISTS audit_classes_ins");
    $db->exec("DROP TRIGGER IF EXISTS audit_classes_upd");
    $db->exec("DROP TRIGGER IF EXISTS audit_classes_del");

    echo "Dropping indexes on classes...\n";
    $db->exec("DROP INDEX IF EXISTS idx_classes_courseid");
    $db->exec("DROP INDEX IF EXISTS idx_classes_venueid");

    echo "Creating classes_new with CHECK constraint...\n";
    $db->exec(<<<'SQL'
CREATE TABLE classes_new (
    ClassID TEXT PRIMARY KEY,
    Status TEXT CHECK(Status IN ('Active', 'Inactive', 'Closed', 'Cancelled', 'Deleted', 'Pending', 'Requested', 'Concluded')),
    Requested TEXT,
    RequestedBy TEXT,
    Dedicated TEXT,
    CourseID TEXT,
    CourseName TEXT,
    ItemCode TEXT,
    StartDate TEXT,
    EndDate TEXT,
    Times TEXT,
    MinEnroll INTEGER,
    MaxEnroll INTEGER,
    ShipDate TEXT,
    WebinarLink TEXT,
    WebinarDate TEXT,
    CourseDays TEXT,
    Enrolled INTEGER,
    ReservedSeats INTEGER,
    PendingApproval INTEGER,
    Waitlisted INTEGER,
    Dropped INTEGER,
    VenueID INTEGER,
    VenueName TEXT,
    VenueCity TEXT,
    VenueAddress TEXT,
    VenuePostalCode TEXT,
    VenueContactName TEXT,
    VenuePhone TEXT,
    VenueEmail TEXT,
    VenueAttention TEXT,
    RequestNotes TEXT,
    Shipper TEXT,
    Boxes INTEGER,
    Weight REAL,
    Courier TEXT,
    TrackingOut TEXT,
    TrackingIn TEXT,
    AttendanceReturned TEXT,
    EvaluationsReturned TEXT,
    VenueNotified TEXT,
    Modified TEXT,
    ModifiedBy TEXT,
    Assigned TEXT,
    DeliveryMethod TEXT,
    CourseCategory TEXT,
    Region TEXT CHECK(Region IN ('LM', 'NBC', 'SBC', 'VI')),
    CheckedBy TEXT,
    ShippingStatus TEXT,
    PickupIn TEXT,
    venueCost TEXT,
    venueBEO TEXT,
    StartTime TEXT,
    EndTime TEXT,
    CourseColor TEXT,
    EvaluationsSent TEXT,
    EvaluationsLink TEXT,
    FOREIGN KEY (CourseID) REFERENCES courses(CourseID),
    FOREIGN KEY (VenueID) REFERENCES venues(VenueID)
)
SQL);

    echo "Copying rows...\n";
    $copied = $db->exec("INSERT INTO classes_new SELECT * FROM classes");
    echo "  Copied $copied rows.\n";

    echo "Swapping tables...\n";
    $db->exec("DROP TABLE classes");
    $db->exec("ALTER TABLE classes_new RENAME TO classes");

    echo "Recreating indexes...\n";
    $db->exec("CREATE INDEX idx_classes_courseid ON classes(CourseID)");
    $db->exec("CREATE INDEX idx_classes_venueid ON classes(VenueID)");

    echo "Recreating audit triggers...\n";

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

    $db->commit();

    echo "Running PRAGMA foreign_key_check...\n";
    $fkProblems = $db->query("PRAGMA foreign_key_check")->fetchAll(PDO::FETCH_ASSOC);
    if (!empty($fkProblems)) {
        fwrite(STDERR, "Foreign key violations detected after rebuild:\n");
        foreach ($fkProblems as $row) {
            fwrite(STDERR, "  " . json_encode($row) . "\n");
        }
        exit(1);
    }

    $db->exec('PRAGMA foreign_keys = ON');
    echo "Done.\n";
} catch (\Throwable $e) {
    $db->rollBack();
    $db->exec('PRAGMA foreign_keys = ON');
    fwrite(STDERR, "Migration failed: " . $e->getMessage() . "\n");
    exit(1);
}
