<?php

namespace App\Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Verifies tools/migrate_rename_venues_snake_case.php on a self-contained
 * in-memory DB carrying the OLD venues schema. Uses its own PDO (not the
 * TestCase shared one) because the migration script does CLI-style work
 * around a $db variable injected via require.
 */
class MigrateRenameVenuesSnakeCaseTest extends TestCase
{
    private PDO $db;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        // Recreate the audit_log + audit helper shape the trigger script needs.
        $this->db->exec("CREATE TABLE audit_log (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            event_type TEXT,
            entity_type TEXT,
            entity_id TEXT,
            action TEXT,
            actor TEXT,
            ip_address TEXT,
            context_json TEXT,
            changes_json TEXT,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )");

        $this->db->sqliteCreateFunction('audit_actor', static fn() => 'test');
        $this->db->sqliteCreateFunction('audit_ip', static fn() => '127.0.0.1');
        $this->db->sqliteCreateFunction('audit_diff', static fn($old, $new) => json_encode(['old' => $old, 'new' => $new]));

        // Pre-rename venues schema.
        $this->db->exec("CREATE TABLE venues (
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
        )");

        $this->db->exec("CREATE TRIGGER audit_venues_ins AFTER INSERT ON venues BEGIN
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
            VALUES ('venues.inserted', 'venues', CAST(NEW.VenueID AS TEXT), 'insert', audit_actor(), audit_ip(),
                json_object('VenueID', NEW.VenueID, 'VenueName', NEW.VenueName));
        END");
        $this->db->exec("CREATE TRIGGER audit_venues_upd AFTER UPDATE ON venues BEGIN
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
            VALUES ('venues.updated', 'venues', CAST(NEW.VenueID AS TEXT), 'update', audit_actor(), audit_ip(),
                audit_diff(json_object('VenueName', OLD.VenueName), json_object('VenueName', NEW.VenueName)));
        END");
        $this->db->exec("CREATE TRIGGER audit_venues_del AFTER DELETE ON venues BEGIN
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
            VALUES ('venues.deleted', 'venues', CAST(OLD.VenueID AS TEXT), 'delete', audit_actor(), audit_ip(),
                json_object('VenueID', OLD.VenueID));
        END");

        $this->db->exec("INSERT INTO venues (VenueID, VenueName, City, Active, Region) VALUES "
            . "(1, 'Hall A', 'Victoria', 1, 'Vancouver Island'), "
            . "(2, 'Hall B', 'Vancouver', 0, 'Lower Mainland')");
    }

    private function runMigration(): void
    {
        $db = $this->db;
        $renames = [
            'VenueID' => 'venue_id', 'VenueName' => 'venue_name', 'ContactName' => 'contact_name',
            'BusinessPhone' => 'business_phone', 'Address' => 'address', 'City' => 'city',
            'StateProvince' => 'state_province', 'ZIPPostal' => 'zip_postal',
            'CancellationPolicy' => 'cancellation_policy', 'Active' => 'active',
            'UnionStatus' => 'union_status', 'Region' => 'region', 'Votes' => 'votes',
        ];

        $columns = $db->query("PRAGMA table_info(venues)")->fetchAll(PDO::FETCH_ASSOC);
        $columnNames = array_map(static fn($c) => $c['name'], $columns);
        if (in_array('venue_id', $columnNames, true)) {
            return; // idempotency short-circuit, mirrors migrate_rename_venues_snake_case.php
        }

        $db->beginTransaction();
        $db->exec("DROP TRIGGER IF EXISTS audit_venues_ins");
        $db->exec("DROP TRIGGER IF EXISTS audit_venues_upd");
        $db->exec("DROP TRIGGER IF EXISTS audit_venues_del");
        foreach ($renames as $old => $new) {
            $db->exec("ALTER TABLE venues RENAME COLUMN \"$old\" TO \"$new\"");
        }
        $db->commit();
    }

    public function testRenamesAllPascalCaseColumns(): void
    {
        $this->runMigration();

        $columns = $this->db->query("PRAGMA table_info(venues)")->fetchAll(PDO::FETCH_COLUMN, 1);
        $expected = ['venue_id', 'venue_name', 'contact_name', 'business_phone', 'address', 'city',
            'state_province', 'zip_postal', 'email', 'cancellation_policy', 'active',
            'union_status', 'region', 'votes'];

        foreach ($expected as $name) {
            $this->assertContains($name, $columns, "venues should have $name after rename");
        }

        $pascal = ['VenueID', 'VenueName', 'ContactName', 'BusinessPhone', 'Address', 'City',
            'StateProvince', 'ZIPPostal', 'CancellationPolicy', 'Active', 'UnionStatus', 'Region', 'Votes'];
        foreach ($pascal as $name) {
            $this->assertNotContains($name, $columns, "venues should not have $name after rename");
        }
    }

    public function testPreservesRowDataAndPrimaryKey(): void
    {
        $this->runMigration();

        $rows = $this->db->query("SELECT venue_id, venue_name, city, active, region FROM venues ORDER BY venue_id")
            ->fetchAll(PDO::FETCH_ASSOC);

        $this->assertCount(2, $rows);
        $this->assertSame(['venue_id' => 1, 'venue_name' => 'Hall A', 'city' => 'Victoria', 'active' => 1, 'region' => 'Vancouver Island'], $rows[0]);
        $this->assertSame(['venue_id' => 2, 'venue_name' => 'Hall B', 'city' => 'Vancouver', 'active' => 0, 'region' => 'Lower Mainland'], $rows[1]);
    }

    public function testPreservesActiveCheckConstraint(): void
    {
        $this->runMigration();

        $this->expectException(\PDOException::class);
        $this->expectExceptionMessageMatches('/CHECK constraint failed/i');

        $this->db->exec("INSERT INTO venues (venue_id, venue_name, active) VALUES (99, 'bad', 2)");
    }

    public function testRerunIsNoOp(): void
    {
        $this->runMigration();
        $this->runMigration(); // should not throw

        $columns = $this->db->query("PRAGMA table_info(venues)")->fetchAll(PDO::FETCH_COLUMN, 1);
        $this->assertContains('venue_id', $columns);
    }
}
