<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/validation.php';
require_once __DIR__ . '/../../includes/people_picker_service.php';
require_once __DIR__ . '/../../includes/class_service.php';
require_once __DIR__ . '/../../includes/digest_service.php';

/**
 * Issue #108: an external (shell) person can be assigned and shows in detail
 * joins, but must be excluded from active-staff surfaces — the picker's active
 * scope, the digest recipient lookup, and the people-audit candidate set (so it
 * is never reconciled against the demographic API).
 */
class PeoplePickerExternalTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    public function testExternalIsAssignableButHiddenFromStaffSurfaces(): void
    {
        $extId = findOrCreateExternalPerson($this->db, 'Outside Expert', 'expert@vendor.com', 'TEST002');

        // assignable to a class
        $result = updateClassIdirList($this->db, 'CLASS001', 'Facilitating', (string)$extId, 'add');
        $this->assertSame('Facilitator added.', $result['message']);

        // shows in the class facilitator join
        $joined = $this->db->query(
            "SELECT p.name FROM classes_people cp JOIN people p ON p.id = cp.person_id
             WHERE cp.class_id = 'CLASS001' AND p.is_external = 1"
        )->fetchColumn();
        $this->assertSame('Outside Expert', $joined);

        // NOT in the active picker scope
        $activeIdirs = array_column(searchAssignablePeople($this->db, 'Outside', 'active', false, 50), 'idir');
        $this->assertEmpty($activeIdirs);

        // NOT a digest recipient
        $this->assertNull(findActivePersonByEmail($this->db, 'expert@vendor.com'));

        // NOT a people-audit candidate (mirror of tools/people-audit.php WHERE clause)
        $candidate = $this->db->query(
            "SELECT idir FROM people
             WHERE status IN ('Active', 'On Hold') AND contractor_org IS NULL AND is_external = 0
               AND email = 'expert@vendor.com'"
        )->fetchColumn();
        $this->assertFalse($candidate, 'external person must not be a people-audit candidate');
    }
}
