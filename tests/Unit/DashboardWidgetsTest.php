<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the dashboard widget registry and layout helpers.
 *
 * The helpers in includes/dashboard_widgets.php are pure functions (submitted
 * slugs + stored string in, ordered layout out), so these tests need no
 * database, session, or app bootstrap. The DB-touching half lives in
 * includes/dashboard_service.php and is covered separately.
 */
class DashboardWidgetsTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../includes/dashboard_widgets.php';
    }

    /** @return list<string> */
    private function slugsOf(array $layout): array
    {
        return array_column($layout, 'slug');
    }

    // ---------------- Registry ----------------

    public function testRegistryEntriesAreWellFormed(): void
    {
        foreach (dashboardWidgetRegistry() as $slug => $def) {
            $this->assertIsString($slug);
            $this->assertMatchesRegularExpression('/^[a-z0-9-]+$/', $slug, "Slug '$slug' must be kebab-case");
            $this->assertNotSame('', $def['title'] ?? '', "Widget '$slug' must have a title");
            $this->assertContains($def['width'] ?? null, DASHBOARD_WIDGET_WIDTHS, "Widget '$slug' has an unsupported width");
            $this->assertNotSame('', $def['description'] ?? '', "Widget '$slug' must have a description for the editor tile");
        }
    }

    public function testRegistryCoversTheSeventeenExtractedSections(): void
    {
        // Locked by #264. Adding a widget is a deliberate act — update this list.
        $this->assertSame([
            'global-search',
            'week-calendar',
            'ed-card',
            'team-cards',
            'org-stat-tiles',
            'top-partners',
            'course-team-roles',
            'course-taxonomy',
            'platform-cards',
            'lsapp-features',
            'top-facilitators',
            'top-administrators',
            'chart-classes-facilitated',
            'chart-service-requests',
            'top-contributors',
            'top-stewards',
            'top-developers',
        ], array_keys(dashboardWidgetRegistry()));
    }

    public function testEveryWidgetHasAPartialOnDisk(): void
    {
        foreach (array_keys(dashboardWidgetRegistry()) as $slug) {
            $this->assertFileExists(
                __DIR__ . '/../../includes/dashboard/_' . $slug . '.php',
                "Widget '$slug' is registered but has no render partial"
            );
        }
    }

    // ---------------- Default layout ----------------

    public function testDefaultLayoutIsEveryWidgetInDocumentOrder(): void
    {
        // The out-of-the-box dashboard must reproduce the pre-#264 page, so a
        // user who never opens the editor sees no change.
        $this->assertSame(array_keys(dashboardWidgetRegistry()), $this->slugsOf(defaultDashboardLayout()));
    }

    public function testDefaultLayoutWidthsMatchTheRegistry(): void
    {
        $registry = dashboardWidgetRegistry();
        foreach (defaultDashboardLayout() as $item) {
            $this->assertSame($registry[$item['slug']]['width'], $item['width']);
        }
    }

    // ---------------- Normalize ----------------

    public function testNormalizeDropsUnknownSlugs(): void
    {
        $layout = normalizeDashboardLayout([
            ['slug' => 'week-calendar', 'width' => null],
            ['slug' => 'not-a-widget', 'width' => null],
        ]);
        $this->assertSame(['week-calendar'], $this->slugsOf($layout));
    }

    public function testNormalizePreservesSubmittedOrder(): void
    {
        $layout = normalizeDashboardLayout([
            ['slug' => 'top-developers', 'width' => null],
            ['slug' => 'global-search', 'width' => null],
            ['slug' => 'week-calendar', 'width' => null],
        ]);
        $this->assertSame(['top-developers', 'global-search', 'week-calendar'], $this->slugsOf($layout));
    }

    public function testNormalizeDropsDuplicatesKeepingFirstPosition(): void
    {
        $layout = normalizeDashboardLayout([
            ['slug' => 'week-calendar', 'width' => null],
            ['slug' => 'global-search', 'width' => null],
            ['slug' => 'week-calendar', 'width' => null],
        ]);
        $this->assertSame(['week-calendar', 'global-search'], $this->slugsOf($layout));
    }

    public function testNormalizeDropsNonStringSlugs(): void
    {
        $layout = normalizeDashboardLayout([
            ['slug' => 'week-calendar', 'width' => null],
            ['slug' => 42, 'width' => null],
            ['slug' => null, 'width' => null],
            ['nonsense' => true],
        ]);
        $this->assertSame(['week-calendar'], $this->slugsOf($layout));
    }

    public function testNormalizeCoercesWidthToTheRegistryValue(): void
    {
        // Widths are registry-fixed for now (#264). The stored format carries the
        // pair so user-selectable widths need no migration later, but until that
        // ships, a stored or submitted width is not authoritative.
        $layout = normalizeDashboardLayout([
            ['slug' => 'top-facilitators', 'width' => 12],
            ['slug' => 'week-calendar', 'width' => 6],
        ]);
        $this->assertSame(6, $layout[0]['width'], 'top-facilitators is a half-width widget');
        $this->assertSame(12, $layout[1]['width'], 'week-calendar is a full-width widget');
    }

    public function testNormalizeAppliesTheAllowedSlugFilter(): void
    {
        $layout = normalizeDashboardLayout([
            ['slug' => 'week-calendar', 'width' => null],
            ['slug' => 'global-search', 'width' => null],
        ], ['global-search']);
        $this->assertSame(['global-search'], $this->slugsOf($layout));
    }

    public function testNormalizeReturnsAListNotAGappedArray(): void
    {
        $layout = normalizeDashboardLayout([
            ['slug' => 'nope', 'width' => null],
            ['slug' => 'week-calendar', 'width' => null],
        ]);
        $this->assertSame([0], array_keys($layout));
    }

    // ---------------- Encode / decode ----------------

    public function testEncodeProducesSlugWidthPairs(): void
    {
        $this->assertSame('week-calendar:12,top-facilitators:6', encodeDashboardLayout([
            ['slug' => 'week-calendar', 'width' => 12],
            ['slug' => 'top-facilitators', 'width' => 6],
        ]));
    }

    public function testEncodeUsesTheNoneSentinelForAnEmptyLayout(): void
    {
        // 'none' distinguishes "user turned everything off" from "never customized",
        // which decodes to null and falls back to the default.
        $this->assertSame('none', encodeDashboardLayout([]));
    }

    public function testDecodeRoundTripsEncode(): void
    {
        $layout = normalizeDashboardLayout([
            ['slug' => 'top-contributors', 'width' => null],
            ['slug' => 'week-calendar', 'width' => null],
        ]);
        $this->assertSame($layout, decodeDashboardLayout(encodeDashboardLayout($layout)));
    }

    public function testDecodeReturnsEmptyLayoutForTheNoneSentinel(): void
    {
        $this->assertSame([], decodeDashboardLayout('none'));
    }

    public function testDecodeReturnsNullWhenAbsent(): void
    {
        $this->assertNull(decodeDashboardLayout(null));
        $this->assertNull(decodeDashboardLayout(''));
    }

    public function testDecodeReturnsNullForGarbage(): void
    {
        $this->assertNull(decodeDashboardLayout('¯\_(ツ)_/¯'));
        $this->assertNull(decodeDashboardLayout('not-a-widget:12,also-not:6'));
    }

    public function testDecodeToleratesABareSlugWithoutAWidth(): void
    {
        $this->assertSame(
            [['slug' => 'week-calendar', 'width' => 12]],
            decodeDashboardLayout('week-calendar')
        );
    }

    public function testDecodeSkipsEmptyChunksAndWhitespace(): void
    {
        $this->assertSame(
            ['week-calendar', 'global-search'],
            $this->slugsOf(decodeDashboardLayout('week-calendar:12, ,global-search:12,'))
        );
    }

    public function testDecodeKeepsValidSlugsWhenOnlySomeAreJunk(): void
    {
        $this->assertSame(
            ['week-calendar'],
            $this->slugsOf(decodeDashboardLayout('week-calendar:12,bogus:6'))
        );
    }

    // ---------------- Resolve ----------------

    public function testResolveUsesTheDefaultWhenNothingIsStored(): void
    {
        $result = resolveDashboardLayout([], null);
        $this->assertSame(defaultDashboardLayout(), $result['layout']);
        $this->assertFalse($result['customized']);
    }

    public function testResolveUsesTheStoredLayoutOverTheDefault(): void
    {
        $result = resolveDashboardLayout([], 'week-calendar:12');
        $this->assertSame(['week-calendar'], $this->slugsOf($result['layout']));
        $this->assertFalse($result['customized']);
    }

    public function testResolveFallsBackToTheDefaultWhenStoredValueIsGarbage(): void
    {
        $result = resolveDashboardLayout([], 'total-nonsense');
        $this->assertSame(defaultDashboardLayout(), $result['layout']);
    }

    public function testResolveHonoursAnExplicitlyEmptyStoredLayout(): void
    {
        // 'none' must NOT resurrect the default — the user chose an empty dashboard.
        $result = resolveDashboardLayout([], 'none');
        $this->assertSame([], $result['layout']);
        $this->assertFalse($result['customized']);
    }

    public function testResolvePrefersASubmissionOverTheStoredLayout(): void
    {
        $result = resolveDashboardLayout(
            ['layout_set' => '1', 'widgets' => ['global-search', 'week-calendar']],
            'top-developers:6'
        );
        $this->assertSame(['global-search', 'week-calendar'], $this->slugsOf($result['layout']));
        $this->assertTrue($result['customized']);
    }

    public function testResolveTreatsAnEmptySubmissionAsAnEmptyDashboard(): void
    {
        // The sentinel is what makes "unchecked everything" different from "no
        // submission" — without it an empty widgets[] would look like a fresh visit.
        $result = resolveDashboardLayout(['layout_set' => '1'], 'week-calendar:12');
        $this->assertSame([], $result['layout']);
        $this->assertTrue($result['customized']);
    }

    public function testResolveIgnoresANonArrayWidgetsSubmission(): void
    {
        $result = resolveDashboardLayout(['layout_set' => '1', 'widgets' => 'week-calendar'], null);
        $this->assertSame([], $result['layout']);
        $this->assertTrue($result['customized']);
    }

    public function testResolveFiltersTheDefaultByAllowedSlugs(): void
    {
        // A user who cannot see a widget must not have it silently seeded into
        // their default layout.
        $result = resolveDashboardLayout([], null, ['global-search', 'week-calendar']);
        $this->assertSame(['global-search', 'week-calendar'], $this->slugsOf($result['layout']));
    }

    public function testResolveFiltersASubmissionByAllowedSlugs(): void
    {
        $result = resolveDashboardLayout(
            ['layout_set' => '1', 'widgets' => ['week-calendar', 'top-developers']],
            null,
            ['top-developers']
        );
        $this->assertSame(['top-developers'], $this->slugsOf($result['layout']));
    }

    // ---------------- Reorder by position (the no-JS path) ----------------

    /** @return list<array{slug: string, width: int}> */
    private function layoutOf(string ...$slugs): array
    {
        return normalizeDashboardLayout(array_map(fn (string $s) => ['slug' => $s, 'width' => null], $slugs));
    }

    public function testReorderByPositionsAppliesTheRequestedOrder(): void
    {
        $layout = $this->layoutOf('global-search', 'week-calendar', 'ed-card');
        $reordered = dashboardReorderByPositions($layout, [
            'global-search' => '3',
            'week-calendar' => '1',
            'ed-card'       => '2',
        ]);
        $this->assertSame(['week-calendar', 'ed-card', 'global-search'], $this->slugsOf($reordered));
    }

    public function testReorderKeepsCurrentIndexForWidgetsWithNoPosition(): void
    {
        $layout = $this->layoutOf('global-search', 'week-calendar', 'ed-card');
        $reordered = dashboardReorderByPositions($layout, ['ed-card' => '1']);
        $this->assertSame(['ed-card', 'global-search', 'week-calendar'], $this->slugsOf($reordered));
    }

    /**
     * The shape the editor ACTUALLY submits: a position for every live tile,
     * each at its current index, with exactly one changed. Every earlier test
     * here passed a full consistent permutation — a shape changing one select
     * can never produce — which is how a real bug survived a green suite.
     */
    public function testReorderMovesAWidgetToTheTopFromTheRealFormShape(): void
    {
        // User drops ed-card's select from 3 to 1. The other two selects submit
        // their pre-rendered values, so TWO tiles claim position 1 and only
        // ed-card is actually asking to move.
        $layout = $this->layoutOf('global-search', 'week-calendar', 'ed-card');
        $reordered = dashboardReorderByPositions($layout, [
            'global-search' => '1',
            'week-calendar' => '2',
            'ed-card'       => '1',
        ]);
        $this->assertSame(['ed-card', 'global-search', 'week-calendar'], $this->slugsOf($reordered));
    }

    public function testReorderMovesAWidgetDownFromTheRealFormShape(): void
    {
        // User pushes global-search's select from 1 to 3; the others are untouched.
        $layout = $this->layoutOf('global-search', 'week-calendar', 'ed-card');
        $reordered = dashboardReorderByPositions($layout, [
            'global-search' => '3',
            'week-calendar' => '2',
            'ed-card'       => '3',
        ]);
        $this->assertSame(['week-calendar', 'ed-card', 'global-search'], $this->slugsOf($reordered));
    }

    public function testReorderToTheTopIsNotAFixedPoint(): void
    {
        // The bug this pins: re-rendering renumbers the selects, so retrying the
        // same intent must eventually work rather than settling one short forever.
        $layout = $this->layoutOf('global-search', 'week-calendar', 'ed-card');
        $reordered = dashboardReorderByPositions($layout, [
            'global-search' => '1',
            'week-calendar' => '2',
            'ed-card'       => '1',
        ]);
        $this->assertSame('ed-card', $this->slugsOf($reordered)[0]);
    }

    public function testReorderIsAnIdentityNoOpWhenNothingAsksToMove(): void
    {
        // What every save carries under JS: renumber() sets each select to its own
        // index, so applying positions on the save path must change nothing.
        $layout = $this->layoutOf('global-search', 'week-calendar', 'ed-card');
        $positions = [];
        foreach ($this->slugsOf($layout) as $i => $slug) {
            $positions[$slug] = (string)($i + 1);
        }
        $this->assertSame($layout, dashboardReorderByPositions($layout, $positions));
    }

    public function testReorderAppliesSeveralChangedSelectsDeterministically(): void
    {
        $layout = $this->layoutOf('global-search', 'week-calendar', 'ed-card');
        $reordered = dashboardReorderByPositions($layout, [
            'global-search' => '3',
            'week-calendar' => '1',
            'ed-card'       => '2',
        ]);
        $this->assertSame(['week-calendar', 'ed-card', 'global-search'], $this->slugsOf($reordered));
    }

    public function testReorderIgnoresJunkPositions(): void
    {
        $layout = $this->layoutOf('global-search', 'week-calendar');
        $reordered = dashboardReorderByPositions($layout, [
            'global-search' => 'banana',
            'week-calendar' => ['nested'],
        ]);
        $this->assertSame(['global-search', 'week-calendar'], $this->slugsOf($reordered));
    }

    public function testReorderNeverDropsOrAddsWidgets(): void
    {
        // A garbled select may shuffle your dashboard; it must never lose a widget.
        $layout = $this->layoutOf('global-search', 'week-calendar', 'ed-card', 'team-cards');
        $reordered = dashboardReorderByPositions($layout, ['week-calendar' => '99', 'ed-card' => '-4']);

        $this->assertCount(4, $reordered);
        $this->assertEqualsCanonicalizing($this->slugsOf($layout), $this->slugsOf($reordered));
    }

    public function testReorderOfAnEmptyLayoutIsEmpty(): void
    {
        $this->assertSame([], dashboardReorderByPositions([], ['week-calendar' => '1']));
    }

    // ---------------- Palette ----------------

    public function testAvailableWidgetsAreThoseNotInTheLayout(): void
    {
        $available = dashboardAvailableWidgets(normalizeDashboardLayout([
            ['slug' => 'week-calendar', 'width' => null],
        ]));
        $this->assertNotContains('week-calendar', $available);
        $this->assertContains('global-search', $available);
        $this->assertCount(count(dashboardWidgetRegistry()) - 1, $available);
    }

    public function testAvailableWidgetsFollowRegistryOrderNotLayoutOrder(): void
    {
        $available = dashboardAvailableWidgets(normalizeDashboardLayout([
            ['slug' => 'global-search', 'width' => null],
        ]));
        $expected = array_values(array_diff(array_keys(dashboardWidgetRegistry()), ['global-search']));
        $this->assertSame($expected, $available);
    }

    public function testAvailableWidgetsRespectAllowedSlugs(): void
    {
        $available = dashboardAvailableWidgets([], ['global-search', 'week-calendar']);
        $this->assertSame(['global-search', 'week-calendar'], $available);
    }

    public function testAvailableWidgetsIsEmptyWhenEverythingIsEnabled(): void
    {
        $this->assertSame([], dashboardAvailableWidgets(defaultDashboardLayout()));
    }
}
