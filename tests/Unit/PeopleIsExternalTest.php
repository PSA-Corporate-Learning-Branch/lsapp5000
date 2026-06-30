<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;

/**
 * Issue #108: external assignees are stored as shell `people` rows marked by an
 * additive `is_external` flag (the `status` CHECK only allows Active/Inactive/On
 * Hold, so it cannot carry an "external" value). The flag must be NOT NULL with a
 * default of 0 and surface in the people audit triggers like every other column.
 */
class PeopleIsExternalTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->db->exec("DELETE FROM audit_log");
    }

    private function colInfo(string $name): ?array
    {
        $columns = $this->db->query("PRAGMA table_info(people)")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($columns as $col) {
            if ($col['name'] === $name) {
                return $col;
            }
        }
        return null;
    }

    public function testIsExternalColumnExistsNotNullDefaultZero(): void
    {
        $col = $this->colInfo('is_external');
        $this->assertNotNull($col, 'people.is_external column must exist');
        $this->assertSame(1, (int)$col['notnull'], 'is_external must be NOT NULL');
        $this->assertSame('0', (string)$col['dflt_value'], 'is_external must default to 0');
    }

    public function testDefaultsToZeroWhenOmitted(): void
    {
        $this->db->exec("INSERT INTO people (idir, name, status) VALUES ('plainstaff', 'Plain Staff', 'Active')");
        $val = $this->db->query("SELECT is_external FROM people WHERE idir = 'plainstaff'")->fetchColumn();
        $this->assertSame(0, (int)$val);
    }

    public function testCheckConstraintRejectsOtherValues(): void
    {
        $this->expectException(\PDOException::class);
        $this->db->exec("INSERT INTO people (idir, name, is_external) VALUES ('badflag', 'Bad', 2)");
    }

    public function testInsertTriggerEmitsIsExternal(): void
    {
        $this->db->exec("INSERT INTO people (idir, name, status, is_external) VALUES ('extguy', 'Ext Guy', 'Active', 1)");
        $ctx = $this->db->query(
            "SELECT context_json FROM audit_log WHERE entity_type = 'people' AND entity_id = 'extguy' AND action = 'insert'"
        )->fetchColumn();
        $this->assertNotFalse($ctx, 'insert audit row must exist');
        $decoded = json_decode((string)$ctx, true);
        $this->assertArrayHasKey('is_external', $decoded, 'insert trigger must record is_external');
        $this->assertSame(1, (int)$decoded['is_external']);
    }

    public function testUpdateTriggerEmitsIsExternalChange(): void
    {
        $this->db->exec("INSERT INTO people (idir, name, status) VALUES ('flipme', 'Flip Me', 'Active')");
        $this->db->exec("DELETE FROM audit_log");
        $this->db->exec("UPDATE people SET is_external = 1 WHERE idir = 'flipme'");
        $changes = $this->db->query(
            "SELECT changes_json FROM audit_log WHERE entity_type = 'people' AND entity_id = 'flipme' AND action = 'update'"
        )->fetchColumn();
        $this->assertNotFalse($changes, 'update audit row must exist');
        $decoded = json_decode((string)$changes, true);
        $this->assertArrayHasKey('is_external', $decoded, 'update trigger must record is_external change');
    }
}
