<?php

/**
 * Dashboard widget registry and layout helpers (#264).
 *
 * index.php renders from this registry so users can customize which widgets
 * appear AND in what order — the stored order is the display order, rearranged
 * in the layout editor. Selection travels as an ordered widgets[] POST (with a
 * layout_set sentinel so "removed everything" is distinguishable from "not
 * customizing") and persists in people.dashboard_widgets.
 *
 * All functions here are pure — no database, no session, no output — so they
 * are unit-testable in isolation. The DB half lives in dashboard_service.php
 * and the loaders/partials in dashboard_render.php.
 *
 * Storage format is a `slug:width` CSV, e.g. `week-calendar:12,top-facilitators:6`.
 * Widths are registry-fixed today and normalizeDashboardLayout() coerces them;
 * the pair is stored anyway so user-selectable widths later are a UI change
 * with no migration. See dashboardWidgetRegistry() for the width vocabulary.
 */

/**
 * Bootstrap column spans a widget may occupy. Widgets render into a single
 * .row, so these are the wrap points — 12 takes a row to itself, 6 pairs up.
 */
const DASHBOARD_WIDGET_WIDTHS = [12, 6];

/**
 * Canonical registry of dashboard widgets, in palette order.
 *
 * Order here is also the default layout order (defaultDashboardLayout()), which
 * reproduces the pre-#264 dashboard top to bottom. The half-width widgets are
 * listed so that Bootstrap's wrapping recreates the old two-column rows:
 * facilitators|administrators, then the two charts, then contributors|stewards.
 *
 * @return array<string, array{title: string, width: int, description: string}>
 */
function dashboardWidgetRegistry(): array
{
    return [
        'global-search' => [
            'title'       => 'Global search',
            'width'       => 12,
            'description' => 'Search box across courses, people, and classes.',
        ],
        'week-calendar' => [
            'title'       => 'Week at a Glance',
            'width'       => 12,
            'description' => 'This week\'s classes, holidays, and who is away.',
        ],
        'ed-card' => [
            'title'       => 'Executive Director',
            'width'       => 12,
            'description' => 'The branch Executive Director, featured.',
        ],
        'team-cards' => [
            'title'       => 'Branch teams',
            'width'       => 12,
            'description' => 'One card per branch team, with its director and headcount.',
        ],
        'org-stat-tiles' => [
            'title'       => 'Org stat tiles',
            'width'       => 12,
            'description' => 'People, Teams, Functions, and Collaborators counts.',
        ],
        'top-partners' => [
            'title'       => 'Top learning partners',
            'width'       => 12,
            'description' => 'The four corporate learning partners with the most published courses.',
        ],
        'course-team-roles' => [
            'title'       => 'Course team roles',
            'width'       => 12,
            'description' => 'Course Steward and Developer roles, with assignment counts.',
        ],
        'course-taxonomy' => [
            'title'       => 'Course categorization',
            'width'       => 12,
            'description' => 'Audiences, delivery methods, platforms, and topics.',
        ],
        'platform-cards' => [
            'title'       => 'Learning platforms',
            'width'       => 12,
            'description' => 'LearningHUB, PSA Learning System, and PSA Moodle.',
        ],
        'lsapp-features' => [
            'title'       => 'LSApp features',
            'width'       => 12,
            'description' => 'Emailer, Resource Reviews, and Documentation.',
        ],
        'top-facilitators' => [
            'title'       => 'Top facilitators',
            'width'       => 6,
            'description' => 'Who facilitated the most classes in the last 12 months.',
        ],
        'top-administrators' => [
            'title'       => 'Top administrators',
            'width'       => 6,
            'description' => 'Who completed the most service requests in the last 12 months.',
        ],
        'chart-classes-facilitated' => [
            'title'       => 'Classes facilitated',
            'width'       => 6,
            'description' => 'Monthly facilitated class volume over the last 12 months.',
        ],
        'chart-service-requests' => [
            'title'       => 'Service requests',
            'width'       => 6,
            'description' => 'Monthly service request volume over the last 12 months.',
        ],
        'top-contributors' => [
            'title'       => 'Top contributors',
            'width'       => 6,
            'description' => 'All-time GitHub commits, PRs, and issues.',
        ],
        'top-stewards' => [
            'title'       => 'Top course stewards',
            'width'       => 6,
            'description' => 'Who stewards the most active courses.',
        ],
        'top-developers' => [
            'title'       => 'Top developers',
            'width'       => 6,
            'description' => 'Who develops the most active courses.',
        ],
    ];
}

