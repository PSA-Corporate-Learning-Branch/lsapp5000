<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

require_once __DIR__ . '/../../includes/course/_feedback.php';

/**
 * Course page Feedback views (#509): the Survey report (filters, response
 * compilation, charts) and the Reviews table.
 */
class CourseFeedbackTest extends TestCase
{
    /** @return array<string, array<string, mixed>> */
    private function questions(): array
    {
        return [
            'rating' => ['label' => 'Rating', 'inputType' => 'radio', 'values' => ['1' => 'Poor', '2' => 'Good']],
            'comment' => ['label' => 'Comments', 'inputType' => 'text'],
            'classCode' => ['label' => 'Class', 'inputType' => 'radio', 'values' => []],
        ];
    }

    public function testViewNormalizesFilters(): void
    {
        $this->assertSame(['class' => 'ITEM-1', 'start' => '2026-01-01', 'end' => ''], courseSurveyView(['sv_class' => ' ITEM-1 ', 'sv_start' => '2026-01-01']));
        $this->assertSame(['class' => '', 'start' => '', 'end' => ''], courseSurveyView(['sv_class' => ['x']]));
    }

    public function testCompileCountsChoicesAndCollectsText(): void
    {
        $compiled = compileSurveyResponses([
            ['response_json' => json_encode(['rating' => '2', 'comment' => 'Great'])],
            ['response_json' => json_encode(['rating' => '2', 'comment' => ''])],
            ['response_json' => json_encode(['rating' => '1'])],
            ['response_json' => 'not json'],
        ], $this->questions());

        $this->assertSame(['total' => 3, 'values' => ['2' => 2, '1' => 1]], $compiled['rating']);
        $this->assertSame(['total' => 1, 'values' => ['Great']], $compiled['comment']);
    }

    public function testLoadFiltersResponsesByClassAndDate(): void
    {
        $sv = new \PDO('sqlite::memory:');
        $sv->exec("CREATE TABLE surveys (id INTEGER PRIMARY KEY, name TEXT, questions_json TEXT)");
        $sv->exec("CREATE TABLE responses (id INTEGER PRIMARY KEY, survey_id INTEGER, response_json TEXT, class_code TEXT, submitted_at TEXT)");
        $sv->prepare("INSERT INTO surveys (id, name, questions_json) VALUES (7, 'Eval', ?)")->execute([json_encode($this->questions())]);
        $insert = $sv->prepare("INSERT INTO responses (survey_id, response_json, class_code, submitted_at) VALUES (7, ?, ?, ?)");
        $insert->execute([json_encode(['rating' => '2']), 'A', '2026-01-10 10:00:00']);
        $insert->execute([json_encode(['rating' => '1']), 'B', '2026-03-10 10:00:00']);
        $insert->execute([json_encode(['rating' => '1']), '', '2026-03-31 18:00:00']);

        $all = courseSurveyLoad($sv, 7, courseSurveyView([]));
        $this->assertSame('Eval', $all['name']);
        $this->assertSame(3, $all['responseCount']);
        $this->assertSame(['A', 'B'], $all['classCodes']);

        $this->assertSame(1, courseSurveyLoad($sv, 7, courseSurveyView(['sv_class' => 'B']))['responseCount']);
        $this->assertSame(2, courseSurveyLoad($sv, 7, courseSurveyView(['sv_start' => '2026-03-01', 'sv_end' => '2026-03-31']))['responseCount'], 'end date is inclusive');
        $this->assertNull(courseSurveyLoad($sv, 99, courseSurveyView([])));
    }

    /** @param array<string, mixed> $overrides */
    private function renderSurvey(array $overrides = [], bool $canManage = false): string
    {
        $data = $overrides + [
            'surveyId' => 7,
            'name' => 'Eval <1>',
            'questions' => $this->questions(),
            'responseCount' => 3,
            'compiled' => ['rating' => ['total' => 3, 'values' => ['2' => 2, '1' => 1]], 'comment' => ['total' => 1, 'values' => ['<b>hi</b>']]],
            'classCodes' => ['A'],
            'view' => ['class' => '', 'start' => '', 'end' => ''],
        ];
        ob_start();
        courseSurveyRender($data, ['base' => '/lsapp', 'courseId' => 'C1', 'csrfToken' => 'tok-1', 'canManage' => $canManage]);
        return (string)ob_get_clean();
    }

    public function testSurveyReportRendersChartsTextAndFilters(): void
    {
        $html = $this->renderSurvey();

        $this->assertStringContainsString('Eval &lt;1&gt;', $html);
        $this->assertStringContainsString('3 responses', $html);
        $this->assertStringContainsString('id="sv-chart-rating"', $html);
        $this->assertStringContainsString('&lt;b&gt;hi&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('sv-chart-classCode', $html, 'course/class code questions are skipped');
        $this->assertStringContainsString('<span class="text-body-secondary">2 (67%)</span>', $html);
        $this->assertStringContainsString('new Chart(document.getElementById("sv-chart-rating")', $html);
        $this->assertStringContainsString('name="sv_class" value="A"', $html);
        $this->assertStringContainsString('action="/lsapp/surveys/export-csv.php"', $html);
        $this->assertStringContainsString('value="tok-1"', $html);
        $this->assertStringNotContainsString('Manage Survey', $html);
        $this->assertStringContainsString('Manage Survey', $this->renderSurvey([], true));
    }

    public function testEmptySurveyHasNoChartsOrExport(): void
    {
        $html = $this->renderSurvey(['responseCount' => 0, 'compiled' => [], 'view' => ['class' => 'A', 'start' => '', 'end' => '']]);

        $this->assertStringContainsString('No responses found for the selected filters.', $html);
        $this->assertStringNotContainsString('new Chart', $html);
        $this->assertStringNotContainsString('export-csv.php', $html);
        $this->assertStringContainsString('surveys/sync.php', $html, 'sync is always offered');
    }

    public function testReviewsTable(): void
    {
        ob_start();
        courseReviewsRender([
            ['review_id' => 5, 'status' => 'Completed', 'resource_name' => 'Deck <A>', 'resource_type' => 'Slides', 'created_by' => 'TEST001', 'created_at' => '2026-02-03 10:00:00', 'principle_overall_percent' => 82, 'recommended_updates' => 'Critical Updates'],
        ], ['base' => '/lsapp', 'courseId' => 'C1', 'reviewBase' => '/lsapp/resource-review']);
        $html = (string)ob_get_clean();

        $this->assertStringContainsString('Deck &lt;A&gt;', $html);
        $this->assertStringContainsString('>82%<', $html);
        $this->assertStringContainsString('>Critical<', $html);
        $this->assertStringContainsString('Feb 3, 2026', $html);

        ob_start();
        courseReviewsRender([], ['base' => '/lsapp', 'courseId' => 'C1', 'reviewBase' => '/lsapp/resource-review']);
        $this->assertStringContainsString('No resource reviews yet for this course.', (string)ob_get_clean());
    }
}
