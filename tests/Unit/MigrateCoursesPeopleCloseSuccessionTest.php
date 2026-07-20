<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

/**
 * Verifies the superseded-row repair in
 * tools/migrate_courses_people_close_succession.php: each open courses_people
 * row whose (course, role) group has a strictly later row is closed at that
 * successor's date, the latest row stays active, rows that already carry an
 * ended_at are untouched, and a second run finds nothing to close.
 * Runs the same UPDATE against the real test schema (triggers + partial
 * unique index live), mirroring the other migration tests. (#280)
 */
class MigrateCoursesPeopleCloseSuccessionTest extends TestCase
{
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['inavarro', 'bquelch', 'lhassall'] as $idir) {
            $this->db->prepare("INSERT INTO people (idir, name, status, role_level) VALUES (?, ?, 'Active', 0)")
                ->execute([$idir, ucfirst($idir)]);
            $this->ids[$idir] = (int)$this->db->lastInsertId();
        }
        $this->db->exec("INSERT INTO courses (course_id, course_name, status) VALUES ('C280', 'Succession Course', 'Active')");
        $this->db->exec("INSERT INTO courses (course_id, course_name, status) VALUES ('OTHER', 'Other Course', 'Active')");
    }

    private function add(string $courseId, string $idir, string $role, string $date, ?string $endedAt = null): void
    {
        $this->db->prepare("INSERT INTO courses_people (course_id, person_id, role, date, ended_at) VALUES (?, ?, ?, ?, ?)")
            ->execute([$courseId, $this->ids[$idir], $role, $date, $endedAt]);
    }

    /** Mirrors the UPDATE in the migration. @return int rows closed */
    private function runRepair(): int
    {
        return (int)$this->db->exec("
            UPDATE courses_people
            SET ended_at = (
                SELECT MIN(next.date) FROM courses_people AS next
                WHERE next.course_id = courses_people.course_id
                  AND next.role = courses_people.role
                  AND next.date > courses_people.date
            )
            WHERE ended_at IS NULL
              AND EXISTS (
                SELECT 1 FROM courses_people AS next
                WHERE next.course_id = courses_people.course_id
                  AND next.role = courses_people.role
                  AND next.date > courses_people.date
              )
        ");
    }

    public function testClosesSupersededRowsAtTheSuccessorsDate(): void
    {
        // The pre-fix import state of course 20221012165706: every row open.
        $this->add('C280', 'inavarro', 'Course Steward', '2024-04-09');
        $this->add('C280', 'bquelch', 'Course Steward', '2025-02-19 09:20:50');
        $this->add('C280', 'lhassall', 'Course Steward', '2026-06-11 11:19:01');
        $this->add('C280', 'bquelch', 'Developer', '2024-04-09');
        $this->add('C280', 'lhassall', 'Developer', '2026-06-02 13:16:39');

        $this->assertSame(3, $this->runRepair());

        $rows = $this->db->query("
            SELECT p.idir, cp.role, cp.ended_at FROM courses_people cp
            JOIN people p ON p.id = cp.person_id
            WHERE cp.course_id = 'C280' ORDER BY cp.role, cp.date
        ")->fetchAll(\PDO::FETCH_ASSOC);

        $this->assertSame([
            ['idir' => 'inavarro', 'role' => 'Course Steward', 'ended_at' => '2025-02-19 09:20:50'],
            ['idir' => 'bquelch', 'role' => 'Course Steward', 'ended_at' => '2026-06-11 11:19:01'],
            ['idir' => 'lhassall', 'role' => 'Course Steward', 'ended_at' => null],
            ['idir' => 'bquelch', 'role' => 'Developer', 'ended_at' => '2026-06-02 13:16:39'],
            ['idir' => 'lhassall', 'role' => 'Developer', 'ended_at' => null],
        ], $rows);
    }

    public function testLeavesSoleHoldersAndOtherCoursesAlone(): void
    {
        $this->add('C280', 'inavarro', 'Course Steward', '2024-01-01');
        $this->add('OTHER', 'bquelch', 'Course Steward', '2026-01-01');

        $this->assertSame(0, $this->runRepair());
        $this->assertSame(2, (int)$this->db->query(
            "SELECT COUNT(*) FROM courses_people WHERE ended_at IS NULL"
        )->fetchColumn());
    }

    public function testDoesNotTouchRowsAlreadyEnded(): void
    {
        // A UI-retired row keeps its real retirement date even though a later
        // row exists in the same role.
        $this->add('C280', 'inavarro', 'Course Steward', '2024-01-01', '2024-09-30');
        $this->add('C280', 'bquelch', 'Course Steward', '2025-01-01');

        $this->assertSame(0, $this->runRepair());
        $this->assertSame('2024-09-30', $this->db->query(
            "SELECT ended_at FROM courses_people WHERE date = '2024-01-01'"
        )->fetchColumn());
    }

    public function testSecondRunIsANoOp(): void
    {
        $this->add('C280', 'inavarro', 'Course Steward', '2024-04-09');
        $this->add('C280', 'bquelch', 'Course Steward', '2025-02-19 09:20:50');

        $this->assertSame(1, $this->runRepair());
        $this->assertSame(0, $this->runRepair());
    }
}
