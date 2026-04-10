<?php

namespace App\Tests\Unit;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

class SqliteBackupTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../includes/sqlite_backup.php';

        $this->tmpDir = __DIR__ . '/../tmp/sqlite-backup-' . bin2hex(random_bytes(6));
        if (!mkdir($this->tmpDir, 0777, true) && !is_dir($this->tmpDir)) {
            throw new \RuntimeException('Failed to create temp backup test directory');
        }
    }

    protected function tearDown(): void
    {
        $this->deleteDirectory($this->tmpDir);
        parent::tearDown();
    }

    public function testSqliteBackupRunCreatesVerifiedBackupArtifactsAndMirror(): void
    {
        $sourcePath = $this->tmpDir . '/main.sqlite';
        $backupRoot = $this->tmpDir . '/backups';
        $mirrorRoot = $this->tmpDir . '/mirror';
        $this->createMainDatabase($sourcePath);

        $summary = sqliteBackupRun([
            'registry' => [
                'main' => [
                    'label' => 'Main Application Database',
                    'path' => $sourcePath,
                    'required_tables' => ['people', 'courses', 'classes', 'scheduled_tasks'],
                    'required' => true,
                ],
            ],
            'root_dir' => $backupRoot,
            'mirror_dir' => $mirrorRoot,
            'now' => new DateTimeImmutable('2026-04-09 01:15:00'),
            'retention' => ['daily' => 14, 'weekly' => 8, 'monthly' => 12],
        ]);

        $this->assertSame('success', $summary['overall_status']);
        $this->assertSame('success', $summary['results']['main']['status']);

        $daily = $summary['results']['main']['backups'][0];
        $this->assertSame('daily', $daily['period']);
        $this->assertFileExists($daily['path']);
        $this->assertFileExists($daily['path'] . '.json');
        $this->assertFileExists($daily['mirror_path']);
        $this->assertFileExists($daily['mirror_path'] . '.json');

        $manifest = json_decode((string)file_get_contents($daily['path'] . '.json'), true);
        $this->assertIsArray($manifest);
        $this->assertSame($sourcePath, $manifest['source']['path']);
        $this->assertArrayHasKey('bytes', $manifest['source']);
        $this->assertArrayHasKey('wal_bytes', $manifest['source']);
        $this->assertArrayHasKey('shm_bytes', $manifest['source']);
        $this->assertArrayHasKey('page_size', $manifest['source']);
        $this->assertArrayHasKey('page_count', $manifest['source']);
        $this->assertArrayHasKey('freelist_count', $manifest['source']);
        $this->assertArrayHasKey('page_size', $manifest['verification']);
        $this->assertArrayHasKey('freelist_count', $manifest['verification']);
        $this->assertArrayHasKey('page_size', $manifest['restore_probe']);
        $this->assertArrayHasKey('freelist_count', $manifest['restore_probe']);

        $statusPath = sqliteBackupStatusPath($backupRoot);
        $this->assertFileExists($statusPath);
        $status = json_decode((string)file_get_contents($statusPath), true);
        $this->assertIsArray($status);
        $this->assertSame('success', $status['overall_status']);

        $health = sqliteBackupEvaluateHealth($status, new DateTimeImmutable('2026-04-09 02:00:00'), 25);
        $this->assertTrue($health['healthy']);

        $backupDb = new \SQLite3($daily['path'], SQLITE3_OPEN_READONLY);
        $this->assertSame(1, (int)$backupDb->querySingle('SELECT COUNT(*) FROM people'));
        $backupDb->close();
    }

    public function testSqliteBackupRunCreatesWeeklyAndMonthlyCopiesAndPrunesOldDailyBackups(): void
    {
        $sourcePath = $this->tmpDir . '/main.sqlite';
        $backupRoot = $this->tmpDir . '/backups';
        $this->createMainDatabase($sourcePath);

        $dailyDir = $backupRoot . '/main/daily';
        mkdir($dailyDir, 0777, true);
        foreach (['20260128-011500', '20260129-011500', '20260130-011500'] as $index => $stamp) {
            $file = $dailyDir . '/main-' . $stamp . '.sqlite';
            file_put_contents($file, 'old-backup-' . $index);
            touch($file, strtotime('2026-01-28 +' . $index . ' day'));
        }

        $summary = sqliteBackupRun([
            'registry' => [
                'main' => [
                    'label' => 'Main Application Database',
                    'path' => $sourcePath,
                    'required_tables' => ['people', 'courses', 'classes', 'scheduled_tasks'],
                    'required' => true,
                ],
            ],
            'root_dir' => $backupRoot,
            'now' => new DateTimeImmutable('2026-02-01 01:15:00'),
            'retention' => ['daily' => 2, 'weekly' => 2, 'monthly' => 2],
        ]);

        $this->assertSame('success', $summary['overall_status']);

        $dailyFiles = glob($backupRoot . '/main/daily/*.sqlite') ?: [];
        $weeklyFiles = glob($backupRoot . '/main/weekly/*.sqlite') ?: [];
        $monthlyFiles = glob($backupRoot . '/main/monthly/*.sqlite') ?: [];

        $this->assertCount(2, $dailyFiles);
        $this->assertCount(1, $weeklyFiles);
        $this->assertCount(1, $monthlyFiles);
    }

    public function testSqliteBackupEvaluateHealthDetectsStaleBackup(): void
    {
        $health = sqliteBackupEvaluateHealth([
            'overall_status' => 'success',
            'last_successful_completed_at' => '2026-04-07 00:00:00',
        ], new DateTimeImmutable('2026-04-09 02:00:00'), 25);

        $this->assertFalse($health['healthy']);
        $this->assertStringContainsString('hours old', $health['reason']);
    }

    private function createMainDatabase(string $path): void
    {
        $db = new \SQLite3($path, SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE);
        $db->exec('PRAGMA journal_mode = WAL');
        $db->exec('CREATE TABLE people (IDIR TEXT PRIMARY KEY, Name TEXT)');
        $db->exec('CREATE TABLE courses (CourseID TEXT PRIMARY KEY, CourseName TEXT)');
        $db->exec('CREATE TABLE classes (ClassID TEXT PRIMARY KEY, CourseID TEXT)');
        $db->exec('CREATE TABLE scheduled_tasks (key TEXT PRIMARY KEY, label TEXT)');
        $db->exec("INSERT INTO people (IDIR, Name) VALUES ('TEST001', 'Test User')");
        $db->exec("INSERT INTO courses (CourseID, CourseName) VALUES ('COURSE1', 'Course')");
        $db->exec("INSERT INTO classes (ClassID, CourseID) VALUES ('CLASS1', 'COURSE1')");
        $db->exec("INSERT INTO scheduled_tasks (key, label) VALUES ('email_queue', 'Email Queue')");
        $db->close();
    }

    private function deleteDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $items = scandir($path);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $target = $path . '/' . $item;
            if (is_dir($target)) {
                $this->deleteDirectory($target);
                continue;
            }
            unlink($target);
        }

        rmdir($path);
    }
}
