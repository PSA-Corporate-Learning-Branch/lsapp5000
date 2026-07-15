<?php

/**
 * Dashboard widget loading and rendering (#264).
 *
 * The DB-and-output half of the widget system: maps a slug to the load/render
 * pair in includes/dashboard/_<slug>.php, and walks a resolved layout. The pure
 * registry lives in dashboard_widgets.php; layout persistence in
 * dashboard_service.php.
 *
 * Each widget file defines exactly two functions, named from its slug:
 *
 *     _week-calendar.php  ->  dashboardLoadWeekCalendar(PDO $db, array $ctx): array
 *                             dashboardRenderWeekCalendar(array $data, array $ctx): void
 *
 * The load half owns every query the widget needs and returns a plain array;
 * the render half is pure presentation over that array and must not touch the
 * database. Keeping them in one file per widget means a widget's queries travel
 * with its markup — pre-#264, index.php computed $topFacil at line 905 and
 * rendered it at 1034, and the `if (!empty(...))` guard in between meant losing
 * one silently rendered nothing at all.
 *
 * $ctx carries what every widget needs and no widget should re-derive:
 *   base       string  APP_BASE_PATH
 *   user       array   getCurrentUser()'s people row
 *   weekOffset int     ?week= offset for the calendar widget
 *   tax        string  ?tax= active tab for the taxonomy widget
 */

require_once __DIR__ . '/dashboard_widgets.php';
require_once __DIR__ . '/dashboard_chart.php';

/**
 * Load + render one widget's markup into its grid column.
 *
 * @param array{base: string, user: array<string, mixed>, weekOffset: int, tax: string} $ctx
 * @param list<array{slug: string, width: int}> $layout
 */
function dashboardRenderLayout(PDO $db, array $layout, array $ctx): void
{
    if ($layout === []) {
        dashboardRenderEmptyState($ctx);
        return;
    }

    echo '<div class="row g-4">' . "\n";
    foreach ($layout as $item) {
        // Widgets with nothing to show render nothing — pre-#264 those sections
        // were wrapped in `if (!empty(...))` and simply vanished. Emitting the
        // column unconditionally would leave a hole in the grid instead, so
        // buffer first and only open a column if the widget produced output.
        ob_start();
        dashboardRenderWidget($db, $item['slug'], $ctx);
        $html = ob_get_clean();
        if (trim((string)$html) === '') {
            continue;
        }

        // col-12 first so every widget stacks full-width on small screens; the
        // declared width is the large-screen span. Widgets flow into this one
        // row and Bootstrap wraps them, which is what makes order the only
        // stored dimension.
        printf(
            '<div class="col-12 col-lg-%d" data-dashboard-widget="%s">' . "\n",
            $item['width'],
            htmlspecialchars($item['slug'])
        );
        echo $html;
        echo "</div>\n";
    }
    echo "</div>\n";
}

/**
 * Shown when someone removes every widget — otherwise the dashboard is a blank
 * page with no way back to the editor.
 *
 * @param array{base: string} $ctx
 */
function dashboardRenderEmptyState(array $ctx): void
{
    ?>
    <div class="card bg-body-tertiary border-0">
        <div class="card-body text-center py-5">
            <i class="bi bi-layout-sidebar fs-1 text-body-secondary d-block mb-2" aria-hidden="true"></i>
            <h2 class="h5">Your dashboard is empty</h2>
            <p class="text-body-secondary mb-3">You've hidden every widget. Add some back, or reset to the default layout.</p>
            <a href="<?= $ctx['base'] ?>/?edit=1" class="btn btn-primary">
                <i class="bi bi-gear me-1" aria-hidden="true"></i> Customize dashboard
            </a>
        </div>
    </div>
    <?php
}

/**
 * Load and render a single widget. Used by dashboardRenderLayout() and directly
 * by index.php's htmx fragment paths, which render one widget and nothing else.
 *
 * @param array<string, mixed> $ctx
 */
