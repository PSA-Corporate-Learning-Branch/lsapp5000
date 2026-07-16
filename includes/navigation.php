<?php

/**
 * The application menu — one definition, rendered twice (#268).
 *
 * The navbar (includes/header.php) draws this as dropdowns; the footer
 * (includes/footer.php) draws it as a site map. Before this existed they were
 * two hardcoded lists that did not know about each other, and they had drifted:
 * the navbar carried ~30 links across five menus while the footer carried 12,
 * with no role gating at all. Nothing told the next person adding a menu item
 * that the footer existed. Adding an item here now updates both.
 *
 * Visibility is resolved here, not by the renderers, so neither can leak a link
 * the current user cannot use. Sections marked 'admin' are omitted from the
 * footer entirely by house decision (#268) — admins reach those tools from the
 * navbar, and the footer stays short and near-identical for everyone.
 *
 * Chrome stays with the renderer that needs it: active-state highlighting, the
 * pending-access badge, and dropdown dividers are the navbar's business. The
 * structure carries 'divider'/'header' as hints and the footer ignores them.
 *
 * Dashboard and Search are deliberately absent: they are single top-level nav
 * links rather than menus, and would render as one-item columns in a site map.
 *
 * Requires its own dependencies rather than trusting the includer — the footer
 * does not otherwise load scheduling_gate.php, and inheriting it by luck from
 * whoever included the header is how this breaks on the one page that doesn't.
 */

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/scheduling_gate.php';

/**
 * The menu, with everything the current user may not see already removed.
 *
 * Deliberately NOT memoized. The navbar and footer both call it, and
 * schedulingVisibleToCurrentUser() reaches getAppSetting(), which does not cache
 * — so a static here would save exactly one indexed lookup per page. It would
 * also serve a stale menu to the second call in any process that changes role,
 * which is every test that checks more than one role. One query is a fair price
 * for a function that can be tested.
 *
 * @return list<array{
 *     key: string,
 *     label: string,
 *     admin: bool,
 *     items: list<array{key: string, label: string, href: string, divider?: bool, header?: string}>
 * }>
 */
