<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

/**
 * Two-level course page navigation through course.php (#509): the class views
 * moved from the bottom of Course Info into a Classes section of the main nav.
 */
class CourseNavRequestTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        // COURSE001 is a classroom course; COURSE002 is eLearning. The fixture
        // classes (CLASS001/CLASS003) are 2025 dates, so they are past.
        $this->db->exec("UPDATE courses SET delivery_method_id = 3 WHERE course_id = 'COURSE001'");
        $this->db->exec("UPDATE courses SET delivery_method_id = 6 WHERE course_id = 'COURSE002'");
        $this->db->exec(
            "INSERT INTO classes (class_id, course_id, start_date, status, enrolled, max_enroll, venue_id)"
            . " VALUES ('FUTURE1', 'COURSE001', date('now', '+30 days'), 'Active', 4, 20, 1)"
        );
    }

    /**
     * @param array<string, string> $get
     * @return array<string, mixed>
     */
    private function get(array $get, bool $htmx = false): array
    {
        $server = ['REMOTE_USER' => 'IDIR\\TEST001'];
        if ($htmx) {
            $server['HTTP_HX_REQUEST'] = 'true';
        }
        return $this->requestPage('course.php', $get, [], $server);
    }

    private function mainNav(string $html): string
    {
        $this->assertSame(1, preg_match('#<nav aria-label="Course sections">.*?</nav>#s', $html, $m), 'main nav present');
        return $m[0];
    }

    public function testInfoNoLongerCarriesTheClassViews(): void
    {
        $response = $this->get(['id' => 'COURSE001']);
        $this->assertPageRenders($response);
        $html = $response['body'];

        $nav = $this->mainNav($html);
        $this->assertStringContainsString('id="course-tab-classes"', $nav);
        $this->assertLessThanOrEqual(5, substr_count($nav, 'class="nav-link'));
        $this->assertMatchesRegularExpression('#id="course-tab-info"[^>]*aria-current="page"#', $nav);

        $this->assertStringNotContainsString('id="course-classes-tabs"', $html);
        $this->assertStringNotContainsString('cl-tab-upcoming', $html);
        $this->assertStringNotContainsString('class.php?id=FUTURE1', $html);
    }

    public function testClassesTabShowsUpcomingWithSubNav(): void
    {
        $response = $this->get(['id' => 'COURSE001', 'tab' => 'classes']);
        $this->assertPageRenders($response);
        $html = $response['body'];

        $this->assertMatchesRegularExpression('#id="course-tab-classes"[^>]*aria-current="true"#', $this->mainNav($html));
        $this->assertHtmlContainsOnce($html, 'id="course-classes-tabs"');
        $this->assertStringContainsString('<nav aria-label="Class views">', $html);
        $this->assertMatchesRegularExpression('#id="cl-tab-upcoming"[^>]*aria-current="page"#', $html);
        $this->assertStringContainsString('class.php?id=FUTURE1', $html);
        $this->assertStringNotContainsString('class.php?id=CLASS001', $html);
        // Course Info content does not ride along.
        $this->assertStringNotContainsString('id="course-notes-section"', $html);
    }

    public function testLegacyClassUrlLandsOnClassesTab(): void
    {
        $response = $this->get(['id' => 'COURSE001', 'cl_tab' => 'past']);
        $this->assertPageRenders($response);
        $html = $response['body'];

        $this->assertMatchesRegularExpression('#id="course-tab-classes"[^>]*aria-current="true"#', $this->mainNav($html));
        $this->assertMatchesRegularExpression('#id="cl-tab-past"[^>]*aria-current="page"#', $html);
        $this->assertStringContainsString('class.php?id=CLASS001', $html);
    }

    public function testHtmxSubNavReturnsOnlyTheClassesSection(): void
    {
        $response = $this->get(['id' => 'COURSE001', 'tab' => 'classes', 'cl_tab' => 'past'], true);
        $this->assertPageRenders($response);
        $body = $response['body'];

        $this->assertHtmlContainsOnce($body, 'id="course-classes-tabs"');
        $this->assertStringContainsString('Showing past classes.', $body);
        $this->assertStringContainsString('class.php?id=CLASS001', $body);
        $this->assertStringNotContainsString('Course sections', $body);
        $this->assertStringNotContainsString('<html', $body);
    }

    public function testHtmxMainNavSwapsInTheClassesSection(): void
    {
        $response = $this->get(['id' => 'COURSE001', 'tab' => 'classes'], true);
        $this->assertPageRenders($response);
        $body = $response['body'];

        $this->assertStringContainsString('id="course-main-tabs"', $body);
        $this->assertStringContainsString('id="course-classes-tabs"', $body);
        $this->assertStringContainsString('Showing upcoming classes.', $body);
        $this->assertStringNotContainsString('<html', $body);
    }

    public function testElearningCourseHasNoClassesSection(): void
    {
        $response = $this->get(['id' => 'COURSE002', 'tab' => 'classes']);
        $this->assertPageRenders($response);
        $html = $response['body'];

        $nav = $this->mainNav($html);
        $this->assertStringNotContainsString('course-tab-classes', $nav);
        $this->assertMatchesRegularExpression('#id="course-tab-info"[^>]*aria-current="page"#', $nav);
        $this->assertStringNotContainsString('id="course-classes-tabs"', $html);
    }

    public function testClassroomCourseWithNoClassesStillOffersTheSection(): void
    {
        $this->db->exec("DELETE FROM classes_people");
        $this->db->exec("DELETE FROM classes WHERE course_id = 'COURSE001'");

        $html = $this->renderPage('course.php', ['id' => 'COURSE001', 'tab' => 'classes'], [], ['REMOTE_USER' => 'IDIR\\TEST001']);

        $this->assertStringContainsString('id="course-tab-classes"', $this->mainNav($html));
        $this->assertStringContainsString('No upcoming classes.', $html);
    }

    public function testFeedbackWithoutSurveyIsTheReviewsPage(): void
    {
        $response = $this->get(['id' => 'COURSE001', 'tab' => 'reviews']);
        $this->assertPageRenders($response);
        $html = $response['body'];

        $nav = $this->mainNav($html);
        $this->assertMatchesRegularExpression('#id="course-tab-feedback"[^>]*aria-current="page"#', $nav);
        $this->assertStringContainsString('href="?id=COURSE001&amp;tab=reviews"', $nav);
        $this->assertStringNotContainsString('Feedback views', $html, 'one view needs no sub-row');
    }

    public function testChangesSubTabsUseTheSubRowStyle(): void
    {
        $response = $this->get(['id' => 'COURSE001', 'tab' => 'changes']);
        $this->assertPageRenders($response);
        $html = $response['body'];

        $this->assertMatchesRegularExpression('#id="course-tab-changes"[^>]*aria-current="true"#', $this->mainNav($html));
        $this->assertStringContainsString('<nav aria-label="Change request views">', $html);
    }
}
