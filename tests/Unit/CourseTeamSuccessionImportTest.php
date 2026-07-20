<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

require_once __DIR__ . '/../../includes/import_helpers.php';

/**
 * Legacy-import succession → ended_at (issue #280).
 *
 * The legacy CSV has no "ended" column — a role change is just a new row with
 * a later date, and legacy treats only the most recent row per (course, role)
 * as current. The importer inserted every row with ended_at NULL, so every
 * former steward/developer rendered as active (603 + 518 open rows; 80
 * courses with two-plus "active" people in one role).
 *
 * computeCourseTeamEndedAt() closes each superseded row at its successor's
 * date BEFORE insert. Pre-insert matters: a returning steward's second stint
 * would otherwise violate idx_courses_people_one_active (one active row per
 * course+person+role) and be dropped by the importer's per-row error handler
 * — silently leaving the wrong person current. The DB-level tests below pin
 * that interplay against the real schema.
 */
class CourseTeamSuccessionImportTest extends TestCase
{
    // ── Pure helper ──────────────────────────────────────────────────────

    public function testClosesEachSupersededRowAtItsSuccessorsDate(): void
    {
        // The literal Course Steward succession from course 20221012165706.
        $ended = computeCourseTeamEndedAt([
            ['course' => 'C280', 'role' => 'Course Steward', 'date' => '2024-04-09'],
            ['course' => 'C280', 'role' => 'Course Steward', 'date' => '2025-02-19 09:20:50'],
            ['course' => 'C280', 'role' => 'Course Steward', 'date' => '2026-06-11 11:19:01'],
        ]);

        $this->assertSame(['2025-02-19 09:20:50', '2026-06-11 11:19:01', null], $ended);
    }

    public function testInputOrderDoesNotMatter(): void
    {
        // CSV export order is not guaranteed chronological.
        $ended = computeCourseTeamEndedAt([
            ['course' => 'C280', 'role' => 'Course Steward', 'date' => '2026-06-11 11:19:01'],
            ['course' => 'C280', 'role' => 'Course Steward', 'date' => '2024-04-09'],
            ['course' => 'C280', 'role' => 'Course Steward', 'date' => '2025-02-19 09:20:50'],
        ]);

        $this->assertSame([null, '2025-02-19 09:20:50', '2026-06-11 11:19:01'], $ended);
    }

    public function testRolesAndCoursesSucceedIndependently(): void
    {
        $ended = computeCourseTeamEndedAt([
            ['course' => 'C280', 'role' => 'Developer', 'date' => '2024-04-09'],
            ['course' => 'C280', 'role' => 'Developer', 'date' => '2026-06-02 13:16:39'],
            ['course' => 'C280', 'role' => 'Course Steward', 'date' => '2025-01-01'],
            ['course' => 'OTHER', 'role' => 'Developer', 'date' => '2026-01-01'],
        ]);

        $this->assertSame(['2026-06-02 13:16:39', null, null, null], $ended);
    }

    public function testSamePersonReturningIsJustAnotherRowInTheChain(): void
    {
        // The helper is person-blind on purpose: succession is by date alone,
        // so an A → B → A chain closes both earlier stints.
        $ended = computeCourseTeamEndedAt([
            ['course' => 'C280', 'role' => 'Course Steward', 'date' => '2024-01-01'],
            ['course' => 'C280', 'role' => 'Course Steward', 'date' => '2025-01-01'],
            ['course' => 'C280', 'role' => 'Course Steward', 'date' => '2026-01-01'],
        ]);

        $this->assertSame(['2025-01-01', '2026-01-01', null], $ended);
    }

    public function testSameDateRowsNeverCloseEachOther(): void
    {
        // Two rows sharing a date have no defined order — both stay open
        // unless a strictly later row exists, and then both close at it.
        $tiedOnly = computeCourseTeamEndedAt([
            ['course' => 'C280', 'role' => 'Course Steward', 'date' => '2024-04-09'],
            ['course' => 'C280', 'role' => 'Course Steward', 'date' => '2024-04-09'],
        ]);
        $this->assertSame([null, null], $tiedOnly);

        $tiedThenLater = computeCourseTeamEndedAt([
            ['course' => 'C280', 'role' => 'Course Steward', 'date' => '2024-04-09'],
            ['course' => 'C280', 'role' => 'Course Steward', 'date' => '2024-04-09'],
            ['course' => 'C280', 'role' => 'Course Steward', 'date' => '2025-01-01'],
        ]);
        $this->assertSame(['2025-01-01', '2025-01-01', null], $tiedThenLater);
    }

