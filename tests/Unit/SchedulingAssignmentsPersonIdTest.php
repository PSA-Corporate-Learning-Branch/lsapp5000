<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/scheduling_service.php';

class SchedulingAssignmentsPersonIdTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->loadFixture('scheduling_data.sql');
    }

    public function testSchemaHasPersonId(): void
    {
        $cols = $this->db->query("PRAGMA table_info(scheduling_assignments)")->fetchAll(PDO::FETCH_ASSOC);
        $byName = [];
        foreach ($cols as $c) {
            $byName[$c['name']] = $c;
        }
        $this->assertArrayHasKey('person_id', $byName);
        $this->assertSame('INTEGER', strtoupper($byName['person_id']['type']));
    }

    public function testAssignFacilitatorDualWrites(): void
    {
        // class 2 is unassigned in the fixture
        $result = assignFacilitator($this->db, 2, 'TEST003', 'facilitator', 'TEST002');
        $this->assertSame('success', $result['type']);

        $row = $this->db->query("
            SELECT IDIR, person_id
            FROM scheduling_assignments
            WHERE scheduling_class_id = 2 AND IDIR = 'TEST003'
        ")->fetch();

        $this->assertNotFalse($row);
        $this->assertSame('TEST003', $row['IDIR']);
        $this->assertSame(3, (int)$row['person_id']);
    }

    public function testAuditInsertCapturesPersonId(): void
    {
        $this->db->exec("DELETE FROM audit_log WHERE entity_type = 'scheduling_assignments'");
        assignFacilitator($this->db, 2, 'TEST003', 'facilitator', 'TEST002');

        $row = $this->db->query("
            SELECT context_json FROM audit_log
            WHERE entity_type = 'scheduling_assignments' AND action = 'insert'
            ORDER BY id DESC LIMIT 1
        ")->fetch();

        $ctx = json_decode($row['context_json'], true);
        $this->assertSame('TEST003', $ctx['IDIR']);
        $this->assertSame(3, $ctx['person_id']);
    }

    public function testJoinViaPersonIdResolves(): void
    {
        assignFacilitator($this->db, 2, 'TEST003', 'facilitator', 'TEST002');

        $row = $this->db->query("
            SELECT p.IDIR, p.Name
            FROM scheduling_assignments sa
            JOIN people p ON p.id = sa.person_id
            WHERE sa.scheduling_class_id = 2
            ORDER BY sa.id DESC LIMIT 1
        ")->fetch();

        $this->assertSame('TEST003', $row['IDIR']);
    }
}
