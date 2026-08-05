<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

class OpenAccessTest extends TestCase
{
    /** Opens the database by path (CLI tool or second connection), so needs a file (#387). */
    protected bool $usesFileDatabase = true;

    private string $publishDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');

        $this->publishDir = __DIR__ . '/../tmp/oa-' . bin2hex(random_bytes(4)) . '/';
        if (!mkdir($this->publishDir, 0777, true) && !is_dir($this->publishDir)) {
            throw new \RuntimeException('Failed to create test publish dir');
        }

        $this->setOpenAccessCode('testcode99');

        require_once __DIR__ . '/../../includes/open_access_publish_service.php';
    }

    protected function tearDown(): void
    {
        if (is_dir($this->publishDir)) {
            foreach (glob(rtrim($this->publishDir, '/') . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($this->publishDir);
        }
        parent::tearDown();
    }

    public function testPublishWritesOneFilePerOptedInCourse(): void
    {
        $this->db->exec("
            UPDATE courses
            SET open_access_optin = 1,
                course_short = 'Test Course 1',
                course_description = 'External-friendly description',
                pre_work = 'https://example.com/prework'
            WHERE course_id = 'COURSE001'
        ");
        $this->db->exec("UPDATE courses SET open_access_optin = 0 WHERE course_id = 'COURSE002'");

        $result = publishOpenAccessPages($this->db, $this->publishDir);

        $this->assertSame(['test-course-1.php'], $result['published']);
        $this->assertFileExists($this->publishDir . 'test-course-1.php');
        $contents = file_get_contents($this->publishDir . 'test-course-1.php');
        $this->assertStringContainsString('Test Course 1', $contents);
        $this->assertStringContainsString('External-friendly description', $contents);
        $this->assertStringContainsString('https://example.com/prework', $contents);
        $this->assertStringContainsString("'testcode99'", $contents);
        $this->assertStringContainsString('hash_equals', $contents);
    }

    public function testPublishRemovesStaleFilesForCoursesNoLongerOptedIn(): void
    {
        $this->db->exec("UPDATE courses SET open_access_optin = 1, course_short = 'Test Course 1' WHERE course_id = 'COURSE001'");
        publishOpenAccessPages($this->db, $this->publishDir);
        $this->assertFileExists($this->publishDir . 'test-course-1.php');

        $this->db->exec("UPDATE courses SET open_access_optin = 0 WHERE course_id = 'COURSE001'");
        $result = publishOpenAccessPages($this->db, $this->publishDir);

        $this->assertSame([], $result['published']);
        $this->assertSame(['test-course-1.php'], $result['removed']);
        $this->assertFileDoesNotExist($this->publishDir . 'test-course-1.php');
    }

    public function testPublishPreservesIndexPhp(): void
    {
        file_put_contents($this->publishDir . 'index.php', '<?php // landing');
        $this->db->exec("UPDATE courses SET open_access_optin = 0");

        publishOpenAccessPages($this->db, $this->publishDir);

        $this->assertFileExists($this->publishDir . 'index.php');
    }

    public function testGeneratedFileRejectsInvalidCodeAndAcceptsValidCode(): void
    {
        $this->db->exec("UPDATE courses SET open_access_optin = 1, course_short = 'Test Course 1' WHERE course_id = 'COURSE001'");

        publishOpenAccessPages($this->db, $this->publishDir);

        $file = $this->publishDir . 'test-course-1.php';
        $this->assertFileExists($file);

        $denied = $this->runGeneratedFile($file, ['accesscode' => 'wrong-code']);
        $this->assertStringContainsString('do not have access', $denied);

        $allowed = $this->runGeneratedFile($file, ['accesscode' => 'testcode99']);
        $this->assertStringContainsString('Test Course 1', $allowed);
        $this->assertStringContainsString('Open Access', $allowed);
    }

    public function testGeneratedFileIncludesSecurityHeaders(): void
    {
        $this->db->exec("UPDATE courses SET open_access_optin = 1, course_short = 'Test Course 1' WHERE course_id = 'COURSE001'");

        publishOpenAccessPages($this->db, $this->publishDir);

        $source = file_get_contents($this->publishDir . 'test-course-1.php');
        $this->assertStringContainsString("X-Content-Type-Options: nosniff", $source);
        $this->assertStringContainsString("X-Frame-Options: DENY", $source);
        $this->assertStringContainsString("Referrer-Policy:", $source);
        $this->assertStringContainsString("Content-Security-Policy:", $source);
        $this->assertStringContainsString("Permissions-Policy:", $source);
        $this->assertStringContainsString("Strict-Transport-Security:", $source);
    }

    public function testGeneratedFileShowsOnlyFutureActiveClassesAndTodayJoinLinks(): void
    {
        $today = date('Y-m-d');
        $future = date('Y-m-d', strtotime('+7 days'));
        $past = date('Y-m-d', strtotime('-7 days'));

        $this->db->exec("UPDATE courses SET open_access_optin = 1, course_short = 'Test Course 1' WHERE course_id = 'COURSE001'");
        $this->db->exec("
            INSERT INTO classes (
                class_id, course_id, status, start_date, start_time, end_time, enrolled, max_enroll, webinar_link, delivery_method
            ) VALUES
                ('OA-TODAY', 'COURSE001', 'Active', '$today', '9:00 AM', '10:00 AM', 5, 20, 'https://teams.microsoft.com/l/meetup-join/today', 'Webinar'),
                ('OA-FUTURE', 'COURSE001', 'Active', '$future', '1:00 PM', '2:00 PM', 10, 20, 'https://teams.microsoft.com/l/meetup-join/future', 'Webinar'),
                ('OA-PAST', 'COURSE001', 'Active', '$past', '3:00 PM', '4:00 PM', 15, 20, 'https://teams.microsoft.com/l/meetup-join/past', 'Webinar'),
                ('OA-CANCELLED', 'COURSE001', 'Cancelled', '$future', '3:00 PM', '4:00 PM', 0, 20, 'https://teams.microsoft.com/l/meetup-join/cancelled', 'Webinar')
        ");

        publishOpenAccessPages($this->db, $this->publishDir);

        $body = $this->runGeneratedFile($this->publishDir . 'test-course-1.php', ['accesscode' => 'testcode99']);

        $this->assertStringContainsString('https://teams.microsoft.com/l/meetup-join/today', $body);
        $this->assertStringContainsString('Available on the day', $body);
        $this->assertStringNotContainsString('meetup-join/past', $body);
        $this->assertStringNotContainsString('meetup-join/cancelled', $body);
    }

    private function setOpenAccessCode(string $code): void
    {
        $stmt = $this->db->prepare("
            INSERT INTO app_settings (key, value)
            VALUES ('open_access_code', ?)
            ON CONFLICT(key) DO UPDATE SET value = excluded.value
        ");
        $stmt->execute([$code]);
    }

    /**
     * Execute a generated open access .php file in an isolated subprocess and
     * return its captured output. Runs outside the test process so a die()
     * inside the file doesn't terminate PHPUnit.
     *
     * @param array<string, string> $get
     */
    private function runGeneratedFile(string $absolutePath, array $get): string
    {
        $script = sprintf(
            '<?php $_GET = %s; require %s;',
            var_export($get, true),
            var_export($absolutePath, true)
        );
        $runner = $this->publishDir . 'runner-' . bin2hex(random_bytes(3)) . '.php';
        file_put_contents($runner, $script);

        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($runner);
        $output = shell_exec($cmd . ' 2>&1') ?? '';
        @unlink($runner);

        return $output;
    }
}
