<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;
use PDO;

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/course_service.php';

class CoursesPeoplePersonIdTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    public function testSchemaAfterPhase4(): void
    {
        // Phase 4 of issue #78: IDIR column dropped, person_id NOT NULL
        // and part of the new PRIMARY KEY (CourseID, person_id, Role, Date).
        $cols = $this->db->query("PRAGMA table_info(courses_people)")->fetchAll(PDO::FETCH_ASSOC);
        $byName = [];
        $pkCols = [];
        foreach ($cols as $c) {
            $byName[$c['name']] = $c;
            if ((int)$c['pk'] > 0) {
                $pkCols[(int)$c['pk']] = $c['name'];
            }
        }
        ksort($pkCols);

        $this->assertArrayNotHasKey('IDIR', $byName);
        $this->assertArrayHasKey('person_id', $byName);
        $this->assertSame(1, (int)$byName['person_id']['notnull']);
        $this->assertSame(['course_id', 'person_id', 'role', 'date'], array_values($pkCols));
    }

    public function testAddCourseTeamMemberWritesPersonIdOnly(): void
    {
        $result = addCourseTeamMember($this->db, new \Actor('TEST001', 1, 0), 'COURSE003', 'TEST003', 'Facilitator');
        $this->assertSame('success', $result['status']);

        $row = $this->db->query("
            SELECT person_id FROM courses_people
            WHERE course_id = 'COURSE003' AND person_id = 3
        ")->fetch();

        $this->assertNotFalse($row);
        $this->assertSame(3, (int)$row['person_id']);
    }

    public function testAuditCapturesPersonId(): void
    {
        $this->db->exec("DELETE FROM audit_log WHERE entity_type = 'courses_people'");
        addCourseTeamMember($this->db, new \Actor('TEST001', 1, 0), 'COURSE003', 'TEST003', 'Facilitator');

        $row = $this->db->query("
            SELECT context_json, entity_id FROM audit_log
            WHERE entity_type = 'courses_people' AND action = 'insert'
            ORDER BY id DESC LIMIT 1
        ")->fetch();

        $ctx = json_decode($row['context_json'], true);
        $this->assertArrayNotHasKey('IDIR', $ctx);
        $this->assertSame(3, $ctx['person_id']);
        $this->assertSame(
            'COURSE003:3',
            $row['entity_id'],
            'entity_id is now CourseID:person_id (was CourseID:IDIR)'
        );
    }

    public function testJoinViaPersonIdResolvesFixtureSeeds(): void
    {
        $rows = $this->db->query("
            SELECT cp.course_id, p.IDIR, p.Name
            FROM courses_people cp
            JOIN people p ON p.id = cp.person_id
            ORDER BY cp.course_id, p.IDIR
        ")->fetchAll(PDO::FETCH_ASSOC);

        $this->assertCount(3, $rows, 'Fixture should yield 3 joinable rows via person_id');
        foreach ($rows as $r) {
            $this->assertNotEmpty($r['idir']);
        }
    }

    public function testCoursePagePickerSubmitsPersonId(): void
    {
        // #108: the team-member picker posts member_person (a people.id). Drive
        // course.php end-to-end to confirm the dual-path handler stores it.
        $response = $this->requestPage(
            'course.php',
            ['id' => 'COURSE003'],
            [
                'csrf_token' => 'valid-csrf',
                'action' => 'add_team_member',
                'member_person' => '3',
                'member_role' => 'Reviewer',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST001'],
            ['csrf_token' => 'valid-csrf']
        );
        $this->assertNull($response['error']);

        $row = $this->db->query("
            SELECT person_id FROM courses_people
            WHERE course_id = 'COURSE003' AND role = 'Reviewer'
        ")->fetch();
        $this->assertNotFalse($row, 'team member should be stored');
        $this->assertSame(3, (int)$row['person_id']);
    }

    public function testCoursePagePickerAcceptsLegacyIdirValue(): void
    {
        // The picker submits member_person = a people.id, but resolvePersonId also
        // accepts a legacy idir (e.g. a bookmarked post), so this still resolves.
        $this->requestPage(
            'course.php',
            ['id' => 'COURSE003'],
            [
                'csrf_token' => 'valid-csrf',
                'action' => 'add_team_member',
                'member_person' => 'TEST002',
                'member_role' => 'Reviewer',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST001'],
            ['csrf_token' => 'valid-csrf']
        );

        $row = $this->db->query("
            SELECT person_id FROM courses_people
            WHERE course_id = 'COURSE003' AND role = 'Reviewer'
        ")->fetch();
        $this->assertSame(2, (int)$row['person_id']);
    }

    public function testCoursePageAddTeamMemberHtmxReturnsSectionFragment(): void
    {
        // #108: an htmx add returns only the #course-team-section fragment.
        $response = $this->requestPage(
            'course.php',
            ['id' => 'COURSE003'],
            [
                'csrf_token' => 'valid-csrf',
                'action' => 'add_team_member',
                'member_person' => '3',
                'member_role' => 'Reviewer',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST001', 'HTTP_HX_REQUEST' => 'true'],
            ['csrf_token' => 'valid-csrf']
        );
        $this->assertNull($response['error']);
        $html = $response['body'];
        $this->assertStringContainsString('id="course-team-section"', $html);
        $this->assertStringNotContainsString('<!DOCTYPE', $html);

        $row = $this->db->query("
            SELECT person_id FROM courses_people
            WHERE course_id = 'COURSE003' AND role = 'Reviewer'
        ")->fetch();
        $this->assertSame(3, (int)$row['person_id']);
    }
}
