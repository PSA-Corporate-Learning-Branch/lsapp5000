<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

class PageRenderingTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    public function testCoursesPageRendersCatalogAndCourseRows(): void
    {
        $html = $this->renderPage('courses.php');

        $this->assertStringContainsString('<title>Courses', $html);
        $this->assertStringContainsString('Courses Found', $html);
        $this->assertStringContainsString('name="search"', $html);
        $this->assertStringContainsString('<table', $html);
        $this->assertStringContainsString('Test Course 1', $html);
        $this->assertStringContainsString('Test Course 2', $html);
        $this->assertStringContainsString('export=csv', $html);
    }

    public function testCoursesPageSearchRendersFilteredResults(): void
    {
        $html = $this->renderPage('courses.php', ['search' => 'Test Course 1']);

        $this->assertStringContainsString('Test Course 1', $html);
        $this->assertStringNotContainsString('Pagination Course', $html);
        $this->assertStringContainsString('name="search"', $html);
        $this->assertStringContainsString('value="Test Course 1"', $html);
    }

    public function testCoursesPageStatusFilterShowsOnlyMatchingStatuses(): void
    {
        $html = $this->renderPage('courses.php', ['status' => ['Active']]);

        $this->assertStringContainsString('Test Course 1', $html);
        $this->assertStringContainsString('Test Course 2', $html);
        $this->assertStringNotContainsString('Test Course 3', $html);
    }

    public function testCoursesPageModelFilterShowsOnlyMatchingModel(): void
    {
        // Give two active courses distinct completion models.
        $this->db->exec("UPDATE courses SET completion_model = 'cohort' WHERE course_id = 'COURSE001'");
        $this->db->exec("UPDATE courses SET completion_model = 'resource' WHERE course_id = 'COURSE002'");

        // The Completion Model filter UI renders on an unfiltered page.
        $unfiltered = $this->renderPage('courses.php');
        $this->assertStringContainsString('Completion Model', $unfiltered);
        $this->assertStringContainsString('name="models[]"', $unfiltered);

        // Filtering by a model slug returns only courses on that model.
        $filtered = $this->renderPage('courses.php', ['models' => ['cohort']]);
        $this->assertStringContainsString('Test Course 1', $filtered);
        $this->assertStringNotContainsString('Test Course 2', $filtered);
    }

    public function testSearchPageRendersPeopleAndCourseMatches(): void
    {
        $this->db->exec("
            INSERT INTO courses_changes (changeid, courseid, category, description, scope, progress, created_by_id, modified_by_id)
            VALUES ('CHG-SEARCH-001', 'COURSE001', 'Content', 'Test search change request', 'Minor', 'In Progress', 1, 1)
        ");
        $this->db->exec("
            INSERT INTO courses_changes_categories (category, summary, guidance, sort_order, active)
            VALUES ('Content', 'Guidance summary for test updates', 'Detailed Test guidance for course updates.', 1, 1)
        ");

        $html = $this->renderPage('search.php', ['q' => 'Test']);

        $this->assertStringContainsString('<title>Search: Test', $html);
        $this->assertStringContainsString('People', $html);
        $this->assertStringContainsString('Courses', $html);
        // The query term is wrapped in <mark> everywhere it appears in a result row.
        $this->assertStringContainsString('<mark>Test</mark> User 1', $html);
        $this->assertStringContainsString('<mark>Test</mark> Course 1', $html);
        $this->assertStringContainsString('/course-changes/view.php?id=CHG-SEARCH-001', $html);
        $this->assertStringContainsString('Course Guidance', $html);
        $this->assertStringContainsString('Guidance summary for <mark>test</mark> updates', $html);
        $this->assertStringContainsString('/course-changes/index.php?categories%5B%5D=Content', $html);
    }

    public function testSearchPageRendersNoResultsForUnmatchedQuery(): void
    {
        $html = $this->renderPage('search.php', ['q' => 'xyznonexistent']);

        $this->assertStringContainsString('<title>Search: xyznonexistent', $html);
        $this->assertStringNotContainsString('Test Course 1', $html);
        $this->assertStringNotContainsString('COURSE001', $html);
    }

    public function testCoursePageRendersCourseDetailsAndRelatedSections(): void
    {
        $html = $this->renderPage('course.php', ['id' => 'COURSE001']);

        $this->assertStringContainsString('<title>Test Course 1', $html);
        $this->assertStringContainsString('test course 1 description about leadership', strtolower($html));
        $this->assertStringContainsString('id="course-main-tabs"', $html);
        $this->assertStringContainsString('id="course-team-section"', $html);
        $this->assertStringContainsString('id="course-classes-tabs"', $html);
        $this->assertStringContainsString('Course Team', $html);
        $this->assertStringContainsString('Classes', $html);
        $this->assertStringContainsString('Test User 1', $html);
    }

    public function testCoursePageReflectsCourseModel(): void
    {
        // COURSE001 defaults to the 'undefined' model; switch it to a distinctive
        // seeded model so the assertions are unambiguous.
        $this->db->exec("UPDATE courses SET completion_model = 'cohort' WHERE course_id = 'COURSE001'");

        $html = $this->renderPage('course.php', ['id' => 'COURSE001']);

        // The sidebar "Completion Model" panel renders the data-driven model name
        // and its full description (proving the join to completion_models, not a
        // label), and links out to the concept documentation.
        $this->assertStringContainsString('Completion Model', $html);
        $this->assertStringContainsString('Cohort / Facilitated', $html);
        $this->assertStringContainsString('Facilitated group learning; attendance-based completion.', $html);
        $this->assertStringContainsString('completion-models.md', $html);
    }

    public function testCoursePageFlagsNoRegistrationOnEnrolmentModel(): void
    {
        // "No registration" is valid only for the Resource/Public model. On a model
        // that expects enrolment it's a contradiction and must be flagged as danger.
        $this->db->exec("
            UPDATE courses
            SET platform = 'No registration', registration_link = NULL, completion_model = 'simple'
            WHERE course_id = 'COURSE001'
        ");
        $html = $this->renderPage('course.php', ['id' => 'COURSE001']);
        $this->assertStringContainsString('expects learners to enrol', $html);

        // The very same platform is fine for Resource/Public — no contradiction.
        $this->db->exec("UPDATE courses SET completion_model = 'resource' WHERE course_id = 'COURSE001'");
        $html = $this->renderPage('course.php', ['id' => 'COURSE001']);
        $this->assertStringNotContainsString('expects learners to enrol', $html);
    }

    public function testCoursePageShowsSchedulingTabForLiveCourseRegardlessOfPartner(): void
    {
        // Scheduling is gated behind a feature flag (default off); turn it on so
        // the partner-agnostic tab visibility is what's under test here.
        $this->db->exec("INSERT OR REPLACE INTO app_settings (key, value) VALUES ('scheduling_enabled', '1')");
        $this->db->exec("
            INSERT INTO partners (id, name, slug, status)
            VALUES (999, 'External Learning Partner', 'external-learning-partner', 'active')
        ");
        $this->db->exec("
            UPDATE courses
            SET learninghub_partner_id = 999, delivery_method_id = 5
            WHERE course_id = 'COURSE001'
        ");

        $html = $this->renderPage('course.php', ['id' => 'COURSE001']);

        $this->assertStringContainsString('tab=scheduling', $html);
        $this->assertStringContainsString('Scheduling', $html);
    }

    public function testCoursePageHidesSchedulingTabWhenSchedulingDisabled(): void
    {
        // Default: flag off. A live-session course must NOT show the scheduling
        // tab to a regular user while the feature is hidden.
        $this->db->exec("
            UPDATE courses SET delivery_method_id = 5 WHERE course_id = 'COURSE001'
        ");

        $html = $this->renderPage('course.php', ['id' => 'COURSE001'], [], ['REMOTE_USER' => 'IDIR\\TEST001']);

        $this->assertStringNotContainsString('tab=scheduling', $html);
    }

    public function testCoursePageShowsSchedulingTabToSuperPreviewWhenDisabled(): void
    {
        // Flag off, but super users may preview: the tab is still rendered.
        $this->db->exec("
            UPDATE courses SET delivery_method_id = 5 WHERE course_id = 'COURSE001'
        ");

        $html = $this->renderPage('course.php', ['id' => 'COURSE001'], [], ['REMOTE_USER' => 'IDIR\\TEST002']);

        $this->assertStringContainsString('tab=scheduling', $html);
    }

    public function testCoursePageRedirectsForMissingCourse(): void
    {
        $response = $this->requestPage('course.php', ['id' => 'NONEXISTENT']);

        $this->assertSame(302, $response['status']);
        $this->assertEmpty($response['body']);
    }

    public function testCoursePageRedirectsForMissingId(): void
    {
        $response = $this->requestPage('course.php');

        $this->assertSame(302, $response['status']);
        $this->assertEmpty($response['body']);
    }

    public function testClassPageRendersClassAndVenueDetails(): void
    {
        $html = $this->renderPage('class.php', ['id' => 'CLASS001']);

        $this->assertStringContainsString('CLASS001', $html);
        $this->assertStringContainsString('Test Course 1', $html);
        $this->assertStringContainsString('Test Venue 1', $html);
        $this->assertStringContainsString('Service Requests', $html);
        $this->assertStringContainsString('breadcrumb', $html);
    }

    public function testClassPageRedirectsForMissingClass(): void
    {
        $response = $this->requestPage('class.php', ['id' => 'NONEXISTENT']);

        $this->assertSame(302, $response['status']);
        $this->assertEmpty($response['body']);
    }

    public function testClassPageShowsElmRosterLinkToFacilitatorWhenInElm(): void
    {
        // Port of the legacy "Expanded Roster Query" footer link, now class-aware.
        // Deep-links into ELM's PUBLIC.GBC_ROSTER_EXPANDED with BIND1 pre-filling the
        // class's item code. Rendered as the default user (TEST001, role_level 0
        // facilitator) to pin the "visible to every authenticated user" decision.
        $this->db->exec("UPDATE classes SET item_code = 'ABC-123' WHERE class_id = 'CLASS001'");
        $html = $this->renderPage('class.php', ['id' => 'CLASS001']);

        $this->assertStringContainsString('PUBLIC.GBC_ROSTER_EXPANDED', $html);
        $this->assertStringContainsString('BIND1=ABC-123', $html);
        $this->assertStringContainsString('Class roster in ELM', $html);
    }

    public function testClassPageHidesElmRosterLinkBeforeClassIsInElm(): void
    {
        // No ELM item code yet → no roster exists in ELM → link is hidden.
        $this->db->exec("UPDATE classes SET item_code = NULL WHERE class_id = 'CLASS001'");
        $html = $this->renderPage('class.php', ['id' => 'CLASS001']);

        $this->assertStringNotContainsString('GBC_ROSTER_EXPANDED', $html);
    }

    public function testCoursePageShowsPreWorkAndPostWorkLinks(): void
    {
        // #381: pre_work/post_work survived migration but never rendered.
        $this->db->exec("UPDATE courses SET pre_work = 'https://example.gov.bc.ca/prep', post_work = 'https://example.gov.bc.ca/followup' WHERE course_id = 'COURSE001'");
        $html = $this->renderPage('course.php', ['id' => 'COURSE001']);

        $this->assertStringContainsString('>Pre-work</h2>', $html);
        $this->assertStringContainsString('https://example.gov.bc.ca/prep', $html);
        $this->assertStringContainsString('https://example.gov.bc.ca/followup', $html);
    }

    public function testCoursePageHidesCourseworkCardWhenEmpty(): void
    {
        $this->db->exec("UPDATE courses SET pre_work = NULL, post_work = NULL WHERE course_id = 'COURSE001'");
        $html = $this->renderPage('course.php', ['id' => 'COURSE001']);

        $this->assertStringNotContainsString('>Pre-work</h2>', $html);
    }

    public function testCoursePageSkipsNonUrlPreWork(): void
    {
        // Imported junk (e.g. "none", "N/A") is not a link and must not render as text.
        $this->db->exec("UPDATE courses SET pre_work = 'none', post_work = 'N/A' WHERE course_id = 'COURSE001'");
        $html = $this->renderPage('course.php', ['id' => 'COURSE001']);

        $this->assertStringNotContainsString('>Pre-work</h2>', $html);
    }

    public function testClassPageShowsPreWorkLinkFromCourse(): void
    {
        // class.php surfaces the course's pre_work so facilitators/participants see it.
        $this->db->exec("UPDATE courses SET pre_work = 'https://example.gov.bc.ca/prep' WHERE course_id = 'COURSE001'");
        $html = $this->renderPage('class.php', ['id' => 'CLASS001']);

        $this->assertStringContainsString('https://example.gov.bc.ca/prep', $html);
        $this->assertStringContainsString('>Pre-work', $html);
    }

    public function testAdminClassPageRendersFacilitatorPicker(): void
    {
        // #108: the people picker renders inside the admin-only assignment forms.
        $this->db->exec("UPDATE people SET role_level = 1 WHERE IDIR = 'TEST001'");
        $html = $this->renderPage('class.php', ['id' => 'CLASS001'], [], ['REMOTE_USER' => 'IDIR\\TEST001']);

        $this->assertStringContainsString('<people-picker', $html);
        $this->assertStringContainsString('<select name="facilitator_person"', $html);
        $this->assertStringContainsString('<select name="assigned_person"', $html);
        // facilitator picker exposes the external disclosure
        $this->assertStringContainsString('facilitator_person_ext_email', $html);
        // no native datalist (the old double-dropdown bug)
        $this->assertStringNotContainsString('<datalist', $html);
        // people section is htmx-swappable
        $this->assertStringContainsString('id="class-people-section"', $html);
    }

    public function testAdminCoursePageRendersTeamPicker(): void
    {
        $this->db->exec("UPDATE people SET role_level = 1 WHERE IDIR = 'TEST001'");
        $html = $this->renderPage('course.php', ['id' => 'COURSE001'], [], ['REMOTE_USER' => 'IDIR\\TEST001']);

        $this->assertStringContainsString('<people-picker', $html);
        $this->assertStringContainsString('<select name="member_person"', $html);
    }

    /**
     * #486: assigning who teaches a class is scheduling work, not administration,
     * so facilitator add and remove are open to any authenticated user. The
     * existing admin test above sets role_level = 1 first, so nothing covered the
     * ordinary-user path this change exists for.
     */
    public function testOrdinaryUserMayAddAndRemoveAFacilitator(): void
    {
        $this->db->exec("UPDATE people SET role_level = 0, Super = '0' WHERE IDIR = 'TEST001'");

        $added = $this->requestPage(
            'class.php',
            ['id' => 'CLASS001'],
            ['csrf_token' => 'valid-csrf', 'action' => 'add_facilitator', 'facilitator_person' => '2'],
            ['REMOTE_USER' => 'IDIR\\TEST001', 'HTTP_HX_REQUEST' => 'true'],
            ['csrf_token' => 'valid-csrf']
        );
        $this->assertNull($added['error']);
        $this->assertStringNotContainsString('Insufficient Privileges', $added['body']);
        $this->assertSame(
            1,
            (int)$this->db->query(
                "SELECT COUNT(*) FROM classes_people"
                . " WHERE class_id = 'CLASS001' AND person_id = 2 AND role = 'Facilitator'"
            )->fetchColumn(),
            'an ordinary user could not add a facilitator (#486)'
        );

        // Removal is open for the same reason — an assignment you can add but not
        // take back is half a tool.
        $removed = $this->requestPage(
            'class.php',
            ['id' => 'CLASS001'],
            ['csrf_token' => 'valid-csrf', 'action' => 'remove_facilitator', 'facilitator_idir' => 'TEST002'],
            ['REMOTE_USER' => 'IDIR\\TEST001', 'HTTP_HX_REQUEST' => 'true'],
            ['csrf_token' => 'valid-csrf']
        );
        $this->assertNull($removed['error']);
        $this->assertSame(
            0,
            (int)$this->db->query(
                "SELECT COUNT(*) FROM classes_people"
                . " WHERE class_id = 'CLASS001' AND person_id = 2 AND role = 'Facilitator'"
            )->fetchColumn(),
            'an ordinary user could not remove a facilitator (#486)'
        );
    }

    /**
     * The boundary of what #486 opened. Assigned Admin is who owns the class
     * record, and stays admin-only — a silently ignored POST, not a 403, because
     * class.php's switch just skips the case.
     */
    public function testOrdinaryUserStillCannotAssignTheClassAdmin(): void
    {
        $this->db->exec("UPDATE people SET role_level = 0, Super = '0' WHERE IDIR = 'TEST001'");
        $this->db->exec("UPDATE classes SET assigned_person_id = NULL WHERE class_id = 'CLASS001'");

        $response = $this->requestPage(
            'class.php',
            ['id' => 'CLASS001'],
            ['csrf_token' => 'valid-csrf', 'action' => 'add_assigned', 'assigned_person' => '2'],
            ['REMOTE_USER' => 'IDIR\\TEST001', 'HTTP_HX_REQUEST' => 'true'],
            ['csrf_token' => 'valid-csrf']
        );

        $this->assertNull($response['error']);
        $this->assertNull(
            $this->db->query("SELECT assigned_person_id FROM classes WHERE class_id = 'CLASS001'")->fetchColumn()
                ?: null,
            'an ordinary user assigned the class admin, which is still admin-only'
        );
    }

    public function testAdminClassAddFacilitatorHtmxReturnsSectionFragment(): void
    {
        // #108: an htmx add returns ONLY the #class-people-section fragment (no
        // full page), with the newly-added person and a fresh picker.
        $this->db->exec("UPDATE people SET role_level = 1 WHERE IDIR = 'TEST001'");
        $response = $this->requestPage(
            'class.php',
            ['id' => 'CLASS001'],
            [
                'csrf_token' => 'valid-csrf',
                'action' => 'add_facilitator',
                'facilitator_person' => '2',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST001', 'HTTP_HX_REQUEST' => 'true'],
            ['csrf_token' => 'valid-csrf']
        );
        $this->assertNull($response['error']);
        $html = $response['body'];
        // fragment only — no <html>/header chrome
        $this->assertStringContainsString('id="class-people-section"', $html);
        $this->assertStringNotContainsString('<!DOCTYPE', $html);
        // the added facilitator and a fresh picker are present
        $this->assertStringContainsString('Test User 2', $html);
        $this->assertStringContainsString('<select name="facilitator_person"', $html);

        // and it actually persisted
        $row = $this->db->query("SELECT person_id FROM classes_people WHERE class_id = 'CLASS001' AND role = 'Facilitator'")->fetch();
        $this->assertSame(2, (int)$row['person_id']);
    }

    public function testClassesViewsRenderMultiDayClassAcrossAllDays(): void
    {
        $monday = new \DateTimeImmutable('monday this week');
        $tuesday = $monday->modify('+1 day');

        $stmt = $this->db->prepare("
            INSERT INTO classes (
                class_id, course_id, course_name, start_date, end_date, start_time, end_time,
                venue_id, venue_name, venue_city, delivery_method, status, enrolled, max_enroll
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            'CLASSSPAN',
            'COURSE001',
            'Test Course 1',
            $monday->format('Y-m-d'),
            $tuesday->format('Y-m-d'),
            '09:00',
            '16:00',
            1,
            'Test Venue 1',
            'Victoria',
            'Webinar',
            'Active',
            12,
            24,
        ]);

        $upcomingHtml = $this->renderPage('classes.php', [
            'tab' => 'upcoming',
            'date_from' => $tuesday->format('Y-m-d'),
            'date_to' => $tuesday->format('Y-m-d'),
        ]);
        $this->assertStringContainsString('CLASSSPAN', $upcomingHtml);
        $this->assertStringContainsString(
            $monday->format('D M j') . ' - ' . $tuesday->format('D M j'),
            $upcomingHtml
        );

        $calendarHtml = $this->renderPage('classes.php', [
            'tab' => 'calendar',
            'cal_year' => $monday->format('Y'),
            'cal_month' => $monday->format('n'),
        ]);
        $crossesMonth = $monday->format('Y-m') !== $tuesday->format('Y-m');
        $this->assertSame($crossesMonth ? 1 : 2, substr_count($calendarHtml, '/class.php?id=CLASSSPAN'));
        if ($crossesMonth) {
            // Each monthly view shows only the portion of the class in that month.
            $nextMonthHtml = $this->renderPage('classes.php', [
                'tab' => 'calendar',
                'cal_year' => $tuesday->format('Y'),
                'cal_month' => $tuesday->format('n'),
            ]);
            $this->assertSame(1, substr_count($nextMonthHtml, '/class.php?id=CLASSSPAN'));
        }

        $dashboardHtml = $this->renderPage('index.php', ['week' => '0']);
        $this->assertSame(2, substr_count($dashboardHtml, '/class.php?id=CLASSSPAN'));
    }

    public function testCalendarTabRespectsSidebarSearchAndStatusFilters(): void
    {
        // Two classes in the same month; the calendar should honour the shared
        // search/status filters (a "searchable calendar"), not just the month.
        $day = (new \DateTimeImmutable('first day of this month'))->modify('+9 days');

        $stmt = $this->db->prepare("
            INSERT INTO classes (
                class_id, course_id, course_name, item_code, start_date, end_date,
                venue_id, venue_name, venue_city, delivery_method, status, enrolled, max_enroll
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute(['CALZEBRA', 'COURSE001', 'Test Course 1', 'ZEBRAITEM', $day->format('Y-m-d'), $day->format('Y-m-d'), 1, 'Test Venue 1', 'Victoria', 'Webinar', 'Active', 5, 20]);
        $stmt->execute(['CALYAK', 'COURSE001', 'Test Course 1', 'YAKITEM', $day->format('Y-m-d'), $day->format('Y-m-d'), 1, 'Test Venue 1', 'Victoria', 'Webinar', 'Inactive', 5, 20]);

        $monthArgs = ['tab' => 'calendar', 'cal_year' => $day->format('Y'), 'cal_month' => $day->format('n')];

        // Unfiltered calendar shows both classes.
        $all = $this->renderPage('classes.php', $monthArgs);
        $this->assertStringContainsString('/class.php?id=CALZEBRA', $all);
        $this->assertStringContainsString('/class.php?id=CALYAK', $all);

        // Search narrows the calendar (matches item code) to the one class.
        $searched = $this->renderPage('classes.php', $monthArgs + ['search' => 'ZEBRA']);
        $this->assertStringContainsString('/class.php?id=CALZEBRA', $searched);
        $this->assertStringNotContainsString('/class.php?id=CALYAK', $searched);

        // Status filter also applies to the calendar.
        $activeOnly = $this->renderPage('classes.php', $monthArgs + ['statuses' => ['Active']]);
        $this->assertStringContainsString('/class.php?id=CALZEBRA', $activeOnly);
        $this->assertStringNotContainsString('/class.php?id=CALYAK', $activeOnly);
    }
}
