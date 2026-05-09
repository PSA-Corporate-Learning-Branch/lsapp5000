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

    public function testGetMyAssignmentsSkipsRowsWithNullPersonId(): void
    {
        // Phase 3: getMyAssignments must filter on person_id, not IDIR.
        // Insert an extra assignment with valid IDIR but NULL person_id; it
        // must not appear in TEST001's result set.
        $this->db->exec("
            INSERT INTO scheduling_assignments (scheduling_class_id, IDIR, person_id, role, status, assigned_by)
            VALUES (1, 'TEST001', NULL, 'tech', 'pending', 'TEST002')
        ");

        $assignments = getMyAssignments($this->db, 'TEST001');
        foreach ($assignments as $a) {
            $this->assertNotSame('tech', $a['role'], 'Orphan tech-role row leaked into getMyAssignments');
        }
    }

    public function testGetClassAssignmentsSkipsRowsWithNullPersonId(): void
    {
        // Same idea, but for getClassAssignments — its INNER JOIN to people via
        // person_id must drop rows where person_id is NULL.
        $this->db->exec("
            INSERT INTO scheduling_assignments (scheduling_class_id, IDIR, person_id, role, status, assigned_by)
            VALUES (2, 'TEST001', NULL, 'facilitator', 'pending', 'TEST002')
        ");

        $assignments = getClassAssignments($this->db, 2);
        $this->assertEmpty($assignments,
            'Class 2 has only an orphan row; result should be empty after person_id JOIN filter');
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