/**
 * The out-of-the-box layout: every widget, in registry order. A user who never
 * opens the editor sees the pre-#264 dashboard unchanged.
 *
 * @return list<array{slug: string, width: int}>
 */
function defaultDashboardLayout(): array
{
    $layout = [];
    foreach (dashboardWidgetRegistry() as $slug => $def) {
        $layout[] = ['slug' => $slug, 'width' => $def['width']];
    }
    return $layout;
}

/**
 * Whitelist slugs against the registry (and an optional visible-to-this-user
 * subset), drop duplicates and non-strings, and stamp the registry width —
 * PRESERVING the given order, since submission order is display order and that
 * is exactly what dragging a tile manipulates.
 *
 * Width is coerced rather than trusted: widths are registry-fixed for now, so
 * this is the single place to relax when user-selectable widths ship.
 *
 * @param array<mixed> $items Each ['slug' => string, 'width' => int|null]
 * @param list<string>|null $allowedSlugs Null means "no visibility filter"
 * @return list<array{slug: string, width: int}>
 */
function normalizeDashboardLayout(array $items, ?array $allowedSlugs = null): array
{
    $registry = dashboardWidgetRegistry();
    $ordered = [];
    $seen = [];
    foreach ($items as $item) {
        if (!is_array($item)) {
            continue;
        }
        $slug = $item['slug'] ?? null;
        if (!is_string($slug) || !isset($registry[$slug]) || isset($seen[$slug])) {
            continue;
        }
        if ($allowedSlugs !== null && !in_array($slug, $allowedSlugs, true)) {
            continue;
        }
        $seen[$slug] = true;
        $ordered[] = ['slug' => $slug, 'width' => $registry[$slug]['width']];
    }
    return $ordered;
}

/**
 * Encode a layout for storage. An empty layout is stored as the sentinel
 * 'none' so "the user removed every widget" is distinguishable from "never
 * customized" (which is an absent value, and decodes to null).
 *
 * @param list<array{slug: string, width: int}> $layout
 */
function encodeDashboardLayout(array $layout): string
{
    if ($layout === []) {
        return 'none';
    }
    $parts = [];
    foreach ($layout as $item) {
        $parts[] = $item['slug'] . ':' . $item['width'];
    }
    return implode(',', $parts);
}

/**
 * Decode a stored layout string. Returns null when absent or carrying nothing
 * valid (caller falls back to the default); returns [] for the explicit 'none'
 * sentinel. A bare slug without a `:width` suffix is tolerated — the width is
 * not authoritative anyway.
 *
 * Note the deliberate conflation at the tail: a stored layout whose slugs are
 * ALL filtered out by $allowedSlugs decodes to null and so falls back to the
 * default. Showing a user the default beats showing them a blank page when
 * their visibility changes out from under a saved layout.
 *
 * @param list<string>|null $allowedSlugs
 * @return list<array{slug: string, width: int}>|null
 */
function decodeDashboardLayout(?string $value, ?array $allowedSlugs = null): ?array
{
    if ($value === null || $value === '') {
        return null;
    }
    if ($value === 'none') {
        return [];
    }

    $items = [];
    foreach (explode(',', $value) as $chunk) {
        $chunk = trim($chunk);
        if ($chunk === '') {
            continue;
        }
        $parts = explode(':', $chunk, 2);
        $items[] = ['slug' => $parts[0], 'width' => isset($parts[1]) ? (int)$parts[1] : null];
    }

    $layout = normalizeDashboardLayout($items, $allowedSlugs);
    return $layout === [] ? null : $layout;
}

/**
 * Resolve the layout for a request.
 *
 * Precedence: an explicit editor submission (layout_set sentinel present) wins,
 * then the stored layout, then the default. 'customized' tells the caller a
 * fresh choice was submitted and should be persisted.
 *
 * @param array<string, mixed> $post The request's $_POST
 * @param string|null $stored Raw people.dashboard_widgets value, if any
 * @param list<string>|null $allowedSlugs
 * @return array{layout: list<array{slug: string, width: int}>, customized: bool}
 */