function dashboardRenderWidget(PDO $db, string $slug, array $ctx): void
{
    $data = dashboardLoadWidget($db, $slug, $ctx);
    $render = dashboardWidgetFunction($slug, 'Render');
    $render($data, $ctx);
}

/**
 * Run one widget's loader. This is the whole point of the widget system: a
 * layout with five widgets runs five widgets' queries, not the 36 the
 * pre-#264 page ran unconditionally on every request.
 *
 * @param array<string, mixed> $ctx
 * @return array<string, mixed>
 */
function dashboardLoadWidget(PDO $db, string $slug, array $ctx): array
{
    $load = dashboardWidgetFunction($slug, 'Load');
    return $load($db, $ctx);
}

/**
 * Resolve a slug to its load/render function, requiring the widget's file.
 *
 * require_once (not a bare require) is load-bearing: two widgets may share an
 * include, and a redeclared function is a fatal, not a warning.
 *
 * @param 'Load'|'Render' $kind
 * @return callable
 */
function dashboardWidgetFunction(string $slug, string $kind): callable
{
    if (!isset(dashboardWidgetRegistry()[$slug])) {
        throw new InvalidArgumentException("Unknown dashboard widget '$slug'");
    }

    $file = __DIR__ . '/dashboard/_' . $slug . '.php';
    if (!is_file($file)) {
        throw new RuntimeException("Dashboard widget '$slug' has no partial at $file");
    }
    require_once $file;

    $fn = 'dashboard' . $kind . str_replace('-', '', ucwords($slug, '-'));
    if (!function_exists($fn)) {
        throw new RuntimeException("Dashboard widget '$slug' does not define $fn()");
    }

    return $fn;
}

/**
 * Directors and the Executive Director, in one pass.
 *
 * Shared by the ed-card and team-cards widgets, which pre-#264 were fed by a
 * single $dirStmt loop that set both $executiveDirector and $teamDirectorsMap.
 * They are separately toggleable now, so the query is memoized here rather than
 * duplicated: enabling both must not cost two queries, and enabling either must
 * still work.
 *
 * team-cards subtracts the ED unconditionally (see _team-cards.php) — the ED is
 * featured by their own widget or not at all, so turning ed-card off hides the
 * ED rather than duplicating them into their team's card.
 *
 * @return array{executiveDirector: array<string, mixed>|null, byTeam: array<string, list<array<string, mixed>>>}
 */
function dashboardLoadDirectors(PDO $db): array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }

    $executiveDirector = null;
    $byTeam = [];

    $stmt = $db->query("
        SELECT p.idir, p.name, p.preferred_name, p.last_name, p.title, p.profile_image, p.role, p.director
        FROM people p
        INNER JOIN teams t ON p.role = t.id AND t.is_branch = 1
        WHERE p.status = 'Active'
          AND (p.director IN ('Director', 'Executive Director') OR p.director LIKE 'Expanded Leadership%')
        ORDER BY p.director DESC, p.name ASC
    ");
    foreach ($stmt as $d) {
        if ($d['director'] === 'Executive Director') {
            $executiveDirector = $d;
        }
        $byTeam[$d['role']][] = $d;
    }

    return $cache = ['executiveDirector' => $executiveDirector, 'byTeam' => $byTeam];
}

/**
 * The medal colour for a leaderboard rank. Four leaderboards recomputed this
 * identical match expression inline pre-#264.
 */
function dashboardMedalColor(int $rank): string
{
    return match ($rank) {
        1 => 'warning',
        2 => 'secondary',
        3 => 'danger',
        default => 'body-secondary',
    };
}

/**
 * The ordinal suffix for a leaderboard rank badge.
 */
function dashboardRankSuffix(int $rank): string
{
    return match ($rank) {
        1 => 'st',
        2 => 'nd',
        3 => 'rd',
        default => 'th',
    };
}
