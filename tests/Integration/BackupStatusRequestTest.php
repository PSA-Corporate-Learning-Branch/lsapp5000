<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

class BackupStatusRequestTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    private string $backupRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->db->exec("UPDATE people SET role_level = 2, Super = '1' WHERE IDIR = 'TEST002'");

        $this->backupRoot = __DIR__ . '/../tmp/backup-status-' . bin2hex(random_bytes(6));
        mkdir($this->backupRoot . '/sqlite/main/daily', 0777, true);

        $backupPath = $this->backupRoot . '/sqlite/main/daily/main-20260409-011500.sqlite';
        file_put_contents($backupPath, 'placeholder');
        file_put_contents($backupPath . '.json', json_encode([
            'period' => 'daily',
            'created_at' => '2026-04-09 01:15:00',
            'backup_path' => $backupPath,
            'backup_bytes' => 123456,
            'backup_sha256' => 'abc123',
            'verification' => [
                'integrity_check' => 'ok',
                'page_count' => 50,
                'freelist_count' => 4,
            ],
            'restore_probe' => [
                'integrity_check' => 'ok',
                'page_count' => 50,
                'freelist_count' => 4,
            ],
            'source' => [
                'path' => TEST_DB_PATH,
                'bytes' => 345678,
                'wal_bytes' => 4567,
                'shm_bytes' => 1234,
                'page_size' => 4096,
                'page_count' => 80,
                'freelist_count' => 20,
            ],
        ], JSON_PRETTY_PRINT));

        file_put_contents($this->backupRoot . '/sqlite/backup-status.json', json_encode([
            'overall_status' => 'success',
            'completed_at' => '2026-04-09 01:15:00',
            'last_successful_completed_at' => '2026-04-09 01:15:00',
            'mirror_configured' => false,
            'results' => [
                'main' => [
                    'status' => 'success',
                    'completed_at' => '2026-04-09 01:15:00',
                ],
            ],
            'alert' => [
                'active' => false,
                'last_alert_at' => null,
                'last_alert_reason' => null,
                'last_delivery_status' => null,
                'last_delivery_error' => null,
            ],
        ], JSON_PRETTY_PRINT));
    }

    protected function tearDown(): void
    {
        $this->deleteDirectory($this->backupRoot);
        parent::tearDown();
    }

    public function testSuperuserCanRenderBackupStatusPage(): void
    {
        $response = $this->requestPage(
            'settings/backup-status.php',
            [],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            [],
            ['BACKUPS_DIR' => $this->backupRoot . '/']
        );

        $this->assertPageRenders($response);
        $this->assertStringContainsString('Backup Status', $response['body']);
        $this->assertStringContainsString('Verified SQLite backup health', $response['body']);
        $this->assertStringContainsString('Main Application Database', $response['body']);
        $this->assertStringContainsString('main/daily/main-20260409-011500.sqlite', $response['body']);
        $this->assertStringContainsString('120.6 KB', $response['body']);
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
