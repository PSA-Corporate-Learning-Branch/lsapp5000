<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

/**
 * Course publishing actions through course.php (#509): admin-only, and
 * refusals or engine errors now explain themselves.
 */
class CoursePublishingRequestTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    /**
     * @param array<string, string> $post
     * @return array<string, mixed>
     */
    private function post(array $post, string $user): array
    {
        return $this->requestPage('course.php', ['id' => 'COURSE001'], $post + ['csrf_token' => 'valid-csrf'], ['REMOTE_USER' => 'IDIR\\' . $user], ['csrf_token' => 'valid-csrf']);
    }

    public function testNonAdminPublishActionsAreRefusedOutLoud(): void
    {
        foreach (['set_publish_target', 'sync_repo', 'unpublish_repo', 'convert_to_repo'] as $action) {
            $response = $this->post(['action' => $action, 'publish_target' => 'private', 'repo_name' => 'x'], 'TEST001');
            $this->assertRedirectsTo($response, '/course.php?id=COURSE001');
            $this->assertFlashMessage($response, 'Only admins', 'danger');
        }
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM course_repo_conversion_jobs')->fetchColumn());
    }

    public function testAdminSeesTheEnginesReason(): void
    {
        // COURSE001 has no repository URL.
        $response = $this->post(['action' => 'set_publish_target', 'publish_target' => 'private'], 'TEST002');

        $this->assertFlashMessage($response, 'no repository URL', 'danger');
    }

    public function testAdminSeesPublishingGroupNonAdminDoesNot(): void
    {
        $admin = $this->renderPage('course.php', ['id' => 'COURSE001'], [], ['REMOTE_USER' => 'IDIR\\TEST002']);
        $user = $this->renderPage('course.php', ['id' => 'COURSE001'], [], ['REMOTE_USER' => 'IDIR\\TEST001']);

        $this->assertStringContainsString('data-pf-anchor="course-learninghub"', $admin);
        $this->assertStringNotContainsString('data-pf-anchor="course-publishing"', $user, 'nothing to publish and not an admin');
    }
}
