<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;
use PDO;

/**
 * End-to-end tests for sync/elm-enrolment-sync.php.
 *
 * The ELM export has one record per offering, while LSApp can store several
 * class rows for that offering (for example, one row per day). The real CLI
 * script must update every database row that shares the ELM item code.
 */
class EnrolmentSyncTest extends TestCase
{
    private string $storageDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->storageDir = __DIR__ . '/../tmp/enrolment-sync-' . bin2hex(random_bytes(6));
        if (!mkdir($this->storageDir . '/sync/logs', 0777, true) && !is_dir($this->storageDir . '/sync/logs')) {
            throw new \RuntimeException('Failed to create enrolment sync test directory');
        }
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->storageDir);
        parent::tearDown();
    }

    public function testUpdatesEveryClassRowForAMultiDayOffering(): void
    {
        $insert = $this->db->prepare("
            INSERT INTO classes (
                class_id, course_name, item_code, enrolled, reserved_seats,
                pending_approval, waitlisted, dropped
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");
        // Mirror the production failure: the first row is already current
        // because the old sync updated it, while the later day is stale.
        $insert->execute(['MULTI-DAY-1', 'Multi-day course', 'ITEM-2162-16', 140, 0, 46, 0, 12]);
        $insert->execute(['MULTI-DAY-2', 'Multi-day course', 'ITEM-2162-16', 129, 0, 46, 0, 10]);

        $this->writeElmCsv([
            ['Multi-day course', 'ITEM-2162-16', 'Active', 'Enrolled', 0, 140],
            ['Multi-day course', 'ITEM-2162-16', 'Active', 'Pending Approval', 0, 46],
            ['Multi-day course', 'ITEM-2162-16', 'Active', 'Waitlisted', 0, 0],
            ['Multi-day course', 'ITEM-2162-16', 'Active', 'Dropped', 0, 12],
            ['Multi-day course', 'ITEM-2162-16', 'Active', 'In-Progress', 0, 0],
        ]);

        ['exitCode' => $exitCode, 'output' => $output] = $this->runSync();

        $this->assertSame(0, $exitCode, $output);
        $rows = $this->db->query("
            SELECT class_id, enrolled, reserved_seats, pending_approval, waitlisted, dropped
            FROM classes
            WHERE item_code = 'ITEM-2162-16'
            ORDER BY class_id
        ")->fetchAll(PDO::FETCH_ASSOC);

        $this->assertSame([
            [
                'class_id' => 'MULTI-DAY-1',
                'enrolled' => 140,
                'reserved_seats' => 0,
                'pending_approval' => 46,
                'waitlisted' => 0,
                'dropped' => 12,
            ],
            [
                'class_id' => 'MULTI-DAY-2',
                'enrolled' => 140,
                'reserved_seats' => 0,
                'pending_approval' => 46,
                'waitlisted' => 0,
                'dropped' => 12,
            ],
        ], $rows);
        $this->assertStringContainsString('1 class(es) updated.', $output);
    }

    /**
     * @param array<int, array{0:string, 1:string, 2:string, 3:string, 4:int, 5:int}> $rows
     */
    private function writeElmCsv(array $rows): void
    {
        $path = $this->storageDir . '/sync/GBC_CURRENT_COURSE_INFO.csv';
        $file = fopen($path, 'wb');
        if ($file === false) {
            throw new \RuntimeException('Failed to create ELM CSV fixture');
        }

        fputcsv($file, [
            'Course Name', 'Item Code', '', '', '', '', 'Status', '', '',
            'Enrollment Status', 'Reserved', 'Count',
        ], ',', '"', '');

        foreach ($rows as [$courseName, $itemCode, $status, $enrolmentStatus, $reserved, $count]) {
            fputcsv($file, [
                $courseName, $itemCode, '', '', '', '', $status, '', '',
                $enrolmentStatus, $reserved, $count,
            ], ',', '"', '');
        }

        fclose($file);
    }

    /**
     * @return array{exitCode:int, output:string}
     */
    private function runSync(): array
    {
        $command = [
            PHP_BINARY,
            dirname(__DIR__, 2) . '/sync/elm-enrolment-sync.php',
        ];
        $environment = array_merge($_ENV, [
            'DATABASE_PATH' => $this->dbPath,
            'STORAGE_DIR' => $this->storageDir,
            'LSAPP_A11Y_TEST_MODE' => '1',
        ]);
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open($command, $descriptors, $pipes, dirname(__DIR__, 2), $environment);
        if (!is_resource($process)) {
            throw new \RuntimeException('Failed to start enrolment sync process');
        }

        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [
            'exitCode' => proc_close($process),
            'output' => $stdout . $stderr,
        ];
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $items = scandir($directory);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $directory . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                unlink($path);
            }
        }

        rmdir($directory);
    }
}
