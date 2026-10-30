<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

/**
 * Issue #458: partner administrators hold `people` rows (#453), so they show up
 * throughout the app with nothing marking them as external. Resolving a person's
 * partner affiliations is the shared piece behind showing that on person.php and
 * people.php — and behind course.php / partner_view.php once #453 phase 3b
 * narrows partner_contacts to an edge table.
 *
 * The role column is the awkward part: 12 distinct values are in use, two of
 * them canonical and the rest blank, 'Unknown', or free text. A committee member
 * is not an administrator, so the resolver must never assert a role it cannot
 * back up.
 */
class PersonPartnerAffiliationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../includes/partner_service.php';

        $this->db->exec(
            "INSERT INTO people (idir, id, name, status, account_type) VALUES
                ('clpa1', 601, 'Cee Elpea', 'Active', 'partner'),
                ('staff1', 602, 'Stan Staff', 'Active', 'staff')"
        );
        $this->db->exec(
            "INSERT INTO partners (id, name, slug, status) VALUES
                (901, 'Zed Ministry', 'zed-ministry', 'active'),
                (902, 'Alpha Office', 'alpha-office', 'active')"
        );
    }

    private function addContact(int $partnerId, int $personId, string $role = '', ?string $retiredAt = null): void
    {
        $this->db->prepare(
            "INSERT INTO partner_contacts (partner_id, person_id, role, retired_at, added_at)
             VALUES (?, ?, ?, ?, '2026-01-01 00:00:00')"
        )->execute([$partnerId, $personId, $role, $retiredAt]);
    }

    public function testReturnsEmptyForSomeoneWithNoAffiliations(): void
    {
        $this->assertSame([], personPartnerAffiliations($this->db, 602));
    }

    public function testResolvesTheOrganizationName(): void
    {
        $this->addContact(901, 601, 'CLP Admin');

        $found = personPartnerAffiliations($this->db, 601);
        $this->assertCount(1, $found);
        $this->assertSame(901, $found[0]['partner_id']);
        $this->assertSame('Zed Ministry', $found[0]['partner_name']);
        $this->assertSame('zed-ministry', $found[0]['partner_slug']);
    }

    /**
     * A person can administer more than one partner — three of the real ones do.
     * Both display surfaces must render a list, so the resolver returns one.
     */
    public function testReturnsEveryActiveAffiliationSortedByOrganization(): void
    {
        $this->addContact(901, 601, 'CLP Admin');
        $this->addContact(902, 601, 'CLP Admin');

        $found = personPartnerAffiliations($this->db, 601);
        $this->assertCount(2, $found);
        $this->assertSame(['Alpha Office', 'Zed Ministry'], array_column($found, 'partner_name'));
    }

    public function testRetiredAffiliationsAreExcluded(): void
    {
        $this->addContact(901, 601, 'CLP Admin', '2026-02-01 00:00:00');

        $this->assertSame([], personPartnerAffiliations($this->db, 601));
    }

    /**
     * This used to insert a contact with a NULL person_id and assert it did not
     * leak. Since #453 phase 3b that row cannot exist — person_id is NOT NULL,
     * and PartnerContactDisplayTest pins the constraint itself. What is still
     * worth asserting is the scoping: one person's affiliations must never
     * include another's.
     */
    public function testAnotherPersonsAffiliationsDoNotLeakIn(): void
    {
        $this->addContact(901, 601, 'CLP Admin');
        $this->addContact(902, 602, 'CLP Admin');

        $mine = personPartnerAffiliations($this->db, 601);

        $this->assertCount(1, $mine);
        $this->assertSame('Zed Ministry', $mine[0]['partner_name']);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function roleLabelProvider(): array
    {
        return [
            'canonical admin' => ['CLP Admin', 'CLP Admin'],
            'canonical committee' => ['CLP Committee member', 'CLP Committee member'],
            'blank' => ['', ''],
            'legacy Unknown' => ['Unknown', ''],
            'legacy free text' => ['Training Specialist', ''],
            'legacy near-miss' => ['Admin', ''],
        ];
    }

    /**
     * The label must never assert "admin" for someone whose role does not say so.
     * Two thirds of the real rows are blank or 'Unknown', and one is a committee
     * member — calling all of them administrators would be a factual claim the
     * data does not support.
     *
     * @dataProvider roleLabelProvider
     */
    public function testRoleLabelOnlyAssertsCanonicalRoles(string $stored, string $expected): void
    {
        $this->addContact(901, 601, $stored);

        $found = personPartnerAffiliations($this->db, 601);
        $this->assertSame($expected, $found[0]['role_label']);
        $this->assertSame($stored, $found[0]['role'], 'the raw value stays available');
    }

    public function testAdminFlagIsTrueOnlyForTheCanonicalAdminRole(): void
    {
        $this->addContact(901, 601, 'CLP Admin');
        $this->addContact(902, 601, 'CLP Committee member');

        $byName = array_column(personPartnerAffiliations($this->db, 601), null, 'partner_name');
        $this->assertTrue($byName['Zed Ministry']['is_admin']);
        $this->assertFalse($byName['Alpha Office']['is_admin']);
    }

    /**
     * people.php renders a page of people at a time, so it needs the map form
     * rather than a query per row.
     */
    public function testBulkLoaderKeysAffiliationsByPersonId(): void
    {
        $this->addContact(901, 601, 'CLP Admin');
        $this->addContact(902, 601, 'CLP Committee member');

        $map = partnerAffiliationsByPerson($this->db);

        $this->assertArrayHasKey(601, $map);
        $this->assertCount(2, $map[601]);
        $this->assertSame(['Alpha Office', 'Zed Ministry'], array_column($map[601], 'partner_name'));
    }

    public function testBulkLoaderOmitsPeopleWithNoAffiliations(): void
    {
        $this->addContact(901, 601, 'CLP Admin');

        $map = partnerAffiliationsByPerson($this->db);

        $this->assertArrayNotHasKey(602, $map, 'staff with no affiliation must not appear');
    }

    public function testBulkLoaderAgreesWithTheSinglePersonLookup(): void
    {
        $this->addContact(901, 601, 'CLP Admin');
        $this->addContact(902, 601, '');

        $map = partnerAffiliationsByPerson($this->db);

        $this->assertEquals(personPartnerAffiliations($this->db, 601), $map[601]);
    }

    public function testBulkLoaderExcludesRetired(): void
    {
        $this->addContact(901, 601, 'CLP Admin', '2026-02-01 00:00:00');

        $this->assertSame([], partnerAffiliationsByPerson($this->db));
    }

    /**
     * Decommissioning retires the affiliation, while the person's account stays
     * a partner account and must not gain internal staff access.
     */
    public function testDecommissionRetiresAffiliationWithoutChangingAccountType(): void
    {
        $this->addContact(901, 601, 'CLP Admin');
        $this->db->exec("UPDATE partners SET status = 'inactive' WHERE id = 901");

        $this->assertSame([], personPartnerAffiliations($this->db, 601));
        $this->assertSame([], partnerAffiliationsByPerson($this->db));
        $this->assertNotEmpty($this->db->query('SELECT retired_at FROM partner_contacts WHERE person_id = 601')->fetchColumn());
        $this->assertSame('partner', $this->db->query('SELECT account_type FROM people WHERE id = 601')->fetchColumn());
    }
}
