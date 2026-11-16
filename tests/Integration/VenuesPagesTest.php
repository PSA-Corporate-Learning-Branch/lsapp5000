<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

/**
 * Page-level flows for the venues sub-app (#564): browse, view, create, edit,
 * and activate/deactivate, including who may do what.
 *
 * Fixture users: TEST001 is level 0 (the default REMOTE_USER for
 * requestPage()), TEST002 is promoted to admin here.
 */
class VenuesPagesTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    private const ADMIN = ['REMOTE_USER' => 'IDIR\\TEST002'];
    private const CSRF = ['csrf_token' => 'test-csrf'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->db->exec("UPDATE people SET role_level = 1, Super = '0' WHERE IDIR = 'TEST002'");
    }

    /** @param array<string, string> $overrides */
    private function form(array $overrides = []): array
    {
        return array_merge([
            'csrf_token' => 'test-csrf',
            'venue_name' => 'Okanagan Training Room',
            'address' => '1 Lake Ave',
            'city' => 'Kelowna',
            'state_province' => 'BC',
            'zip_postal' => 'V1Y 1A1',
            'region' => 'SBC',
            'contact_name' => 'Pat Kim',
            'business_phone' => '250-555-0199',
            'email' => 'rooms@okanagan.example.com',
            'cancellation_policy' => '',
            'active' => '1',
        ], $overrides);
    }

    private function venueIdByName(string $name): ?int
    {
        $stmt = $this->db->prepare("SELECT venue_id FROM venues WHERE venue_name = ?");
        $stmt->execute([$name]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : (int)$id;
    }

    // ── browse / view ───────────────────────────────────────────────────────

    public function testIndexListsVenuesAndOffersAddOnlyToAdmins(): void
    {
        $user = $this->requestPage('venues/index.php');
        $this->assertPageRenders($user);
        $this->assertStringContainsString('Test Venue 1', $user['body']);
        $this->assertStringContainsString('venues/view.php?id=1', $user['body']);
        $this->assertStringNotContainsString('venues/create.php', $user['body']);

        $admin = $this->requestPage('venues/index.php', [], [], self::ADMIN);
        $this->assertStringContainsString('venues/create.php', $admin['body']);
    }

    public function testViewShowsUnionStatusAsYesNo(): void
    {
        $this->db->exec("UPDATE venues SET union_status = 'FALSE' WHERE venue_id = 1");

        $response = $this->requestPage('venues/view.php', ['id' => '1']);

        $this->assertPageRenders($response);
        $this->assertStringContainsString('Test Venue 1', $response['body']);
        $this->assertStringNotContainsString('FALSE', $response['body'], 'the raw legacy TRUE/FALSE text must not leak');
    }

    public function testViewShowsStatusClearly(): void
    {
        // The old detail page never said whether a venue was active.
        $active = $this->requestPage('venues/view.php', ['id' => '1']);
        $this->assertStringContainsString('data-venue-status="active"', $active['body']);
        $this->assertStringNotContainsString('This venue is inactive', $active['body']);

        $this->db->exec("UPDATE venues SET active = 0 WHERE venue_id = 1");
        $inactive = $this->requestPage('venues/view.php', ['id' => '1']);
        $this->assertStringContainsString('data-venue-status="inactive"', $inactive['body']);
        $this->assertStringContainsString('This venue is inactive', $inactive['body']);
    }

    public function testInactiveVenueOffersReactivateToAdmins(): void
    {
        $this->db->exec("UPDATE venues SET active = 0 WHERE venue_id = 1");

        $admin = $this->requestPage('venues/view.php', ['id' => '1'], [], self::ADMIN);
        $this->assertStringContainsString('Reactivate', $admin['body']);
        $this->assertStringNotContainsString('Deactivate', $admin['body']);
    }

    public function testViewOffersEditAndDeactivateOnlyToAdmins(): void
    {
        $user = $this->requestPage('venues/view.php', ['id' => '1']);
        $this->assertStringNotContainsString('venues/edit.php?id=1', $user['body']);
        $this->assertStringNotContainsString('venues/set-active.php', $user['body']);

        $admin = $this->requestPage('venues/view.php', ['id' => '1'], [], self::ADMIN);
        $this->assertStringContainsString('venues/edit.php?id=1', $admin['body']);
        $this->assertStringContainsString('venues/set-active.php', $admin['body']);
        $this->assertStringContainsString('Deactivate', $admin['body']);
    }

    public function testViewOfMissingVenueRedirectsToTheList(): void
    {
        $response = $this->requestPage('venues/view.php', ['id' => '999999']);
        $this->assertStringEndsWith('/venues/', (string)$response['redirect']);
    }

    // ── create ──────────────────────────────────────────────────────────────

    public function testCreateIsRefusedForNonAdmins(): void
    {
        $get = $this->requestPage('venues/create.php');
        $this->assertSame(403, $get['status']);

        $post = $this->requestPage('venues/create.php', [], $this->form(), [], self::CSRF);
        $this->assertSame(403, $post['status']);
        $this->assertNull($this->venueIdByName('Okanagan Training Room'));
    }

    public function testCreateFormStartsActive(): void
    {
        $response = $this->requestPage('venues/create.php', [], [], self::ADMIN);

        $this->assertPageRenders($response);
        $this->assertMatchesRegularExpression('/name="active"[^>]*checked/', $response['body']);
        $this->assertStringContainsString('Lower Mainland', $response['body'], 'region is a fixed dropdown');
    }

    public function testAdminCanCreateAVenue(): void
    {
        $response = $this->requestPage('venues/create.php', [], $this->form(), self::ADMIN, self::CSRF);

        $id = $this->venueIdByName('Okanagan Training Room');
        $this->assertNotNull($id, 'the venue row must be created');
        $this->assertStringEndsWith('/venues/view.php?id=' . $id, (string)$response['redirect']);
        $this->assertSame('success', $response['session']['_flash']['type'] ?? null);
    }

    public function testCreateWithErrorsRedisplaysTheForm(): void
    {
        $response = $this->requestPage('venues/create.php', [], $this->form(['city' => '']), self::ADMIN, self::CSRF);

        $this->assertSame(200, $response['status']);
        $this->assertNull($response['redirect']);
        $this->assertStringContainsString('City is required.', $response['body']);
        $this->assertStringContainsString('value="Okanagan Training Room"', $response['body'], 'submitted values are kept');
        $this->assertNull($this->venueIdByName('Okanagan Training Room'));
    }

    // ── edit ────────────────────────────────────────────────────────────────

    public function testEditIsRefusedForNonAdmins(): void
    {
        $response = $this->requestPage('venues/edit.php', ['id' => '1'], $this->form(['venue_name' => 'Hijacked']), [], self::CSRF);

        $this->assertSame(403, $response['status']);
        $this->assertNull($this->venueIdByName('Hijacked'));
    }

    public function testAdminCanEditAVenue(): void
    {
        $form = $this->form(['venue_name' => 'Test Venue 1 (Renovated)', 'city' => 'Victoria', 'region' => 'VI']);
        $response = $this->requestPage('venues/edit.php', ['id' => '1'], $form, self::ADMIN, self::CSRF);

        $this->assertSame(1, $this->venueIdByName('Test Venue 1 (Renovated)'));
        $this->assertStringEndsWith('/venues/view.php?id=1', (string)$response['redirect']);
    }

    public function testEditFormIsPrefilledFromTheRecord(): void
    {
        $this->db->exec("UPDATE venues SET contact_name = 'Robin Fixture', region = 'SVI' WHERE venue_id = 1");

        $response = $this->requestPage('venues/edit.php', ['id' => '1'], [], self::ADMIN);

        $this->assertPageRenders($response);
        $this->assertStringContainsString('value="Robin Fixture"', $response['body']);
        $this->assertMatchesRegularExpression('/<option value="SVI"[^>]*selected/', $response['body'], 'a legacy region stays selected');
    }

    // ── activate / deactivate ───────────────────────────────────────────────

    public function testAdminCanDeactivateAndReactivate(): void
    {
        $off = $this->requestPage('venues/set-active.php', [], ['csrf_token' => 'test-csrf', 'id' => '1', 'active' => '0'], self::ADMIN, self::CSRF);
        $this->assertSame(0, (int)$this->db->query("SELECT active FROM venues WHERE venue_id = 1")->fetchColumn());
        $this->assertStringEndsWith('/venues/view.php?id=1', (string)$off['redirect']);

        $this->requestPage('venues/set-active.php', [], ['csrf_token' => 'test-csrf', 'id' => '1', 'active' => '1'], self::ADMIN, self::CSRF);
        $this->assertSame(1, (int)$this->db->query("SELECT active FROM venues WHERE venue_id = 1")->fetchColumn());
    }

    public function testSetActiveIsRefusedForNonAdmins(): void
    {
        $response = $this->requestPage('venues/set-active.php', [], ['csrf_token' => 'test-csrf', 'id' => '1', 'active' => '0'], [], self::CSRF);

        $this->assertSame(403, $response['status']);
        $this->assertSame(1, (int)$this->db->query("SELECT active FROM venues WHERE venue_id = 1")->fetchColumn());
    }

    public function testSetActiveIgnoresGet(): void
    {
        $this->requestPage('venues/set-active.php', ['id' => '1', 'active' => '0'], [], self::ADMIN);
        $this->assertSame(1, (int)$this->db->query("SELECT active FROM venues WHERE venue_id = 1")->fetchColumn());
    }
}
