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

    public function testSchemaAfterPhase4(): void
    {
        // Phase 4 of issue #78: person_idir and created_by columns dropped.
        // person_id is NOT NULL; created_by_id stays nullable for imports.
        $cols = $this->db->query("PRAGMA table_info(leave_entries)")->fetchAll(PDO::FETCH_ASSOC);
        $byName = [];
        foreach ($cols as $c) {
            $byName[$c['name']] = $c;
        }
        $this->assertArrayNotHasKey('person_idir', $byName);
        $this->assertArrayNotHasKey('created_by', $byName);
        $this->assertArrayHasKey('person_id', $byName);
        $this->assertArrayHasKey('created_by_id', $byName);
        $this->assertSame(1, (int)$byName['person_id']['notnull']);
        $this->assertSame(
            0,
            (int)$byName['created_by_id']['notnull'],
            'created_by_id stays nullable so imports (no creator) can land'
        );
    }

    public function testCreateLeaveEntryWritesIdsOnly(): void
    {
        $result = createLeaveEntry($this->db, [
            'person_idir' => 'TEST001',
            'leave_type_id' => 1,
            'start_date' => '2027-06-01',
            'end_date' => '2027-06-05',
        ], 'TEST002');

        $this->assertSame('success', $result['type']);

        $row = $this->db->query("
            SELECT person_id, created_by_id
            FROM leave_entries WHERE id = " . (int)$result['id'])->fetch();

        $this->assertSame(1, (int)$row['person_id']);
        $this->assertSame(2, (int)$row['created_by_id']);
    }

    public function testAuditCapturesIdsOnly(): void
    {
        $this->db->exec("DELETE FROM audit_log WHERE entity_type = 'leave_entries'");

        createLeaveEntry($this->db, [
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
        $this->assertArrayNotHasKey('person_idir', $ctx);
        $this->assertArrayNotHasKey('created_by', $ctx);
        $this->assertSame(1, $ctx['person_id']);
        $this->assertSame(2, $ctx['created_by_id']);
    }

    public function testCreateLeaveEntryRejectsUnknownIdir(): void
    {
        $result = createLeaveEntry($this->db, [
            'person_idir' => 'NOSUCHUSER',
            'leave_type_id' => 1,
            'start_date' => '2027-09-01',
            'end_date' => '2027-09-05',
        ], 'TEST002');

        $this->assertSame('danger', $result['type']);
    }

    public function testImportEntryAllowsNullCreatedById(): void
    {
        // Phase 4 keeps created_by_id nullable specifically for imports.
        $stmt = $this->db->prepare("
            INSERT INTO leave_entries (person_id, leave_type_id, start_date, end_date,
                start_portion, end_portion, source, created_by_id)
            VALUES (1, 1, '2027-10-01', '2027-10-03', 'full', 'full', 'import', NULL)
        ");
        $stmt->execute();
        $this->assertSame(1, $stmt->rowCount());
    }
}
