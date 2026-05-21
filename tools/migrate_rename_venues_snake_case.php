<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Phase E.2 — venues: rename PascalCase columns to snake_case.
 *
 * Tracking: #83 (database normalization cleanup) — see
 * docs/assessments/overall-technical/database-normalization-review-addendum-2026-05-19.md
 *
 * After this runs, the venues table matches the canonical snake_case shape
 * defined in database/schema.sql. The classes.VenueID -> venues.venue_id
 * declared FK is auto-rewritten by SQLite (>= 3.25) on RENAME COLUMN.
 * Classes snapshot columns (classes.VenueName, classes.VenueCity, etc.)
 * are intentionally NOT renamed — they're point-in-time delivery snapshots
 * and belong to the future classes rename pass, not the venues table.
 *
 * Sequence (in one transaction):
 *   1. Drop venues audit triggers (they reference PascalCase columns)
 *   2. ALTER TABLE venues RENAME COLUMN ... x13
 *   3. Recreate audit triggers with snake_case json_object keys
 *
 * Idempotent: re-running is a no-op once venue_id exists.
 *
 * Run once:  php tools/migrate_rename_venues_snake_case.php
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    fwrite(STDERR, "Database not found at $dbFile\n");
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$columns = $db->query("PRAGMA table_info(venues)")->fetchAll(PDO::FETCH_ASSOC);
$columnNames = array_map(static fn($c) => $c['name'], $columns);

if (in_array('venue_id', $columnNames, true)) {
    echo "venues already snake_case; nothing to do.\n";
    exit(0);
}

if (!in_array('VenueID', $columnNames, true)) {
    fwrite(STDERR, "venues table not found in expected pre-rename shape (no VenueID column)\n");
    exit(1);
}

// Map: PascalCase -> snake_case. `email` is already lowercase, skipped.
$renames = [
    'VenueID'            => 'venue_id',
    'VenueName'          => 'venue_name',
    'ContactName'        => 'contact_name',
    'BusinessPhone'      => 'business_phone',
    'Address'            => 'address',
    'City'               => 'city',
    'StateProvince'      => 'state_province',
    'ZIPPostal'          => 'zip_postal',
    'CancellationPolicy' => 'cancellation_policy',
    'Active'             => 'active',
    'UnionStatus'        => 'union_status',
    'Region'             => 'region',
    'Votes'              => 'votes',
];

$db->beginTransaction();

try {
    echo "Dropping venues audit triggers...\n";
    $db->exec("DROP TRIGGER IF EXISTS audit_venues_ins");
    $db->exec("DROP TRIGGER IF EXISTS audit_venues_upd");
    $db->exec("DROP TRIGGER IF EXISTS audit_venues_del");

    echo "Renaming columns...\n";
    foreach ($renames as $old => $new) {
        $db->exec("ALTER TABLE venues RENAME COLUMN \"$old\" TO \"$new\"");
        echo "  $old -> $new\n";
    }

    echo "Recreating audit triggers with snake_case JSON keys...\n";

    $db->exec(<<<'SQL'
CREATE TRIGGER audit_venues_ins AFTER INSERT ON venues BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('venues.inserted', 'venues', CAST(NEW.venue_id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('venue_id', NEW.venue_id, 'venue_name', NEW.venue_name, 'contact_name', NEW.contact_name,
            'business_phone', NEW.business_phone, 'address', NEW.address, 'city', NEW.city,
            'state_province', NEW.state_province, 'zip_postal', NEW.zip_postal, 'email', NEW.email,
            'cancellation_policy', NEW.cancellation_policy, 'active', NEW.active,
            'union_status', NEW.union_status, 'region', NEW.region, 'votes', NEW.votes));
END
SQL);

    $db->exec(<<<'SQL'
CREATE TRIGGER audit_venues_upd AFTER UPDATE ON venues BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('venues.updated', 'venues', CAST(NEW.venue_id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('venue_id', OLD.venue_id, 'venue_name', OLD.venue_name, 'contact_name', OLD.contact_name,
                'business_phone', OLD.business_phone, 'address', OLD.address, 'city', OLD.city,
                'state_province', OLD.state_province, 'zip_postal', OLD.zip_postal, 'email', OLD.email,
                'cancellation_policy', OLD.cancellation_policy, 'active', OLD.active,
                'union_status', OLD.union_status, 'region', OLD.region, 'votes', OLD.votes),
            json_object('venue_id', NEW.venue_id, 'venue_name', NEW.venue_name, 'contact_name', NEW.contact_name,
                'business_phone', NEW.business_phone, 'address', NEW.address, 'city', NEW.city,
                'state_province', NEW.state_province, 'zip_postal', NEW.zip_postal, 'email', NEW.email,
                'cancellation_policy', NEW.cancellation_policy, 'active', NEW.active,
                'union_status', NEW.union_status, 'region', NEW.region, 'votes', NEW.votes)));
END
SQL);

    $db->exec(<<<'SQL'
CREATE TRIGGER audit_venues_del AFTER DELETE ON venues BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('venues.deleted', 'venues', CAST(OLD.venue_id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('venue_id', OLD.venue_id, 'venue_name', OLD.venue_name, 'contact_name', OLD.contact_name,
            'business_phone', OLD.business_phone, 'address', OLD.address, 'city', OLD.city,
            'state_province', OLD.state_province, 'zip_postal', OLD.zip_postal, 'email', OLD.email,
            'cancellation_policy', OLD.cancellation_policy, 'active', OLD.active,
            'union_status', OLD.union_status, 'region', OLD.region, 'votes', OLD.votes));
END
SQL);

    $db->commit();

    // Scope FK check to `classes` — the only table with a declared FK into
    // venues. PRAGMA foreign_key_check (unscoped) reports pre-existing
    // orphans on unrelated tables (e.g., courses_people) that long predate
    // FK enforcement and aren't this migration's concern.
    echo "Running PRAGMA foreign_key_check(classes)...\n";
    $fkProblems = $db->query("PRAGMA foreign_key_check(classes)")->fetchAll(PDO::FETCH_ASSOC);
    $venueFkOrphans = array_filter($fkProblems, static fn($r) => ($r['parent'] ?? '') === 'venues');
    if (!empty($venueFkOrphans)) {
        fwrite(STDERR, "Foreign key violations into venues detected after rename:\n");
        foreach ($venueFkOrphans as $row) {
            fwrite(STDERR, "  " . json_encode($row) . "\n");
        }
        exit(1);
    }

    echo "Done.\n";
} catch (\Throwable $e) {
    $db->rollBack();
    fwrite(STDERR, "Migration failed: " . $e->getMessage() . "\n");
    exit(1);
}
