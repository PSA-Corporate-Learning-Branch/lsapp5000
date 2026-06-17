<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

require_once __DIR__ . '/../../includes/validation.php';
require_once __DIR__ . '/../../includes/text_sanitizer.php';
require_once __DIR__ . '/../../includes/hosting_platform_service.php';

/**
 * Covers the data-driven hosting_platforms lookup (where a course runs; replaces
 * the former is_moodle flag): seed, the soft FK (courses.hosting_platform), and
 * the service business rules (validation, slug-locking, delete guard).
 */
class HostingPlatformServiceTest extends TestCase
{
    private function insertCourse(string $courseId, ?string $hostingSlug): void
    {
        $stmt = $this->db->prepare(
            "INSERT INTO courses (course_id, course_name, hosting_platform) VALUES (?, ?, ?)"
        );
        $stmt->execute([$courseId, "Course {$courseId}", $hostingSlug]);
    }

    public function testSeededPlatformsPresent(): void
    {
        $slugs = array_column(listHostingPlatforms($this->db), 'slug');
        $this->assertSame(['moodle', 'website', 'github-pages'], $slugs);

        $moodle = getHostingPlatformBySlug($this->db, 'moodle');
        $this->assertSame('Moodle', $moodle['name']);
    }

    public function testValidSlugsReturnsActiveOnly(): void
    {
        $this->db->exec("UPDATE hosting_platforms SET is_active = 0 WHERE slug = 'website'");
        $slugs = validHostingPlatformSlugs($this->db, true);
        $this->assertContains('moodle', $slugs);
        $this->assertNotContains('website', $slugs);
        $this->assertTrue(hostingPlatformSlugIsValid($this->db, 'moodle'));
        $this->assertFalse(hostingPlatformSlugIsValid($this->db, 'website'));
        $this->assertTrue(hostingPlatformSlugIsValid($this->db, 'website', false));
    }

    public function testValidateRejectsMissingName(): void
    {
        $errors = validateHostingPlatformForm($this->db, ['name' => '', 'slug' => ''], null);
        $this->assertNotEmpty($errors);
    }

    public function testValidateRejectsDuplicateSlug(): void
    {
        $errors = validateHostingPlatformForm($this->db, ['name' => 'Moodle copy', 'slug' => 'moodle'], null);
        $this->assertStringContainsString('already exists', implode(' ', $errors));
    }

    public function testValidateLocksSlugWhenReferenced(): void
    {
        $moodleId = (int)$this->db->query("SELECT id FROM hosting_platforms WHERE slug = 'moodle'")->fetchColumn();
        $this->insertCourse('C1', 'moodle');
        $errors = validateHostingPlatformForm($this->db, ['name' => 'Moodle renamed', 'slug' => 'moodle-v2'], $moodleId);
        $this->assertStringContainsString('locked', implode(' ', $errors));
    }

    public function testSaveCreatesAndUpdates(): void
    {
        $result = saveHostingPlatform($this->db, ['name' => 'SharePoint', 'slug' => '', 'description' => 'Intranet'], null);
        $this->assertSame('success', $result['type']);
        $row = getHostingPlatformBySlug($this->db, 'sharepoint');
        $this->assertSame('SharePoint', $row['name']);

        $update = saveHostingPlatform($this->db, ['name' => 'SharePoint Online', 'slug' => 'sharepoint'], (int)$result['id']);
        $this->assertSame('success', $update['type']);
        $this->assertSame('SharePoint Online', getHostingPlatform($this->db, (int)$result['id'])['name']);
    }

    public function testSavePreservesLockedSlugOnUpdate(): void
    {
        $moodleId = (int)$this->db->query("SELECT id FROM hosting_platforms WHERE slug = 'moodle'")->fetchColumn();
        $this->insertCourse('C2', 'moodle');
        saveHostingPlatform($this->db, ['name' => 'Moodle renamed', 'slug' => 'moodle-x'], $moodleId);
        $this->assertSame('moodle', getHostingPlatform($this->db, $moodleId)['slug']);
    }

    public function testDeleteGuard(): void
    {
        $moodleId = (int)$this->db->query("SELECT id FROM hosting_platforms WHERE slug = 'moodle'")->fetchColumn();
        $this->insertCourse('C3', 'moodle');
        $this->assertSame('danger', deleteHostingPlatform($this->db, $moodleId)['type']);

        $created = saveHostingPlatform($this->db, ['name' => 'Throwaway', 'slug' => 'throwaway'], null);
        $this->assertSame('success', deleteHostingPlatform($this->db, (int)$created['id'])['type']);
        $this->assertNull(getHostingPlatform($this->db, (int)$created['id']));
    }
}
