<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

class CatalogManagerOutcomesGapTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        // TEST002 is admin (role_level 2).
    }

    private function render(array $get): string
    {
        return $this->renderPage('catalog-manager.php', $get, [], ['REMOTE_USER' => 'IDIR\\TEST002']);
    }

    public function testCoverageListsLearningOutcomesDimension(): void
    {
        $html = $this->render(['section' => 'catalog', 'gap' => 'taxonomy']);
        $this->assertStringContainsString('Learning outcomes', $html);
        $this->assertStringContainsString('tax=outcomes', $html);
    }

    public function testOutcomesDrillDownLinksToCoursePage(): void
    {
        // COURSE001/002 are Active with no outcomes; COURSE003 is Draft (excluded).
        $html = $this->render(['section' => 'catalog', 'gap' => 'taxonomy', 'tax' => 'outcomes']);
        $this->assertStringContainsString('Courses missing <strong>Learning outcomes</strong>', $html);
        $this->assertStringContainsString('course.php?id=COURSE001', $html);
        $this->assertStringNotContainsString('course_edit.php?id=COURSE001', $html);
        $this->assertStringNotContainsString('Test Course 3', $html);
    }

    public function testAttachedOutcomeClearsCourseFromDrillDown(): void
    {
        $this->db->exec("INSERT INTO learning_outcomes (id, name, slug) VALUES (1, 'Be privacy aware', 'be-privacy-aware')");
        $this->db->exec("INSERT INTO courses_learning_outcomes (course_id, learning_outcome_id, display_order) VALUES ('COURSE001', 1, 10)");

        $html = $this->render(['section' => 'catalog', 'gap' => 'taxonomy', 'tax' => 'outcomes']);
        $this->assertStringNotContainsString('course.php?id=COURSE001', $html);
        $this->assertStringContainsString('course.php?id=COURSE002', $html);
    }

    public function testOtherDimensionsStillLinkToEditPage(): void
    {
        // COURSE003 is Draft; only actives show. COURSE001/002 have topics in the
        // fixture, so use the platform dimension, which both are missing.
        $html = $this->render(['section' => 'catalog', 'gap' => 'taxonomy', 'tax' => 'platform']);
        $this->assertStringContainsString('course_edit.php?id=COURSE001', $html);
    }
}
