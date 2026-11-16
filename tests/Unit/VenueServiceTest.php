<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

require_once __DIR__ . '/../../includes/venue_service.php';

/**
 * Venue CRUD service (#564).
 *
 * Venues had no create or edit path at all — only browse, view, and the super
 * delete harness. These pin the service the new venues/ sub-app dispatches to.
 */
class VenueServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    /** @param array<string, mixed> $overrides */
    private function input(array $overrides = []): array
    {
        return array_merge([
            'venue_name' => 'Harbour Conference Centre',
            'address' => '100 Wharf St',
            'city' => 'Nanaimo',
            'state_province' => 'BC',
            'zip_postal' => 'V9R 1A1',
            'region' => 'VI',
            'contact_name' => 'Dana Lee',
            'business_phone' => '250-555-0100',
            'email' => 'events@harbour.example.com',
            'cancellation_policy' => '48 hours notice',
            'union_status' => '1',
            'active' => '1',
        ], $overrides);
    }

    /** @return array<string, mixed>|false */
    private function row(int $venueId): array|false
    {
        $stmt = $this->db->prepare("SELECT * FROM venues WHERE venue_id = ?");
        $stmt->execute([$venueId]);
        return $stmt->fetch(\PDO::FETCH_ASSOC);
    }

    private function venueCount(): int
    {
        return (int)$this->db->query("SELECT COUNT(*) FROM venues")->fetchColumn();
    }

    // ── form defaults / regions ─────────────────────────────────────────────

    public function testFormDefaultsStartActiveInBc(): void
    {
        // The column defaults to active = 0, so a create that relied on the
        // schema default would produce a venue hidden from the class picker.
        $defaults = venueFormDefaults();
        $this->assertSame(1, $defaults['active']);
        $this->assertSame('BC', $defaults['state_province']);
        $this->assertSame('', $defaults['venue_name']);
    }

    public function testRegionsAreTheLegacySixWithLabels(): void
    {
        $this->assertSame(['VI', 'NVI', 'LM', 'SBC', 'CBC', 'NBC'], array_keys(VENUE_REGIONS));
        $this->assertSame('Lower Mainland', venueRegionLabel('LM'));
        $this->assertSame('SVI', venueRegionLabel('SVI'), 'an unknown legacy code falls back to the raw code');
        $this->assertSame('', venueRegionLabel(null));
    }

    public function testRegionOptionsCarryAnOffListCurrentValue(): void
    {
        $this->assertSame(array_keys(VENUE_REGIONS), array_keys(venueRegionOptions(null)));
        $this->assertSame(array_keys(VENUE_REGIONS), array_keys(venueRegionOptions('LM')));

        $withLegacy = venueRegionOptions('SVI');
        $this->assertArrayHasKey('SVI', $withLegacy);
        $this->assertStringContainsString('legacy', strtolower($withLegacy['SVI']));
    }

    // ── create ──────────────────────────────────────────────────────────────

    public function testCreateVenueInsertsTheRow(): void
    {
        $result = createVenue($this->db, $this->input());

        $this->assertSame('success', $result['type'], $result['message']);
        $row = $this->row((int)$result['venue_id']);
        $this->assertNotFalse($row);
        $this->assertSame('Harbour Conference Centre', $row['venue_name']);
        $this->assertSame('Nanaimo', $row['city']);
        $this->assertSame('VI', $row['region']);
        $this->assertSame('events@harbour.example.com', $row['email']);
        $this->assertSame(1, (int)$row['active']);
        $this->assertSame('TRUE', $row['union_status'], 'union_status keeps the legacy TRUE/FALSE text encoding');
    }

    public function testCreateVenueSanitizesTextAndNormalizesPostalCode(): void
    {
        $result = createVenue($this->db, $this->input([
            'venue_name' => "  Joe\u{2019}s Hall  ",
            'zip_postal' => ' v9r 1a1 ',
            'union_status' => '',
        ]));

        $row = $this->row((int)$result['venue_id']);
        $this->assertSame("Joe's Hall", $row['venue_name']);
        $this->assertSame('V9R 1A1', $row['zip_postal']);
        $this->assertSame('FALSE', $row['union_status']);
    }

    public function testUncheckedActiveCreatesAnInactiveVenue(): void
    {
        $input = $this->input();
        unset($input['active']);

        $result = createVenue($this->db, $input);
        $this->assertSame(0, (int)$this->row((int)$result['venue_id'])['active']);
    }

    public function testBlankOptionalFieldsAreStoredAsNull(): void
    {
        $result = createVenue($this->db, [
            'venue_name' => 'Bare Venue',
            'city' => 'Kamloops',
            'active' => '1',
        ]);

        $row = $this->row((int)$result['venue_id']);
        $this->assertNull($row['email']);
        $this->assertNull($row['region']);
        $this->assertNull($row['contact_name']);
    }

    public function testCreateRequiresNameAndCity(): void
    {
        $before = $this->venueCount();
        $result = createVenue($this->db, $this->input(['venue_name' => '  ', 'city' => '']));

        $this->assertSame('danger', $result['type']);
        $this->assertContains('Venue name is required.', $result['errors']);
        $this->assertContains('City is required.', $result['errors']);
        $this->assertSame($before, $this->venueCount());
        $this->assertSame('', $result['data']['venue_name'], 'normalized input is handed back for re-display');
    }

    public function testCreateRejectsAnInvalidEmail(): void
    {
        $result = createVenue($this->db, $this->input(['email' => 'not-an-email']));

        $this->assertSame('danger', $result['type']);
        $this->assertContains('Email must be a valid email address.', $result['errors']);
    }

    public function testCreateRejectsARegionOffTheFixedList(): void
    {
        $result = createVenue($this->db, $this->input(['region' => 'SVI']));

        $this->assertSame('danger', $result['type']);
        $this->assertContains('Choose a region from the list.', $result['errors']);
    }

    public function testCreateRejectsADuplicateNameInTheSameCity(): void
    {
        // Fixture: (1, 'Test Venue 1', 'Victoria').
        $before = $this->venueCount();
        $result = createVenue($this->db, $this->input(['venue_name' => 'test venue 1', 'city' => 'VICTORIA']));

        $this->assertSame('danger', $result['type']);
        $this->assertCount(1, $result['errors']);
        $this->assertStringContainsString('already exists', $result['errors'][0]);
        $this->assertSame($before, $this->venueCount());
    }

    public function testSameNameInADifferentCityIsAllowed(): void
    {
        $result = createVenue($this->db, $this->input(['venue_name' => 'Test Venue 1', 'city' => 'Nanaimo']));
        $this->assertSame('success', $result['type'], $result['message']);
    }

    public function testCreateIsAudited(): void
    {
        $result = createVenue($this->db, $this->input());

        $stmt = $this->db->prepare("SELECT COUNT(*) FROM audit_log WHERE event_type = 'venues.inserted' AND entity_id = ?");
        $stmt->execute([(string)$result['venue_id']]);
        $this->assertSame(1, (int)$stmt->fetchColumn());
    }

    // ── update ──────────────────────────────────────────────────────────────

    public function testUpdateVenueChangesFieldsAndPreservesVotes(): void
    {
        $this->db->exec("UPDATE venues SET votes = 4 WHERE venue_id = 1");

        $result = updateVenue($this->db, 1, $this->input(['venue_name' => 'Test Venue 1', 'city' => 'Victoria', 'region' => 'NVI']));

        $this->assertSame('success', $result['type'], $result['message']);
        $row = $this->row(1);
        $this->assertSame('NVI', $row['region']);
        $this->assertSame('Dana Lee', $row['contact_name']);
        $this->assertSame(4, (int)$row['votes'], 'votes is not on the form and must survive an edit');
    }

    public function testUpdateDoesNotTreatTheVenueAsItsOwnDuplicate(): void
    {
        $result = updateVenue($this->db, 1, $this->input(['venue_name' => 'Test Venue 1', 'city' => 'Victoria']));
        $this->assertSame('success', $result['type'], $result['message']);
    }

    public function testUpdateRejectsRenamingOntoAnotherVenue(): void
    {
        // Fixture: (2, 'Test Venue 2', 'Vancouver').
        $result = updateVenue($this->db, 1, $this->input(['venue_name' => 'Test Venue 2', 'city' => 'Vancouver']));

        $this->assertSame('danger', $result['type']);
        $this->assertSame('Test Venue 1', $this->row(1)['venue_name']);
    }

    public function testUpdateKeepsAnUnchangedLegacyRegion(): void
    {
        // 37 production venues carry SVI, which is not on the fixed list. Editing
        // their phone number must not force a region decision.
        $this->db->exec("UPDATE venues SET region = 'SVI' WHERE venue_id = 1");

        $result = updateVenue($this->db, 1, $this->input(['venue_name' => 'Test Venue 1', 'city' => 'Victoria', 'region' => 'SVI']));

        $this->assertSame('success', $result['type'], $result['message']);
        $this->assertSame('SVI', $this->row(1)['region']);
    }

    public function testUpdateRejectsSwitchingToADifferentOffListRegion(): void
    {
        $this->db->exec("UPDATE venues SET region = 'SVI' WHERE venue_id = 1");

        $result = updateVenue($this->db, 1, $this->input(['venue_name' => 'Test Venue 1', 'city' => 'Victoria', 'region' => 'HG']));

        $this->assertSame('danger', $result['type']);
        $this->assertSame('SVI', $this->row(1)['region']);
    }

    public function testUpdateMissingVenueFails(): void
    {
        $result = updateVenue($this->db, 999999, $this->input());
        $this->assertSame('danger', $result['type']);
        $this->assertSame('Venue not found.', $result['message']);
    }

    public function testUpdateWithNoChangesWritesNoAuditRow(): void
    {
        $first = updateVenue($this->db, 1, $this->input(['venue_name' => 'Test Venue 1', 'city' => 'Victoria']));
        $this->assertSame('success', $first['type']);
        $audits = (int)$this->db->query("SELECT COUNT(*) FROM audit_log WHERE event_type = 'venues.updated'")->fetchColumn();

        $second = updateVenue($this->db, 1, $this->input(['venue_name' => 'Test Venue 1', 'city' => 'Victoria']));

        $this->assertSame('info', $second['type']);
        $this->assertSame($audits, (int)$this->db->query("SELECT COUNT(*) FROM audit_log WHERE event_type = 'venues.updated'")->fetchColumn());
    }

    // ── activate / deactivate ───────────────────────────────────────────────

    public function testSetVenueActiveTogglesTheFlag(): void
    {
        $off = setVenueActive($this->db, 1, false);
        $this->assertSame('success', $off['type']);
        $this->assertSame(0, (int)$this->row(1)['active']);

        $on = setVenueActive($this->db, 1, true);
        $this->assertSame('success', $on['type']);
        $this->assertSame(1, (int)$this->row(1)['active']);
    }

    public function testSetVenueActiveOnMissingVenueFails(): void
    {
        $this->assertSame('danger', setVenueActive($this->db, 999999, true)['type']);
    }

    // ── reads ───────────────────────────────────────────────────────────────

    public function testListVenuesFiltersAndCountsClasses(): void
    {
        $this->db->exec("UPDATE venues SET region = 'LM' WHERE venue_id = 2");
        $this->db->exec("UPDATE venues SET active = 0 WHERE venue_id = 2");

        $all = listVenues($this->db, []);
        $this->assertSame(['Test Venue 1', 'Test Venue 2'], array_column($all, 'venue_name'));
        // Fixture: CLASS001 + CLASS003 at venue 1, CLASS002 at venue 2.
        $this->assertSame(2, (int)$all[0]['class_count']);

        $this->assertSame(['Test Venue 2'], array_column(listVenues($this->db, ['status' => 'inactive']), 'venue_name'));
        $this->assertSame(['Test Venue 1'], array_column(listVenues($this->db, ['status' => 'active']), 'venue_name'));
        $this->assertSame(['Test Venue 2'], array_column(listVenues($this->db, ['region' => 'LM']), 'venue_name'));
        $this->assertSame(['Test Venue 1'], array_column(listVenues($this->db, ['search' => 'victoria']), 'venue_name'));
    }

    // ── legacy URL shims ────────────────────────────────────────────────────

    public function testLegacyUrlsMapIntoTheSubApp(): void
    {
        // venues.php / venue.php became redirect shims when the pages moved into
        // venues/. The shims use a bare header() (so the sitemap classifies them
        // as redirect infrastructure), which the CLI test harness cannot observe —
        // so the destination is pinned here instead.
        $this->assertSame('/lsapp/venues/', venueLegacyRedirectUrl('/lsapp', 'venues.php', []));
        $this->assertSame('/lsapp/venues/?region=LM&status=active', venueLegacyRedirectUrl('/lsapp', 'venues.php', ['region' => 'LM', 'status' => 'active']));
        $this->assertSame('/lsapp/venues/view.php?id=42', venueLegacyRedirectUrl('/lsapp', 'venue.php', ['id' => '42']));
        $this->assertSame('/lsapp/venues/', venueLegacyRedirectUrl('/lsapp', 'venue.php', []));
        $this->assertSame('/venues/view.php?id=7', venueLegacyRedirectUrl('', 'venue.php', ['id' => '7', 'junk' => 'x']));
    }

    public function testVenueIsUnionizedReadsTheLegacyEncoding(): void
    {
        $this->assertTrue(venueIsUnionized(['union_status' => 'TRUE']));
        $this->assertFalse(venueIsUnionized(['union_status' => 'FALSE']));
        $this->assertFalse(venueIsUnionized(['union_status' => null]));
    }
}