function appNavigation(): array
{
    $base = defined('APP_BASE_PATH') ? APP_BASE_PATH : '';
    $isAdmin = function_exists('isAdmin') && isAdmin();
    $isSuper = function_exists('isSuperUser') && isSuperUser();

    $classes = [
        ['key' => 'classes-upcoming', 'label' => 'Upcoming', 'href' => $base . '/classes.php?tab=upcoming'],
        ['key' => 'classes-past',     'label' => 'Past',     'href' => $base . '/classes.php?tab=past'],
        ['key' => 'classes-calendar', 'label' => 'Calendar', 'href' => $base . '/classes.php?tab=calendar'],
    ];
    if (schedulingVisibleToCurrentUser()) {
        // Admins land on the scheduling hub; everyone else on their own schedule.
        $classes[] = [
            'key' => 'scheduling',
            'label' => 'Scheduling',
            'href' => $base . '/scheduling/' . ($isAdmin ? '' : 'my-schedule.php'),
            'divider' => true,
        ];
    }

    $courses = [
        ['key' => 'courses-catalog', 'label' => 'Catalog', 'href' => $base . '/courses.php'],
    ];
    if ($isAdmin) {
        $courses[] = ['key' => 'catalog-manager', 'label' => 'Catalog Manager', 'href' => $base . '/catalog-manager.php'];
    }
    $courses[] = ['key' => 'surveys',          'label' => 'Surveys',                 'href' => $base . '/surveys/'];
    $courses[] = ['key' => 'course-roles',     'label' => 'Course Team Roles',       'href' => $base . '/course_roles.php'];
    $courses[] = ['key' => 'course-changes',   'label' => 'Change Requests',         'href' => $base . '/course-changes/'];
    $courses[] = ['key' => 'change-guidance',  'label' => 'Change Request Guidance', 'href' => $base . '/course-changes/guidance.php'];

    // Leave Calendar is deliberately absent: it is commented out in the navbar
    // (pre-#268 header.php:196-197) and must stay off until timeoff/ is released.
    $colleagues = [
        ['key' => 'people',              'label' => 'All People',           'href' => $base . '/people.php'],
        ['key' => 'teams',               'label' => 'CLB Teams',            'href' => $base . '/teams.php'],
        ['key' => 'partners',            'label' => 'Corporate Partners',   'href' => $base . '/partners/'],
        ['key' => 'partners-development', 'label' => 'Development Partners', 'href' => $base . '/partners-development/'],
    ];

    $more = [
        ['key' => 'documentation',      'label' => 'Documentation',     'href' => $base . '/documentation/'],
        ['key' => 'content-inventory',  'label' => 'Content Inventory', 'href' => $base . '/content-inventory/'],
        ['key' => 'functions',          'label' => 'Functions',         'href' => $base . '/function-map.php'],
        ['key' => 'newsletters',        'label' => 'Emailer',           'href' => $base . '/newsletters/'],
    ];
    if (function_exists('canViewPageFeedback') && canViewPageFeedback()) {
        $more[] = ['key' => 'feedback', 'label' => 'Page Feedback', 'href' => $base . '/feedback/'];
    }
    $more[] = ['key' => 'resource-reviews',  'label' => 'Resource Reviews',  'href' => (defined('RESOURCE_REVIEW_BASE_PATH') ? RESOURCE_REVIEW_BASE_PATH : '') . '/'];
    $more[] = ['key' => 'taxonomy',          'label' => 'Taxonomy',          'href' => $base . '/taxonomy.php'];
    $more[] = ['key' => 'completion-models', 'label' => 'Completion Models', 'href' => $base . '/taxonomy.php?tab=completion_models'];
    $more[] = ['key' => 'venues',            'label' => 'Venues',            'href' => $base . '/venues.php'];

    $sections = [
        ['key' => 'classes',    'label' => 'Classes',    'admin' => false, 'items' => $classes],
        ['key' => 'courses',    'label' => 'Courses',    'admin' => false, 'items' => $courses],
        ['key' => 'colleagues', 'label' => 'Colleagues', 'admin' => false, 'items' => $colleagues],
        ['key' => 'more',       'label' => 'More',       'admin' => false, 'items' => $more],
    ];

    if ($isAdmin) {
        $admin = [
            ['key' => 'admin-dashboard',   'label' => 'LST Dashboard',            'href' => $base . '/admin.php'],
            ['key' => 'teams-admin',       'label' => 'Manage Teams',             'href' => $base . '/teams_admin.php'],
            ['key' => 'course-roles-admin', 'label' => 'Course Team Roles',        'href' => $base . '/course_team_roles_admin.php'],
            ['key' => 'sync',              'label' => 'Synchronize',              'href' => $base . '/sync/'],
            ['key' => 'open-access',       'label' => 'Open Access Code Manager', 'href' => $base . '/open-access-code-manager.php'],
            ['key' => 'audit',             'label' => 'Audit Log',                'href' => $base . '/audit/'],
            ['key' => 'links',             'label' => 'Link Manager',             'href' => $base . '/links/'],
        ];
        if ($isSuper) {
            $admin[] = ['key' => 'queries',  'label' => 'Saved Queries', 'href' => $base . '/queries/', 'divider' => true, 'header' => 'Super'];
            $admin[] = ['key' => 'settings', 'label' => 'Settings',      'href' => $base . '/settings/'];
        }
        $sections[] = ['key' => 'admin', 'label' => 'Admin', 'admin' => true, 'items' => $admin];
    }

    return $sections;
}

/**
 * The sections the footer's site map shows: everything that is not admin-only.
 *
 * @return list<array{key: string, label: string, admin: bool, items: list<array{key: string, label: string, href: string, divider?: bool, header?: string}>}>
 */
function appNavigationPublicSections(): array
{
    return array_values(array_filter(
        appNavigation(),
        static fn (array $section): bool => !$section['admin']
    ));
}
