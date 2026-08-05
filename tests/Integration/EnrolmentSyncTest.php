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
    /** Opens the database by path (CLI tool or second connection), so needs a file (#387). */
    protected bool $usesFileDatabase = true;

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

    public function testLandsEveryOfferingIncludingExternalWithAllStatusBuckets(): void
    {
        // Only the first offering exists as an LSApp class; the second is an
        // external partner offering with no matching class row.
        $this->db->prepare("
            INSERT INTO classes (class_id, course_name, item_code, enrolled)
            VALUES ('CLS-1', 'Our course', 'ITEM-100-1', 0)
        ")->execute();

        $this->writeFullElmCsv([
            [
                'course_name' => 'Our course', 'item_code' => 'ITEM-100-1',
                'start_date' => '2026/08/11', 'type' => 'Webinar', 'facility' => 'Teams',
                'class_status' => 'Active', 'min_enroll' => 5, 'max_enroll' => 100,
                'reserved' => 0, 'city' => 'Victoria',
                'statuses' => [
                    'Enrolled' => 20, 'In-Progress' => 2, 'Pending Approval' => 3,
                    'Waitlisted' => 1, 'Dropped' => 4, 'Denied' => 1, 'Completed' => 5,
                    'Not Completed' => 2, 'Planned' => 1, 'Waived' => 1,
                ],
            ],
            [
                'course_name' => 'Partner-run course', 'item_code' => 'ITEM-777-9',
                'start_date' => '2026/09/01', 'type' => 'Classroom', 'facility' => 'Nanaimo Campus',
                'class_status' => 'Active', 'min_enroll' => 8, 'max_enroll' => 40,
                'reserved' => 2, 'city' => 'Nanaimo',
                'statuses' => [
                    'Enrolled' => 8, 'Denied' => 2, 'Completed' => 1, 'Waived' => 3,
                ],
            ],
        ]);

        ['exitCode' => $exitCode, 'output' => $output] = $this->runSync();
        $this->assertSame(0, $exitCode, $output);

        // Matched class still updated (Enrolled + In-Progress folded together).
        $enrolled = $this->db->query("SELECT enrolled FROM classes WHERE class_id = 'CLS-1'")
            ->fetchColumn();
        $this->assertSame(22, (int) $enrolled);

        // Both offerings landed in the snapshot — external included.
        $snapshot = $this->db->query("
            SELECT item_code, course_item_code, course_name, start_date, type, city,
                   min_enroll, max_enroll, enrolled, reserved_seats, pending_approval,
                   waitlisted, dropped, denied, completed, not_completed, in_progress,
                   planned, waived
            FROM elm_course_stats ORDER BY item_code
        ")->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(2, $snapshot);

        $external = $snapshot[1];
        $this->assertSame('ITEM-777-9', $external['item_code']);
        $this->assertSame('ITEM-777', $external['course_item_code']);
        $this->assertSame('Partner-run course', $external['course_name']);
        $this->assertSame('2026/09/01', $external['start_date']);
        $this->assertSame('Nanaimo', $external['city']);
        $this->assertSame(8, (int) $external['enrolled']);
        $this->assertSame(2, (int) $external['reserved_seats']);
        $this->assertSame(2, (int) $external['denied']);
        $this->assertSame(1, (int) $external['completed']);
        $this->assertSame(3, (int) $external['waived']);

        // The matched offering captured the buckets the classes table can't hold.
        $matched = $snapshot[0];
        $this->assertSame('ITEM-100', $matched['course_item_code']);
        $this->assertSame(1, (int) $matched['denied']);
        $this->assertSame(5, (int) $matched['completed']);
        $this->assertSame(2, (int) $matched['not_completed']);
        $this->assertSame(2, (int) $matched['in_progress']);
        $this->assertSame(1, (int) $matched['planned']);
    }

    public function testLatestViewReturnsOnlyTheMostRecentRun(): void
    {
        $this->writeFullElmCsv([[
            'course_name' => 'Course A', 'item_code' => 'ITEM-100-1',
            'class_status' => 'Active', 'reserved' => 0,
            'statuses' => ['Enrolled' => 5],
        ]]);
        $this->runSync();

        $this->writeFullElmCsv([
            [
                'course_name' => 'Course A', 'item_code' => 'ITEM-100-1',
                'class_status' => 'Active', 'reserved' => 0,
                'statuses' => ['Enrolled' => 9],
            ],
            [
                'course_name' => 'Course B', 'item_code' => 'ITEM-200-1',
                'class_status' => 'Active', 'reserved' => 0,
                'statuses' => ['Enrolled' => 3],
            ],
        ]);
        $this->runSync();

        // History is kept across runs...
        $total = (int) $this->db->query("SELECT COUNT(*) FROM elm_course_stats")->fetchColumn();
        $this->assertSame(3, $total);

        // ...but the latest view shows only the second run.
        $latest = $this->db->query("
            SELECT item_code, enrolled FROM elm_course_stats_latest ORDER BY item_code
        ")->fetchAll(PDO::FETCH_ASSOC);
        $this->assertSame([
            ['item_code' => 'ITEM-100-1', 'enrolled' => 9],
            ['item_code' => 'ITEM-200-1', 'enrolled' => 3],
        ], array_map(
            static fn (array $r): array => ['item_code' => $r['item_code'], 'enrolled' => (int) $r['enrolled']],
            $latest
        ));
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
     * Write a full-fidelity GBC_CURRENT_COURSE_INFO fixture: one CSV row per
     * (offering, enrollment status), mirroring the real ELM export layout
     * (17 columns). Each offering is an assoc array with a `statuses` map.
     *
     * @param array<int, array<string, mixed>> $offerings
     */
    private function writeFullElmCsv(array $offerings): void
    {
        $path = $this->storageDir . '/sync/GBC_CURRENT_COURSE_INFO.csv';
        $file = fopen($path, 'wb');
        if ($file === false) {
            throw new \RuntimeException('Failed to create ELM CSV fixture');
        }

        fputcsv($file, [
            'Course Name', 'Class', 'Start Date', 'End Date', 'Type', 'Facility',
            'Class Status', 'Min Enroll', 'Max Enroll', 'Enrollment Status',
            'Reserved Seats', 'No. Learners', 'Enroll Date', 'Drop Date',
            'Reminder Date', 'Last Wtlst Date', 'City',
        ], ',', '"', '');

        foreach ($offerings as $o) {
            foreach (($o['statuses'] ?? []) as $status => $count) {
                fputcsv($file, [
                    $o['course_name'] ?? '', $o['item_code'] ?? '',
                    $o['start_date'] ?? '', $o['end_date'] ?? '', $o['type'] ?? '',
                    $o['facility'] ?? '', $o['class_status'] ?? '',
                    $o['min_enroll'] ?? '', $o['max_enroll'] ?? '',
                    $status, $o['reserved'] ?? 0, $count,
                    $o['enroll_date'] ?? '', $o['drop_date'] ?? '',
                    $o['reminder_date'] ?? '', $o['last_waitlist_date'] ?? '',
                    $o['city'] ?? '',
                ], ',', '"', '');
            }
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
            'DATABASE_PATH' => $this->dbPath(),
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
