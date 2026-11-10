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

    public function testPreferredNameIsUsedForDisplayLookupOrderingAndSearch(): void
    {
        $this->db->exec(
            "UPDATE people SET preferred_name = 'Aaron', last_name = 'Zebra' WHERE id = 851"
        );
        $this->link(851);
        $this->link(852);

        $display = partnerContactsForDisplay($this->db, 990);
        $this->assertSame(
            ['Aaron Zebra', 'Amy Aardvark'],
            array_column($display, 'name'),
            'contacts must be displayed and sorted by preferred name'
        );

        $identity = partnerContactIdentityByIdir($this->db, 'zoe');
        $this->assertNotNull($identity);
        $this->assertSame('Aaron Zebra', $identity['name'], 'LearningHUB pre-fill must use the preferred name');

        $admin = partnerContactsForAdmin($this->db, 990);
        $this->assertSame('Aaron Zebra', $admin[0]['name'], 'the admin contact list must use the preferred name');

        $search = searchPartnerContacts($this->db, 'Aaron Zebra');
        $this->assertCount(1, $search, 'a contact must be searchable by preferred name');
        $this->assertSame('Aaron Zebra', $search[0]['name']);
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

    public function testFormerContactIdentityCanPrefillANewAccessRequest(): void
    {
        $this->link(851, 'CLP Admin', '2026-02-01 00:00:00');

        $identity = partnerContactIdentityByIdir($this->db, 'ZOE');
        $this->assertSame('Zoe Zebra', $identity['name']);
        $this->assertSame('zoe@gov.bc.ca', $identity['email']);
        $this->assertSame([], partnerContactsForDisplay($this->db, 990));
        $this->assertSame([], partnerContactEmails($this->db, 990));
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

    // ---- the narrowed shape (#453 phase 3b part 2) ---------------------

    /**
     * The identity columns are gone. partner_contacts is (partner_id, person_id,
     * role, added_at, retired_at) and nothing else — anything reintroducing a
     * second copy of a person's name belongs on `people`.
     */
    public function testTheIdentityColumnsAreGone(): void
    {
        $columns = array_column(
            $this->db->query("PRAGMA table_info(partner_contacts)")->fetchAll(\PDO::FETCH_ASSOC),
            'name'
        );

        foreach (['idir', 'name', 'email', 'title'] as $dropped) {
            $this->assertNotContains($dropped, $columns, "partner_contacts.$dropped must not exist");
        }
        $this->assertContains('person_id', $columns);
        $this->assertContains('role', $columns);
    }

    /**
     * person_id NOT NULL is the whole point. A contact resolving to nobody
     * grants nothing — hub authorization joins this column — so a NULL was never
     * a valid state, only an undetected one, and it locked out 48 people.
     */
    public function testPersonIdIsNotNullable(): void
    {
        $col = null;
        foreach ($this->db->query("PRAGMA table_info(partner_contacts)")->fetchAll(\PDO::FETCH_ASSOC) as $c) {
            if ($c['name'] === 'person_id') {
                $col = $c;
            }
        }

        $this->assertNotNull($col);
        $this->assertSame(1, (int)$col['notnull'], 'person_id must be NOT NULL');
    }

    public function testAnUnlinkedContactCannotBeInserted(): void
    {
        $this->expectException(\PDOException::class);
        $this->db->exec(
            "INSERT INTO partner_contacts (partner_id, person_id, role, added_at)
             VALUES (990, NULL, 'CLP Admin', '2026-01-01 00:00:00')"
        );
    }

    /**
     * Re-adding somebody who is already an active contact should be a no-op, not
     * a second row that doubles them in every display and every notification.
     */
    public function testAPersonCannotBeAnActiveContactTwiceForOnePartner(): void
    {
        $this->link(851);

        $this->expectException(\PDOException::class);
        $this->link(851);
    }

    /**
     * But retiring and re-adding must work — the partial index only covers
     * active rows, so history does not block a genuine return.
     */
    public function testAPersonCanBeReAddedAfterBeingRetired(): void
    {
        $this->link(851, 'CLP Admin', '2026-02-01 00:00:00');
        $this->link(851);

        $this->assertCount(1, partnerContactsForDisplay($this->db, 990), 'only the active row shows');
        $this->assertSame(
            2,
            (int)$this->db->query("SELECT COUNT(*) FROM partner_contacts WHERE person_id = 851")->fetchColumn(),
            'the retired row is kept as history'
        );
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
