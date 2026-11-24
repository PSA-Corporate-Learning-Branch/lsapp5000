<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

require_once __DIR__ . '/../../includes/course/_publishing.php';

/**
 * Course sidebar Publishing group (#509): coursePublishing() is a pure
 * function of the course row plus what the loader fetched (hosting
 * platforms, GitHub stats, the latest conversion job, the GitHub org); the
 * page actions over the publish/convert engines are admin-only.
 */
class CoursePublishingTest extends TestCase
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
            'course_id' => 'C1',
            'course_name' => 'Course <One>',
            'course_short' => 'C One',
            'repository_url' => '',
            'repo_publish_target' => '',
            'repo_published_at' => null,
            'legacy_content_folder' => '',
            'legacy_content_source' => 'learning',
            'hub_published' => 0,
            'hub_persistent' => 0,
            'hub_include_sync' => 0,
            'hub_persist_state' => '',
            'hub_persist_message' => '',
            'hub_expires_at' => '',
            'course_name_slug' => 'course-one',
            'open_access_optin' => 0,
        ];
    }

    /** @return array<string, mixed> */
    private function build(array $course, bool $admin = true, array $extra = []): array
    {
        return coursePublishing(
            $course,
            $admin ? new \Actor('TEST002', 2, 2) : new \Actor('TEST001', 1, 0),
            '/lsapp',
            $extra + ['hosting' => [], 'repoStats' => null, 'conversion' => null, 'githubOrg' => 'the-org']
        );
    }

    private function render(array $data): string
    {
        ob_start();
        coursePublishingRender($data, ['base' => '/lsapp', 'courseId' => 'C1', 'csrfToken' => 'tok-1']);
        return (string)ob_get_clean();
    }

    // ── Builder ──────────────────────────────────────────────────────────

    public function testHiddenForNonAdminsWithNothingToShow(): void
    {
        $this->assertFalse($this->build($this->course(), false)['show']);
        $this->assertTrue($this->build($this->course(), true)['show'], 'admins always see LearningHUB and Open Access');
        $this->assertTrue($this->build($this->course(), false, ['hosting' => ['Moodle']])['show']);
    }

    public function testPublishedSiteUrlOnlyOnceDeployed(): void
    {
        $repo = 'https://github.com/PSA-Corporate-Learning-Branch/my-course';
        $notSynced = $this->build($this->course(['repository_url' => $repo, 'repo_publish_target' => 'public']))['publish'];
        $this->assertTrue($notSynced['isPublished']);
        $this->assertNull($notSynced['publishedSiteUrl']);

        $synced = $this->build($this->course(['repository_url' => $repo, 'repo_publish_target' => 'private', 'repo_published_at' => '2026-09-01 10:00']))['publish'];
        $this->assertSame('my-course', $synced['slug']);
        $this->assertNotNull($synced['publishedSiteUrl']);
        $this->assertStringEndsWith('/my-course/', (string)$synced['publishedSiteUrl']);
    }

    public function testRepositoryFallsBackToTheUrlWithoutStats(): void
    {
        $repo = $this->build($this->course(['repository_url' => 'javascript:alert(1)']))['repository'];
        $this->assertFalse($repo['safeUrl']);
        $this->assertNull($repo['stats']);

        $html = $this->render($this->build($this->course(['repository_url' => 'javascript:alert(1)'])));
        $this->assertStringNotContainsString('href="javascript:', $html);
    }

    public function testContentFolderSuggestsARepoNameAndOffersConversionToAdmins(): void
    {
        $data = $this->build($this->course(['legacy_content_folder' => 'courses/abc']));
        $folder = $data['contentFolder'];

        $this->assertSame('courses/abc', $folder['folder']);
        $this->assertSame('c-one', $folder['suggestedRepo']);
        $this->assertTrue($folder['canConvert']);
        $this->assertNull($folder['conversion']);

        $html = $this->render($data);
        $this->assertStringContainsString('content-inventory/folder-detail.php?path=courses%2Fabc&amp;source=learning', $html);
        $this->assertStringContainsString('name="action" value="convert_to_repo"', $html);
        $this->assertStringContainsString('value="c-one"', $html);
        $this->assertStringContainsString('value="Course &lt;One&gt;"', $html);
        $this->assertStringContainsString('<code>the-org</code>', $html);

        $user = $this->build($this->course(['legacy_content_folder' => 'courses/abc']), false);
        $this->assertFalse($user['contentFolder']['canConvert']);
    }

    public function testConversionStates(): void
    {
        $course = $this->course(['legacy_content_folder' => 'courses/abc']);

        $running = $this->render($this->build($course, true, ['conversion' => ['status' => 'running', 'repo_name' => 'abc-repo', 'created_at' => '2026-10-01 09:00', 'message' => '']]));
        $this->assertStringContainsString('Converting <code>abc-repo</code> to a GitHub repo', $running);
        $this->assertStringNotContainsString('convert_to_repo', $running);

        $failed = $this->render($this->build($course, true, ['conversion' => ['status' => 'error', 'repo_name' => 'abc-repo', 'created_at' => '', 'message' => 'Folder empty']]));
        $this->assertStringContainsString('Last conversion failed: Folder empty', $failed);
        $this->assertStringContainsString('convert_to_repo', $failed, 'a failed conversion can be retried');
    }

    public function testLearningHubStatus(): void
    {
        $hub = $this->build($this->course(['hub_published' => 1, 'hub_persistent' => 1, 'hub_persist_state' => 'inactive', 'hub_persist_message' => 'Gone']))['hub'];

        $this->assertTrue($hub['include']);
        $this->assertTrue($hub['retired']);

        $html = $this->render($this->build($this->course(['hub_published' => 1, 'hub_persistent' => 1, 'hub_persist_state' => 'inactive', 'hub_persist_message' => 'Gone'])));
        $this->assertStringContainsString('>Published<', $html);
        $this->assertStringContainsString('>Retired<', $html);
        $this->assertStringContainsString('learninghub/course/course-one/', $html);
    }

    public function testManagedBySyncOnlyForPsalsCoursesInTheSync(): void
    {
        // hub_include_sync only means anything on a PSA Learning System course.
        // Every course now defaults to 1 (#575), so a Moodle course must not be
        // labelled "Managed by sync" — the ELM sync never touches it.
        $psals = $this->build($this->course(['platform' => 'PSA Learning System', 'hub_include_sync' => 1]))['hub'];
        $excluded = $this->build($this->course(['platform' => 'PSA Learning System', 'hub_include_sync' => 0]))['hub'];
        $other = $this->build($this->course(['platform' => 'Moodle', 'hub_include_sync' => 1]))['hub'];

        $this->assertTrue($psals['sync']);
        $this->assertFalse($excluded['sync']);
        $this->assertFalse($other['sync'], 'non-PSALS course is never sync-managed');

        $html = $this->render($this->build($this->course(['platform' => 'Moodle', 'hub_include_sync' => 1])));
        $this->assertStringNotContainsString('Managed by sync', $html);
        $this->assertStringContainsString('Manually managed', $html);

        $html = $this->render($this->build($this->course(['platform' => 'PSA Learning System', 'hub_include_sync' => 0])));
        $this->assertStringContainsString('Excluded from the ELM sync', $html, 'an excluded PSALS course says so');
    }

    public function testPublishControlsAreAdminOnly(): void
    {
        $course = $this->course(['repository_url' => 'https://github.com/PSA-Corporate-Learning-Branch/my-course', 'repo_publish_target' => 'private']);

        $this->assertStringContainsString('set_publish_target', $this->render($this->build($course)));
        $user = $this->render($this->build($course, false));
        $this->assertStringNotContainsString('set_publish_target', $user);
        $this->assertStringNotContainsString('course-learninghub', $user);
    }

    // ── Page actions ─────────────────────────────────────────────────────

    public function testPublishActionsAreAdminOnly(): void
    {
        $user = new \Actor('TEST001', 1, 0);

        $this->assertSame('forbidden', syncCourseRepoAction($this->db, $user, 'COURSE001', 'private')['status']);
        $this->assertSame('forbidden', setCoursePublishTargetAction($this->db, $user, 'COURSE001', 'private')['status']);
        $this->assertSame('forbidden', unpublishCourseRepoAction($this->db, $user, 'COURSE001')['status']);
        $this->assertSame('forbidden', convertCourseFolderAction($this->db, $user, 'COURSE001', 'repo', '')['status']);
    }

    public function testEngineResultTypesBecomeStatuses(): void
    {
        $this->assertSame('success', coursePublishStatus('success'));
        $this->assertSame('unchanged', coursePublishStatus('info'));
        $this->assertSame('incomplete', coursePublishStatus('warning'));
        $this->assertSame('validation_failed', coursePublishStatus('danger'));
    }
}
