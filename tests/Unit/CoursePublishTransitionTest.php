<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;

/**
 * Publish-target transitions made from the course edit form must keep the
 * published folders tidy: switching sides moves the content, switching to
 * "Not published" removes it, and changing the repository URL removes the
 * old slug's content. No orphan copies left behind.
 */
class CoursePublishTransitionTest extends TestCase
{
    private string $publishDir;

    protected function setUp(): void
    {
        parent::setUp();

        // saveCourse() lazily loads course_publish_service.php (-> config.php)
        // when a publish transition needs reconciling; pin the constants it
        // expects before that first load (same pattern as GitHubClientTest).
        if (!defined('APP_ENCRYPTION_KEY')) {
            define('APP_ENCRYPTION_KEY', base64_encode(str_repeat('k', SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
        }
        if (!defined('STORAGE_DIR')) {
            define('STORAGE_DIR', sys_get_temp_dir() . '/lsapp_test_' . getmypid() . '/');
        }

        require_once __DIR__ . '/../../includes/course_edit_service.php';

        $this->publishDir = __DIR__ . '/../tmp/publish-' . bin2hex(random_bytes(6)) . '/';
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->publishDir);
        parent::tearDown();
    }

    private function baseData(array $overrides = []): array
    {
        return array_merge([
            'course_name' => 'Test Course',
            'course_short' => 'TC',
            'status' => 'Active',
            'effective_date' => '',
            'item_code' => '',
            'course_description' => '',
            'course_abstract' => '',
            'topic_id' => '',
            'audience_id' => '',
            'delivery_method_id' => '',
            'keywords' => '',
            'platform' => '',
            'min_enroll' => '',
            'max_enroll' => '',
            'class_days' => '',
            'start_time' => '',
            'end_time' => '',
            'hub_include' => '',
            'registration_link' => '',
            'repository_url' => 'https://github.com/test-org/finance-foundations',
            'repo_publish_target' => '',
            'legacy_content_folder' => '',
            'legacy_content_source' => 'learning',
            'hub_expiration_date' => '',
            'open_access_optin' => 0,
            'course_name_slug' => '',
            'chefs_form_id' => '',
            'learning_hub_partner' => '',
            'elm_course_id' => '',
            'completion_model' => 'undefined',
            'hosting_platforms' => [],
            'course_technologies' => [],
            'hub_persist_message' => '',
        ], $overrides);
    }

    /**
     * Create a course published to $target with deployed content on disk,
     * as if a Sync had already run.
     */
    private function makePublishedCourse(string $target, string $slug = 'finance-foundations'): string
    {
        $courseId = saveCourse($this->db, $this->baseData([
            'repository_url' => "https://github.com/test-org/{$slug}",
            'repo_publish_target' => $target,
        ]), null, 'cli', $this->publishDir);

        $stmt = $this->db->prepare(
            "UPDATE courses SET repo_published_at = '2026-06-01 10:00:00', repo_published_ref = 'abc1234' WHERE course_id = ?"
        );
        $stmt->execute([$courseId]);

        $this->seedContent($target, $slug, "content-of-{$slug}-on-{$target}");

        return $courseId;
    }

    private function seedContent(string $side, string $slug, string $marker): void
    {
        $dir = $this->publishDir . $side . '/' . $slug;
        mkdir($dir, 0755, true);
        file_put_contents($dir . '/index.html', $marker);
    }

    private function fetchPublishState(string $courseId): array
    {
        $stmt = $this->db->prepare(
            "SELECT repository_url, repo_publish_target, repo_published_at, repo_published_ref FROM courses WHERE course_id = ?"
        );
        $stmt->execute([$courseId]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }

    public function testSwitchingSidesMovesPublishedContent(): void
    {
        $id = $this->makePublishedCourse('private');

        saveCourse($this->db, $this->baseData(['repo_publish_target' => 'public']), $id, 'cli', $this->publishDir);

        $this->assertFileExists($this->publishDir . 'public/finance-foundations/index.html');
        $this->assertSame(
            'content-of-finance-foundations-on-private',
            file_get_contents($this->publishDir . 'public/finance-foundations/index.html')
        );
        $this->assertDirectoryDoesNotExist($this->publishDir . 'private/finance-foundations');

        // Content is unchanged, just relocated — the sync state stays truthful.
        $state = $this->fetchPublishState($id);
        $this->assertSame('public', $state['repo_publish_target']);
        $this->assertSame('2026-06-01 10:00:00', $state['repo_published_at']);
        $this->assertSame('abc1234', $state['repo_published_ref']);
    }

    public function testSwitchingSidesReplacesStaleCopyOnDestination(): void
    {
        $id = $this->makePublishedCourse('private');
        // A stale copy left on the public side by some earlier state.
        $this->seedContent('public', 'finance-foundations', 'stale-old-copy');

        saveCourse($this->db, $this->baseData(['repo_publish_target' => 'public']), $id, 'cli', $this->publishDir);

        $this->assertSame(
            'content-of-finance-foundations-on-private',
            file_get_contents($this->publishDir . 'public/finance-foundations/index.html')
        );
        $this->assertDirectoryDoesNotExist($this->publishDir . 'private/finance-foundations');
    }

    public function testUnpublishingViaDropdownRemovesContentAndClearsState(): void
    {
        $id = $this->makePublishedCourse('public');
        // Belt-and-braces: a leftover on the other side is swept too.
        $this->seedContent('private', 'finance-foundations', 'leftover');

        saveCourse($this->db, $this->baseData(['repo_publish_target' => '']), $id, 'cli', $this->publishDir);

        $this->assertDirectoryDoesNotExist($this->publishDir . 'public/finance-foundations');
        $this->assertDirectoryDoesNotExist($this->publishDir . 'private/finance-foundations');

        $state = $this->fetchPublishState($id);
        $this->assertNull($state['repo_publish_target']);
        $this->assertNull($state['repo_published_at']);
        $this->assertNull($state['repo_published_ref']);
    }

    public function testChangingRepoUrlRemovesOldSlugContent(): void
    {
        $id = $this->makePublishedCourse('public');

        saveCourse($this->db, $this->baseData([
            'repository_url' => 'https://github.com/test-org/budgeting-basics',
            'repo_publish_target' => 'public',
        ]), $id, 'cli', $this->publishDir);

        $this->assertDirectoryDoesNotExist($this->publishDir . 'public/finance-foundations');
        $this->assertDirectoryDoesNotExist($this->publishDir . 'private/finance-foundations');

        // Target choice survives, but the old sync state no longer applies —
        // the new repo needs a fresh Sync.
        $state = $this->fetchPublishState($id);
        $this->assertSame('public', $state['repo_publish_target']);
        $this->assertNull($state['repo_published_at']);
        $this->assertNull($state['repo_published_ref']);
    }

    public function testClearingRepoUrlRemovesContentAndUnpublishes(): void
    {
        $id = $this->makePublishedCourse('public');

        saveCourse($this->db, $this->baseData([
            'repository_url' => '',
            'repo_publish_target' => 'public',
        ]), $id, 'cli', $this->publishDir);

        $this->assertDirectoryDoesNotExist($this->publishDir . 'public/finance-foundations');

        $state = $this->fetchPublishState($id);
        $this->assertNull($state['repo_publish_target']);
        $this->assertNull($state['repo_published_at']);
        $this->assertNull($state['repo_published_ref']);
    }

    public function testSaveWithoutPublishChangesLeavesContentAlone(): void
    {
        $id = $this->makePublishedCourse('public');

        saveCourse($this->db, $this->baseData([
            'course_name' => 'Renamed Course',
            'repo_publish_target' => 'public',
        ]), $id, 'cli', $this->publishDir);

        $this->assertSame(
            'content-of-finance-foundations-on-public',
            file_get_contents($this->publishDir . 'public/finance-foundations/index.html')
        );

        $state = $this->fetchPublishState($id);
        $this->assertSame('2026-06-01 10:00:00', $state['repo_published_at']);
        $this->assertSame('abc1234', $state['repo_published_ref']);
    }

    public function testSettingTargetBeforeFirstSyncCreatesNothing(): void
    {
        // Course with a repo URL but never synced, no folders anywhere.
        $id = saveCourse($this->db, $this->baseData(), null, 'cli', $this->publishDir);

        saveCourse($this->db, $this->baseData(['repo_publish_target' => 'public']), $id, 'cli', $this->publishDir);

        $this->assertDirectoryDoesNotExist($this->publishDir . 'public/finance-foundations');
        $this->assertDirectoryDoesNotExist($this->publishDir . 'private/finance-foundations');

        $state = $this->fetchPublishState($id);
        $this->assertSame('public', $state['repo_publish_target']);
        $this->assertNull($state['repo_published_at']);
    }

    public function testMoveRefusesUnsafeSlug(): void
    {
        require_once __DIR__ . '/../../includes/course_publish_service.php';

        $this->seedContent('private', 'safe-slug', 'safe');

        $this->assertFalse(moveCoursePublishDir($this->publishDir, 'private', 'public', '..'));
        $this->assertFalse(moveCoursePublishDir($this->publishDir, 'private', 'private', 'safe-slug'));
        $this->assertFalse(moveCoursePublishDir($this->publishDir, 'private', 'nonsense', 'safe-slug'));

        // The guarded calls above must not have touched the real folder.
        $this->assertFileExists($this->publishDir . 'private/safe-slug/index.html');
        $this->assertTrue(moveCoursePublishDir($this->publishDir, 'private', 'public', 'safe-slug'));
        $this->assertFileExists($this->publishDir . 'public/safe-slug/index.html');
    }

    /** The inline "Course site" switch on course.php reconciles like the editor does. */
    public function testSetCoursePublishTargetMovesContentOnSideSwitch(): void
    {
        require_once __DIR__ . '/../../includes/course_publish_service.php';
        $id = $this->makePublishedCourse('private');

        $result = setCoursePublishTarget($this->db, $id, 'public', $this->publishDir);

        $this->assertSame('success', $result['type']);
        $this->assertSame('public', $this->fetchPublishState($id)['repo_publish_target']);
        $this->assertFileExists($this->publishDir . 'public/finance-foundations/index.html');
        $this->assertDirectoryDoesNotExist($this->publishDir . 'private/finance-foundations');
    }

    public function testSetCoursePublishTargetNotPublishedRemovesContent(): void
    {
        require_once __DIR__ . '/../../includes/course_publish_service.php';
        $id = $this->makePublishedCourse('public');

        $result = setCoursePublishTarget($this->db, $id, '', $this->publishDir);

        $this->assertSame('success', $result['type']);
        $this->assertNull($this->fetchPublishState($id)['repo_publish_target']);
        $this->assertDirectoryDoesNotExist($this->publishDir . 'public/finance-foundations');
    }

    public function testSetCoursePublishTargetGuardsUnchangedAndNoRepo(): void
    {
        require_once __DIR__ . '/../../includes/course_publish_service.php';
        $id = $this->makePublishedCourse('private');

        $this->assertSame('info', setCoursePublishTarget($this->db, $id, 'private', $this->publishDir)['type']);

        $noRepoId = saveCourse($this->db, $this->baseData(['repository_url' => '', 'repo_publish_target' => '']), null, 'cli', $this->publishDir);
        $this->assertSame('danger', setCoursePublishTarget($this->db, $noRepoId, 'private', $this->publishDir)['type']);
    }
}
