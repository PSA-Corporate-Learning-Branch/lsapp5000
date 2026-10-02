<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

require_once __DIR__ . '/../../includes/course/_outcomes.php';

/**
 * Course Learning Outcomes panel: loader and template, without course.php or
 * a session (#509). Request behaviour lives in Integration/CourseOutcomesRequestTest.
 */
class CourseOutcomesSectionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->db->exec("INSERT INTO learning_outcomes (id, name, slug) VALUES (1, 'Zeta outcome', 'zeta'), (2, 'Alpha outcome', 'alpha')");
        $this->db->exec("INSERT INTO courses_learning_outcomes (course_id, learning_outcome_id, display_order) VALUES ('COURSE001', 1, 10)");
    }

    /**
     * @param array<string, mixed> $data
     */
    private function render(array $data, string $message = '', string $type = ''): string
    {
        ob_start();
        courseOutcomesRender($data, [
            'base' => '/lsapp', 'courseId' => 'COURSE001', 'csrfToken' => 'tok-123',
            'message' => $message, 'messageType' => $type,
        ]);
        return (string)ob_get_clean();
    }

    public function testLoaderGivesAdminsThePickerOptions(): void
    {
        $admin = courseOutcomesLoad($this->db, 'COURSE001', new \Actor('TEST002', 2, 2));
        $user = courseOutcomesLoad($this->db, 'COURSE001', new \Actor('TEST001', 1, 0));

        $this->assertSame([['id' => 1, 'name' => 'Zeta outcome']], $admin['outcomes']);
        $this->assertTrue($admin['canManage']);
        $this->assertSame(['Alpha outcome', 'Zeta outcome'], array_column($admin['allOutcomes'], 'name'));

        $this->assertSame($admin['outcomes'], $user['outcomes']);
        $this->assertFalse($user['canManage']);
        $this->assertSame([], $user['allOutcomes']);
    }

    public function testTemplateRendersFromSuppliedDataWithoutADatabase(): void
    {
        $saved = $GLOBALS['db'] ?? null;
        $GLOBALS['db'] = null;
        try {
            $html = $this->render(['outcomes' => [['id' => 1, 'name' => 'Spot <fraud>']], 'allOutcomes' => [], 'canManage' => false]);
        } finally {
            $GLOBALS['db'] = $saved;
        }

        $this->assertHtmlContainsOnce($html, 'id="course-outcomes-section"');
        $this->assertStringContainsString('Spot &lt;fraud&gt;', $html);
        $this->assertStringNotContainsString('remove_outcome', $html);
        $this->assertStringNotContainsString('<outcome-picker', $html);
    }

    public function testNonAdminWithNoOutcomesSeesNothingButTheSwapTarget(): void
    {
        $html = trim($this->render(['outcomes' => [], 'allOutcomes' => [], 'canManage' => false]));

        $this->assertStringStartsWith('<div id="course-outcomes-section"', $html);
        $this->assertStringNotContainsString('Learning Outcomes', $html);
    }

    public function testAdminGetsPickerAndRemoveControls(): void
    {
        $html = $this->render([
            'outcomes' => [['id' => 1, 'name' => 'Zeta outcome']],
            'allOutcomes' => [['id' => 2, 'name' => 'Alpha outcome'], ['id' => 1, 'name' => 'Zeta outcome']],
            'canManage' => true,
        ]);

        $this->assertStringContainsString('hx-target="#course-outcomes-section"', $html);
        $this->assertStringContainsString('name="action" value="remove_outcome"', $html);
        $this->assertStringContainsString('aria-label="Remove outcome: Zeta outcome"', $html);
        $this->assertStringContainsString('<outcome-picker', $html);
        $this->assertStringContainsString('<option value="2">Alpha outcome</option>', $html);
        $this->assertStringContainsString('name="outcome_new" maxlength="500"', $html);
        $this->assertStringContainsString('value="tok-123"', $html);
    }

    public function testTemplateShowsResultMessage(): void
    {
        $html = $this->render(['outcomes' => [], 'allOutcomes' => [], 'canManage' => true], 'That outcome is already on this course.', 'info');

        $this->assertStringContainsString('alert-info', $html);
        $this->assertStringContainsString('That outcome is already on this course.', $html);
    }
}
