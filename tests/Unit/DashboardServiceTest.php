<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

require_once dirname(__DIR__, 2) . '/includes/dashboard_service.php';

/**
 * Persistence for the customizable dashboard (#264).
 *
 * The pure registry/encode/decode layer is covered by DashboardWidgetsTest with
 * no database. These tests pin the guarantees that only exist once storage is
 * involved: an empty dashboard survives as a choice rather than decaying back
 * into the default, a reset genuinely un-customizes, and the layout column is
 * covered by the people audit triggers.
 */
class DashboardServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    /** @return list<array{slug: string, width: int}> */
    private function layout(string ...$slugs): array
    {
        return normalizeDashboardLayout(array_map(
            fn (string $s) => ['slug' => $s, 'width' => null],
            $slugs
        ));
    }

    public function testLayoutIsNullUntilCustomized(): void
    {
        $this->assertNull(getDashboardLayoutRaw($this->db, 'TEST001'));
    }

    public function testSaveThenReadRoundTrips(): void
    {
        saveDashboardLayout($this->db, 'TEST001', $this->layout('week-calendar', 'top-facilitators'));

        $raw = getDashboardLayoutRaw($this->db, 'TEST001');
        $this->assertSame('week-calendar:12,top-facilitators:6', $raw);
        $this->assertSame(
            ['week-calendar', 'top-facilitators'],
            array_column(decodeDashboardLayout($raw), 'slug')
        );
    }

    public function testSaveIsScopedToOnePerson(): void
    {
        saveDashboardLayout($this->db, 'TEST001', $this->layout('week-calendar'));

        $this->assertNotNull(getDashboardLayoutRaw($this->db, 'TEST001'));
        $this->assertNull(getDashboardLayoutRaw($this->db, 'TEST002'), 'One person customizing must not touch another');
    }

    public function testIdirLookupIsCaseInsensitive(): void
    {
        saveDashboardLayout($this->db, 'test001', $this->layout('week-calendar'));
        $this->assertSame('week-calendar:12', getDashboardLayoutRaw($this->db, 'TEST001'));
    }

    public function testSaveReportsTheWidgetCount(): void
    {
        $result = saveDashboardLayout($this->db, 'TEST001', $this->layout('week-calendar', 'ed-card'));
        $this->assertSame('success', $result['type']);
        $this->assertStringContainsString('2 widgets', $result['message']);

        $one = saveDashboardLayout($this->db, 'TEST001', $this->layout('week-calendar'));
        $this->assertStringContainsString('1 widget.', $one['message'], 'Must not say "1 widgets"');
    }

    public function testAnEmptyLayoutIsStoredAsTheNoneSentinelNotNull(): void
    {
        // The whole point of the sentinel: NULL means "never customized" and
        // renders the default, so storing NULL here would resurrect every widget
        // the user just removed on their next page load.
        saveDashboardLayout($this->db, 'TEST001', []);

        $this->assertSame('none', getDashboardLayoutRaw($this->db, 'TEST001'));
        $this->assertSame([], resolveDashboardLayout([], getDashboardLayoutRaw($this->db, 'TEST001'))['layout']);
    }

    public function testResetClearsToNullSoTheDefaultComesBack(): void
    {
        saveDashboardLayout($this->db, 'TEST001', $this->layout('week-calendar'));
        $result = resetDashboardLayout($this->db, 'TEST001');

        $this->assertSame('success', $result['type']);
        $this->assertNull(getDashboardLayoutRaw($this->db, 'TEST001'));
        $this->assertSame(
            defaultDashboardLayout(),
            resolveDashboardLayout([], getDashboardLayoutRaw($this->db, 'TEST001'))['layout']
        );
    }

    public function testResetAfterRemovingEverythingRestoresTheDefault(): void
    {
        // 'none' -> NULL is the only way back from an empty dashboard.
        saveDashboardLayout($this->db, 'TEST001', []);
        resetDashboardLayout($this->db, 'TEST001');

        $this->assertNull(getDashboardLayoutRaw($this->db, 'TEST001'));
    }

    public function testSaveRejectsAnUnknownPerson(): void
    {
        $result = saveDashboardLayout($this->db, 'NOPE999', $this->layout('week-calendar'));

        $this->assertSame('danger', $result['type']);
        $this->assertStringContainsString('could not be found', $result['message']);
    }

    public function testResetRejectsAnUnknownPerson(): void
    {
        $result = resetDashboardLayout($this->db, 'NOPE999');
        $this->assertSame('danger', $result['type']);
    }

    public function testGetForAnUnknownPersonIsNullNotAnError(): void
    {
        $this->assertNull(getDashboardLayoutRaw($this->db, 'NOPE999'));
    }

    public function testSavingALayoutIsAudited(): void
    {
        // people's audit triggers carry explicit json_object() column lists, so a
        // new column is silently absent from the audit trail until they are
        // updated (CLAUDE.md). This is the test that catches that.
        saveDashboardLayout($this->db, 'TEST001', $this->layout('week-calendar'));

        $changes = $this->db->query("
            SELECT changes_json FROM audit_log
            WHERE entity_type = 'people' AND action = 'update' AND entity_id = 'TEST001'
            ORDER BY id DESC LIMIT 1
        ")->fetchColumn();

        $this->assertNotFalse($changes, 'Saving a layout must write an audit row');
        $decoded = json_decode((string)$changes, true);
        $this->assertArrayHasKey('dashboard_widgets', $decoded, 'The people audit triggers must cover dashboard_widgets');
        $this->assertNull($decoded['dashboard_widgets']['old']);
        $this->assertSame('week-calendar:12', $decoded['dashboard_widgets']['new']);
    }

    public function testGarbageInTheColumnDegradesToTheDefaultRatherThanBreaking(): void
    {
        // Hand-edited or half-migrated data must not blank someone's dashboard.
        $this->db->exec("UPDATE people SET dashboard_widgets = 'nonsense:99,junk' WHERE idir = 'TEST001'");

        $resolved = resolveDashboardLayout([], getDashboardLayoutRaw($this->db, 'TEST001'));
        $this->assertSame(defaultDashboardLayout(), $resolved['layout']);
    }
}
