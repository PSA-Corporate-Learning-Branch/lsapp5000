<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../tools/import_course_objectives.php';

class ImportCourseObjectivesTest extends TestCase
{
    private string $csvPath = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->db->exec("UPDATE courses SET item_code = 'CODE-1' WHERE course_id = 'COURSE001'");
        $this->db->exec("UPDATE courses SET item_code = 'CODE-2' WHERE course_id = 'COURSE002'");
        $this->db->exec("UPDATE courses SET item_code = 'CODE-3' WHERE course_id = 'COURSE003'");
        $this->db->exec("INSERT INTO courses (course_id, course_name, status, item_code) VALUES ('COURSE004', 'Space Code Course', 'Active', 'CODE-4')");
    }

    protected function tearDown(): void
    {
        if ($this->csvPath !== '' && file_exists($this->csvPath)) {
            unlink($this->csvPath);
        }
        parent::tearDown();
    }

    /** Write a CSV (with BOM, like the real export) and return parsed rows. */
    private function writeCsv(string $content): string
    {
        $this->csvPath = __DIR__ . '/../tmp/objectives-' . bin2hex(random_bytes(6)) . '.csv';
        file_put_contents($this->csvPath, "\u{FEFF}" . $content);
        return $this->csvPath;
    }

    private function sampleCsv(): string
    {
        $lines = [
            'Course Name,Course Code,Course description,Learning Outcomes,Assessment of Objectives,Course Outcome Evaluation,Corporate Course Owner,Course Topic,Course Group,Tag,Last Reviewed',
            'Test One,CODE-1,desc,"Outcome A,""Outcome B, with comma"",Outcome C",SCORM quiz confirming completion,,,,,,',
            'Pair Row,"CODE-2, CODE-3",desc,Outcome A,Self-directed knowledge check(s),,,,,,',
            'Space Code,CODE 4,desc,Outcome D,"Self-directed knowledge check(s),SCORM quiz confirming completion",,,,,,',
            'No Match,NOPE-9,desc,Outcome E,No assessment of learning objectives,,,,,,',
            'No Code,,desc,Outcome F,,,,,,,',
        ];
        return implode("\n", $lines) . "\n";
    }

    private function outcomeNames(string $courseId): array
    {
        $stmt = $this->db->prepare(
            'SELECT lo.name FROM courses_learning_outcomes clo
             JOIN learning_outcomes lo ON lo.id = clo.learning_outcome_id
             WHERE clo.course_id = ? ORDER BY clo.display_order'
        );
        $stmt->execute([$courseId]);
        return array_column($stmt->fetchAll(), 'name');
    }

    // ── parsing ─────────────────────────────────────────────────────────────

    public function testSplitOutcomeListHandlesInnerQuoting(): void
    {
        $cell = 'Outcome A,"Outcome B, with comma",Outcome C';
        $this->assertSame(
            ['Outcome A', 'Outcome B, with comma', 'Outcome C'],
            importObjectivesSplitList($cell)
        );
    }

    public function testNormalizeCodeConvertsSpacesToDashes(): void
    {
        $this->assertSame('ITEM-814', importObjectivesNormalizeCode('ITEM 814'));
        $this->assertSame('ITEM-956', importObjectivesNormalizeCode(' ITEM-956 '));
    }

    public function testParseCsvStripsBomAndSplitsMultiCodes(): void
    {
        $rows = importObjectivesParseCsv($this->writeCsv($this->sampleCsv()));
        $this->assertCount(5, $rows);
        $this->assertSame('Test One', $rows[0]['course_name']);
        $this->assertSame(['CODE-1'], $rows[0]['codes']);
        $this->assertSame(['CODE-2', 'CODE-3'], $rows[1]['codes']);
        $this->assertSame(['Outcome A', 'Outcome B, with comma', 'Outcome C'], $rows[0]['outcomes']);
    }

    // ── import behaviour ────────────────────────────────────────────────────

    public function testImportAttachesOutcomesInCsvOrder(): void
    {
        runCourseObjectivesImport($this->db, importObjectivesParseCsv($this->writeCsv($this->sampleCsv())), true);
        $this->assertSame(['Outcome A', 'Outcome B, with comma', 'Outcome C'], $this->outcomeNames('COURSE001'));
    }

    public function testMultiCodeRowAppliesToBothCourses(): void
    {
        runCourseObjectivesImport($this->db, importObjectivesParseCsv($this->writeCsv($this->sampleCsv())), true);
        $this->assertSame(['Outcome A'], $this->outcomeNames('COURSE002'));
        $this->assertSame(['Outcome A'], $this->outcomeNames('COURSE003'));
        // Shared taxonomy: one row serves all three attachments.
        $count = (int)$this->db->query("SELECT COUNT(*) FROM learning_outcomes WHERE name = 'Outcome A'")->fetchColumn();
        $this->assertSame(1, $count);
    }

    public function testSpaceCodeNormalizesForMatching(): void
    {
        runCourseObjectivesImport($this->db, importObjectivesParseCsv($this->writeCsv($this->sampleCsv())), true);
        $this->assertSame(['Outcome D'], $this->outcomeNames('COURSE004'));
    }

    public function testUnmatchedAndCodelessRowsCreateNothing(): void
    {
        $result = runCourseObjectivesImport($this->db, importObjectivesParseCsv($this->writeCsv($this->sampleCsv())), true);
        foreach (['Outcome E', 'Outcome F'] as $orphan) {
            $stmt = $this->db->prepare('SELECT COUNT(*) FROM learning_outcomes WHERE name = ?');
            $stmt->execute([$orphan]);
            $this->assertSame(0, (int)$stmt->fetchColumn(), "{$orphan} must not be created for an unmatched row");
        }
        $this->assertSame(2, $result['stats']['rows_skipped']);
    }

    public function testImportIsIdempotent(): void
    {
        $rows = importObjectivesParseCsv($this->writeCsv($this->sampleCsv()));
        runCourseObjectivesImport($this->db, $rows, true);
        runCourseObjectivesImport($this->db, $rows, true);
        $this->assertSame(['Outcome A', 'Outcome B, with comma', 'Outcome C'], $this->outcomeNames('COURSE001'));
        $junction = (int)$this->db->query('SELECT COUNT(*) FROM courses_learning_outcomes')->fetchColumn();
        $this->assertSame(6, $junction, '3 + 1 + 1 + 1 attachments, no duplicates on rerun');
    }

    public function testDryRunPersistsNothing(): void
    {
        runCourseObjectivesImport($this->db, importObjectivesParseCsv($this->writeCsv($this->sampleCsv())), false);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM learning_outcomes')->fetchColumn());
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM courses_learning_outcomes')->fetchColumn());
    }
}
