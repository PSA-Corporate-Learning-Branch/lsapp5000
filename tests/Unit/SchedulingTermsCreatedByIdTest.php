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

    public function testSchemaHasCreatedById(): void
    {
        $cols = $this->db->query("PRAGMA table_info(scheduling_terms)")->fetchAll(PDO::FETCH_ASSOC);
        $byName = [];
        foreach ($cols as $c) {
            $byName[$c['name']] = $c;
        }
        $this->assertArrayHasKey('created_by_id', $byName);
        $this->assertSame('INTEGER', strtoupper($byName['created_by_id']['type']));
    }

    public function testCreateTermDualWritesBothColumns(): void
    {
        $result = createSchedulingTerm($this->db, [
            'name' => 'Dual Write Term',
            'start_date' => '2027-01-01',
            'end_date' => '2027-04-30',
        ], 'TEST002');

        $this->assertSame('success', $result['type']);

        $row = $this->db->query("SELECT created_by, created_by_id FROM scheduling_terms WHERE id = " . (int)$result['id'])->fetch();
        $this->assertSame('TEST002', $row['created_by']);
        $this->assertSame(2, (int)$row['created_by_id']);
    }

    public function testAuditCapturesBothColumns(): void
    {
        $this->db->exec("DELETE FROM audit_log WHERE entity_type = 'scheduling_terms'");

        $result = createSchedulingTerm($this->db, [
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
        $this->assertSame('TEST002', $ctx['created_by']);
        $this->assertSame(2, $ctx['created_by_id']);
    }

    public function testGetSchedulingTermReturnsCreatedByFromFk(): void
    {
        // Phase 3: getSchedulingTerm must read created_by via the FK to
        // people.id. We can't construct a divergent state (FK on the legacy
        // column prevents it), but we can confirm that NULL'ing the FK column
        // makes created_by NULL — proving the field is sourced from the FK,
        // not the legacy string column.
        $result = createSchedulingTerm($this->db, [
            'name' => 'FK Source Probe',
            'start_date' => '2027-01-01',
            'end_date' => '2027-04-30',
        ], 'TEST002');
        $termId = (int)$result['id'];

        $this->db->exec("UPDATE scheduling_terms SET created_by_id = NULL WHERE id = $termId");

        $term = getSchedulingTerm($this->db, $termId);
        $this->assertNull($term['created_by'],
            'created_by must come from JOIN people via created_by_id; clearing the FK clears it');
    }

    public function testJoinViaCreatedByIdResolves(): void
    {
        $result = createSchedulingTerm($this->db, [
            'name' => 'Join Probe Term',
            'start_date' => '2027-01-01',
            'end_date' => '2027-04-30',
        ], 'TEST002');

        $row = $this->db->query("
            SELECT p.IDIR, p.Name
            FROM scheduling_terms st
            JOIN people p ON p.id = st.created_by_id
            WHERE st.id = " . (int)$result['id']
        )->fetch();

        $this->assertSame('TEST002', $row['IDIR']);
    }
}
