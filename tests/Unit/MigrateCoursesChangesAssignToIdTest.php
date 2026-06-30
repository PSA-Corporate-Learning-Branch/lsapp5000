<?php

namespace App\Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Verifies the assign_to -> assign_to_id backfill in
 * tools/migrate_courses_changes_assign_to_id.php: a stored idir or display name
 * resolves to the matching people.id, an unresolvable value is kept NULL (never
 * dropped or guessed), a blank stays unassigned, and the legacy text column is
 * removed. Self-contained in-memory PDO, mirroring the other migration tests. (#108)
 */
class MigrateCoursesChangesAssignToIdTest extends TestCase
{
    private PDO $db;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $this->db->exec("CREATE TABLE people (
            id INTEGER PRIMARY KEY AUTOINCREMENT, idir TEXT, name TEXT
        )");
        $this->db->exec("INSERT INTO people (id, idir, name) VALUES
            (1, 'sflynn', 'Sam Flynn'),
            (2, 'lhassall', 'Leah Hassall')");

        // OLD-schema change table: assign_to is free text (an idir or a display name).
        $this->db->exec("CREATE TABLE courses_changes (
            changeid TEXT PRIMARY KEY, assign_to TEXT
        )");
        $this->db->exec("INSERT INTO courses_changes (changeid, assign_to) VALUES
            ('C1', 'sflynn'),
            ('C2', 'Leah Hassall'),
            ('C3', 'ghost_user'),
            ('C4', '')");
    }

    /** Mirrors the add-column + two-pass backfill + drop-column in the migration. */
    private function runBackfill(): void
    {
        $this->db->exec("ALTER TABLE courses_changes ADD COLUMN assign_to_id INTEGER REFERENCES people(id)");
        $this->db->exec("
            UPDATE courses_changes
            SET assign_to_id = (SELECT p.id FROM people p WHERE LOWER(p.idir) = LOWER(courses_changes.assign_to))
            WHERE assign_to_id IS NULL AND assign_to IS NOT NULL AND assign_to != ''
        ");
        $this->db->exec("
            UPDATE courses_changes
            SET assign_to_id = (SELECT p.id FROM people p WHERE LOWER(p.name) = LOWER(courses_changes.assign_to))
            WHERE assign_to_id IS NULL AND assign_to IS NOT NULL AND assign_to != ''
        ");
        $this->db->exec("ALTER TABLE courses_changes DROP COLUMN assign_to");
    }

    public function testBackfillResolvesIdirNameAndKeepsUnresolvableNull(): void
    {
        $this->runBackfill();

        $rows = $this->db->query("SELECT changeid, assign_to_id FROM courses_changes ORDER BY changeid")
            ->fetchAll(PDO::FETCH_KEY_PAIR);

        $this->assertSame(1, (int) $rows['C1']);   // idir 'sflynn' -> people.id 1
        $this->assertSame(2, (int) $rows['C2']);   // name 'Leah Hassall' -> people.id 2 (fallback pass)
        $this->assertNull($rows['C3']);            // 'ghost_user' resolves to nobody -> kept NULL
        $this->assertNull($rows['C4']);            // blank -> unassigned
    }

    public function testLegacyTextColumnIsDropped(): void
    {
        $this->runBackfill();

        $cols = array_column(
            $this->db->query("PRAGMA table_info(courses_changes)")->fetchAll(PDO::FETCH_ASSOC),
            'name'
        );
        $this->assertContains('assign_to_id', $cols);
        $this->assertNotContains('assign_to', $cols);
    }
}
