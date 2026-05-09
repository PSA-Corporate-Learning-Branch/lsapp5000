<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/scheduling_service.php';

class SchedulingTermsCreatedByIdTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    public function testSchemaAfterPhase4(): void
    {
        // Phase 4 of issue #78: created_by column dropped, created_by_id NOT NULL.
        $cols = $this->db->query("PRAGMA table_info(scheduling_terms)")->fetchAll(PDO::FETCH_ASSOC);
        $byName = [];
        foreach ($cols as $c) {
            $byName[$c['name']] = $c;
        }
        $this->assertArrayNotHasKey('created_by', $byName);
        $this->assertArrayHasKey('created_by_id', $byName);
        $this->assertSame(1, (int)$byName['created_by_id']['notnull']);
    }

    public function testCreateTermWritesCreatedByIdOnly(): void
    {
        $result = createSchedulingTerm($this->db, [
            'name' => 'Pilot Term',
            'start_date' => '2027-01-01',
            'end_date' => '2027-04-30',
        ], 'TEST002');

        $this->assertSame('success', $result['type']);

        $row = $this->db->query("SELECT created_by_id FROM scheduling_terms WHERE id = " . (int)$result['id'])->fetch();
        $this->assertSame(2, (int)$row['created_by_id']);
    }

    public function testAuditCapturesCreatedById(): void
    {
        $this->db->exec("DELETE FROM audit_log WHERE entity_type = 'scheduling_terms'");

        createSchedulingTerm($this->db, [
            'name' => 'Audit Probe Term',
            'start_date' => '2027-01-01',
            'end_date' => '2027-04-30',
        ], 'TEST002');

        $row = $this->db->query("
            SELECT context_json FROM audit_log
            WHERE entity_type = 'scheduling_terms' AND action = 'insert'
            ORDER BY id DESC LIMIT 1
        ")->fetch();

        $ctx = json_decode($row['context_json'], true);
        $this->assertArrayNotHasKey('created_by', $ctx);
        $this->assertSame(2, $ctx['created_by_id']);
    }

    public function testCreateTermRejectsUserWithoutPeopleRow(): void
    {
        $result = createSchedulingTerm($this->db, [
            'name' => 'Ghost Term',
            'start_date' => '2027-01-01',
            'end_date' => '2027-04-30',
        ], 'NOSUCHUSER');

        $this->assertSame('danger', $result['type']);
        $this->assertNull($result['id']);
    }
}
