<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

require_once __DIR__ . '/../../includes/validation.php';
require_once __DIR__ . '/../../includes/text_sanitizer.php';
require_once __DIR__ . '/../../includes/hosting_platform_service.php';

/**
 * Covers the data-driven hosting_platforms lookup (WHERE a course runs; replaces
 * the former is_moodle flag; multi-select via the courses_hosting_platforms
 * junction): seed, the junction helpers, usage counting, and the service
 * business rules.
 */
class HostingPlatformServiceTest extends TestCase
{
    private function insertCourse(string $courseId): void
    {
        $stmt = $this->db->prepare("INSERT INTO courses (course_id, course_name) VALUES (?, ?)");
        $stmt->execute([$courseId, "Course {$courseId}"]);
    }

    private function platformId(string $slug): int
    {
        return (int)$this->db->query("SELECT id FROM hosting_platforms WHERE slug = " . $this->db->quote($slug))->fetchColumn();
    }

    public function testSeededPlatformsPresent(): void
    {
        $slugs = array_column(listHostingPlatforms($this->db), 'slug');
        $this->assertSame(['moodle', 'website', 'github-pages'], $slugs);
        $this->assertSame('Moodle', getHostingPlatformBySlug($this->db, 'moodle')['name']);
    }

    public function testSetAndGetHostingPlatforms(): void
    {
        $this->insertCourse('C1');
        $moodle = $this->platformId('moodle');
        $website = $this->platformId('website');

        setHostingPlatformsForCourse($this->db, 'C1', [$moodle, $website]);

        $ids = getHostingPlatformIdsForCourse($this->db, 'C1');
        sort($ids);
        $expected = [$moodle, $website];
        sort($expected);
        $this->assertSame($expected, $ids);

        $slugs = array_column(getHostingPlatformsForCourse($this->db, 'C1'), 'slug');
        $this->assertContains('moodle', $slugs);
        $this->assertContains('website', $slugs);

        $this->assertSame(1, hostingPlatformUsageCount($this->db, $moodle));
    }

    public function testSetReplacesExistingLinks(): void
    {
        $this->insertCourse('C1');
        $moodle = $this->platformId('moodle');
        $website = $this->platformId('website');

        setHostingPlatformsForCourse($this->db, 'C1', [$moodle, $website]);
        setHostingPlatformsForCourse($this->db, 'C1', [$website]); // replace

        $this->assertSame([$website], getHostingPlatformIdsForCourse($this->db, 'C1'));
        $this->assertSame(0, hostingPlatformUsageCount($this->db, $moodle));
    }

    public function testSetFiltersInvalidIds(): void
    {
        $this->insertCourse('C1');
        $moodle = $this->platformId('moodle');

        setHostingPlatformsForCourse($this->db, 'C1', [$moodle, 999999]); // 999999 unknown
        $this->assertSame([$moodle], getHostingPlatformIdsForCourse($this->db, 'C1'));
    }

    public function testSetEmptyClearsLinks(): void
    {
        $this->insertCourse('C1');
        setHostingPlatformsForCourse($this->db, 'C1', [$this->platformId('moodle')]);
        setHostingPlatformsForCourse($this->db, 'C1', []);
        $this->assertSame([], getHostingPlatformIdsForCourse($this->db, 'C1'));
    }

    public function testValidateRejectsMissingNameAndDuplicateSlug(): void
    {
        $this->assertNotEmpty(validateHostingPlatformForm($this->db, ['name' => '', 'slug' => ''], null));
        $dup = validateHostingPlatformForm($this->db, ['name' => 'Moodle copy', 'slug' => 'moodle'], null);
        $this->assertStringContainsString('already exists', implode(' ', $dup));
    }

    public function testSaveCreatesAndUpdates(): void
    {
        $result = saveHostingPlatform($this->db, ['name' => 'SharePoint', 'slug' => ''], null);
        $this->assertSame('success', $result['type']);
        $this->assertSame('SharePoint', getHostingPlatformBySlug($this->db, 'sharepoint')['name']);

        $update = saveHostingPlatform($this->db, ['name' => 'SharePoint Online', 'slug' => 'sharepoint'], (int)$result['id']);
        $this->assertSame('success', $update['type']);
        $this->assertSame('SharePoint Online', getHostingPlatform($this->db, (int)$result['id'])['name']);
    }

    public function testDeleteGuard(): void
    {
        $this->insertCourse('C1');
        $moodle = $this->platformId('moodle');
        setHostingPlatformsForCourse($this->db, 'C1', [$moodle]);
        $this->assertSame('danger', deleteHostingPlatform($this->db, $moodle)['type']);

        $created = saveHostingPlatform($this->db, ['name' => 'Throwaway', 'slug' => 'throwaway'], null);
        $this->assertSame('success', deleteHostingPlatform($this->db, (int)$created['id'])['type']);
        $this->assertNull(getHostingPlatform($this->db, (int)$created['id']));
    }
}
