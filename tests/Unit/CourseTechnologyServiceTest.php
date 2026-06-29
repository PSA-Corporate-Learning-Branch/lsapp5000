<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

require_once __DIR__ . '/../../includes/validation.php';
require_once __DIR__ . '/../../includes/text_sanitizer.php';
require_once __DIR__ . '/../../includes/course_technology_service.php';

/**
 * Covers the data-driven course_technologies lookup (what a course is built with;
 * multi-select via the courses_course_technologies junction): seed, the junction
 * helpers, usage counting, and the service business rules.
 */
class CourseTechnologyServiceTest extends TestCase
{
    private function insertCourse(string $courseId): void
    {
        $stmt = $this->db->prepare("INSERT INTO courses (course_id, course_name) VALUES (?, ?)");
        $stmt->execute([$courseId, "Course {$courseId}"]);
    }

    private function techId(string $slug): int
    {
        return (int)$this->db->query("SELECT id FROM course_technologies WHERE slug = " . $this->db->quote($slug))->fetchColumn();
    }

    public function testSeededTechnologiesPresent(): void
    {
        $slugs = array_column(listCourseTechnologies($this->db), 'slug');
        $this->assertSame(['h5p', 'storyline', 'rise', 'scorm', 'custom-js'], $slugs);
        $this->assertSame('H5P', getCourseTechnologyBySlug($this->db, 'h5p')['name']);
    }

    public function testSetAndGetCourseTechnologies(): void
    {
        $this->insertCourse('C1');
        $h5p = $this->techId('h5p');
        $scorm = $this->techId('scorm');

        setCourseTechnologiesForCourse($this->db, 'C1', [$h5p, $scorm]);

        $ids = getCourseTechnologyIdsForCourse($this->db, 'C1');
        sort($ids);
        $expected = [$h5p, $scorm];
        sort($expected);
        $this->assertSame($expected, $ids);

        $slugs = array_column(getCourseTechnologiesForCourse($this->db, 'C1'), 'slug');
        $this->assertContains('h5p', $slugs);
        $this->assertContains('scorm', $slugs);

        $this->assertSame(1, courseTechnologyUsageCount($this->db, $h5p));
    }

    public function testSetReplacesExistingLinks(): void
    {
        $this->insertCourse('C1');
        $h5p = $this->techId('h5p');
        $scorm = $this->techId('scorm');

        setCourseTechnologiesForCourse($this->db, 'C1', [$h5p, $scorm]);
        setCourseTechnologiesForCourse($this->db, 'C1', [$scorm]); // replace

        $this->assertSame([$scorm], getCourseTechnologyIdsForCourse($this->db, 'C1'));
        $this->assertSame(0, courseTechnologyUsageCount($this->db, $h5p));
    }

    public function testSetFiltersInvalidIds(): void
    {
        $this->insertCourse('C1');
        $h5p = $this->techId('h5p');

        setCourseTechnologiesForCourse($this->db, 'C1', [$h5p, 999999]); // 999999 unknown
        $this->assertSame([$h5p], getCourseTechnologyIdsForCourse($this->db, 'C1'));
    }

    public function testSetEmptyClearsLinks(): void
    {
        $this->insertCourse('C1');
        setCourseTechnologiesForCourse($this->db, 'C1', [$this->techId('h5p')]);
        setCourseTechnologiesForCourse($this->db, 'C1', []);
        $this->assertSame([], getCourseTechnologyIdsForCourse($this->db, 'C1'));
    }

    public function testValidateRejectsMissingNameAndDuplicateSlug(): void
    {
        $this->assertNotEmpty(validateCourseTechnologyForm($this->db, ['name' => '', 'slug' => ''], null));
        $dup = validateCourseTechnologyForm($this->db, ['name' => 'H5P copy', 'slug' => 'h5p'], null);
        $this->assertStringContainsString('already exists', implode(' ', $dup));
    }

    public function testSaveCreatesAndUpdates(): void
    {
        $result = saveCourseTechnology($this->db, ['name' => 'Genially', 'slug' => ''], null);
        $this->assertSame('success', $result['type']);
        $this->assertSame('Genially', getCourseTechnologyBySlug($this->db, 'genially')['name']);

        $update = saveCourseTechnology($this->db, ['name' => 'Genially (interactive)', 'slug' => 'genially'], (int)$result['id']);
        $this->assertSame('success', $update['type']);
        $this->assertSame('Genially (interactive)', getCourseTechnology($this->db, (int)$result['id'])['name']);
    }

    public function testDeleteGuard(): void
    {
        $this->insertCourse('C1');
        $h5p = $this->techId('h5p');
        setCourseTechnologiesForCourse($this->db, 'C1', [$h5p]);
        $this->assertSame('danger', deleteCourseTechnology($this->db, $h5p)['type']);

        $created = saveCourseTechnology($this->db, ['name' => 'Throwaway', 'slug' => 'throwaway'], null);
        $this->assertSame('success', deleteCourseTechnology($this->db, (int)$created['id'])['type']);
        $this->assertNull(getCourseTechnology($this->db, (int)$created['id']));
    }
}
