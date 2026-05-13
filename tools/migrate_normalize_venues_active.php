<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: normalize venues.Active from TEXT 'TRUE'/'FALSE' to INTEGER 0/1.
 *
 * Current dev data: 261 'TRUE', 45 'FALSE', 0 NULL or other.
 *
 * New shape: INTEGER NOT NULL DEFAULT 0 CHECK(Active IN (0, 1)).
 *
 * Read sites (class_edit.php, venues.php) updated to use integer comparisons.
 * api/venues.php gains a small coerceVenuesActive() helper that accepts the
 * legacy 'TRUE'/'FALSE' strings as well as 0/1, so any external API client
 * passing the old shape continues to work.
 *
 * SQLite doesn't allow column-type changes in place — table rebuild required.
 * classes.VenueID FKs into venues so FKs are disabled around the rebuild.
 *
 * Run once:  php tools/migrate_normalize_venues_active.php
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    fwrite(STDERR, "Database not found at $dbFile\n");
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$existingSql = $db->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='venues'")->fetchColumn();
if ($existingSql === false) {
    fwrite(STDERR, "venues table not found\n");
    exit(1);
}

if (preg_match('/Active\s+INTEGER[^,]*CHECK/i', $existingSql)) {
    echo "venues.Active already normalized; nothing to do.\n";
    exit(0);
}

$unmappable = $db->query(
    "SELECT COUNT(*) FROM venues WHERE Active IS NOT NULL "
    . "AND Active NOT IN ('TRUE', 'FALSE', '1', '0', 1, 0)"
)->fetchColumn();
if ($unmappable > 0) {
    fwrite(STDERR, "Refusing to rebuild: $unmappable rows have Active values that don't map cleanly to 0/1.\n");
    fwrite(STDERR, "Inspect with: SELECT DISTINCT Active FROM venues;\n");
    exit(1);
}

$db->exec('PRAGMA foreign_keys = OFF');
$db->beginTransaction();

try {
    echo "Dropping venues audit triggers...\n";
    $db->exec("DROP TRIGGER IF EXISTS audit_venues_ins");
    $db->exec("DROP TRIGGER IF EXISTS audit_venues_upd");
    $db->exec("DROP TRIGGER IF EXISTS audit_venues_del");

    echo "Creating venues_new with normalized Active column...\n";
    $db->exec(<<<'SQL'
CREATE TABLE venues_new (
    VenueID INTEGER PRIMARY KEY,
    VenueName TEXT,
    ContactName TEXT,
    BusinessPhone TEXT,
    Address TEXT,
    City TEXT,
    StateProvince TEXT,
    ZIPPostal TEXT,
    email TEXT,
    CancellationPolicy TEXT,
    Active INTEGER NOT NULL DEFAULT 0 CHECK(Active IN (0, 1)),
    UnionStatus TEXT,
    Region TEXT,
    Votes INTEGER
)
SQL);

    echo "Copying rows (TRUE→1, FALSE→0)...\n";
    $copied = $db->exec(<<<'SQL'
INSERT INTO venues_new (
    VenueID, VenueName, ContactName, BusinessPhone, Address, City,
    StateProvince, ZIPPostal, email, CancellationPolicy, Active,
    UnionStatus, Region, Votes
)
SELECT
    VenueID, VenueName, ContactName, BusinessPhone, Address, City,
    StateProvince, ZIPPostal, email, CancellationPolicy,
    CASE
        WHEN Active IN ('TRUE', '1', 1) THEN 1
        WHEN Active IN ('FALSE', '0', 0) THEN 0
        ELSE 0
    END AS Active,
    UnionStatus, Region, Votes
FROM venues
SQL);
    echo "  Copied $copied rows.\n";

    echo "Swapping tables...\n";
    $db->exec("DROP TABLE venues");
    $db->exec("ALTER TABLE venues_new RENAME TO venues");

    echo "Recreating audit triggers...\n";

    $db->exec(<<<'SQL'
CREATE TRIGGER audit_venues_ins AFTER INSERT ON venues BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('venues.inserted', 'venues', CAST(NEW.VenueID AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('VenueID', NEW.VenueID, 'VenueName', NEW.VenueName, 'ContactName', NEW.ContactName,
            'BusinessPhone', NEW.BusinessPhone, 'Address', NEW.Address, 'City', NEW.City,
            'StateProvince', NEW.StateProvince, 'ZIPPostal', NEW.ZIPPostal, 'email', NEW.email,
            'CancellationPolicy', NEW.CancellationPolicy, 'Active', NEW.Active,
            'UnionStatus', NEW.UnionStatus, 'Region', NEW.Region, 'Votes', NEW.Votes));
END
SQL);

    $db->exec(<<<'SQL'
CREATE TRIGGER audit_venues_upd AFTER UPDATE ON venues BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('venues.updated', 'venues', CAST(NEW.VenueID AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('VenueID', OLD.VenueID, 'VenueName', OLD.VenueName, 'ContactName', OLD.ContactName,
                'BusinessPhone', OLD.BusinessPhone, 'Address', OLD.Address, 'City', OLD.City,
                'StateProvince', OLD.StateProvince, 'ZIPPostal', OLD.ZIPPostal, 'email', OLD.email,
                'CancellationPolicy', OLD.CancellationPolicy, 'Active', OLD.Active,
                'UnionStatus', OLD.UnionStatus, 'Region', OLD.Region, 'Votes', OLD.Votes),
            json_object('VenueID', NEW.VenueID, 'VenueName', NEW.VenueName, 'ContactName', NEW.ContactName,
                'BusinessPhone', NEW.BusinessPhone, 'Address', NEW.Address, 'City', NEW.City,
                'StateProvince', NEW.StateProvince, 'ZIPPostal', NEW.ZIPPostal, 'email', NEW.email,
                'CancellationPolicy', NEW.CancellationPolicy, 'Active', NEW.Active,
                'UnionStatus', NEW.UnionStatus, 'Region', NEW.Region, 'Votes', NEW.Votes)));
END
SQL);

    $db->exec(<<<'SQL'
CREATE TRIGGER audit_venues_del AFTER DELETE ON venues BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('venues.deleted', 'venues', CAST(OLD.VenueID AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('VenueID', OLD.VenueID, 'VenueName', OLD.VenueName, 'ContactName', OLD.ContactName,
            'BusinessPhone', OLD.BusinessPhone, 'Address', OLD.Address, 'City', OLD.City,
            'StateProvince', OLD.StateProvince, 'ZIPPostal', OLD.ZIPPostal, 'email', OLD.email,
            'CancellationPolicy', OLD.CancellationPolicy, 'Active', OLD.Active,
            'UnionStatus', OLD.UnionStatus, 'Region', OLD.Region, 'Votes', OLD.Votes));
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