    public function testUnknownDateSortsEarliest(): void
    {
        $ended = computeCourseTeamEndedAt([
            ['course' => 'C280', 'role' => 'Course Steward', 'date' => null],
            ['course' => 'C280', 'role' => 'Course Steward', 'date' => '2025-01-01'],
        ]);

        $this->assertSame(['2025-01-01', null], $ended);
    }

    public function testEmptyInput(): void
    {
        $this->assertSame([], computeCourseTeamEndedAt([]));
    }

    public function testRoleNormalizationMapIsPinned(): void
    {
        // The pre-insert pass groups by these canonical names and the
        // post-insert SQL normalization rewrites to them — both consume this
        // map, and the CSV shorthands must keep resolving.
        $this->assertSame(
            ['dev' => 'Developer', 'steward' => 'Course Steward'],
            courseTeamRoleNormalizations()
        );
    }

    // ── Against the real schema ──────────────────────────────────────────

    private function seedPeopleAndCourse(): array
    {
        $ids = [];
        foreach (['inavarro', 'bquelch', 'lhassall'] as $idir) {
            $this->db->prepare("INSERT INTO people (idir, name, status, role_level) VALUES (?, ?, 'Active', 0)")
                ->execute([$idir, ucfirst($idir)]);
            $ids[$idir] = (int)$this->db->lastInsertId();
        }
        $this->db->exec("INSERT INTO courses (course_id, course_name, status) VALUES ('C280', 'Succession Course', 'Active')");
        return $ids;
    }

    public function testComputedRowsInsertCleanlyIncludingAReturnStint(): void
    {
        // This is the exact case a post-insert backfill cannot fix: without a
        // precomputed ended_at, inavarro's 2026 return would collide with
        // their still-open 2024 row on idx_courses_people_one_active.
        $ids = $this->seedPeopleAndCourse();
        $rows = [
            ['idir' => 'inavarro', 'date' => '2024-01-01'],
            ['idir' => 'bquelch', 'date' => '2025-01-01'],
            ['idir' => 'inavarro', 'date' => '2026-01-01'],
        ];
        $ended = computeCourseTeamEndedAt(array_map(
            fn ($r) => ['course' => 'C280', 'role' => 'Course Steward', 'date' => $r['date']],
            $rows
        ));

        $insert = $this->db->prepare(
            "INSERT INTO courses_people (course_id, person_id, role, date, ended_at) VALUES ('C280', ?, 'Course Steward', ?, ?)"
        );
        foreach ($rows as $i => $r) {
            $insert->execute([$ids[$r['idir']], $r['date'], $ended[$i]]);
        }

        $active = $this->db->query("
            SELECT p.idir FROM courses_people cp JOIN people p ON p.id = cp.person_id
            WHERE cp.course_id = 'C280' AND cp.ended_at IS NULL
        ")->fetchAll(\PDO::FETCH_COLUMN);

        $this->assertSame(3, (int)$this->db->query("SELECT COUNT(*) FROM courses_people WHERE course_id = 'C280'")->fetchColumn());
        $this->assertSame(['inavarro'], $active, 'only the returning stint is current');
    }

    public function testExactlyOneActivePersonPerRoleAfterImportShapedInsert(): void
    {
        // Both role chains from course 20221012165706, driven end to end.
        $ids = $this->seedPeopleAndCourse();
        $rows = [
            ['idir' => 'inavarro', 'role' => 'Course Steward', 'date' => '2024-04-09'],
            ['idir' => 'bquelch', 'role' => 'Course Steward', 'date' => '2025-02-19 09:20:50'],
            ['idir' => 'lhassall', 'role' => 'Course Steward', 'date' => '2026-06-11 11:19:01'],
            ['idir' => 'bquelch', 'role' => 'Developer', 'date' => '2024-04-09'],
            ['idir' => 'lhassall', 'role' => 'Developer', 'date' => '2026-06-02 13:16:39'],
        ];
        $ended = computeCourseTeamEndedAt(array_map(
            fn ($r) => ['course' => 'C280', 'role' => $r['role'], 'date' => $r['date']],
            $rows
        ));

        $insert = $this->db->prepare(
            "INSERT INTO courses_people (course_id, person_id, role, date, ended_at) VALUES ('C280', ?, ?, ?, ?)"
        );
        foreach ($rows as $i => $r) {
            $insert->execute([$ids[$r['idir']], $r['role'], $r['date'], $ended[$i]]);
        }

        $current = $this->db->query("
            SELECT cp.role, p.idir FROM courses_people cp JOIN people p ON p.id = cp.person_id
            WHERE cp.course_id = 'C280' AND cp.ended_at IS NULL ORDER BY cp.role
        ")->fetchAll(\PDO::FETCH_KEY_PAIR);

        $this->assertSame(['Course Steward' => 'lhassall', 'Developer' => 'lhassall'], $current);
    }
}
