<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

/**
 * Issue #453 phase 3b: partner_contacts narrows to an edge table.
 *
 * `idir`, `name`, `email` and `title` come off it — they were a second copy of
 * an identity that now lives in `people` — leaving (partner_id, person_id, role,
 * added_at, retired_at). Three pages read those columns today: course.php:816,
 * partner_view.php:34 and search.php:179, each with its own near-identical
 * query and its own LEFT JOIN back to people.
 *
 * They share a resolver instead, so the columns have one place to disappear
 * from and search.php stops matching on a copy of the directory.
 */
class PartnerContactDisplayTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../includes/partner_service.php';

        $this->db->exec(
            "INSERT INTO partners (id, name, slug, status) VALUES
                (990, 'Ministry of Widgets', 'ministry-of-widgets', 'active')"
        );
        $this->db->exec(
            "INSERT INTO people (id, idir, name, email, title, status, account_type, profile_image) VALUES
                (851, 'zoe', 'Zoe Zebra', 'zoe@gov.bc.ca', 'Director', 'Active', 'partner', 'zoe.jpg'),
                (852, 'amy', 'Amy Aardvark', 'amy@gov.bc.ca', 'Analyst', 'Active', 'partner', NULL)"
        );
    }

    private function link(int $personId, string $role = 'CLP Admin', ?string $retiredAt = null): void
    {
        $this->db->prepare(
            "INSERT INTO partner_contacts (partner_id, person_id, role, retired_at, added_at)
             VALUES (990, ?, ?, ?, '2026-01-01 00:00:00')"
        )->execute([$personId, $role, $retiredAt]);
    }

    public function testIdentityComesFromPeopleNotFromTheContactRow(): void
    {
        $this->link(851);

        $contacts = partnerContactsForDisplay($this->db, 990);

        $this->assertCount(1, $contacts);
        $this->assertSame('Zoe Zebra', $contacts[0]['name']);
        $this->assertSame('zoe@gov.bc.ca', $contacts[0]['email']);
        $this->assertSame('Director', $contacts[0]['title']);
        $this->assertSame('zoe', $contacts[0]['idir']);
        $this->assertSame('zoe.jpg', $contacts[0]['profile_image']);
    }

    public function testRoleStaysOnTheEdgeAndIsNormalizedForDisplay(): void
    {
        $this->link(851, 'CLP Admin');
        $this->link(852, 'Training Specialist');

        $byName = array_column(partnerContactsForDisplay($this->db, 990), null, 'name');

        $this->assertSame('CLP Admin', $byName['Zoe Zebra']['role_label']);
        $this->assertSame(
            '',
            $byName['Amy Aardvark']['role_label'],
            'legacy free-text roles must not reach the page'
        );
    }

    public function testSortedByPersonName(): void
    {
        $this->link(851);
        $this->link(852);

        $this->assertSame(
            ['Amy Aardvark', 'Zoe Zebra'],
            array_column(partnerContactsForDisplay($this->db, 990), 'name')
        );
    }

    public function testRetiredContactsAreExcluded(): void
    {
        $this->link(851, 'CLP Admin', '2026-02-01 00:00:00');

        $this->assertSame([], partnerContactsForDisplay($this->db, 990));
    }

    /**
     * Search matched a copy of the directory held on partner_contacts. After the
     * narrowing there is only one copy, so it matches people — which also means a
     * contact found by their current directory name rather than whatever was
     * typed when the contact was created.
     */
    public function testSearchMatchesTheDirectoryIdentity(): void
    {
        $this->link(851);

        $this->assertCount(1, searchPartnerContacts($this->db, 'Zebra'), 'by name');
        $this->assertCount(1, searchPartnerContacts($this->db, 'zoe@gov'), 'by email');
        $this->assertCount(1, searchPartnerContacts($this->db, 'Direct'), 'by title');
        $this->assertSame([], searchPartnerContacts($this->db, 'Nonexistent'));
    }

    public function testSearchExcludesRetiredContacts(): void
    {
        $this->link(851, 'CLP Admin', '2026-02-01 00:00:00');

        $this->assertSame([], searchPartnerContacts($this->db, 'Zebra'));
    }

    public function testSearchCarriesThePartnerForLinking(): void
    {
        $this->link(851);

        $hit = searchPartnerContacts($this->db, 'Zebra')[0];
        $this->assertSame(990, $hit['partner_id']);
        $this->assertSame('Ministry of Widgets', $hit['partner_name']);
    }

    /**
     * One person can contact several partners, so search must return a row per
     * affiliation rather than collapsing them.
     */
    public function testSearchReturnsOneRowPerPartnerForTheSamePerson(): void
    {
        $this->db->exec("INSERT INTO partners (id, name, slug, status) VALUES (991, 'Office of Gadgets', 'gadgets', 'active')");
        $this->link(851);
        $this->db->prepare(
            "INSERT INTO partner_contacts (partner_id, person_id, role, added_at) VALUES (991, 851, 'CLP Admin', '2026-01-01 00:00:00')"
        )->execute();

        $this->assertCount(2, searchPartnerContacts($this->db, 'Zebra'));
    }
}
