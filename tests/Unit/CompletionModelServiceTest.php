<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

require_once __DIR__ . '/../../includes/validation.php';
require_once __DIR__ . '/../../includes/text_sanitizer.php';
require_once __DIR__ . '/../../includes/completion_model_service.php';

/**
 * Covers the data-driven completion_models lookup (formerly course_models): seed,
 * the soft FK (courses.completion_model accepts any slug), and the service
 * business rules (validation, slug-locking-once-referenced, delete guard).
 */
class CompletionModelServiceTest extends TestCase
{
    private function insertCourse(string $courseId, string $modelSlug): void
    {
        $stmt = $this->db->prepare(
            "INSERT INTO courses (course_id, course_name, completion_model) VALUES (?, ?, ?)"
        );
        $stmt->execute([$courseId, "Course {$courseId}", $modelSlug]);
    }

    public function testSeededModelsPresent(): void
    {
        $models = listCompletionModels($this->db);
        $slugs = array_column($models, 'slug');
        $this->assertSame(['undefined', 'simple', 'advanced', 'cohort', 'resource'], $slugs);

        $undefined = getCompletionModelBySlug($this->db, 'undefined');
        $this->assertSame('Undefined', $undefined['name']);

        $resource = getCompletionModelBySlug($this->db, 'resource');
        $this->assertSame(1, (int)$resource['is_public']);
        $this->assertSame('public', $resource['default_publish_target']);
        $this->assertSame('resource', $resource['repo_template']);

        $cohort = getCompletionModelBySlug($this->db, 'cohort');
        $this->assertSame(1, (int)$cohort['enables_cohorts']);
        $this->assertSame('attendance', $cohort['default_completion_mode']);
    }

    public function testCompletionModelColumnAcceptsAnySlug(): void
    {
        $this->insertCourse('C-RES', 'resource');
        $this->insertCourse('C-NEW', 'brand-new-model');

        $rows = $this->db->query("SELECT completion_model FROM courses ORDER BY course_id")->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertContains('resource', $rows);
        $this->assertContains('brand-new-model', $rows);
    }

    public function testValidCompletionModelSlugsReturnsActiveOnly(): void
    {
        $this->db->exec("UPDATE completion_models SET is_active = 0 WHERE slug = 'advanced'");
        $slugs = validCompletionModelSlugs($this->db, true);
        $this->assertContains('simple', $slugs);
        $this->assertNotContains('advanced', $slugs);

        $this->assertTrue(completionModelSlugIsValid($this->db, 'cohort'));
        $this->assertFalse(completionModelSlugIsValid($this->db, 'advanced')); // inactive
        $this->assertTrue(completionModelSlugIsValid($this->db, 'advanced', false)); // includes inactive
    }

    public function testValidateRejectsMissingName(): void
    {
        $errors = validateCompletionModelForm($this->db, ['name' => '', 'slug' => ''], null);
        $this->assertNotEmpty($errors);
    }

    public function testValidateRejectsDuplicateSlug(): void
    {
        $errors = validateCompletionModelForm($this->db, ['name' => 'Cohort copy', 'slug' => 'cohort'], null);
        $this->assertNotEmpty($errors);
        $this->assertStringContainsString('already exists', implode(' ', $errors));
    }

    public function testValidateAllowsUpdatingSameRowSlug(): void
    {
        $cohortId = (int)$this->db->query("SELECT id FROM completion_models WHERE slug = 'cohort'")->fetchColumn();
        $errors = validateCompletionModelForm($this->db, ['name' => 'Cohort / Facilitated', 'slug' => 'cohort'], $cohortId);
        $this->assertSame([], $errors);
    }

    public function testValidateLocksSlugWhenReferenced(): void
    {
        $simpleId = (int)$this->db->query("SELECT id FROM completion_models WHERE slug = 'simple'")->fetchColumn();
        $this->insertCourse('C1', 'simple');

        $errors = validateCompletionModelForm($this->db, ['name' => 'Simple renamed', 'slug' => 'simple-v2'], $simpleId);
        $this->assertNotEmpty($errors);
        $this->assertStringContainsString('locked', implode(' ', $errors));
    }

    public function testSaveCreatesModel(): void
    {
        $result = saveCompletionModel($this->db, [
            'name' => 'Microlearning',
            'slug' => '',
            'description' => 'Bite-sized',
            'is_active' => 1,
            'enables_completion_tracking' => 1,
            'default_publish_target' => 'private',
            'repo_template' => 'simple',
        ], null);

        $this->assertSame('success', $result['type']);
        $row = getCompletionModelBySlug($this->db, 'microlearning'); // derived from name
        $this->assertNotNull($row);
        $this->assertSame('Microlearning', $row['name']);
        $this->assertSame('private', $row['default_publish_target']);
    }

    public function testSaveUpdatesModel(): void
    {
        $advancedId = (int)$this->db->query("SELECT id FROM completion_models WHERE slug = 'advanced'")->fetchColumn();
        $result = saveCompletionModel($this->db, [
            'name' => 'Advanced (updated)',
            'slug' => 'advanced',
            'enables_cohorts' => 1,
        ], $advancedId);

        $this->assertSame('success', $result['type']);
        $row = getCompletionModel($this->db, $advancedId);
        $this->assertSame('Advanced (updated)', $row['name']);
        $this->assertSame(1, (int)$row['enables_cohorts']);
        $this->assertNotEmpty($row['updated_at']);
    }

    public function testSavePreservesLockedSlugOnUpdate(): void
    {
        $cohortId = (int)$this->db->query("SELECT id FROM completion_models WHERE slug = 'cohort'")->fetchColumn();
        $this->insertCourse('C2', 'cohort');

        saveCompletionModel($this->db, ['name' => 'Cohort renamed', 'slug' => 'cohort-x'], $cohortId);
        $row = getCompletionModel($this->db, $cohortId);
        $this->assertSame('cohort', $row['slug']); // unchanged
        $this->assertSame('Cohort renamed', $row['name']); // other fields still update
    }

    public function testDeleteBlockedWhenReferenced(): void
    {
        $simpleId = (int)$this->db->query("SELECT id FROM completion_models WHERE slug = 'simple'")->fetchColumn();
        $this->insertCourse('C3', 'simple');

        $result = deleteCompletionModel($this->db, $simpleId);
        $this->assertSame('danger', $result['type']);
        $this->assertNotNull(getCompletionModel($this->db, $simpleId)); // still there
    }

    public function testDeleteSucceedsWhenUnreferenced(): void
    {
        $created = saveCompletionModel($this->db, ['name' => 'Throwaway', 'slug' => 'throwaway'], null);
        $result = deleteCompletionModel($this->db, (int)$created['id']);
        $this->assertSame('success', $result['type']);
        $this->assertNull(getCompletionModel($this->db, (int)$created['id']));
    }
}
