/**
 * Representative page set for the keyboard / focus-management audit
 * (scripts/keyboard-audit.js).
 *
 * Keyboard tests are an order of magnitude slower than axe's static scan (they
 * physically drive Tab/Enter/Escape and read document.activeElement between
 * presses), so we do NOT run all 137 axe routes. Instead we pick a
 * representative slice that exercises every interaction *shape* in the app:
 * tables + sidebar filters, detail pages, forms, the htmx tab/partial-swap
 * flows (the field's single biggest a11y risk for this stack — see
 * docs/assessments/overall-technical/accessibility-testing-assessment-2026-05-30.md),
 * a Bootstrap modal, and the navbar dropdown.
 *
 * `checks` narrows which targeted checks run on a page (the universal checks —
 * focus-visible, positive-tabindex, trap, skip-link, roles — run everywhere).
 *   - 'htmx-tabs'  : drive an htmx tab swap, assert focus survives the swap
 *   - 'modal'      : assert the Bootstrap modal traps + restores focus
 *   - 'dropdown'   : assert the navbar dropdown opens/closes by keyboard
 */
function buildKeyboardPages() {
    return [
        // Dashboard — widgets, search, navbar dropdown. Skip-link origin page.
        { path: '/', name: 'Dashboard', checks: ['dropdown'] },

        // Browse/table + sidebar-filter shape.
        { path: '/courses.php', name: 'Courses List' },
        { path: '/people.php', name: 'People List' },

        // Detail page with htmx partial swaps — THE high-risk flow. The class
        // sub-row (Upcoming/Past/Calendar) lives in the Classes section of the
        // course nav (#509) and swaps #course-classes-tabs in place.
        {
            path: '/course.php?id=FCON&tab=classes',
            name: 'Course View',
            checks: ['htmx-tabs'],
            htmx: {
                // Keyboard-activate the "Past" class sub-tab and assert focus is
                // not dumped onto <body> after the hx-swap.
                triggerText: 'Past',
                swapTarget: '#course-classes-tabs',
            },
        },

        // The course's main section nav swaps the whole #course-main-tabs region
        // (rendered alone, before page output — #509). Keyboard-activate
        // Classes from Course Info.
        {
            path: '/course.php?id=FCON',
            name: 'Course Sections Nav',
            checks: ['htmx-tabs'],
            htmx: {
                triggerText: 'Classes',
                swapTarget: '#course-main-tabs',
            },
        },

        // Classes uses plain full-page tab navigation (Upcoming/Past/Calendar),
        // so it is a standard keyboard page, not an htmx-tabs surface.
        { path: '/classes.php', name: 'Classes List' },
        { path: '/classes.php?tab=calendar', name: 'Classes Calendar' },

        { path: '/class.php?id=CLS-001', name: 'Class Detail' },

        // Sidebar filter form, then posts with <details> disclosures and links.
        { path: '/activity.php', name: 'Activity Feed' },

        // Person detail shares the same htmx tab pattern (#person-classes-tabs);
        // covered to keep its focus-restore + announcement in step with course.php.
        {
            // mhoskins facilitates seeded classes, so the sub-tab nav renders
            // (jmoreau has none → empty state, no tabs to drive).
            path: '/person.php?id=mhoskins&tab=facilitating',
            name: 'Person Facilitating',
            checks: ['htmx-tabs'],
            htmx: {
                triggerText: 'Past',
                swapTarget: '#person-classes-tabs',
            },
        },

        // Form shapes — labels, fieldsets, submit/cancel reachability.
        { path: '/course_edit.php?id=FCON', name: 'Course Edit' },
        { path: '/course_request.php', name: 'Course Request Form' },

        // Bootstrap modal auto-shown via &new=1 — should trap focus while open
        // and restore it to the page on close.
        {
            path: '/course-changes/view.php?id=CHG-TEST-001&new=1',
            name: 'Change Request New Modal',
            checks: ['modal'],
            modal: { selector: '#newRequestModal' },
        },
    ];
}

module.exports = { buildKeyboardPages };
