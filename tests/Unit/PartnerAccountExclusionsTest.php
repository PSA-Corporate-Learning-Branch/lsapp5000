<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

/**
 * Issue #453 phase 2: partner administrators share the people table with staff,
 * so every query that assumed "a people row is CLB staff" needs an explicit
 * answer about them.
 *
 * Assignment pickers are the sharpest case: a partner admin is not a candidate
 * facilitator or course-team member, and offering them in a type-ahead invites
 * an admin to assign one by accident.
 */
class PartnerAccountExclusionsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../includes/config.php';
        require_once __DIR__ . '/../../includes/people_picker_service.php';

        $this->db->exec(
            "INSERT INTO people (idir, name, status, account_type) VALUES
                ('pickstaff', 'Pick Staff', 'Active', 'staff'),
                ('pickpartner', 'Pick Partner', 'Active', 'partner')"
        );
        $this->db->exec(
            "INSERT INTO people (idir, name, status, is_external, account_type)
             VALUES ('pickext', 'Pick External', 'Active', 1, 'external')"
        );
    }

    /**
     * @return list<string>
     */
    private function idirsFor(string $q, bool $includeExternal = false): array
    {
        return array_column(searchAssignablePeople($this->db, $q, 'active', $includeExternal, 50), 'idir');
    }

    public function testPartnerAccountsAreNotAssignable(): void
    {
        $found = $this->idirsFor('Pick');
        $this->assertContains('pickstaff', $found, 'staff must remain assignable');
        $this->assertNotContains('pickpartner', $found, 'partner accounts must not appear in assignment pickers');
    }

    /**
     * includeExternal opens the picker to shell rows for external assignees. It
     * must not quietly open it to partner administrators as well.
     */
    public function testIncludeExternalStillExcludesPartners(): void
    {
        $found = $this->idirsFor('Pick', true);
        $this->assertContains('pickext', $found, 'includeExternal must still surface shell rows');
        $this->assertNotContains('pickpartner', $found, 'includeExternal must not surface partner accounts');
    }

    public function testExternalsRemainExcludedByDefault(): void
    {
        $found = $this->idirsFor('Pick');
        $this->assertNotContains('pickext', $found, 'externals stay excluded unless asked for');
    }

    /**
     * New shell rows must carry both flags while is_external still has readers,
     * or the two axes drift apart before is_external retires in phase 3.
     */
    /**
     * Rows written before account_type existed carry is_external = 1 but the
     * default 'staff' account_type. The picker must still exclude them — reading
     * only the new axis silently readmitted every legacy shell row.
     */
    public function testLegacyShellRowWithoutAccountTypeStaysExcluded(): void
    {
        $this->db->exec(
            "INSERT INTO people (idir, name, status, is_external) VALUES ('picklegacy', 'Pick Legacy', 'Active', 1)"
        );

        $this->assertNotContains('picklegacy', $this->idirsFor('Pick'));
        $this->assertContains('picklegacy', $this->idirsFor('Pick', true), 'still reachable when externals are asked for');
    }

    public function testShellRowsAreCreatedAsExternalOnBothAxes(): void
    {
        $id = findOrCreateExternalPerson($this->db, 'Brand New External', 'brand.new@example.org', 'pickstaff');

        $row = $this->db->query(
            "SELECT is_external, account_type FROM people WHERE id = " . (int)$id
        )->fetch(\PDO::FETCH_ASSOC);

        $this->assertSame(1, (int)$row['is_external']);
        $this->assertSame('external', $row['account_type']);
    }
}