function resolveDashboardLayout(array $post, ?string $stored, ?array $allowedSlugs = null): array
{
    if (isset($post['layout_set'])) {
        $raw = $post['widgets'] ?? [];
        $items = [];
        if (is_array($raw)) {
            foreach ($raw as $slug) {
                if (is_string($slug)) {
                    $items[] = ['slug' => $slug, 'width' => null];
                }
            }
        }
        return ['layout' => normalizeDashboardLayout($items, $allowedSlugs), 'customized' => true];
    }

    $fromStore = decodeDashboardLayout($stored, $allowedSlugs);
    if ($fromStore !== null) {
        return ['layout' => $fromStore, 'customized' => false];
    }

    return ['layout' => normalizeDashboardLayout(defaultDashboardLayout(), $allowedSlugs), 'customized' => false];
}

/**
 * Reorder a layout by the editor's per-tile position selects — the no-JS
 * reordering path.
 *
 * Applied as a sequence of MOVES, not a sort. The distinction is the whole
 * correctness of this function. The editor renders a select for every live tile,
 * each pre-selected to its current index, so a real submission always carries a
 * position for every widget. Changing one select yields something like
 * [a => 1, b => 2, c => 1]: two tiles claim position 1, and only the *changed*
 * one is asking to move. Sorting by the requested number cannot express that —
 * ties break toward whoever already sits lower, so the tile the user just moved
 * loses to the incumbent and can never reach position 1. It is a fixed point:
 * re-rendering renumbers the selects and retrying produces the same order.
 *
 * So: a tile whose requested position equals its current index is not asking for
 * anything, and is skipped. Every tile that IS asking is spliced out and
 * reinserted at its target — which is exactly what dashboard-editor.js does on a
 * select change (filter the tile out, insertBefore(items[target - 1])). The two
 * paths run the same algorithm, so JS and no-JS cannot disagree.
 *
 * Positions are user input and therefore arbitrary: duplicates, gaps, missing
 * entries, out-of-range numbers, and non-numeric junk all reach here. Junk is
 * ignored (that tile isn't asking to move) and targets are clamped, so a garbled
 * select can shuffle your own dashboard but can never drop a widget or error.
 *
 * Also called on the save path, where it is a no-op under JS: renumber() sets
 * every live select to its own index, so nothing is asking to move.
 *
 * @param list<array{slug: string, width: int}> $layout
 * @param array<string, mixed> $positions slug => 1-based position
 * @return list<array{slug: string, width: int}>
 */
function dashboardReorderByPositions(array $layout, array $positions): array
{
    $moves = [];
    foreach ($layout as $index => $item) {
        $raw = $positions[$item['slug']] ?? null;
        if (!(is_string($raw) || is_int($raw)) || !ctype_digit((string)$raw)) {
            continue;
        }
        $wanted = (int)$raw;
        if ($wanted === $index + 1) {
            continue;
        }
        $moves[] = ['slug' => $item['slug'], 'target' => $wanted];
    }

    $result = $layout;
    foreach ($moves as $move) {
        $from = null;
        foreach ($result as $i => $item) {
            if ($item['slug'] === $move['slug']) {
                $from = $i;
                break;
            }
        }
        if ($from === null) {
            continue;
        }
        $tile = $result[$from];
        array_splice($result, $from, 1);
        $to = max(0, min(count($result), $move['target'] - 1));
        array_splice($result, $to, 0, [$tile]);
    }

    // No array_values(): array_splice() reindexes, so $result is still a list.
    return $result;
}

/**
 * Slugs for the editor's sidebar palette: registry widgets not currently in the
 * layout, in registry order (not layout order) so the palette stays stable as
 * tiles come and go.
 *
 * @param list<array{slug: string, width: int}> $layout
 * @param list<string>|null $allowedSlugs
 * @return list<string>
 */
function dashboardAvailableWidgets(array $layout, ?array $allowedSlugs = null): array
{
    $inUse = array_column($layout, 'slug');
    $available = [];
    foreach (array_keys(dashboardWidgetRegistry()) as $slug) {
        if (in_array($slug, $inUse, true)) {
            continue;
        }
        if ($allowedSlugs !== null && !in_array($slug, $allowedSlugs, true)) {
            continue;
        }
        $available[] = $slug;
    }
    return $available;
}
