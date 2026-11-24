<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

class ElmCsvPipelineTest extends TestCase
{
    protected bool $usesFileDatabase = true;
    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->storage = sys_get_temp_dir() . '/elm-pipeline-' . bin2hex(random_bytes(6));
        mkdir($this->storage . '/sync', 0770, true);
        $this->db->exec("INSERT INTO partners (id, name, status) VALUES (1, 'PSA', 'active')");
        $this->db->exec("INSERT INTO courses (course_id, course_name, item_code, elm_course_id, status, platform, hub_published, hub_include_sync) VALUES
            ('KEEP', 'Old title', 'ITEM-1', '123', 'Active', 'PSA Learning System', 1, 1),
            ('MISSING', 'Absent course', 'ITEM-2', '456', 'Active', 'PSA Learning System', 1, 1)");
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->storage, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->storage);
        parent::tearDown();
    }

    public function testSyncTabsRenderCsvUploadControlsAndLegacyQueryLinks(): void
    {
        $this->db->exec("INSERT INTO people (idir, first_name, last_name, email, role_level) VALUES ('CSVADMIN', 'CSV', 'Admin', 'csvadmin@example.test', 1)");
        foreach (['courses', 'enrolment'] as $tab) {
            $response = $this->requestPage(
                'sync/index.php',
                ['tab' => $tab],
                [],
                ['REMOTE_USER' => 'IDIR\\CSVADMIN'],
                [],
                ['STORAGE_DIR' => $this->storage]
            );
            $this->assertPageRenders($response);
            $this->assertStringContainsString('accept=".csv"', $response['body']);
            $this->assertStringContainsString('/EMPLOYEE/ELM/q/?ICAction=', $response['body']);
            $this->assertStringContainsString('CSV Text File', $response['body']);
        }
    }

    private function writeInputs(string $partnerKeyword = 'PSA'): void
    {
        $catalog = [['Course Code' => 'ITEM-1', 'Course Name' => 'Métis learning',
            'Course Description' => 'Description, with "quotes"', 'Delivery Method' => 'Webinar',
            'Category' => 'All Employees', 'Learner Group' => 'Ministries - All',
            'Available Classes' => '0', 'Link to ELM Search' => 'https://example.test/course',
            'Course Last Modified' => '2026-09-08', 'Course Owner Org' => 'PSA',
            'Course ID' => '123', 'Short Name' => 'Audience']];
        $keywords = [['Course Code' => 'ITEM-1', 'Keyword' => $partnerKeyword, 'Keyword Type ID' => '1039']];
        foreach (['GBC_LEARNINGHUB_SYNC2' => $catalog, 'GBC_ATWORK_CATALOG_KEYWORDS' => $keywords] as $query => $rows) {
            $file = fopen($this->storage . '/sync/' . $query . '.csv', 'wb');
            fputcsv($file, array_keys($rows[0]), ',', '"', '');
            foreach ($rows as $row) {
                fputcsv($file, array_values($row), ',', '"', '');
            }
            fclose($file);
        }
        // Leftover JSON exports and an invalid manifest must not override CSV.
        file_put_contents($this->storage . '/sync/catalog_batch.json', '{stale');
        file_put_contents($this->storage . '/sync/GBC_LEARNINGHUB_SYNC2.json', '{stale');
        file_put_contents($this->storage . '/sync/intermediate_courses.json', '{stale');
    }

    private function runStage(string $name): array
    {
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 2) . '/sync/' . $name],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__, 2),
            array_merge($_ENV, ['DATABASE_PATH' => $this->dbPath(), 'STORAGE_DIR' => $this->storage, 'LSAPP_A11Y_TEST_MODE' => '1'])
        );
        $this->assertIsResource($process);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($process), $output];
    }

    public function testCsvPipelineUnpublishesAbsentCourseButKeepsItActiveInLsapp(): void
    {
        $this->writeInputs();
        [$status, $output] = $this->runStage('process.php');
        $this->assertSame(0, $status, $output);
        $this->assertStringNotContainsString('Warning:', $output);
        $file = fopen($this->storage . '/sync/intermediate_courses.csv', 'rb');
        $headers = fgetcsv($file, 0, ',', '"', '');
        $intermediate = array_combine($headers, fgetcsv($file, 0, ',', '"', ''));
        fclose($file);
        $this->assertSame('Métis learning', $intermediate['Course Name']);
        $this->assertSame('PSA', $intermediate['Course Owner Org']);
        $this->assertSame('Description, with "quotes"', $intermediate['Course Description']);
        [$status, $output] = $this->runStage('elm-course-sync.php');
        $this->assertSame(0, $status, $output);
        $this->assertStringNotContainsString('Warning:', $output);
        $missing = $this->db->query("SELECT status, hub_published, hub_include_sync FROM courses WHERE course_id='MISSING'")->fetch();
        $this->assertSame('Active', $missing['status']);
        $this->assertSame(0, (int)$missing['hub_published']);
        $this->assertSame(1, (int)$missing['hub_include_sync'], 'the sweep clears hub_published only (#575)');
        $this->assertSame('Métis learning', $this->db->query("SELECT course_name FROM courses WHERE course_id='KEEP'")->fetchColumn());
        $this->assertSame(2, (int)$this->db->query("SELECT COUNT(*) FROM courses WHERE course_id IN ('KEEP', 'MISSING')")->fetchColumn());
    }

    public function testPartnerMigrationKeepsCoursesSyncingWithOldAndReplacementKeywords(): void
    {
        require_once __DIR__ . '/../../includes/partner_migration_service.php';
        $this->db->exec("INSERT INTO people (id, idir, role_level) VALUES (11, 'MIGRATOR', 1);
            INSERT INTO partners (id, name, status) VALUES (2, 'New Learning Partner', 'active');
            INSERT INTO partner_aliases (alias, partner_id) VALUES ('OLD-KEYWORD', 1), ('NEW-KEYWORD', 2);
            UPDATE courses SET learninghub_partner_id = 1 WHERE course_id = 'KEEP'");
        $plan = previewPartnerMigration($this->db, [1], 2, []);
        $result = migratePartnerCourses($this->db, new \Actor('MIGRATOR', 11, 1), [1], 2, [], partnerMigrationReviewToken($plan, 'key'), 'key');
        $this->assertSame('success', $result['type']);

        foreach (['PSA', 'OLD-KEYWORD', 'NEW-KEYWORD', 'New Learning Partner'] as $keyword) {
            $this->writeInputs($keyword);
            [$status, $output] = $this->runStage('process.php');
            $this->assertSame(0, $status, $output);
            $this->assertStringContainsString('New Learning Partner: 1 courses', $output);
            [$status, $output] = $this->runStage('elm-course-sync.php');
            $this->assertSame(0, $status, $output);
            $course = $this->db->query("SELECT course_id, item_code, elm_course_id, learninghub_partner_id, hub_published, hub_include_sync FROM courses WHERE course_id = 'KEEP'")->fetch(\PDO::FETCH_ASSOC);
            $this->assertSame('ITEM-1', $course['item_code']);
            $this->assertSame('123', $course['elm_course_id']);
            $this->assertSame(2, (int)$course['learninghub_partner_id']);
            $this->assertSame(1, (int)$course['hub_published']);
            $this->assertSame(1, (int)$course['hub_include_sync']);
            $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM courses WHERE item_code = 'ITEM-1'")->fetchColumn());
        }
    }

    public function testWindows1252AndUtf8BomExportsPreserveAccentedNames(): void
    {
        foreach (['Windows-1252', 'UTF-8'] as $encoding) {
            $this->writeInputs();
            $path = $this->storage . '/sync/GBC_LEARNINGHUB_SYNC2.csv';
            $content = file_get_contents($path);
            file_put_contents($path, $encoding === 'UTF-8'
                ? "\xEF\xBB\xBF" . $content
                : mb_convert_encoding($content, $encoding, 'UTF-8'));
            [$status, $output] = $this->runStage('process.php');
            $this->assertSame(0, $status, $output);
            [$status, $output] = $this->runStage('elm-course-sync.php');
            $this->assertSame(0, $status, $output);
            $this->assertSame('Métis learning', $this->db->query("SELECT course_name FROM courses WHERE course_id='KEEP'")->fetchColumn());
        }
    }

    public function testEmptyOrMalformedIntermediateCannotUnpublishCourses(): void
    {
        foreach (["Course Code,Course Name\n", "Course Code,Course Name\nITEM-1,Valid\nITEM-2\n"] as $content) {
            file_put_contents($this->storage . '/sync/intermediate_courses.csv', $content);
            [$status] = $this->runStage('elm-course-sync.php');
            $this->assertNotSame(0, $status);
            $this->assertSame(2, (int)$this->db->query("SELECT COUNT(*) FROM courses WHERE course_id IN ('KEEP','MISSING') AND hub_published=1")->fetchColumn());
        }
    }

    public function testFailedProcessingClearsStaleIntermediateAndCannotUnpublishCourses(): void
    {
        $this->writeInputs();
        file_put_contents($this->storage . '/sync/intermediate_courses.csv', 'stale');
        unlink($this->storage . '/sync/GBC_LEARNINGHUB_SYNC2.csv');
        [$status] = $this->runStage('process.php');
        $this->assertNotSame(0, $status);
        $this->assertFileDoesNotExist($this->storage . '/sync/intermediate_courses.csv');
        [$status] = $this->runStage('elm-course-sync.php');
        $this->assertNotSame(0, $status);
        $this->assertSame(2, (int)$this->db->query("SELECT COUNT(*) FROM courses WHERE course_id IN ('KEEP','MISSING') AND hub_published=1")->fetchColumn());
    }
}
