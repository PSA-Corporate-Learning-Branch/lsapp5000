<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

/**
 * Issue #453 phase 4: a partner contact must never be created without a linked
 * `people` row.
 *
 * Every writer resolved person_id with
 *     (SELECT id FROM people WHERE idir = ? COLLATE NOCASE)
 * a scalar subquery that yields NULL when the person is not in `people` — and
 * partner administrators are by definition not Branch staff. The INSERT then
 * succeeded and the UI reported "Contact added", while LearningHUB authorization
 * (which INNER JOINs people on person_id) granted nothing. That is what locked
 * out 48 contacts including CIRMO's.
 *
 * The fix is structural: resolve or create the person and write the contact in
 * one transaction, or write nothing at all. These tests pin the invariant rather
 * than the implementation, so any future writer that reintroduces the subquery
 * fails here.
 */
class PartnerContactPersonLinkTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../includes/partner_service.php';

        $this->db->exec(
            "INSERT INTO partners (id, name, slug, status)
             VALUES (960, 'Ministry of Widgets', 'ministry-of-widgets', 'active')"
        );
        $this->db->exec(
            "INSERT INTO people (idir, id, name, email, status, role_level, account_type)
             VALUES ('existingstaff', 801, 'Ex Isting', 'ex.isting@gov.bc.ca', 'Active', 2, 'staff')"
        );
    }

    private function contactRow(int $id): array
    {
        $stmt = $this->db->prepare("SELECT * FROM partner_contacts WHERE id = ?");
        $stmt->execute([$id]);
        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * The core regression. A person not yet in `people` must come out linked,
     * not stranded.
     */
    public function testCreatesThePersonWhenTheyAreNotInTheDirectory(): void
    {
        $result = createLinkedPartnerContact($this->db, 960, [
            'idir' => 'brandnew',
            'name' => 'Brand New',
            'email' => 'brand.new@gov.bc.ca',
            'title' => 'Learning Specialist',
            'role' => 'CLP Admin',
        ]);

        $this->assertSame('success', $result['type'], $result['message']);
        $contact = $this->contactRow((int)$result['contact_id']);
        $this->assertNotNull($contact['person_id'], 'person_id must never be NULL');

        $person = $this->db->query("SELECT * FROM people WHERE id = " . (int)$contact['person_id'])
            ->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('brandnew', $person['idir']);
        $this->assertSame('partner', $person['account_type'], 'a created partner must not be staff');
        $this->assertSame(0, (int)$person['role_level']);
    }

    public function testLinksToAnExistingPersonInsteadOfDuplicating(): void
    {
        $before = (int)$this->db->query("SELECT COUNT(*) FROM people")->fetchColumn();

        $result = createLinkedPartnerContact($this->db, 960, [
            'idir' => 'existingstaff',
            'name' => 'Ex Isting',
            'email' => 'ex.isting@gov.bc.ca',
        ]);

        $after = (int)$this->db->query("SELECT COUNT(*) FROM people")->fetchColumn();
        $this->assertSame($before, $after, 'no duplicate people row');
        $this->assertSame(801, (int)$this->contactRow((int)$result['contact_id'])['person_id']);
    }

    /**
     * Several partner contacts are Branch staff, and one is a super user who is a
     * contact for three partners. Linking them must never rewrite their account.
     */
    public function testNeverDemotesAnExistingStaffAccount(): void
    {
        createLinkedPartnerContact($this->db, 960, ['idir' => 'existingstaff', 'name' => 'Ex Isting']);

        $person = $this->db->query("SELECT account_type, role_level FROM people WHERE id = 801")
            ->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('staff', $person['account_type'], 'must not be demoted to partner');
        $this->assertSame(2, (int)$person['role_level'], 'must not lose privileges');
    }

    public function testMatchesAnExistingPersonCaseInsensitively(): void
    {
        $result = createLinkedPartnerContact($this->db, 960, ['idir' => 'EXISTINGSTAFF', 'name' => 'Ex Isting']);

        $this->assertSame(801, (int)$this->contactRow((int)$result['contact_id'])['person_id']);
    }

    public function testStoresANewPersonsIdirLowercased(): void
    {
        $result = createLinkedPartnerContact($this->db, 960, ['idir' => 'SHOUTY', 'name' => 'Shouty Person']);

        $personId = (int)$this->contactRow((int)$result['contact_id'])['person_id'];
        $this->assertSame('shouty', $this->db->query("SELECT idir FROM people WHERE id = $personId")->fetchColumn());
    }

    /**
     * Failing loudly is the point. A contact with no usable identity must not be
     * written at all — a half-created row is what this whole phase exists to stop.
     */
    public function testRefusesToCreateAContactWithNoIdir(): void
    {
        $result = createLinkedPartnerContact($this->db, 960, ['idir' => '', 'name' => 'No Idir']);

        $this->assertSame('danger', $result['type']);
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM partner_contacts")->fetchColumn());
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM people")->fetchColumn());
    }

    public function testRefusesPlaceholderIdentities(): void
    {
        $result = createLinkedPartnerContact($this->db, 960, [
            'idir' => 'unknown',
            'name' => 'Unknown',
            'email' => 'unknown@gov.bc.ca',
        ]);

        $this->assertSame('danger', $result['type']);
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM partner_contacts")->fetchColumn());
    }

    /**
     * The schema has always supported non-employee contacts — display-only people
     * shown on course.php and partner_view.php who never sign in. Refusing them
     * would remove a documented capability, so they get an external shell row
     * instead: person_id is still never NULL, and a shell has no real IDIR to
     * match REMOTE_USER against, so it grants no access by construction.
     */
    public function testNonEmployeeContactGetsAnExternalShellRatherThanBeingRefused(): void
    {
        $result = createLinkedPartnerContact($this->db, 960, [
            'idir' => '',
            'name' => 'Outside Consultant',
            'email' => 'consultant@example.org',
        ]);

        $this->assertSame('success', $result['type'], $result['message']);
        $personId = (int)$this->contactRow((int)$result['contact_id'])['person_id'];
        $this->assertGreaterThan(0, $personId, 'person_id must still be set');

        $person = $this->db->query("SELECT account_type, is_external FROM people WHERE id = $personId")
            ->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('external', $person['account_type'], 'a non-employee is external, not a partner account');
        $this->assertSame(1, (int)$person['is_external']);
    }

    /**
     * Neither half of the write may survive on its own.
     */
    public function testLeavesNothingBehindWhenTheContactInsertFails(): void
    {
        $peopleBefore = (int)$this->db->query("SELECT COUNT(*) FROM people")->fetchColumn();

        // partner 999 does not exist; the FK on partner_contacts rejects it.
        $this->db->exec('PRAGMA foreign_keys = ON');
        $result = createLinkedPartnerContact($this->db, 999, ['idir' => 'orphaned', 'name' => 'Orph Aned']);

        $this->assertSame('danger', $result['type']);
        $this->assertSame(
            $peopleBefore,
            (int)$this->db->query("SELECT COUNT(*) FROM people")->fetchColumn(),
            'the person must be rolled back with the contact'
        );
    }

    public function testNormalizesTheRoleLikeTheOtherWriters(): void
    {
        $result = createLinkedPartnerContact($this->db, 960, [
            'idir' => 'rolecheck',
            'name' => 'Role Check',
            'role' => 'Supreme Overlord',
        ]);

        $this->assertSame('', $this->contactRow((int)$result['contact_id'])['role']);
    }

    /**
     * The same person can administer more than one partner.
     */
    public function testTheSamePersonCanBeAddedToASecondPartner(): void
    {
        $this->db->exec("INSERT INTO partners (id, name, slug, status) VALUES (961, 'Second Org', 'second-org', 'active')");

        $first = createLinkedPartnerContact($this->db, 960, ['idir' => 'twohats', 'name' => 'Two Hats']);
        $second = createLinkedPartnerContact($this->db, 961, ['idir' => 'twohats', 'name' => 'Two Hats']);

        $this->assertSame('success', $second['type'], $second['message']);
        $this->assertSame(
            (int)$this->contactRow((int)$first['contact_id'])['person_id'],
            (int)$this->contactRow((int)$second['contact_id'])['person_id'],
            'both contacts point at one person'
        );
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM people WHERE idir = 'twohats'")->fetchColumn());
    }
}
