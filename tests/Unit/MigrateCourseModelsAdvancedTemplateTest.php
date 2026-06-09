<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

/**
 * Covers tools/migrate_course_models_advanced_template.php — repointing the
 * `advanced` model from the shared `simple` template to its own `advanced` one,
 * idempotently and without clobbering an admin-customised value.
 */
class MigrateCourseModelsAdvancedTemplateTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../tools/migrate_course_models_advanced_template.php';
    }

    public function testRepointsLegacySimpleTemplateToAdvanced(): void
    {
        // Simulate a pre-Phase-C database where advanced reused the simple template.
        $this->db->exec("UPDATE course_models SET repo_template = 'simple' WHERE slug = 'advanced'");

        $report = runAdvancedTemplateMigration($this->db);

        $this->assertSame(
            'advanced',
            $this->db->query("SELECT repo_template FROM course_models WHERE slug = 'advanced'")->fetchColumn()
        );
        $this->assertStringContainsString('Repointed', implode("\n", $report));
    }

    public function testIsIdempotentOnAlreadyMigratedDatabase(): void
    {
        // The fresh schema already seeds 'advanced'; running the migration is a no-op.
        $report = runAdvancedTemplateMigration($this->db);

        $this->assertSame(
            'advanced',
            $this->db->query("SELECT repo_template FROM course_models WHERE slug = 'advanced'")->fetchColumn()
        );
        $this->assertStringContainsString('already points', implode("\n", $report));
    }

    public function testLeavesCustomisedTemplateUntouched(): void
    {
        $this->db->exec("UPDATE course_models SET repo_template = 'bespoke' WHERE slug = 'advanced'");

        $report = runAdvancedTemplateMigration($this->db);

        $this->assertSame(
            'bespoke',
            $this->db->query("SELECT repo_template FROM course_models WHERE slug = 'advanced'")->fetchColumn()
        );
        $this->assertStringContainsString('customised', implode("\n", $report));
    }

    public function testNoOpWhenAdvancedModelAbsent(): void
    {
        $this->db->exec("DELETE FROM course_models WHERE slug = 'advanced'");

        $report = runAdvancedTemplateMigration($this->db);

        $this->assertStringContainsString('nothing to do', implode("\n", $report));
    }
}
