<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;
use PDO;

/**
 * Integration test for tools/migrate_normalize_class_times.php.
 *
 * Drives the real CLI script (via DATABASE_PATH) against a seeded temp DB to
 * confirm it normalizes the messy legacy time formats, regenerates classes.times,
 * nulls out junk, leaves clean rows untouched, and is idempotent.
 */
class MigrateNormalizeClassTimesTest extends TestCase
{
    /** Opens the database by path (CLI tool or second connection), so needs a file (#387). */
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');

        // Messy class rows spanning the real-world formats.
        $this->db->exec("
            INSERT INTO classes (class_id, course_id, start_date, start_time, end_time, times, status) VALUES
            ('NORM-1', 'COURSE001', '2099-01-01', '9:00',    '04:30',   '9:00 - 04:30',     'Active'),
            ('NORM-2', 'COURSE001', '2099-01-02', '10:00AM', '12:00PM', '10:00AM - 12:00PM','Active'),
            ('NORM-3', 'COURSE001', '2099-01-03', 'N/A',     'N/A',     'N/A - N/A',        'Active'),
            ('NORM-4', 'COURSE001', '2099-01-04', '09:00',   '12:00',   '09:00 - 12:00',    'Active')
        ");

        // Messy course row (courses has no `times` column).
        $this->db->exec("
            INSERT INTO courses (course_id, course_name, status, start_time, end_time) VALUES
            ('NORMC-1', 'Norm Course', 'Active', '1:00', '4:30')
        ");
    }

    private function runMigration(): string
    {
        $tool = dirname(__DIR__, 2) . '/tools/migrate_normalize_class_times.php';
        $cmd = 'DATABASE_PATH=' . escapeshellarg($this->dbPath()) . ' '
            . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tool) . ' 2>&1';
        return (string)shell_exec($cmd);
    }

    public function testNormalizesMessyTimesAndRegeneratesTimesColumn(): void
    {
        $this->runMigration();

        $check = new PDO('sqlite:' . $this->dbPath());
        $check->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $rows = [];
        foreach ($check->query("SELECT class_id, start_time, end_time, times FROM classes WHERE class_id LIKE 'NORM-%'") as $r) {
            $rows[$r['class_id']] = $r;
        }

        // Unpadded + bare-afternoon "04:30" => 16:30; times regenerated.
        $this->assertSame('09:00', $rows['NORM-1']['start_time']);
        $this->assertSame('16:30', $rows['NORM-1']['end_time']);
        $this->assertSame('09:00 - 16:30', $rows['NORM-1']['times']);

        // 12-hour AM/PM => 24h.
        $this->assertSame('10:00', $rows['NORM-2']['start_time']);
        $this->assertSame('12:00', $rows['NORM-2']['end_time']);
        $this->assertSame('10:00 - 12:00', $rows['NORM-2']['times']);

        // Junk => NULL (both times and the derived display string).
        $this->assertNull($rows['NORM-3']['start_time']);
        $this->assertNull($rows['NORM-3']['end_time']);
        $this->assertNull($rows['NORM-3']['times']);

        // Already-clean row is left exactly as-is.
        $this->assertSame('09:00', $rows['NORM-4']['start_time']);
        $this->assertSame('12:00', $rows['NORM-4']['end_time']);
        $this->assertSame('09:00 - 12:00', $rows['NORM-4']['times']);

        // Courses normalized too (bare "1:00"/"4:30" => 13:00/16:30).
        $course = $check->query("SELECT start_time, end_time FROM courses WHERE course_id='NORMC-1'")->fetch();
        $this->assertSame('13:00', $course['start_time']);
        $this->assertSame('16:30', $course['end_time']);
    }

    public function testIdempotentSecondRunChangesNothing(): void
    {
        $this->runMigration();
        $second = $this->runMigration();
        $this->assertStringContainsString('Changed 0 row(s).', $second);
    }

    public function testDryRunWritesNothing(): void
    {
        $tool = dirname(__DIR__, 2) . '/tools/migrate_normalize_class_times.php';
        $cmd = 'DATABASE_PATH=' . escapeshellarg($this->dbPath()) . ' '
            . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tool) . ' --dry-run 2>&1';
        $out = (string)shell_exec($cmd);

        $this->assertStringContainsString('DRY RUN', $out);
        $this->assertStringContainsString('Would change', $out);

        // Value is untouched on disk.
        $check = new PDO('sqlite:' . $this->dbPath());
        $start = $check->query("SELECT start_time FROM classes WHERE class_id='NORM-1'")->fetchColumn();
        $this->assertSame('9:00', $start);
    }
}
