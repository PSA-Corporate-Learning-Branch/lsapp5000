<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

require_once __DIR__ . '/../../includes/course/_actions.php';

/**
 * Course sidebar actions and registration status (#509). The registration
 * rules — where a learner enrols, and when a missing platform is a problem —
 * are a pure function of the course row; the loader adds the hosted-content
 * link and the class/calendar actions.
 */
class CourseActionsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    /** @return array<string, mixed> */
    private function course(array $overrides = []): array
    {
        return $overrides + [
            'course_id' => 'COURSE001',
            'status' => 'Active',
            'platform' => 'LearningHUB',
            'completion_model' => 'cohort',
            'registration_link' => 'https://hub.example/register',
            'item_code' => '',
            'elm_course_id' => '',
            'path_live' => '',
        ];
    }

    // ── Registration status (pure) ───────────────────────────────────────

    public function testExplicitRegistrationLinkIsTheRegistrationUrl(): void
    {
        $status = courseRegistrationStatus($this->course());

        $this->assertSame('https://hub.example/register', $status['url']);
        $this->assertNull($status['alertLevel']);
        $this->assertSame([], $status['activationErrors']);
    }

    public function testUnsafeRegistrationLinkIsNeverUsed(): void
    {
        $this->assertNull(courseRegistrationStatus($this->course(['registration_link' => 'javascript:alert(1)']))['url']);
    }

    public function testPsalsRegistersThroughElm(): void
    {
        $status = courseRegistrationStatus($this->course(['platform' => 'PSA Learning System', 'elm_course_id' => '4242', 'item_code' => 'ITEM-1']));

        $this->assertStringEndsWith('&LM_CI_ID=4242', (string)$status['url']);
        $this->assertStringStartsWith('https://learning.gov.bc.ca/psc/CHIPSPLM/', (string)$status['url']);
        $this->assertFalse($status['psalsItemCodeMissing']);
        $this->assertFalse($status['psalsCourseIdMissing']);
        $this->assertSame([], $status['activationErrors'], 'PSALS gets its own warning, not the generic banner');
    }

    public function testActivePsalsMissingIdentifiersIsFlagged(): void
    {
        // Without an ELM Course ID a PSALS course falls back to registration_link, like any other.
        $status = courseRegistrationStatus($this->course(['platform' => 'PSA Learning System', 'registration_link' => '']));

        $this->assertNull($status['url']);
        $this->assertTrue($status['psalsItemCodeMissing']);
        $this->assertTrue($status['psalsCourseIdMissing']);

        $inactive = courseRegistrationStatus($this->course(['platform' => 'PSA Learning System', 'status' => 'Inactive']));
        $this->assertFalse($inactive['psalsItemCodeMissing'], 'only an active course is flagged');
    }

    public function testMissingPlatformIsDangerUnlessResourceContent(): void
    {
        $missing = courseRegistrationStatus($this->course(['platform' => '', 'registration_link' => '']));
        $this->assertSame(['danger', 'missing'], [$missing['alertLevel'], $missing['alertKind']]);

        $resource = courseRegistrationStatus($this->course(['platform' => '', 'registration_link' => '', 'completion_model' => 'resource']));
        $this->assertSame(['warning', 'missing'], [$resource['alertLevel'], $resource['alertKind']]);
    }

    public function testNoRegistrationContradictsAnEnrolmentModel(): void
    {
        $status = courseRegistrationStatus($this->course(['platform' => 'No registration', 'registration_link' => '']));
        $this->assertSame(['danger', 'contradiction'], [$status['alertLevel'], $status['alertKind']]);
        $this->assertCount(1, $status['activationErrors']);

        $resource = courseRegistrationStatus($this->course(['platform' => 'No registration', 'registration_link' => '', 'completion_model' => 'resource']));
        $this->assertNull($resource['alertLevel']);
        $this->assertSame([], $resource['activationErrors']);
    }

    public function testActivationErrorsOnlyForActiveCourses(): void
    {
        $draft = courseRegistrationStatus($this->course(['registration_link' => '', 'status' => 'Draft']));
        $active = courseRegistrationStatus($this->course(['registration_link' => '']));

        $this->assertSame([], $draft['activationErrors']);
        $this->assertCount(1, $active['activationErrors']);
    }

    // ── Loader ───────────────────────────────────────────────────────────

    private function load(array $course, ?string $publishedSiteUrl = null, int $roleLevel = 0, bool $calendar = false): array
    {
        return courseActionsLoad($this->db, $course, new \Actor('TEST001', 1, $roleLevel), $calendar, $publishedSiteUrl);
    }

    public function testHostedContentPrefersThePublishedSiteThenTheElearningLinkThenPathLive(): void
    {
        $course = $this->course(['path_live' => 'https://live.example/']);
        $this->assertSame('https://live.example/', $this->load($course)['hostedUrl']);

        $this->db->exec("INSERT INTO courses_links (course_id, url, link_type_id, sort_order) VALUES ('COURSE001', 'https://webinar.example/', 8, 1)");
        $this->assertSame('https://webinar.example/', $this->load($course)['hostedUrl']);

        $this->assertSame('https://site.example/c/', $this->load($course, 'https://site.example/c/')['hostedUrl']);
    }

    public function testElmEditLinkOnlyForPsalsWithACourseId(): void
    {
        $this->assertNull($this->load($this->course())['elmEditUrl']);

        $psals = $this->load($this->course(['platform' => 'PSA Learning System', 'elm_course_id' => '4242']));
        $this->assertStringEndsWith('LM_CI_ID=4242', (string)$psals['elmEditUrl']);
    }

    public function testDeleteIsSuperOnly(): void
    {
        $this->assertFalse($this->load($this->course(), null, 1)['canDelete']);
        $this->assertTrue($this->load($this->course(), null, 2)['canDelete']);
    }

    public function testCalendarSubscribeNeedsADatedClass(): void
    {
        $this->assertFalse($this->load($this->course(), null, 0, false)['canRequestClass']);

        $data = $this->load($this->course(), null, 0, true);
        $this->assertTrue($data['canRequestClass']);
        $this->assertTrue($data['hasScheduledClasses'], 'fixture CLASS001 is dated');

        $this->db->exec("DELETE FROM classes_people");
        $this->db->exec("DELETE FROM classes");
        $this->assertFalse($this->load($this->course(), null, 0, true)['hasScheduledClasses']);
    }

    // ── Rendering ────────────────────────────────────────────────────────

    private function render(array $data): string
    {
        ob_start();
        courseActionsRender($data, ['base' => '/lsapp', 'courseId' => 'COURSE001']);
        return (string)ob_get_clean();
    }

    public function testRendersRegistrationOrItsAlert(): void
    {
        $html = $this->render($this->load($this->course()));
        $this->assertStringContainsString('href="https://hub.example/register"', $html);
        $this->assertStringContainsString('View Registration', $html);

        $contradiction = $this->render($this->load($this->course(['platform' => 'No registration', 'registration_link' => ''])));
        $this->assertStringContainsString('alert-danger', $contradiction);
        $this->assertStringContainsString('Marked &ldquo;No registration&rdquo;.', $contradiction);

        $resource = $this->render($this->load($this->course(['platform' => '', 'registration_link' => '', 'completion_model' => 'resource'])));
        $this->assertStringContainsString('alert-warning', $resource);
        $this->assertStringContainsString('That&rsquo;s fine for Resource/Public content.', $resource);
    }

    public function testRendersPsalsWarningAndStandingActions(): void
    {
        $html = $this->render($this->load($this->course(['platform' => 'PSA Learning System', 'elm_course_id' => '4242']), null, 2, true));

        $this->assertStringContainsString('Incomplete PSA Learning System setup.', $html);
        $this->assertStringContainsString('its <strong>ELM Item Code</strong> &mdash;', $html);
        $this->assertStringContainsString('href="/lsapp/course-changes/create.php?courseid=COURSE001"', $html);
        $this->assertStringContainsString('href="/lsapp/course_edit.php?id=COURSE001"', $html);
        $this->assertStringContainsString('Delete Course&hellip;', $html);
        $this->assertStringContainsString('Request New Class', $html);
        $this->assertStringContainsString('Calendar Subscribe', $html);
        $this->assertStringContainsString('Edit in ELM', $html);
    }

    public function testActivationBanner(): void
    {
        ob_start();
        courseActivationBannerRender(courseRegistrationStatus($this->course(['registration_link' => ''])), ['base' => '/lsapp', 'courseId' => 'COURSE001']);
        $html = (string)ob_get_clean();

        $this->assertStringContainsString('This active course is misconfigured.', $html);
        $this->assertStringContainsString('A registration link is required', $html);

        ob_start();
        courseActivationBannerRender(courseRegistrationStatus($this->course()), ['base' => '/lsapp', 'courseId' => 'COURSE001']);
        $this->assertSame('', trim((string)ob_get_clean()));
    }
}
