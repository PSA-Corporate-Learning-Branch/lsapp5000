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
            // The key must be PRESENT so adding a widget forces a conscious answer,
            // but null is a legitimate one: "this was never new to anyone".
            $this->assertArrayHasKey(
                'added',
                $def,
                "Widget '$slug' must declare 'added' — a Y-m-d date to badge it as new, or null for never"
            );
            if ($def['added'] !== null) {
                $this->assertMatchesRegularExpression(
                    '/^\d{4}-\d{2}-\d{2}$/',
                    $def['added'],
                    "Widget '$slug' has a malformed 'added' date"
                );
            }
            if (array_key_exists('default', $def)) {
                $this->assertIsBool($def['default'], "Widget '$slug': 'default' must be a bool");
            }
        }
    }

    public function testNoWidgetIsDatedInTheFuture(): void
    {
        // A widget dated ahead of the app clock is SILENTLY never badged —
        // dashboardWidgetIsNew()'s future guard suppresses it with no error and no
        // failing test, because every other test here pins its own dates.
        //
        // This is not hypothetical: #266 shipped both widgets dated from a UTC
        // merge timestamp while the app runs in America/Vancouver (config.php:21),
        // so "today" was still yesterday and the badge never appeared. The pinned
        // tests all passed. This is the one test allowed to read a real clock,
        // because it can only fail on a genuine mistake.
        $today = (new \DateTimeImmutable('now', new \DateTimeZone('America/Vancouver')))->format('Y-m-d');

        foreach (dashboardWidgetRegistry() as $slug => $def) {
            if ($def['added'] === null) {
                continue;
            }
            $this->assertLessThanOrEqual(
                $today,
                $def['added'],
                "Widget '$slug' is dated {$def['added']}, ahead of the app's today ($today). It will never be "
                . "badged as new. Use the app's timezone (America/Vancouver), not UTC."
            );
        }
    }

    public function testTheOriginalWidgetsAreNeverBadgedAsNew(): void
    {
        // Dating the extracted 17 to #264's ship date would badge the whole palette
        // for a month and make the badge meaningless. They predate the widget
        // system; only genuinely new widgets carry a date.
        $registry = dashboardWidgetRegistry();
        foreach (['global-search', 'week-calendar', 'top-developers', 'chart-service-requests'] as $slug) {
            $this->assertNull($registry[$slug]['added'], "'$slug' was extracted, not added — it was never new");
            $this->assertFalse(dashboardWidgetIsNew($slug, null, '2026-07-16'));
        }
    }

    // ---------------- "New" badge (a 30-day window, #266) ----------------

    public function testWidgetIsNewWithinTheWindow(): void
    {
        // Pinned dates, never date('now') — a window test that reads the clock is a
        // test that fails on a calendar boundary at 3am.
        $this->assertTrue(dashboardWidgetIsNew('external-resources', '2026-07-16', '2026-07-16'));
        $this->assertTrue(dashboardWidgetIsNew('external-resources', '2026-07-16', '2026-08-14'), 'day 29 is still new');
    }

    public function testWidgetIsNotNewOnceTheWindowCloses(): void
    {
        $this->assertFalse(dashboardWidgetIsNew('external-resources', '2026-07-16', '2026-08-15'), 'day 30 is the cutoff');
        $this->assertFalse(dashboardWidgetIsNew('external-resources', '2026-07-16', '2026-12-01'));
    }

    public function testWidgetIsNotNewBeforeItWasAdded(): void
    {
        $this->assertFalse(dashboardWidgetIsNew('external-resources', '2026-07-16', '2026-07-01'));
    }

    public function testUnknownWidgetIsNeverNew(): void
    {
        $this->assertFalse(dashboardWidgetIsNew('not-a-widget', '2026-07-16', '2026-07-16'));
    }

    public function testWidgetIsNewReadsTheRegistryDateByDefault(): void
    {
        // The two-arg form is what the editor calls; the registry supplies 'added'.
        $registry = dashboardWidgetRegistry();
        $added = $registry['external-resources']['added'];
        $this->assertTrue(dashboardWidgetIsNew('external-resources', null, $added));
        $this->assertFalse(dashboardWidgetIsNew('external-resources', null, '2099-01-01'));
    }

    // ---------------- Palette order ----------------

    public function testPaletteSortsNewWidgetsToTheTop(): void
    {
        // A user with a saved layout only meets a new widget in the palette, so it
        // has to be somewhere they'll actually see it.
        $available = ['global-search', 'external-resources', 'week-calendar'];
        $this->assertSame(
            ['external-resources', 'global-search', 'week-calendar'],
            dashboardPaletteOrder($available, '2026-07-16')
        );
    }

    public function testPaletteKeepsRegistryOrderOnceNothingIsNew(): void
    {
        $available = ['global-search', 'external-resources', 'week-calendar'];
        $this->assertSame(
            ['global-search', 'week-calendar', 'external-resources'],
            dashboardPaletteOrder($available, '2099-01-01'),
            'With the window closed the palette must fall back to plain registry order'
        );
    }

    public function testPaletteIsStableAmongNewWidgets(): void
    {
        // Two widgets added the same day keep registry order relative to each other.
        $available = ['external-resources', 'course-change-requests'];
        $this->assertSame(
            ['course-change-requests', 'external-resources'],
            dashboardPaletteOrder($available, '2026-07-16'),
            'course-change-requests precedes external-resources in the registry'
        );
    }

    public function testPaletteOrderDropsUnknownSlugs(): void
    {
        $this->assertSame(
            ['global-search'],
            dashboardPaletteOrder(['global-search', 'not-a-widget'], '2026-07-16')
        );
    }

    public function testPaletteOrderOfNothingIsNothing(): void
    {
        $this->assertSame([], dashboardPaletteOrder([], '2026-07-16'));
    }

    public function testRegistryCoversEveryWidget(): void
    {
        // Locked by #264, extended by #266. Adding a widget is a deliberate act —
        // update this list. Order is load-bearing twice over: it is the default
        // layout order AND the editor palette order.
        $this->assertSame([
            'global-search',
            'week-calendar',
            'ed-card',
            'team-cards',
            'org-stat-tiles',
            'course-change-requests',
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
            'external-resources',
            'doc-bookmarks',
            'activity-feed',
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

    public function testDefaultLayoutIsEveryDefaultWidgetInDocumentOrder(): void
    {
        // The out-of-the-box dashboard must reproduce the pre-#264 page, so a
        // user who never opens the editor sees no change. Opt-in widgets
        // ('default' => false) are the only ones left out.
        $expected = [];
        foreach (dashboardWidgetRegistry() as $slug => $def) {
            if (($def['default'] ?? true) !== false) {
                $expected[] = $slug;
            }
        }
        $this->assertSame($expected, $this->slugsOf(defaultDashboardLayout()));
    }

    public function testTheActivityFeedIsOptIn(): void
    {
        // Ruled when the widget shipped: people enable it themselves, at least
        // at first. It must not appear for anyone who never customized.
        $this->assertNotContains('activity-feed', $this->slugsOf(defaultDashboardLayout()));
        $this->assertNotContains('activity-feed', $this->slugsOf(resolveDashboardLayout([], null)['layout']));
    }

    public function testOptInWidgetsAreStillOfferedInThePalette(): void
    {
        // Left out of the default is not hidden: it must be in the editor
        // palette for a user on the default layout, or nobody could enable it.
        $this->assertContains('activity-feed', dashboardAvailableWidgets(defaultDashboardLayout()));
    }

    public function testOnlyTheActivityFeedIsOptIn(): void
    {
        // Pinned so a second opt-in widget is a deliberate decision.
        $optIn = array_keys(array_filter(
            dashboardWidgetRegistry(),
            static fn (array $def): bool => ($def['default'] ?? true) === false
        ));
        $this->assertSame(['activity-feed'], $optIn);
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

    // ---------------- Move one spot (the chevron path) ----------------

    /** @return list<array{slug: string, width: int}> */
    private function layoutOf(string ...$slugs): array
    {
        return normalizeDashboardLayout(array_map(fn (string $s) => ['slug' => $s, 'width' => null], $slugs));
    }

    public function testMoveUpSwapsWithThePrecedingWidget(): void
    {
        $layout = $this->layoutOf('global-search', 'week-calendar', 'ed-card');
        $moved = dashboardMoveWidget($layout, 'ed-card', 'up');
        $this->assertSame(['global-search', 'ed-card', 'week-calendar'], $this->slugsOf($moved));
    }

    public function testMoveDownSwapsWithTheFollowingWidget(): void
    {
        $layout = $this->layoutOf('global-search', 'week-calendar', 'ed-card');
        $moved = dashboardMoveWidget($layout, 'global-search', 'down');
        $this->assertSame(['week-calendar', 'global-search', 'ed-card'], $this->slugsOf($moved));
    }

    public function testRepeatedMoveUpReachesTheTop(): void
    {
        // One spot at a time, but it must actually get there — the position-select
        // predecessor could not reach the top at all (a fixed point).
        $layout = $this->layoutOf('global-search', 'week-calendar', 'ed-card');
        $layout = dashboardMoveWidget($layout, 'ed-card', 'up');
        $layout = dashboardMoveWidget($layout, 'ed-card', 'up');
        $this->assertSame(['ed-card', 'global-search', 'week-calendar'], $this->slugsOf($layout));
    }

    public function testMoveUpAtTheTopIsANoOp(): void
    {
        $layout = $this->layoutOf('global-search', 'week-calendar');
        $this->assertSame($layout, dashboardMoveWidget($layout, 'global-search', 'up'));
    }

    public function testMoveDownAtTheBottomIsANoOp(): void
    {
        $layout = $this->layoutOf('global-search', 'week-calendar');
        $this->assertSame($layout, dashboardMoveWidget($layout, 'week-calendar', 'down'));
    }

    public function testMoveIsANoOpForAWidgetNotInTheLayout(): void
    {
        $layout = $this->layoutOf('global-search', 'week-calendar');
        $this->assertSame($layout, dashboardMoveWidget($layout, 'ed-card', 'up'));
        $this->assertSame($layout, dashboardMoveWidget($layout, 'not-a-widget', 'down'));
    }

    public function testMoveRejectsAnUnknownDirection(): void
    {
        // Direction is user input from a submit button's value.
        $layout = $this->layoutOf('global-search', 'week-calendar');
        $this->assertSame($layout, dashboardMoveWidget($layout, 'week-calendar', 'sideways'));
        $this->assertSame($layout, dashboardMoveWidget($layout, 'week-calendar', ''));
    }

    public function testMoveNeverDropsOrAddsWidgets(): void
    {
        $layout = $this->layoutOf('global-search', 'week-calendar', 'ed-card', 'team-cards');
        foreach (['up', 'down', 'nonsense'] as $dir) {
            $moved = dashboardMoveWidget($layout, 'ed-card', $dir);
            $this->assertCount(4, $moved);
            $this->assertEqualsCanonicalizing($this->slugsOf($layout), $this->slugsOf($moved));
        }
    }

    public function testMoveOfAnEmptyLayoutIsEmpty(): void
    {
        $this->assertSame([], dashboardMoveWidget([], 'week-calendar', 'up'));
    }

    public function testMoveOfTheOnlyWidgetIsANoOpInBothDirections(): void
    {
        $layout = $this->layoutOf('week-calendar');
        $this->assertSame($layout, dashboardMoveWidget($layout, 'week-calendar', 'up'));
        $this->assertSame($layout, dashboardMoveWidget($layout, 'week-calendar', 'down'));
    }

    public function testMovePreservesWidths(): void
    {
        $layout = $this->layoutOf('week-calendar', 'top-facilitators');
        $moved = dashboardMoveWidget($layout, 'top-facilitators', 'up');
        $this->assertSame(6, $moved[0]['width'], 'top-facilitators stays half-width after moving');
        $this->assertSame(12, $moved[1]['width']);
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
        // Every REGISTERED widget — not the default layout, which leaves the
        // opt-in ones out (see testOptInWidgetsAreStillOfferedInThePalette).
        $everything = array_map(
            static fn (string $slug): array => ['slug' => $slug, 'width' => 12],
            array_keys(dashboardWidgetRegistry())
        );
        $this->assertSame([], dashboardAvailableWidgets($everything));
    }
}
