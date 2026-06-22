<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

class PageRenderingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    public function testCoursesPageRendersCatalogAndCourseRows(): void
    {
        $html = $this->renderPage('courses.php');

        $this->assertStringContainsString('<title>Courses', $html);
        $this->assertStringContainsString('Browse and manage course catalog', $html);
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
            INSERT INTO courses_changes (changeid, courseid, category, description, scope, progress, created_by, modified_by)
            VALUES ('CHG-SEARCH-001', 'COURSE001', 'Content', 'Test search change request', 'Minor', 'In Progress', 'TEST001', 'TEST001')
        ");
        $this->db->exec("
            INSERT INTO courses_changes_categories (category, summary, guidance, sort_order, active)
            VALUES ('Content', 'Guidance summary for test updates', 'Detailed Test guidance for course updates.', 1, 1)
        ");

        $html = $this->renderPage('search.php', ['q' => 'Test']);

        $this->assertStringContainsString('<title>Search: Test', $html);
        $this->assertStringContainsString('People', $html);
        $this->assertStringContainsString('Courses', $html);
        $this->assertStringContainsString('Test User 1', $html);
        $this->assertStringContainsString('Test Course 1', $html);
        $this->assertStringContainsString('/course-changes/view.php?id=CHG-SEARCH-001', $html);
        $this->assertStringContainsString('Course Guidance', $html);
        $this->assertStringContainsString('Guidance summary for test updates', $html);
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
        $this->assertSame(2, substr_count($calendarHtml, '/class.php?id=CLASSSPAN'));

        $dashboardHtml = $this->renderPage('index.php', ['week' => '0']);
        $this->assertSame(2, substr_count($dashboardHtml, '/class.php?id=CLASSSPAN'));
    }
}
