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

    public function testSchemaAfterPhase4(): void
    {
        // Phase 4 of issue #78: IDIR column dropped, person_id NOT NULL,
        // UNIQUE moved from (class, IDIR, role) to (class, person_id, role).
        $cols = $this->db->query("PRAGMA table_info(scheduling_assignments)")->fetchAll(PDO::FETCH_ASSOC);
        $byName = [];
        foreach ($cols as $c) {
            $byName[$c['name']] = $c;
        }
        $this->assertArrayNotHasKey('IDIR', $byName);
        $this->assertArrayHasKey('person_id', $byName);
        $this->assertSame(1, (int)$byName['person_id']['notnull']);

        $indexes = $this->db->query("PRAGMA index_list(scheduling_assignments)")->fetchAll(PDO::FETCH_ASSOC);
        $hasUnique = false;
        foreach ($indexes as $idx) {
            if ((int)$idx['unique'] !== 1) {
                continue;
            }
            $cols = $this->db->query("PRAGMA index_info('{$idx['name']}')")->fetchAll(PDO::FETCH_ASSOC);
            $names = array_column($cols, 'name');
            if (in_array('person_id', $names, true) && in_array('role', $names, true)) {
                $hasUnique = true;
                break;
            }
        }
        $this->assertTrue($hasUnique, 'Expected UNIQUE on (scheduling_class_id, person_id, role)');
    }

    public function testAssignFacilitatorWritesPersonIdOnly(): void
    {
        $result = assignFacilitator($this->db, 2, 'TEST003', 'facilitator', 'TEST002');
        $this->assertSame('success', $result['type']);

        $row = $this->db->query("
            SELECT person_id
            FROM scheduling_assignments
            WHERE scheduling_class_id = 2 AND person_id = 3
        ")->fetch();

        $this->assertNotFalse($row);
        $this->assertSame(3, (int)$row['person_id']);
    }

    public function testAssignFacilitatorRejectsUnknownIdir(): void
    {
        $result = assignFacilitator($this->db, 2, 'NOSUCHUSER', 'facilitator', 'TEST002');
        $this->assertSame('danger', $result['type']);
    }

    public function testAssignFacilitatorAcceptsPeopleIdToken(): void
    {
        // The people-picker submits a people.id (not an idir); assignFacilitator
        // resolves it via resolvePersonId() the same as a legacy idir. (#108)
        $result = assignFacilitator($this->db, 2, '3', 'facilitator', 'TEST002');
        $this->assertSame('success', $result['type']);

        $row = $this->db->query("
            SELECT person_id FROM scheduling_assignments
            WHERE scheduling_class_id = 2 AND person_id = 3 AND role = 'facilitator'
        ")->fetch();
        $this->assertNotFalse($row);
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
        $this->assertArrayNotHasKey('IDIR', $ctx);
        $this->assertSame(3, $ctx['person_id']);
    }

    public function testNewUniqueConstraintBlocksDuplicate(): void
    {
        // First assignment lands.
        $first = assignFacilitator($this->db, 2, 'TEST003', 'facilitator', 'TEST002');
        $this->assertSame('success', $first['type']);

        // Same (class, person, role) must be rejected as duplicate.
        $second = assignFacilitator($this->db, 2, 'TEST003', 'facilitator', 'TEST002');
        $this->assertSame('warning', $second['type']);
        $this->assertSame('Already assigned.', $second['message']);
    }
}
