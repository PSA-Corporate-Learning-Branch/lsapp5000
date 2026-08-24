<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;

/**
 * Issue #453 phase 2: `people` gains a second axis — what *kind* of account this
 * is — orthogonal to `role_level` (what it may do).
 *
 * Partner administrators move into `people` so there is one identity store, but
 * a plain `people` row grants role_level 0, which is the whole internal app. The
 * `account_type` column is what keeps them out of it; `requireAuth()` reads it.
 *
 * 'external' subsumes the older `is_external` shell-row flag (#108), which stays
 * in place for one more phase so its six readers keep working unchanged.
 */
class PeopleAccountTypeTest extends TestCase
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

    public function testAccountTypeColumnExistsNotNullDefaultStaff(): void
    {
        $col = $this->colInfo('account_type');
        $this->assertNotNull($col, 'people.account_type column must exist');
        $this->assertSame(1, (int)$col['notnull'], 'account_type must be NOT NULL');
        $this->assertSame("'staff'", (string)$col['dflt_value'], "account_type must default to 'staff'");
    }

    public function testDefaultsToStaffWhenOmitted(): void
    {
        $this->db->exec("INSERT INTO people (idir, name, status) VALUES ('plainstaff', 'Plain Staff', 'Active')");
        $val = $this->db->query("SELECT account_type FROM people WHERE idir = 'plainstaff'")->fetchColumn();
        $this->assertSame('staff', (string)$val);
    }

    /**
     * The whole point of the column is that only these three values exist. A
     * typo'd fourth value would read as "not a partner" at the requireAuth()
     * gate and silently grant internal access.
     */
    public function testCheckConstraintRejectsUnknownValues(): void
    {
        $this->expectException(\PDOException::class);
        $this->db->exec("INSERT INTO people (idir, name, account_type) VALUES ('badkind', 'Bad', 'contractor')");
    }

    public function testAcceptsEachKnownValue(): void
    {
        foreach (['staff', 'partner', 'external'] as $i => $kind) {
            $this->db->prepare("INSERT INTO people (idir, name, status, account_type) VALUES (?, ?, 'Active', ?)")
                ->execute(["kind{$i}", "Kind {$i}", $kind]);
        }
        $count = (int)$this->db->query(
            "SELECT COUNT(*) FROM people WHERE account_type IN ('staff', 'partner', 'external')"
        )->fetchColumn();
        $this->assertGreaterThanOrEqual(3, $count);
    }

    public function testInsertTriggerEmitsAccountType(): void
    {
        $this->db->exec("INSERT INTO people (idir, name, status, account_type) VALUES ('hubadmin', 'Hub Admin', 'Active', 'partner')");
        $ctx = $this->db->query(
            "SELECT context_json FROM audit_log WHERE entity_type = 'people' AND entity_id = 'hubadmin' AND action = 'insert'"
        )->fetchColumn();
        $this->assertNotFalse($ctx, 'insert audit row must exist');
        $decoded = json_decode((string)$ctx, true);
        $this->assertArrayHasKey('account_type', $decoded, 'insert trigger must record account_type');
        $this->assertSame('partner', $decoded['account_type']);
    }

    /**
     * Promoting a partner account to staff is a privilege escalation — it must
     * leave a trail.
     */
    public function testUpdateTriggerEmitsAccountTypeChange(): void
    {
        $this->db->exec("INSERT INTO people (idir, name, status, account_type) VALUES ('promoteme', 'Promote Me', 'Active', 'partner')");
        $this->db->exec("DELETE FROM audit_log");
        $this->db->exec("UPDATE people SET account_type = 'staff' WHERE idir = 'promoteme'");
        $changes = $this->db->query(
            "SELECT changes_json FROM audit_log WHERE entity_type = 'people' AND entity_id = 'promoteme' AND action = 'update'"
        )->fetchColumn();
        $this->assertNotFalse($changes, 'update audit row must exist');
        $decoded = json_decode((string)$changes, true);
        $this->assertArrayHasKey('account_type', $decoded, 'update trigger must record account_type change');
        $this->assertSame('partner', $decoded['account_type']['old']);
        $this->assertSame('staff', $decoded['account_type']['new']);
    }

    public function testDeleteTriggerEmitsAccountType(): void
    {
        $this->db->exec("INSERT INTO people (idir, name, status, account_type) VALUES ('goneaway', 'Gone Away', 'Active', 'partner')");
        $this->db->exec("DELETE FROM audit_log");
        $this->db->exec("DELETE FROM people WHERE idir = 'goneaway'");
        $ctx = $this->db->query(
            "SELECT context_json FROM audit_log WHERE entity_type = 'people' AND entity_id = 'goneaway' AND action = 'delete'"
        )->fetchColumn();
        $this->assertNotFalse($ctx, 'delete audit row must exist');
        $decoded = json_decode((string)$ctx, true);
        $this->assertArrayHasKey('account_type', $decoded, 'delete trigger must record account_type');
        $this->assertSame('partner', $decoded['account_type']);
    }
}
