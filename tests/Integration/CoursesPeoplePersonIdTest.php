<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;
use PDO;

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/course_service.php';

class CoursesPeoplePersonIdTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    public function testSchemaHasPersonId(): void
    {
        $cols = $this->db->query("PRAGMA table_info(courses_people)")->fetchAll(PDO::FETCH_ASSOC);
        $byName = [];
        foreach ($cols as $c) {
            $byName[$c['name']] = $c;
        }
        $this->assertArrayHasKey('person_id', $byName);
        $this->assertSame('INTEGER', strtoupper($byName['person_id']['type']));
    }

    public function testAddCourseTeamMemberDualWrites(): void
    {
        $result = addCourseTeamMember($this->db, 'COURSE003', 'TEST003', 'Facilitator');
        $this->assertSame('success', $result['type']);

        $row = $this->db->query("
            SELECT IDIR, person_id FROM courses_people
            WHERE CourseID = 'COURSE003' AND IDIR = 'TEST003'
        ")->fetch();

        $this->assertNotFalse($row);
        $this->assertSame('TEST003', $row['IDIR']);
        $this->assertSame(3, (int)$row['person_id']);
    }

    public function testAuditCapturesPersonId(): void
    {
        $this->db->exec("DELETE FROM audit_log WHERE entity_type = 'courses_people'");
        addCourseTeamMember($this->db, 'COURSE003', 'TEST003', 'Facilitator');

        $row = $this->db->query("
            SELECT context_json FROM audit_log
            WHERE entity_type = 'courses_people' AND action = 'insert'
            ORDER BY id DESC LIMIT 1
        ")->fetch();

        $ctx = json_decode($row['context_json'], true);
        $this->assertSame('TEST003', $ctx['IDIR']);
        $this->assertSame(3, $ctx['person_id']);
    }

    public function testJoinViaPersonIdResolvesFixtureSeeds(): void
    {
        $rows = $this->db->query("
            SELECT cp.CourseID, p.IDIR, p.Name
            FROM courses_people cp
            JOIN people p ON p.id = cp.person_id
            ORDER BY cp.CourseID, p.IDIR
        ")->fetchAll(PDO::FETCH_ASSOC);

        $this->assertCount(3, $rows, 'Fixture should yield 3 joinable rows via person_id');
        foreach ($rows as $r) {
            $this->assertNotEmpty($r['IDIR']);
        }
    }
}
