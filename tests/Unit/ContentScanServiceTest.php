<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PDO;
use DateTimeImmutable;

require_once __DIR__ . '/../../includes/content_scan_service.php';

/**
 * Tests for the resumable content inventory scan engine
 * (includes/content_scan_service.php).
 *
 * Each test builds a throwaway SQLite database and a temporary directory tree,
 * then drives contentScanRunOnce() the way the CLI does. Determinism for
 * multi-invocation resume is achieved with the max_dirs budget (one directory
 * per call) and a fixed clock.
 */
class ContentScanServiceTest extends TestCase
{
    private PDO $db;
    private string $dbPath;
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dbPath = sys_get_temp_dir() . '/content_scan_test_' . uniqid() . '.db';
        $this->db = new PDO('sqlite:' . $this->dbPath);
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->db->exec('PRAGMA journal_mode = WAL');

        $this->createBaseSchema();
        // Bring the schema up to the engine's expectations (scan_dirs,
        // scan_runs.phase, orphan index) so test-body seed INSERTs can set phase.
        contentScanEnsureSchema($this->db);

        $this->root = sys_get_temp_dir() . '/content_scan_root_' . uniqid();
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

    // ----- Helpers -------------------------------------------------------

    private function createBaseSchema(): void
    {
        // Mirrors the "existing" content inventory schema; contentScanEnsureSchema()
        // adds scan_dirs, scan_runs.phase and the orphan index on top.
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
        $this->db->exec("CREATE INDEX idx_files_directory ON files(directory)");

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

        // Mirror production's deletion_queue: file_id has a foreign key to
        // files(id) (see migrate_learning_inventory_deletion_queue.php), which
        // orphan removal must respect.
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
            'source'    => 'learning',
            'scan_root' => $this->root,
            'force'     => true,
            'max_seconds' => 60,
            'now'       => new DateTimeImmutable('2026-06-30 02:00:00'),
        ], $overrides);
    }

    private function fileCount(): int
    {
        return (int)$this->db->query("SELECT COUNT(*) FROM files")->fetchColumn();
    }

    /**
     * Drive runOnce until the run completes, mirroring the frequent-cadence
     * driver. Returns the number of invocations.
     *
     * @param array<string,mixed> $config
     */
    private function runToCompletion(array $config, int $maxCalls = 200): int
    {
        $calls = 0;
        while ($calls < $maxCalls) {
            $calls++;
            $res = contentScanRunOnce($this->db, $config);
            // Mirror the CLI --loop driver: force/full only on the first call,
            // then resume the in-progress run instead of abandoning it.
            $config['force'] = false;
            $config['scan_type'] = 'incremental';
            if (($res['action'] ?? '') === 'completed') {
                return $calls;
            }
            if (in_array($res['action'] ?? '', ['noop', 'dry_run'], true)) {
                return $calls;
            }
        }
        $this->fail("Run did not complete within {$maxCalls} invocations");
    }

    // ----- Tests ---------------------------------------------------------

    public function testSinglePassScanInsertsAllFilesAndCompletes(): void
    {
        $this->makeFile('a.txt');
        $this->makeFile('sub/b.pdf');
        $this->makeFile('sub/deep/c.docx');

        $res = contentScanRunOnce($this->db, $this->config());

        $this->assertSame('completed', $res['action']);
        $this->assertSame(3, $this->fileCount());
        $this->assertSame('completed', $this->db->query("SELECT status FROM scan_runs")->fetchColumn());

        // Summary tables built.
        $this->assertGreaterThan(0, (int)$this->db->query("SELECT COUNT(*) FROM summary_by_extension")->fetchColumn());
    }

    public function testResumeAcrossManyInvocations(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->makeFile("dir{$i}/file{$i}.txt");
        }

        // One directory per invocation forces multi-pass resume.
        $calls = $this->runToCompletion($this->config(['max_dirs' => 1]));

        $this->assertGreaterThan(1, $calls, 'Expected multiple invocations');
        $this->assertSame(6, $this->fileCount());
        $this->assertSame('completed', $this->db->query("SELECT status FROM scan_runs ORDER BY id DESC LIMIT 1")->fetchColumn());
        // Worklist cleaned up on completion.
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM scan_dirs")->fetchColumn());
    }

    public function testNoDuplicateRowsWhenResumedDirectoryReprocessed(): void
    {
        $this->makeFile('a.txt');
        $this->makeFile('b.txt');

        // First run completes.
        $this->runToCompletion($this->config(['max_dirs' => 1]));
        $this->assertSame(2, $this->fileCount());

        // A second full run (next day) must not create duplicates.
        $this->runToCompletion($this->config(['max_dirs' => 1, 'now' => new DateTimeImmutable('2026-07-01 02:00:00')]));
        $this->assertSame(2, $this->fileCount());
    }

    public function testUnchangedFilePreservesFirstSeenAndCountsUnchanged(): void
    {
        $this->makeFile('a.txt', 'x', 1_700_000_000);

        contentScanRunOnce($this->db, $this->config(['now' => new DateTimeImmutable('2026-06-30 02:00:00')]));
        $firstSeen = $this->db->query("SELECT first_seen_at FROM files WHERE name='a.txt'")->fetchColumn();

        // Re-scan a day later, file untouched.
        $res = contentScanRunOnce($this->db, $this->config(['now' => new DateTimeImmutable('2026-07-01 02:00:00')]));

        $this->assertSame(0, $res['run_totals']['files_added']);
        $this->assertSame($firstSeen, $this->db->query("SELECT first_seen_at FROM files WHERE name='a.txt'")->fetchColumn());
    }

    public function testChangedFileIsUpdated(): void
    {
        $path = $this->makeFile('a.txt', 'small', 1_700_000_000);
        contentScanRunOnce($this->db, $this->config(['now' => new DateTimeImmutable('2026-06-30 02:00:00')]));

        // Grow the file and bump mtime.
        file_put_contents($path, 'a much larger body of content');
        touch($path, 1_700_100_000);

        $res = contentScanRunOnce($this->db, $this->config(['now' => new DateTimeImmutable('2026-07-01 02:00:00')]));

        $this->assertSame(1, $res['run_totals']['files_updated']);
        $this->assertSame(29, (int)$this->db->query("SELECT size_bytes FROM files WHERE name='a.txt'")->fetchColumn());
    }

    public function testOrphanRemovedWhenFileDeletedFromDisk(): void
    {
        $keep = $this->makeFile('keep.txt');
        $gone = $this->makeFile('gone.txt');

        contentScanRunOnce($this->db, $this->config(['now' => new DateTimeImmutable('2026-06-30 02:00:00')]));
        $this->assertSame(2, $this->fileCount());

        unlink($gone);
        $res = contentScanRunOnce($this->db, $this->config(['now' => new DateTimeImmutable('2026-07-01 02:00:00')]));

        $this->assertSame(1, $this->fileCount());
        $this->assertSame('keep.txt', $this->db->query("SELECT name FROM files")->fetchColumn());
        $this->assertSame(1, $res['run_totals']['files_removed']);
    }

    public function testWholeDirectoryRemovalRemovesItsFiles(): void
    {
        $this->makeFile('keep/a.txt');
        $this->makeFile('drop/b.txt');
        $this->makeFile('drop/c.txt');

        contentScanRunOnce($this->db, $this->config(['now' => new DateTimeImmutable('2026-06-30 02:00:00')]));
        $this->assertSame(3, $this->fileCount());

        $this->rmrf($this->root . '/drop');
        contentScanRunOnce($this->db, $this->config(['now' => new DateTimeImmutable('2026-07-01 02:00:00')]));

        $this->assertSame(1, $this->fileCount());
        $this->assertSame('keep', $this->db->query("SELECT root_folder FROM files")->fetchColumn());
    }

    public function testQueuedFileNotRemovedEvenWhenGone(): void
    {
        $keep = $this->makeFile('keep.txt');
        $queued = $this->makeFile('queued.txt');

        contentScanRunOnce($this->db, $this->config(['now' => new DateTimeImmutable('2026-06-30 02:00:00')]));
        // Mark queued.txt as being in the deletion pipeline.
        $this->db->prepare("UPDATE files SET queue_status = 'flagged' WHERE name = 'queued.txt'")->execute();

        unlink($queued);
        contentScanRunOnce($this->db, $this->config(['now' => new DateTimeImmutable('2026-07-01 02:00:00')]));

        // queued.txt is protected from orphan removal.
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM files WHERE name='queued.txt'")->fetchColumn());
    }

    public function testTrashedPathsAreSkipped(): void
    {
        $this->makeFile('a.txt');
        $trashPath = $this->makeFile('trash-me.txt');
        $this->db->prepare("INSERT INTO deletion_queue (file_id, original_path, status, source) VALUES (0, ?, 'approved', 'learning')")
                 ->execute([$trashPath]);

        contentScanRunOnce($this->db, $this->config());

        $this->assertSame(1, $this->fileCount());
        $this->assertSame('a.txt', $this->db->query("SELECT name FROM files")->fetchColumn());
    }

    public function testJunkAndDeadTechClassification(): void
    {
        $this->makeFile('Thumbs.db');
        $this->makeFile('movie.swf');
        $this->makeFile('normal.txt');

        contentScanRunOnce($this->db, $this->config());

        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM files WHERE is_junk = 1")->fetchColumn());
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM files WHERE is_dead_tech = 1")->fetchColumn());
    }

    public function testDailyGateNoopWhenAlreadyRanToday(): void
    {
        $this->makeFile('a.txt');
        // A completed run earlier today.
        $this->db->exec("INSERT INTO scan_runs (started_at, completed_at, status, phase, source, scan_type)
            VALUES ('2026-06-30 02:00:00', '2026-06-30 02:05:00', 'completed', 'completed', 'learning', 'incremental')");

        $res = contentScanRunOnce($this->db, $this->config(['force' => false, 'now' => new DateTimeImmutable('2026-06-30 14:00:00')]));

        $this->assertSame('noop', $res['action']);
        $this->assertSame(0, $this->fileCount());
    }

    public function testDailyGateStartsFreshTheNextDay(): void
    {
        $this->makeFile('a.txt');
        $this->db->exec("INSERT INTO scan_runs (started_at, completed_at, status, phase, source, scan_type)
            VALUES ('2026-06-30 02:00:00', '2026-06-30 02:05:00', 'completed', 'completed', 'learning', 'incremental')");

        $res = contentScanRunOnce($this->db, $this->config(['force' => false, 'now' => new DateTimeImmutable('2026-07-01 02:01:00')]));

        $this->assertContains($res['action'], ['started', 'completed']);
        $this->assertSame(1, $this->fileCount());
    }

    public function testDailyGateNoopBeforeTriggerHour(): void
    {
        $this->makeFile('a.txt');
        $res = contentScanRunOnce($this->db, $this->config(['force' => false, 'now' => new DateTimeImmutable('2026-06-30 01:30:00')]));
        $this->assertSame('noop', $res['action']);
    }

    public function testStaleRunIsAbandonedAndFreshStarts(): void
    {
        $this->makeFile('a.txt');
        // A run stuck 'running' for 5 hours.
        $this->db->exec("INSERT INTO scan_runs (started_at, status, phase, source, scan_type)
            VALUES ('2026-06-30 02:00:00', 'running', 'scanning', 'learning', 'incremental')");

        $res = contentScanRunOnce($this->db, $this->config(['force' => false, 'stale_hours' => 3, 'now' => new DateTimeImmutable('2026-06-30 07:30:00')]));

        // The wedged run is abandoned and a fresh pass runs to completion.
        $this->assertSame('abandoned', $this->db->query("SELECT status FROM scan_runs WHERE id = 1")->fetchColumn());
        $this->assertContains($res['action'], ['started', 'completed']);
        $this->assertSame(1, $this->fileCount());
    }

    public function testInProgressRunResumesRegardlessOfTime(): void
    {
        $this->makeFile('dir0/a.txt');
        $this->makeFile('dir1/b.txt');

        // Start a run (max_dirs=1 leaves it in-progress), then resume at a time
        // that would NOT trigger a fresh pass (mid-afternoon, not the gate).
        $first = contentScanRunOnce($this->db, $this->config(['force' => true, 'max_dirs' => 1, 'now' => new DateTimeImmutable('2026-06-30 02:00:00')]));
        $this->assertSame('running', $this->db->query("SELECT status FROM scan_runs WHERE id = {$first['run_id']}")->fetchColumn());

        // force=false so only an in-progress run would be picked up. 30 minutes
        // later: past the fresh-pass gate (a run already started today) but well
        // within the stale window, so the engine must resume the same run.
        $res = contentScanRunOnce($this->db, $this->config(['force' => false, 'max_dirs' => 1, 'now' => new DateTimeImmutable('2026-06-30 02:30:00')]));
        $this->assertContains($res['action'], ['resumed', 'completed']);
        $this->assertSame($first['run_id'], $res['run_id']);
    }

    public function testFinalizeIsIdempotent(): void
    {
        $this->makeFile('a.txt');
        $this->makeFile('b.txt');
        contentScanRunOnce($this->db, $this->config());

        $run = $this->db->query("SELECT * FROM scan_runs ORDER BY id DESC LIMIT 1")->fetch();
        $config = contentScanNormalizeConfig($this->config());

        // Re-running finalize must not error or change the file set.
        $res = contentScanFinalize($this->db, $run, $config);
        $this->assertNull($res['error']);
        $this->assertSame(2, $this->fileCount());
    }

    public function testDryRunWritesNothing(): void
    {
        $this->makeFile('a.txt');
        $this->makeFile('sub/b.txt');

        $res = contentScanRunOnce($this->db, $this->config(['dry_run' => true]));

        $this->assertSame('dry_run', $res['action']);
        $this->assertSame(2, $res['scanned']);
        $this->assertSame(0, $this->fileCount());
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM scan_runs")->fetchColumn());
    }

    public function testEmptyRootCompletesCleanly(): void
    {
        $res = contentScanRunOnce($this->db, $this->config());
        $this->assertSame('completed', $res['action']);
        $this->assertSame(0, $this->fileCount());
    }

    public function testRootFilesGetRootFilesBucket(): void
    {
        $this->makeFile('top.txt');
        contentScanRunOnce($this->db, $this->config());
        $this->assertSame('(root files)', $this->db->query("SELECT root_folder FROM files WHERE name='top.txt'")->fetchColumn());
    }

    // ----- Crash-safety / data-loss regression tests -----

    public function testEmptyWorklistIsReseededNotTreatedAsCompleteWipe(): void
    {
        // A file that exists on disk and MUST end up in the inventory.
        $this->makeFile('a.txt');

        // Simulate a crash between the scan_runs insert and the worklist seed:
        // a running, scanning-phase run with ZERO scan_dirs rows.
        $this->db->exec("INSERT INTO scan_runs (started_at, status, phase, source, scan_type, last_progress_at)
            VALUES ('2026-06-30 02:00:00', 'running', 'scanning', 'learning', 'incremental', '2026-06-30 02:00:00')");
        $runId = (int)$this->db->lastInsertId();
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM scan_dirs WHERE run_id = $runId")->fetchColumn());

        $res = contentScanRunOnce($this->db, $this->config([
            'force' => false, 'now' => new DateTimeImmutable('2026-06-30 02:30:00'),
        ]));

        // The empty worklist must be re-seeded and the real file scanned — NOT
        // treated as "nothing on disk" and finalized into a wipe.
        $this->assertSame($runId, $res['run_id']);
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM files WHERE name = 'a.txt'")->fetchColumn());
        $this->assertSame('completed', $res['action']);
    }

    public function testFinalizeSkipsOrphanRemovalWhenADirectoryErrored(): void
    {
        // Two rows stamped BEFORE the run — they would be orphans if not seen.
        $this->db->exec("INSERT INTO files (full_path, directory, name, size_bytes, source, last_scanned_at, first_seen_at) VALUES
            ('/r/a.txt', '/r', 'a.txt', 1, 'learning', '2026-06-30 01:00:00', '2026-06-30 01:00:00'),
            ('/r/sub/b.txt', '/r/sub', 'b.txt', 1, 'learning', '2026-06-30 01:00:00', '2026-06-30 01:00:00')");
        $this->db->exec("INSERT INTO scan_runs (started_at, status, phase, source, scan_type)
            VALUES ('2026-06-30 02:00:00', 'running', 'finalizing', 'learning', 'incremental')");
        $runId = (int)$this->db->lastInsertId();
        // One directory was marked done WITH an error (e.g. transient unreadable).
        $this->db->prepare("INSERT INTO scan_dirs (run_id, source, directory, done, error) VALUES (?, 'learning', '/r', 1, 'unreadable: EACCES')")
                 ->execute([$runId]);

        $run = $this->db->query("SELECT * FROM scan_runs WHERE id = $runId")->fetch();
        $res = contentScanFinalize($this->db, $run, contentScanNormalizeConfig($this->config()));

        // Orphan removal skipped — both still-present rows survive.
        $this->assertSame(1, $res['dir_errors']);
        $this->assertSame(0, $res['removed']);
        $this->assertSame(2, $this->fileCount());
        $this->assertStringContainsString('orphan removal skipped', (string)$this->db->query("SELECT error_message FROM scan_runs WHERE id = $runId")->fetchColumn());
    }

    public function testCompletedRunTotalsAreScopedToItsSource(): void
    {
        // Two files on disk, scanned as 'learning'.
        $this->makeFile('a.txt');
        $this->makeFile('b.txt');
        // Pre-existing rows for ANOTHER source that must NOT inflate this run's totals.
        $this->db->exec("INSERT INTO files (full_path, directory, name, size_bytes, source, last_scanned_at, first_seen_at) VALUES
            ('/pub/x.txt', '/pub', 'x.txt', 999, 'public', '2026-06-01 00:00:00', '2026-06-01 00:00:00'),
            ('/pub/y.txt', '/pub', 'y.txt', 999, 'public', '2026-06-01 00:00:00', '2026-06-01 00:00:00'),
            ('/pub/z.txt', '/pub', 'z.txt', 999, 'public', '2026-06-01 00:00:00', '2026-06-01 00:00:00')");

        $res = contentScanRunOnce($this->db, $this->config()); // source=learning

        $this->assertSame('completed', $res['action']);
        // total_files counts only this run's source (2 learning), not all 5 rows.
        $this->assertSame(2, (int)$this->db->query("SELECT total_files FROM scan_runs WHERE status='completed'")->fetchColumn());
        $this->assertSame(2, $res['run_totals']['total_files']);
        // Size excludes the 999-byte public rows.
        $this->assertLessThan(999, (int)$this->db->query("SELECT total_size_bytes FROM scan_runs WHERE status='completed'")->fetchColumn());
    }

    public function testFinalizeRemovesOrphansWhenNoDirectoryErrored(): void
    {
        // a.txt was seen this run (stamped run_ts); b.txt is a real orphan (older).
        $this->db->exec("INSERT INTO files (full_path, directory, name, size_bytes, source, last_scanned_at, first_seen_at) VALUES
            ('/r/a.txt', '/r', 'a.txt', 1, 'learning', '2026-06-30 02:00:00', '2026-06-30 01:00:00'),
            ('/r/b.txt', '/r', 'b.txt', 1, 'learning', '2026-06-30 01:00:00', '2026-06-30 01:00:00')");
        $this->db->exec("INSERT INTO scan_runs (started_at, status, phase, source, scan_type)
            VALUES ('2026-06-30 02:00:00', 'running', 'finalizing', 'learning', 'incremental')");
        $runId = (int)$this->db->lastInsertId();
        $this->db->prepare("INSERT INTO scan_dirs (run_id, source, directory, done, error) VALUES (?, 'learning', '/r', 1, NULL)")
                 ->execute([$runId]);

        $run = $this->db->query("SELECT * FROM scan_runs WHERE id = $runId")->fetch();
        $res = contentScanFinalize($this->db, $run, contentScanNormalizeConfig($this->config()));

        $this->assertSame(0, $res['dir_errors']);
        $this->assertSame(1, $res['removed']);
        $this->assertSame('a.txt', $this->db->query("SELECT name FROM files")->fetchColumn());
    }

    public function testProgressingRunNotAbandonedDespiteOldStartedAt(): void
    {
        $this->makeFile('a.txt');
        // Started 4h ago, but made progress 20 minutes ago (heartbeat).
        $this->db->exec("INSERT INTO scan_runs (started_at, status, phase, source, scan_type, last_progress_at)
            VALUES ('2026-06-30 02:00:00', 'running', 'scanning', 'learning', 'incremental', '2026-06-30 05:40:00')");
        $runId = (int)$this->db->lastInsertId();
        $this->db->prepare("INSERT INTO scan_dirs (run_id, source, directory, done) VALUES (?, 'learning', ?, 0)")
                 ->execute([$runId, $this->root]);

        // age = 4h (> stale 3h) but idle = 20min (< 3h) → must resume, not abandon.
        $res = contentScanRunOnce($this->db, $this->config([
            'force' => false, 'stale_hours' => 3, 'now' => new DateTimeImmutable('2026-06-30 06:00:00'),
        ]));

        $this->assertSame($runId, $res['run_id']);
        $this->assertNotSame('abandoned', $this->db->query("SELECT status FROM scan_runs WHERE id = $runId")->fetchColumn());
        $this->assertContains($res['action'], ['resumed', 'completed']);
    }

    public function testForceAbandonsInProgressRunAndStartsFresh(): void
    {
        $this->makeFile('dir0/a.txt');
        $this->makeFile('dir1/b.txt');

        $first = contentScanRunOnce($this->db, $this->config([
            'force' => true, 'max_dirs' => 1, 'now' => new DateTimeImmutable('2026-06-30 02:00:00'),
        ]));
        $this->assertSame('running', $this->db->query("SELECT status FROM scan_runs WHERE id = {$first['run_id']}")->fetchColumn());

        // A new forced pass supersedes the in-progress run.
        $second = contentScanRunOnce($this->db, $this->config([
            'force' => true, 'now' => new DateTimeImmutable('2026-06-30 02:05:00'),
        ]));

        $this->assertNotSame($first['run_id'], $second['run_id']);
        $this->assertSame('abandoned', $this->db->query("SELECT status FROM scan_runs WHERE id = {$first['run_id']}")->fetchColumn());
        $this->assertSame(2, $this->fileCount());
    }

    public function testBatchSubCommitProcessesDirectoryWithoutDoubleCounting(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->makeFile("f{$i}.txt");
        }
        // batch=2 forces mid-directory sub-commits (commit at 2, 4, then final).
        $res = contentScanRunOnce($this->db, $this->config(['batch' => 2]));

        $this->assertSame('completed', $res['action']);
        $this->assertSame(5, $this->fileCount());
        $this->assertSame(5, $res['run_totals']['files_added']);
    }

    public function testOrphanRemovedEvenWhenTwoRunsShareTheSameSecond(): void
    {
        $this->makeFile('keep.txt');
        $gone = $this->makeFile('gone.txt');
        $now = new DateTimeImmutable('2026-06-30 02:00:00');

        contentScanRunOnce($this->db, $this->config(['now' => $now]));
        unlink($gone);

        // A forced re-scan in the SAME wall-clock second must still remove the
        // now-deleted file (the run boundary is bumped past existing stamps).
        contentScanRunOnce($this->db, $this->config(['now' => $now, 'force' => true]));

        $this->assertSame(1, $this->fileCount());
        $this->assertSame('keep.txt', $this->db->query("SELECT name FROM files")->fetchColumn());
    }

    public function testSymlinkedDirectoryIsNotFollowed(): void
    {
        $this->makeFile('real/a.txt');
        $this->makeFile('target/b.txt');
        if (!@symlink($this->root . '/target', $this->root . '/real/link')) {
            $this->markTestSkipped('symlinks not supported on this filesystem');
        }

        contentScanRunOnce($this->db, $this->config());

        // b.txt is inventoried once (via target/), not again through the symlink.
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM files WHERE name = 'b.txt'")->fetchColumn());
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM files WHERE directory LIKE '%/link%'")->fetchColumn());
    }

    // ----- Finalize: per-source, collision-proof, resumable (prod wedge fix) -----

    public function testFinalizeCollapsesNullAndEmptyExtensionsWithoutPrimaryKeyCollision(): void
    {
        // Legacy CSV-imported rows can carry a NULL extension; the live scanner
        // writes ''. The summary rebuild maps BOTH to '(none)', so a naive
        // GROUP BY on the raw extension emits two '(none)' rows and violates the
        // summary_by_extension (source, extension) primary key — aborting finalize
        // and wedging the run. They must collapse into a single '(none)' row.
        $this->db->exec("INSERT INTO files (full_path, directory, name, extension, size_bytes, source, last_scanned_at, first_seen_at) VALUES
            ('/r/legacy', '/r', 'legacy', NULL, 10, 'learning', '2026-06-30 02:00:00', '2026-06-30 02:00:00'),
            ('/r/noext',  '/r', 'noext',  '',   20, 'learning', '2026-06-30 02:00:00', '2026-06-30 02:00:00')");
        $this->db->exec("INSERT INTO scan_runs (started_at, status, phase, source, scan_type)
            VALUES ('2026-06-30 02:00:00', 'running', 'finalizing', 'learning', 'incremental')");
        $runId = (int)$this->db->lastInsertId();
        $this->db->prepare("INSERT INTO scan_dirs (run_id, source, directory, done, error) VALUES (?, 'learning', '/r', 1, NULL)")
                 ->execute([$runId]);

        $run = $this->db->query("SELECT * FROM scan_runs WHERE id = $runId")->fetch();
        $res = contentScanFinalize($this->db, $run, contentScanNormalizeConfig($this->config()));

        $this->assertNull($res['error'], 'finalize must not throw on NULL + empty extension');
        $this->assertTrue($res['complete']);
        $row = $this->db->query("SELECT file_count, total_size_bytes FROM summary_by_extension WHERE source='learning' AND extension='(none)'")->fetch();
        $this->assertSame(2, (int)$row['file_count']);
        $this->assertSame(30, (int)$row['total_size_bytes']);
    }

    public function testFinalizeRebuildIsScopedToScannedSourceLeavingOtherSourcesIntact(): void
    {
        // A public summary row with NO backing public files. A GLOBAL rebuild
        // (DELETE with no WHERE, then INSERT ... GROUP BY source over all files)
        // would drop it — nothing regenerates it. A per-source learning rebuild
        // must leave other sources' summary rows untouched.
        $this->db->exec("INSERT INTO summary_by_extension (source, extension, file_count, total_size_bytes)
            VALUES ('public', '.pdf', 42, 4200)");
        $this->makeFile('a.txt');

        $res = contentScanRunOnce($this->db, $this->config()); // source=learning
        $this->assertSame('completed', $res['action']);

        $this->assertSame(42, (int)$this->db->query("SELECT file_count FROM summary_by_extension WHERE source='public' AND extension='.pdf'")->fetchColumn());
        $this->assertGreaterThan(0, (int)$this->db->query("SELECT COUNT(*) FROM summary_by_extension WHERE source='learning'")->fetchColumn());
    }

    public function testFinalizeResumeSkipsAlreadyCommittedOrphanStep(): void
    {
        // a.txt present (stamped this run); b.txt would be a removable orphan.
        $this->db->exec("INSERT INTO files (full_path, directory, name, size_bytes, source, last_scanned_at, first_seen_at) VALUES
            ('/r/a.txt', '/r', 'a.txt', 1, 'learning', '2026-06-30 02:00:00', '2026-06-30 01:00:00'),
            ('/r/b.txt', '/r', 'b.txt', 1, 'learning', '2026-06-30 01:00:00', '2026-06-30 01:00:00')");
        // A finalizing run that already committed its orphan step (finalize_step=1)
        // and recorded a removed count. A resume must NOT re-run orphan removal.
        $this->db->exec("INSERT INTO scan_runs (started_at, status, phase, source, scan_type, finalize_step, files_removed)
            VALUES ('2026-06-30 02:00:00', 'running', 'finalizing', 'learning', 'incremental', 1, 7)");
        $runId = (int)$this->db->lastInsertId();
        $this->db->prepare("INSERT INTO scan_dirs (run_id, source, directory, done, error) VALUES (?, 'learning', '/r', 1, NULL)")
                 ->execute([$runId]);

        $run = $this->db->query("SELECT * FROM scan_runs WHERE id = $runId")->fetch();
        $res = contentScanFinalize($this->db, $run, contentScanNormalizeConfig($this->config()));

        $this->assertTrue($res['complete']);
        // Orphan step skipped: b.txt survives and the recorded removed count is preserved.
        $this->assertSame(2, $this->fileCount());
        $this->assertSame(7, (int)$this->db->query("SELECT files_removed FROM scan_runs WHERE id = $runId")->fetchColumn());
        $this->assertSame('completed', $this->db->query("SELECT status FROM scan_runs WHERE id = $runId")->fetchColumn());
    }

    public function testPerDirectoryPreloadUsesCompositeIndexNotSourceScan(): void
    {
        // Regression guard: the per-directory preload (WHERE directory = ? AND
        // source = ?) runs once per directory (~11k times in prod). With only a
        // low-cardinality source index present, the planner picks it and rescans
        // the whole source on every directory — the ~70x scan slowdown. The
        // (directory, source) composite index added by contentScanEnsureSchema
        // must be chosen instead, resolving both equality predicates.
        $this->db->exec("CREATE INDEX IF NOT EXISTS idx_files_source ON files(source)");
        contentScanEnsureSchema($this->db); // ensures idx_files_directory_source

        // Seed enough rows across many directories for a realistic plan.
        $this->db->beginTransaction();
        $ins = $this->db->prepare("INSERT INTO files (full_path, directory, name, source, size_bytes, modified_at, last_scanned_at, first_seen_at)
            VALUES (?, ?, ?, 'learning', 1, '2026-01-01 00:00:00', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        for ($d = 0; $d < 200; $d++) {
            for ($f = 0; $f < 10; $f++) {
                $ins->execute(["/L/d$d/f$f", "/L/d$d", "f$f"]);
            }
        }
        $this->db->commit();

        $plan = '';
        foreach ($this->db->query("EXPLAIN QUERY PLAN SELECT full_path, modified_at, size_bytes FROM files WHERE directory = '/L/d100' AND source = 'learning'") as $r) {
            $plan .= $r['detail'] . "\n";
        }

        $this->assertStringContainsString('idx_files_directory_source', $plan, "preload must use the (directory, source) index; plan was: $plan");
        // Must NOT fall back to scanning via the source-only index.
        $this->assertStringNotContainsString('USING INDEX idx_files_source ', $plan, "preload must not scan the whole source; plan was: $plan");
    }

    public function testFinalizeOrphanRemovalDoesNotViolateDeletionQueueForeignKey(): void
    {
        // Reproduce production: deletion_queue.file_id has a FK to files(id) (see
        // the base schema) and foreign_keys enforcement is ON (secondary_db.php
        // enables it in prod). A file flagged then rejected keeps its
        // deletion_queue row but has queue_status = NULL; if it later vanishes from
        // disk it becomes an orphan. Orphan removal must not blow up on the FK.
        $this->db->exec('PRAGMA foreign_keys = ON');

        // 501 = orphan still referenced by a (rejected) deletion_queue row -> must be kept.
        // 502 = a plain orphan with no queue reference -> must be removed.
        $this->db->exec("INSERT INTO files (id, full_path, directory, name, size_bytes, source, last_scanned_at, first_seen_at, queue_status) VALUES
            (501, '/r/ghost.txt',  '/r', 'ghost.txt',  1, 'learning', '2026-06-30 01:00:00', '2026-06-30 01:00:00', NULL),
            (502, '/r/plain.txt',  '/r', 'plain.txt',  1, 'learning', '2026-06-30 01:00:00', '2026-06-30 01:00:00', NULL)");
        $this->db->exec("INSERT INTO deletion_queue (file_id, original_path, status, source) VALUES (501, '/r/ghost.txt', 'rejected', 'learning')");

        $this->db->exec("INSERT INTO scan_runs (started_at, status, phase, source, scan_type)
            VALUES ('2026-06-30 02:00:00', 'running', 'finalizing', 'learning', 'incremental')");
        $runId = (int)$this->db->lastInsertId();
        $this->db->prepare("INSERT INTO scan_dirs (run_id, source, directory, done, error) VALUES (?, 'learning', '/r', 1, NULL)")->execute([$runId]);

        $run = $this->db->query("SELECT * FROM scan_runs WHERE id = $runId")->fetch();
        $res = contentScanFinalize($this->db, $run, contentScanNormalizeConfig($this->config()));

        $this->assertNull($res['error'], 'finalize must not fail on the deletion_queue foreign key');
        $this->assertTrue($res['complete']);
        // The queue-referenced orphan is preserved; the plain orphan is removed.
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM files WHERE id = 501")->fetchColumn());
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM files WHERE id = 502")->fetchColumn());
        $this->assertSame(1, $res['removed']);
    }
}
