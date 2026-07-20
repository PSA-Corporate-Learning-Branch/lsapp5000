<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PDO;
use DateTimeImmutable;

require_once __DIR__ . '/../../includes/content_scan_service.php';
require_once __DIR__ . '/../../includes/content_inventory_service.php';

/**
 * Tests for the per-file scan change log (scan_changes): every file the scanner
 * adds, materially updates, or orphan-removes is recorded per run, so the
 * dashboard's aggregate counts ("493 added / 9 updated / 608 removed") can be
 * drilled into. See issue #282.
 *
 * Harness mirrors ContentScanServiceTest: throwaway SQLite + temp directory
 * tree, deterministic clock via config['now'].
 */
class ContentScanChangesTest extends TestCase
{
    private PDO $db;
    private string $dbPath;
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dbPath = sys_get_temp_dir() . '/content_scan_changes_test_' . uniqid() . '.db';
        $this->db = new PDO('sqlite:' . $this->dbPath);
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->db->exec('PRAGMA journal_mode = WAL');

        $this->createBaseSchema();
        contentScanEnsureSchema($this->db);

        $this->root = sys_get_temp_dir() . '/content_scan_changes_root_' . uniqid();
        mkdir($this->root, 0777, true);
    }

    protected function tearDown(): void
    {
        unset($this->db);
        foreach ([$this->dbPath, $this->dbPath . '-wal', $this->dbPath . '-shm'] as $f) {
            if (file_exists($f)) {
                @unlink($f);
            }
        }
        $this->rmrf($this->root);
        parent::tearDown();
    }

    // ----- Helpers (mirrors ContentScanServiceTest) ----------------------

    private function createBaseSchema(): void
    {
        $this->db->exec("CREATE TABLE files (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            full_path TEXT NOT NULL UNIQUE,
            directory TEXT NOT NULL,
            name TEXT NOT NULL,
            extension TEXT,
            size_bytes INTEGER NOT NULL DEFAULT 0,
            created_at TEXT,
            modified_at TEXT,
            accessed_at TEXT,
            root_folder TEXT,
            depth INTEGER NOT NULL DEFAULT 0,
            is_junk INTEGER NOT NULL DEFAULT 0,
            is_dead_tech INTEGER NOT NULL DEFAULT 0,
            first_seen_at TEXT NOT NULL DEFAULT (datetime('now')),
            last_scanned_at TEXT NOT NULL DEFAULT (datetime('now')),
            source TEXT NOT NULL DEFAULT 'learning',
            queue_status TEXT
        )");

        $this->db->exec("CREATE TABLE scan_runs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            started_at TEXT NOT NULL,
            completed_at TEXT,
            scan_type TEXT NOT NULL DEFAULT 'incremental',
            files_scanned INTEGER DEFAULT 0,
            files_added INTEGER DEFAULT 0,
            files_updated INTEGER DEFAULT 0,
            files_removed INTEGER DEFAULT 0,
            total_files INTEGER DEFAULT 0,
            total_size_bytes INTEGER DEFAULT 0,
            status TEXT NOT NULL DEFAULT 'running',
            error_message TEXT,
            scan_root TEXT,
            source TEXT
        )");

        foreach (['summary_by_extension' => 'extension', 'summary_by_folder' => 'root_folder',
                  'summary_by_modified_year' => 'modified_year', 'summary_by_accessed_year' => 'accessed_year'] as $table => $col) {
            $this->db->exec("CREATE TABLE {$table} (
                source TEXT NOT NULL,
                {$col} TEXT NOT NULL,
                file_count INTEGER NOT NULL,
                total_size_bytes INTEGER NOT NULL,
                PRIMARY KEY (source, {$col})
            )");
        }

        $this->db->exec("CREATE TABLE deletion_queue (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            file_id INTEGER NOT NULL,
            original_path TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'pending',
            source TEXT,
            FOREIGN KEY (file_id) REFERENCES files(id)
        )");
    }

    private function makeFile(string $relPath, string $contents = 'x', ?int $mtime = null): string
    {
        $full = $this->root . '/' . $relPath;
        $dir = dirname($full);
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        file_put_contents($full, $contents);
        if ($mtime !== null) {
            touch($full, $mtime);
        }
        return $full;
    }

    private function rmrf(string $path): void
    {
        if (!file_exists($path)) {
            return;
        }
        if (is_dir($path)) {
            foreach (scandir($path) as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $this->rmrf($path . '/' . $entry);
                }
            }
            @rmdir($path);
        } else {
            @unlink($path);
        }
    }

    /**
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    private function config(array $overrides = []): array
    {
        return array_merge([
            'source'      => 'learning',
            'scan_root'   => $this->root,
            'force'       => true,
            'max_seconds' => 60,
            'now'         => new DateTimeImmutable('2026-06-30 02:00:00'),
        ], $overrides);
    }

    /**
     * @return array<int, array<string,mixed>>
     */
    private function changeRows(?int $runId = null, ?string $type = null): array
    {
        $sql = "SELECT * FROM scan_changes WHERE 1=1";
        $params = [];
        if ($runId !== null) {
            $sql .= " AND run_id = ?";
            $params[] = $runId;
        }
        if ($type !== null) {
            $sql .= " AND change_type = ?";
            $params[] = $type;
        }
        $stmt = $this->db->prepare($sql . " ORDER BY id");
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    // ----- Capture: added ------------------------------------------------

    public function testAddedFilesAreLoggedWithMetadata(): void
    {
        $this->makeFile('course-a/index.html', 'hello', 1_700_000_000);
        $this->makeFile('course-a/img/logo.txt', 'logo!!', 1_700_000_000);

        $res = contentScanRunOnce($this->db, $this->config());
        $this->assertSame('completed', $res['action']);

        $rows = $this->changeRows($res['run_id'], 'added');
        $this->assertCount(2, $rows, 'every new file gets an added row');
        // Log agrees with the run tally the dashboard shows.
        $this->assertSame(2, (int)$this->db->query("SELECT files_added FROM scan_runs WHERE id = {$res['run_id']}")->fetchColumn());

        $byName = [];
        foreach ($rows as $row) {
            $byName[basename($row['full_path'])] = $row;
        }
        $index = $byName['index.html'];
        $this->assertSame('learning', $index['source']);
        $this->assertSame('course-a', $index['root_folder']);
        $this->assertSame('.html', $index['extension']);
        $this->assertSame(5, (int)$index['size_bytes']);
        $this->assertSame(date('Y-m-d H:i:s', 1_700_000_000), $index['modified_at']);
        $this->assertNull($index['old_size_bytes']);
        $this->assertNull($index['old_modified_at']);
        $this->assertNotEmpty($index['logged_at']);
    }

    // ----- Capture: updated ----------------------------------------------

    public function testUpdatedFileLogsOldAndNewValues(): void
    {
        $path = $this->makeFile('a.txt', 'small', 1_700_000_000);
        contentScanRunOnce($this->db, $this->config(['now' => new DateTimeImmutable('2026-06-30 02:00:00')]));

        file_put_contents($path, 'a much larger body of content');
        touch($path, 1_700_100_000);

        $res = contentScanRunOnce($this->db, $this->config(['now' => new DateTimeImmutable('2026-07-01 02:00:00')]));

        $rows = $this->changeRows($res['run_id'], 'updated');
        $this->assertCount(1, $rows);
        $row = $rows[0];
        $this->assertSame($path, $row['full_path']);
        $this->assertSame(5, (int)$row['old_size_bytes']);
        $this->assertSame(29, (int)$row['size_bytes']);
        $this->assertSame(date('Y-m-d H:i:s', 1_700_000_000), $row['old_modified_at']);
        $this->assertSame(date('Y-m-d H:i:s', 1_700_100_000), $row['modified_at']);
        // The second run added nothing.
        $this->assertCount(0, $this->changeRows($res['run_id'], 'added'));
    }

    public function testUnchangedFilesProduceNoLogRows(): void
    {
        $this->makeFile('a.txt', 'x', 1_700_000_000);
        $first = contentScanRunOnce($this->db, $this->config(['now' => new DateTimeImmutable('2026-06-30 02:00:00')]));
        $this->assertCount(1, $this->changeRows($first['run_id']));

        // Next day, file untouched: the run logs nothing at all.
        $second = contentScanRunOnce($this->db, $this->config(['now' => new DateTimeImmutable('2026-07-01 02:00:00')]));
        $this->assertSame('completed', $second['action']);
        $this->assertCount(0, $this->changeRows($second['run_id']));
    }

    // ----- Capture: removed ----------------------------------------------

    public function testRemovedFileLogsSnapshotBeforeDeletion(): void
    {
        $this->makeFile('keep.txt', 'stay', 1_700_000_000);
        $gone = $this->makeFile('sub/gone.txt', 'bye bye', 1_700_000_000);

        contentScanRunOnce($this->db, $this->config(['now' => new DateTimeImmutable('2026-06-30 02:00:00')]));
        unlink($gone);
        $res = contentScanRunOnce($this->db, $this->config(['now' => new DateTimeImmutable('2026-07-01 02:00:00')]));

        $rows = $this->changeRows($res['run_id'], 'removed');
        $this->assertCount(1, $rows);
        $row = $rows[0];
        // The files row is gone, but the log kept a usable snapshot.
        $this->assertSame($gone, $row['full_path']);
        $this->assertSame(7, (int)$row['size_bytes']);
        $this->assertSame('.txt', $row['extension']);
        $this->assertSame(date('Y-m-d H:i:s', 1_700_000_000), $row['modified_at']);
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM files WHERE full_path = " . $this->db->quote($gone))->fetchColumn());
        // Log agrees with the run tally.
        $this->assertSame(1, (int)$this->db->query("SELECT files_removed FROM scan_runs WHERE id = {$res['run_id']}")->fetchColumn());
    }

    public function testRemovedNotLoggedWhenDirectoryErrored(): void
    {
        // Orphan-removal is skipped when a directory errored; the log must not
        // record removals that did not happen.
        $this->db->exec("INSERT INTO files (full_path, directory, name, size_bytes, source, last_scanned_at, first_seen_at) VALUES
            ('/r/a.txt', '/r', 'a.txt', 1, 'learning', '2026-06-30 01:00:00', '2026-06-30 01:00:00')");
        $this->db->exec("INSERT INTO scan_runs (started_at, status, phase, source, scan_type)
            VALUES ('2026-06-30 02:00:00', 'running', 'finalizing', 'learning', 'incremental')");
        $runId = (int)$this->db->lastInsertId();
        $this->db->prepare("INSERT INTO scan_dirs (run_id, source, directory, done, error) VALUES (?, 'learning', '/r', 1, 'unreadable: EACCES')")
                 ->execute([$runId]);

        $run = $this->db->query("SELECT * FROM scan_runs WHERE id = $runId")->fetch();
        contentScanFinalize($this->db, $run, contentScanNormalizeConfig($this->config()));

        $this->assertCount(0, $this->changeRows($runId, 'removed'));
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM files")->fetchColumn());
    }

    public function testRemovedRespectsQueueStatusAndDeletionQueueGuards(): void
    {
        $this->db->exec('PRAGMA foreign_keys = ON');
        // 501: orphan referenced by a rejected deletion_queue row — kept, not logged.
        // 502: orphan flagged into the pipeline (queue_status set) — kept, not logged.
        // 503: plain orphan — removed AND logged.
        $this->db->exec("INSERT INTO files (id, full_path, directory, name, size_bytes, source, last_scanned_at, first_seen_at, queue_status) VALUES
            (501, '/r/ghost.txt', '/r', 'ghost.txt', 1, 'learning', '2026-06-30 01:00:00', '2026-06-30 01:00:00', NULL),
            (502, '/r/queued.txt', '/r', 'queued.txt', 1, 'learning', '2026-06-30 01:00:00', '2026-06-30 01:00:00', 'flagged'),
            (503, '/r/plain.txt', '/r', 'plain.txt', 1, 'learning', '2026-06-30 01:00:00', '2026-06-30 01:00:00', NULL)");
        $this->db->exec("INSERT INTO deletion_queue (file_id, original_path, status, source) VALUES (501, '/r/ghost.txt', 'rejected', 'learning')");
        $this->db->exec("INSERT INTO scan_runs (started_at, status, phase, source, scan_type)
            VALUES ('2026-06-30 02:00:00', 'running', 'finalizing', 'learning', 'incremental')");
        $runId = (int)$this->db->lastInsertId();
        $this->db->prepare("INSERT INTO scan_dirs (run_id, source, directory, done, error) VALUES (?, 'learning', '/r', 1, NULL)")->execute([$runId]);

        $run = $this->db->query("SELECT * FROM scan_runs WHERE id = $runId")->fetch();
        $res = contentScanFinalize($this->db, $run, contentScanNormalizeConfig($this->config()));

        $this->assertNull($res['error']);
        $rows = $this->changeRows($runId, 'removed');
        $this->assertCount(1, $rows, 'only the actually-deleted orphan is logged');
        $this->assertSame('/r/plain.txt', $rows[0]['full_path']);
    }

    public function testFinalizeResumeDoesNotDuplicateRemovedRows(): void
    {
        // A finalizing run whose orphan step already committed (finalize_step=1).
        // Resuming finalize must not log (or delete) anything further.
        $this->db->exec("INSERT INTO files (full_path, directory, name, size_bytes, source, last_scanned_at, first_seen_at) VALUES
            ('/r/a.txt', '/r', 'a.txt', 1, 'learning', '2026-06-30 01:00:00', '2026-06-30 01:00:00')");
        $this->db->exec("INSERT INTO scan_runs (started_at, status, phase, source, scan_type, finalize_step, files_removed)
            VALUES ('2026-06-30 02:00:00', 'running', 'finalizing', 'learning', 'incremental', 1, 7)");
        $runId = (int)$this->db->lastInsertId();
        $this->db->prepare("INSERT INTO scan_dirs (run_id, source, directory, done, error) VALUES (?, 'learning', '/r', 1, NULL)")->execute([$runId]);

        $run = $this->db->query("SELECT * FROM scan_runs WHERE id = $runId")->fetch();
        $res = contentScanFinalize($this->db, $run, contentScanNormalizeConfig($this->config()));

        $this->assertTrue($res['complete']);
        $this->assertCount(0, $this->changeRows($runId, 'removed'));
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM files")->fetchColumn());
    }

    // ----- Retention -----------------------------------------------------

    public function testPruneDisabledByDefaultKeepsOldRows(): void
    {
        $this->db->exec("INSERT INTO scan_changes (run_id, source, change_type, full_path, logged_at)
            VALUES (1, 'learning', 'added', '/old/file.txt', '2020-01-01 00:00:00')");
        $this->makeFile('a.txt');

        contentScanRunOnce($this->db, $this->config());

        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM scan_changes WHERE full_path = '/old/file.txt'")->fetchColumn());
    }

    public function testPruneRemovesOnlyRowsOlderThanCutoffWhenEnabled(): void
    {
        $this->db->exec("INSERT INTO scan_changes (run_id, source, change_type, full_path, logged_at) VALUES
            (1, 'learning', 'added', '/ancient/file.txt', '2020-01-01 00:00:00'),
            (2, 'learning', 'added', '/recent/file.txt', '2026-06-15 00:00:00')");
        $this->makeFile('a.txt');

        contentScanRunOnce($this->db, $this->config(['prune_days' => 90]));

        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM scan_changes WHERE full_path = '/ancient/file.txt'")->fetchColumn());
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM scan_changes WHERE full_path = '/recent/file.txt'")->fetchColumn());
        // This run's own rows survive too.
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM scan_changes WHERE change_type = 'added' AND full_path LIKE '%a.txt'")->fetchColumn());
    }

    // ----- Summary (feeds the notification email) ------------------------

    public function testChangeSummaryCountsAndTopFolders(): void
    {
        $this->db->exec("INSERT INTO scan_runs (started_at, status, phase, source, scan_type)
            VALUES ('2026-06-30 02:00:00', 'completed', 'completed', 'learning', 'incremental')");
        $runId = (int)$this->db->lastInsertId();
        $ins = $this->db->prepare("INSERT INTO scan_changes (run_id, source, change_type, full_path, root_folder, logged_at)
            VALUES (?, 'learning', ?, ?, ?, '2026-06-30 02:30:00')");
        foreach ([['added', '/L/big/a', 'big'], ['added', '/L/big/b', 'big'], ['removed', '/L/big/c', 'big'],
                  ['updated', '/L/small/d', 'small'], ['removed', '/L/other/e', 'other']] as [$type, $path, $folder]) {
            $ins->execute([$runId, $type, $path, $folder]);
        }

        $summary = contentScanChangeSummary($this->db, $runId);

        $this->assertSame(2, $summary['added']);
        $this->assertSame(1, $summary['updated']);
        $this->assertSame(2, $summary['removed']);
        $this->assertSame(5, $summary['total']);
        $this->assertSame('big', $summary['top_folders'][0]['root_folder']);
        $this->assertSame(3, $summary['top_folders'][0]['changes']);
    }
}
