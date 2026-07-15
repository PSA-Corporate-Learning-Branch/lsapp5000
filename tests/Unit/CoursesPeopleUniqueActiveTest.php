<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

/**
 * One active assignment per (course, person, role).
 *
 * courses_people is keyed PRIMARY KEY (course_id, person_id, role, date), so
 * `date` participates in identity and re-adding someone already on a team
 * inserts a second row rather than conflicting. Nothing prevented two
 * concurrently-active rows for the same person in the same role, and
 * course.php reads the team with no DISTINCT — so the duplicate rendered twice.
 *
 * The constraint is deliberately PARTIAL on `ended_at IS NULL`. A retired row
 * leaves the index entirely, so the full lifecycle — steward, retire, return
 * years later, retire again — is unconstrained and keeps every stint. Only
 * *concurrent* duplicates are rejected, because being two stewards of one
 * course at the same instant is meaningless.
 *
 * Note this is a NEW index on (course_id, person_id, role). The pre-existing
 * idx_courses_people_active is on (course_id, role) and stays a plain lookup
 * index — making THAT unique would allow only one person per role per course,
 * and 80 courses already share a role between two people.
 */
class CoursesPeopleUniqueActiveTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->db->exec("INSERT INTO people (idir, name, status, role_level) VALUES ('dupe1', 'Dupe One', 'Active', 0)");
        $this->personId = (int)$this->db->lastInsertId();
        $this->db->exec("INSERT INTO people (idir, name, status, role_level) VALUES ('dupe2', 'Dupe Two', 'Active', 0)");
        $this->otherId = (int)$this->db->lastInsertId();
        $this->db->exec("INSERT INTO courses (course_id, course_name, status) VALUES ('DUPE-C1', 'Dupe Course', 'Active')");
    }

    private int $personId;
    private int $otherId;

    private function add(string $role, string $date, ?string $endedAt = null): void
    {
        $this->db->prepare("INSERT INTO courses_people (course_id, person_id, role, date, ended_at) VALUES ('DUPE-C1', ?, ?, ?, ?)")
            ->execute([$this->personId, $role, $date, $endedAt]);
    }

    public function testBlocksASecondConcurrentActiveAssignment(): void
    {
        $this->add('Course Steward', '2024-01-01');
        $this->expectException(\PDOException::class);
        $this->add('Course Steward', '2026-01-01');
    }

    public function testAllowsRetireThenReturn(): void
    {
        // The lifecycle that must keep working: someone stewards a course,
        // steps away, and comes back later. Both stints are real history.
        $this->add('Course Steward', '2024-01-01', '2025-06-01');
        $this->add('Course Steward', '2026-01-01');

        $rows = (int)$this->db->query("SELECT COUNT(*) FROM courses_people WHERE course_id = 'DUPE-C1'")->fetchColumn();
        $active = (int)$this->db->query("SELECT COUNT(*) FROM courses_people WHERE course_id = 'DUPE-C1' AND ended_at IS NULL")->fetchColumn();

        $this->assertSame(2, $rows, 'both stints are kept');
        $this->assertSame(1, $active, 'only the current one is active');
    }

    public function testAllowsRepeatedComingsAndGoings(): void
    {
        $this->add('Course Steward', '2024-01-01', '2024-06-01');
        $this->add('Course Steward', '2025-01-01', '2025-06-01');
        $this->add('Course Steward', '2026-01-01', '2026-06-01');
        $this->add('Course Steward', '2026-08-01');

        $this->assertSame(4, (int)$this->db->query("SELECT COUNT(*) FROM courses_people WHERE course_id = 'DUPE-C1'")->fetchColumn());
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM courses_people WHERE course_id = 'DUPE-C1' AND ended_at IS NULL")->fetchColumn());
    }

    public function testAllowsTheSamePersonInADifferentRole(): void
    {
        $this->add('Course Steward', '2024-01-01');
        $this->add('Developer', '2024-01-01');
        $this->assertSame(2, (int)$this->db->query("SELECT COUNT(*) FROM courses_people WHERE ended_at IS NULL AND course_id = 'DUPE-C1'")->fetchColumn());
    }

    public function testAllowsDifferentPeopleSharingARole(): void
    {
        // 80 courses on prod already have two people in one role. A unique
        // index on the EXISTING (course_id, role) index would reject all of them.
        $this->add('Course Steward', '2024-01-01');
        $this->db->prepare("INSERT INTO courses_people (course_id, person_id, role, date) VALUES ('DUPE-C1', ?, 'Course Steward', '2024-01-01')")
            ->execute([$this->otherId]);

        $this->assertSame(2, (int)$this->db->query("SELECT COUNT(*) FROM courses_people WHERE ended_at IS NULL AND course_id = 'DUPE-C1'")->fetchColumn());
    }

    public function testBlocksReinstatingWhileAnotherIsActive(): void
    {
        // Clearing ended_at is an UPDATE, and the index applies to it too.
        $this->add('Course Steward', '2024-01-01', '2025-06-01');
        $this->add('Course Steward', '2026-01-01');

        $this->expectException(\PDOException::class);
        $this->db->exec("UPDATE courses_people SET ended_at = NULL WHERE course_id = 'DUPE-C1' AND date = '2024-01-01'");
    }

    public function testTheExistingLookupIndexIsNotUnique(): void
    {
        // Guards against the mistake this work nearly shipped: promoting
        // idx_courses_people_active (course_id, role) to UNIQUE would cap every
        // course role at one person.
        $sql = (string)$this->db->query(
            "SELECT sql FROM sqlite_master WHERE type='index' AND name='idx_courses_people_active'"
        )->fetchColumn();

        $this->assertStringNotContainsStringIgnoringCase('UNIQUE', $sql, 'this index must stay a plain lookup index');
    }

    public function testBothTablesCarryTheConstraint(): void
    {
        foreach (['idx_courses_people_one_active', 'idx_classes_people_one_active'] as $idx) {
            $sql = (string)$this->db->query(
                "SELECT sql FROM sqlite_master WHERE type='index' AND name = " . $this->db->quote($idx)
            )->fetchColumn();

            $this->assertStringContainsStringIgnoringCase('UNIQUE', $sql, "$idx must be unique");
            $this->assertStringContainsStringIgnoringCase('ended_at IS NULL', $sql, "$idx must be partial on ended_at");
            $this->assertStringContainsStringIgnoringCase('person_id', $sql, "$idx must key on person_id");
        }
    }
}
