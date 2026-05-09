<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/vacation_service.php';

class LeaveEntriesPersonIdTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->loadFixture('vacation_data.sql');
    }

    public function testSchemaHasPersonIdAndCreatedById(): void
    {
        $cols = $this->db->query("PRAGMA table_info(leave_entries)")->fetchAll(PDO::FETCH_ASSOC);
        $byName = [];
        foreach ($cols as $c) {
            $byName[$c['name']] = $c;
        }
        $this->assertArrayHasKey('person_id', $byName);
        $this->assertArrayHasKey('created_by_id', $byName);
        $this->assertSame('INTEGER', strtoupper($byName['person_id']['type']));
        $this->assertSame('INTEGER', strtoupper($byName['created_by_id']['type']));
    }

    public function testCreateLeaveEntryDualWritesBothColumns(): void
    {
        // TEST002 (admin) creates a leave entry for TEST001
        $result = createLeaveEntry($this->db, [
            'person_idir' => 'TEST001',
            'leave_type_id' => 1,
            'start_date' => '2027-06-01',
            'end_date' => '2027-06-05',
        ], 'TEST002');

        $this->assertSame('success', $result['type']);

        $row = $this->db->query("
            SELECT person_idir, person_id, created_by, created_by_id
            FROM leave_entries WHERE id = " . (int)$result['id']
        )->fetch();

        $this->assertSame('TEST001', $row['person_idir']);
        $this->assertSame(1, (int)$row['person_id']);
        $this->assertSame('TEST002', $row['created_by']);
        $this->assertSame(2, (int)$row['created_by_id']);
    }

    public function testAuditCapturesAllFour(): void
    {
        $this->db->exec("DELETE FROM audit_log WHERE entity_type = 'leave_entries'");

        $result = createLeaveEntry($this->db, [
            'person_idir' => 'TEST001',
            'leave_type_id' => 1,
            'start_date' => '2027-07-01',
            'end_date' => '2027-07-05',
        ], 'TEST002');

        $row = $this->db->query("
            SELECT context_json FROM audit_log
            WHERE entity_type = 'leave_entries' AND action = 'insert'
            ORDER BY id DESC LIMIT 1
        ")->fetch();

        $ctx = json_decode($row['context_json'], true);
        $this->assertSame('TEST001', $ctx['person_idir']);
        $this->assertSame(1, $ctx['person_id']);
        $this->assertSame('TEST002', $ctx['created_by']);
        $this->assertSame(2, $ctx['created_by_id']);
    }

    public function testJoinViaPersonIdAndCreatedByIdResolves(): void
    {
        $result = createLeaveEntry($this->db, [
            'person_idir' => 'TEST001',
            'leave_type_id' => 1,
            'start_date' => '2027-08-01',
            'end_date' => '2027-08-05',
        ], 'TEST002');

        $row = $this->db->query("
            SELECT pp.IDIR AS subject_idir, pc.IDIR AS creator_idir
            FROM leave_entries le
            JOIN people pp ON pp.id = le.person_id
            JOIN people pc ON pc.id = le.created_by_id
            WHERE le.id = " . (int)$result['id']
        )->fetch();

        $this->assertSame('TEST001', $row['subject_idir']);
        $this->assertSame('TEST002', $row['creator_idir']);
    }
}
