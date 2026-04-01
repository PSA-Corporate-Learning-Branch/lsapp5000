<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PDO;

class ContentInventoryTest extends TestCase
{
    private PDO $db;
    private string $dbPath;

    protected function setUp(): void
    {
        parent::setUp();

        require_once __DIR__ . '/../../includes/config.php';

        // Use a temporary database for tests
        $this->dbPath = sys_get_temp_dir() . '/learning_inventory_test_' . uniqid() . '.db';
        if (!defined('LEARNING_INVENTORY_DB_PATH_TEST')) {
            define('LEARNING_INVENTORY_DB_PATH_TEST', $this->dbPath);
        }

        $this->db = new PDO('sqlite:' . $this->dbPath);
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->db->exec('PRAGMA journal_mode = WAL');
        $this->db->exec('PRAGMA foreign_keys = ON');

        $this->createSchema();
    }

    protected function tearDown(): void
    {
        unset($this->db);
        if (file_exists($this->dbPath)) {
            unlink($this->dbPath);
        }
        parent::tearDown();
    }

    private function createSchema(): void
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
            source TEXT NOT NULL DEFAULT 'learning'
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

        $this->db->exec("CREATE TABLE summary_by_extension (
            source TEXT NOT NULL, extension TEXT NOT NULL, file_count INTEGER NOT NULL, total_size_bytes INTEGER NOT NULL, PRIMARY KEY (source, extension)
        )");
        $this->db->exec("CREATE TABLE summary_by_folder (
            source TEXT NOT NULL, root_folder TEXT NOT NULL, file_count INTEGER NOT NULL, total_size_bytes INTEGER NOT NULL, PRIMARY KEY (source, root_folder)
        )");
        $this->db->exec("CREATE TABLE summary_by_modified_year (
            source TEXT NOT NULL, modified_year TEXT NOT NULL, file_count INTEGER NOT NULL, total_size_bytes INTEGER NOT NULL, PRIMARY KEY (source, modified_year)
        )");
        $this->db->exec("CREATE TABLE summary_by_accessed_year (
            source TEXT NOT NULL, accessed_year TEXT NOT NULL, file_count INTEGER NOT NULL, total_size_bytes INTEGER NOT NULL, PRIMARY KEY (source, accessed_year)
        )");

        // Deletion queue tables
        $this->db->exec("ALTER TABLE files ADD COLUMN queue_status TEXT");

        $this->db->exec("CREATE TABLE deletion_queue (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            file_id INTEGER NOT NULL,
            original_path TEXT NOT NULL,
            trash_path TEXT,
            size_bytes INTEGER NOT NULL DEFAULT 0,
            status TEXT NOT NULL DEFAULT 'pending'
                CHECK(status IN ('pending','approved','rejected','completed','failed')),
            reason TEXT,
            flagged_by TEXT NOT NULL,
            flagged_at TEXT NOT NULL DEFAULT (datetime('now')),
            reviewed_by TEXT,
            reviewed_at TEXT,
            completed_at TEXT,
            error_message TEXT,
            batch_id TEXT,
            source TEXT,
            FOREIGN KEY (file_id) REFERENCES files(id)
        )");
    }

    private function insertFile(array $overrides = []): void
    {
        $defaults = [
            'full_path' => 'E:\\Learning\\test\\file.txt',
            'directory' => 'E:\\Learning\\test',
            'name' => 'file.txt',
            'extension' => '.txt',
            'size_bytes' => 1024,
            'created_at' => '2024-01-15 10:00:00',
            'modified_at' => '2024-06-20 14:30:00',
            'accessed_at' => '2025-01-10 09:00:00',
            'root_folder' => 'test',
            'depth' => 1,
            'is_junk' => 0,
            'is_dead_tech' => 0,
        ];
        $data = array_merge($defaults, $overrides);

        $this->db->prepare("INSERT INTO files (full_path, directory, name, extension, size_bytes, created_at, modified_at, accessed_at, root_folder, depth, is_junk, is_dead_tech) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute(array_values($data));
    }

    // ----- Schema Tests -----

    public function testFilesTableExists(): void
    {
        $tables = $this->db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='files'")->fetchColumn();
        $this->assertEquals('files', $tables);
    }

    public function testScanRunsTableExists(): void
    {
        $tables = $this->db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='scan_runs'")->fetchColumn();
        $this->assertEquals('scan_runs', $tables);
    }

    public function testSummaryTablesExist(): void
    {
        $expected = ['summary_by_extension', 'summary_by_folder', 'summary_by_modified_year', 'summary_by_accessed_year'];
        foreach ($expected as $table) {
            $result = $this->db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='$table'")->fetchColumn();
            $this->assertEquals($table, $result, "Table $table should exist");
        }
    }

    // ----- File Insert/Query Tests -----

    public function testInsertAndRetrieveFile(): void
    {
        $this->insertFile();

        $file = $this->db->query("SELECT * FROM files WHERE name = 'file.txt'")->fetch();
        $this->assertNotFalse($file);
        $this->assertEquals('file.txt', $file['name']);
        $this->assertEquals('.txt', $file['extension']);
        $this->assertEquals(1024, $file['size_bytes']);
        $this->assertEquals('test', $file['root_folder']);
    }

    public function testUniquePathConstraint(): void
    {
        $this->insertFile();

        $this->expectException(\PDOException::class);
        $this->insertFile(); // Same path — should fail
    }

    public function testJunkFlagFiltering(): void
    {
        $this->insertFile(['full_path' => 'E:\\Learning\\a.txt', 'name' => 'a.txt', 'is_junk' => 0]);
        $this->insertFile(['full_path' => 'E:\\Learning\\Thumbs.db', 'name' => 'Thumbs.db', 'is_junk' => 1]);
        $this->insertFile(['full_path' => 'E:\\Learning\\.DS_Store', 'name' => '.DS_Store', 'is_junk' => 1]);

        $junkCount = (int)$this->db->query("SELECT COUNT(*) FROM files WHERE is_junk = 1")->fetchColumn();
        $this->assertEquals(2, $junkCount);
    }

    public function testDeadTechFlagFiltering(): void
    {
        $this->insertFile(['full_path' => 'E:\\Learning\\a.html', 'extension' => '.html', 'is_dead_tech' => 0]);
        $this->insertFile(['full_path' => 'E:\\Learning\\b.swf', 'extension' => '.swf', 'is_dead_tech' => 1]);
        $this->insertFile(['full_path' => 'E:\\Learning\\c.flv', 'extension' => '.flv', 'is_dead_tech' => 1]);

        $deadCount = (int)$this->db->query("SELECT COUNT(*) FROM files WHERE is_dead_tech = 1")->fetchColumn();
        $this->assertEquals(2, $deadCount);
    }

    // ----- Summary Table Tests -----

    public function testSummaryByExtension(): void
    {
        $this->insertFile(['full_path' => 'E:\\Learning\\a.txt', 'extension' => '.txt', 'size_bytes' => 100]);
        $this->insertFile(['full_path' => 'E:\\Learning\\b.txt', 'extension' => '.txt', 'size_bytes' => 200]);
        $this->insertFile(['full_path' => 'E:\\Learning\\c.pdf', 'extension' => '.pdf', 'size_bytes' => 500]);

        $this->db->exec("DELETE FROM summary_by_extension");
        $this->db->exec("INSERT INTO summary_by_extension (source, extension, file_count, total_size_bytes)
            SELECT source, COALESCE(NULLIF(extension, ''), '(none)'), COUNT(*), SUM(size_bytes) FROM files GROUP BY source, extension");

        $results = $this->db->query("SELECT * FROM summary_by_extension ORDER BY total_size_bytes DESC")->fetchAll();
        $this->assertCount(2, $results);
        $this->assertEquals('.pdf', $results[0]['extension']);
        $this->assertEquals(500, $results[0]['total_size_bytes']);
        $this->assertEquals('.txt', $results[1]['extension']);
        $this->assertEquals(300, $results[1]['total_size_bytes']);
        $this->assertEquals(2, $results[1]['file_count']);
    }

    public function testSummaryByFolder(): void
    {
        $this->insertFile(['full_path' => 'E:\\Learning\\courseA\\a.txt', 'root_folder' => 'courseA', 'size_bytes' => 1000]);
        $this->insertFile(['full_path' => 'E:\\Learning\\courseA\\b.txt', 'root_folder' => 'courseA', 'size_bytes' => 2000]);
        $this->insertFile(['full_path' => 'E:\\Learning\\courseB\\c.txt', 'root_folder' => 'courseB', 'size_bytes' => 500]);

        $this->db->exec("DELETE FROM summary_by_folder");
        $this->db->exec("INSERT INTO summary_by_folder (source, root_folder, file_count, total_size_bytes)
            SELECT source, root_folder, COUNT(*), SUM(size_bytes) FROM files GROUP BY source, root_folder");

        $results = $this->db->query("SELECT * FROM summary_by_folder ORDER BY total_size_bytes DESC")->fetchAll();
        $this->assertCount(2, $results);
        $this->assertEquals('courseA', $results[0]['root_folder']);
        $this->assertEquals(3000, $results[0]['total_size_bytes']);
        $this->assertEquals(2, $results[0]['file_count']);
    }

    public function testSummaryByModifiedYear(): void
    {
        $this->insertFile(['full_path' => 'E:\\Learning\\a.txt', 'modified_at' => '2020-03-15 10:00:00', 'size_bytes' => 100]);
        $this->insertFile(['full_path' => 'E:\\Learning\\b.txt', 'modified_at' => '2020-08-20 14:00:00', 'size_bytes' => 200]);
        $this->insertFile(['full_path' => 'E:\\Learning\\c.txt', 'modified_at' => '2024-01-10 09:00:00', 'size_bytes' => 300]);

        $this->db->exec("DELETE FROM summary_by_modified_year");
        $this->db->exec("INSERT INTO summary_by_modified_year (source, modified_year, file_count, total_size_bytes)
            SELECT source, substr(modified_at, 1, 4), COUNT(*), SUM(size_bytes) FROM files GROUP BY source, substr(modified_at, 1, 4)");

        $results = $this->db->query("SELECT * FROM summary_by_modified_year ORDER BY modified_year")->fetchAll();
        $this->assertCount(2, $results);
        $this->assertEquals('2020', $results[0]['modified_year']);
        $this->assertEquals(2, $results[0]['file_count']);
        $this->assertEquals('2024', $results[1]['modified_year']);
    }

    // ----- Scan Run Tests -----

    public function testScanRunLifecycle(): void
    {
        $this->db->exec("INSERT INTO scan_runs (started_at, scan_type, scan_root, status) VALUES ('2026-03-24 22:00:00', 'full', 'E:\\Learning', 'running')");
        $id = $this->db->lastInsertId();

        $run = $this->db->query("SELECT * FROM scan_runs WHERE id = $id")->fetch();
        $this->assertEquals('running', $run['status']);
        $this->assertEquals('full', $run['scan_type']);

        $this->db->prepare("UPDATE scan_runs SET status = 'completed', completed_at = '2026-03-24 22:05:00', files_scanned = 260000, total_files = 260000, total_size_bytes = 51918298134 WHERE id = ?")->execute([$id]);

        $run = $this->db->query("SELECT * FROM scan_runs WHERE id = $id")->fetch();
        $this->assertEquals('completed', $run['status']);
        $this->assertEquals(260000, $run['files_scanned']);
    }

    // ----- Size Filtering Tests -----

    public function testFilterByMinimumSize(): void
    {
        $this->insertFile(['full_path' => 'E:\\Learning\\small.txt', 'size_bytes' => 1024]);
        $this->insertFile(['full_path' => 'E:\\Learning\\medium.txt', 'size_bytes' => 10485760]);
        $this->insertFile(['full_path' => 'E:\\Learning\\large.mp4', 'size_bytes' => 104857600]);

        $stmt = $this->db->prepare("SELECT COUNT(*) FROM files WHERE size_bytes >= ?");

        $stmt->execute([10485760]); // 10 MB
        $this->assertEquals(2, $stmt->fetchColumn());

        $stmt->execute([104857600]); // 100 MB
        $this->assertEquals(1, $stmt->fetchColumn());
    }

    public function testFilterByExtension(): void
    {
        $this->insertFile(['full_path' => 'E:\\Learning\\a.swf', 'extension' => '.swf']);
        $this->insertFile(['full_path' => 'E:\\Learning\\b.swf', 'extension' => '.swf']);
        $this->insertFile(['full_path' => 'E:\\Learning\\c.html', 'extension' => '.html']);

        $count = (int)$this->db->query("SELECT COUNT(*) FROM files WHERE extension = '.swf'")->fetchColumn();
        $this->assertEquals(2, $count);
    }

    public function testFilterByRootFolder(): void
    {
        $this->insertFile(['full_path' => 'E:\\Learning\\courseA\\a.txt', 'root_folder' => 'courseA']);
        $this->insertFile(['full_path' => 'E:\\Learning\\courseB\\b.txt', 'root_folder' => 'courseB']);

        $count = (int)$this->db->query("SELECT COUNT(*) FROM files WHERE root_folder = 'courseA'")->fetchColumn();
        $this->assertEquals(1, $count);
    }

    // ----- CSV Import Helper Function Tests -----

    public function testDateParsingFunction(): void
    {
        // Test the same date parsing logic used in the importer
        $formats = [
            '3/24/2026 2:58:00 PM' => '2026-03-24 14:58:00',
            '1/1/2020 12:00:00 AM' => '2020-01-01 00:00:00',
            '12/31/2025 11:59:59 PM' => '2025-12-31 23:59:59',
            '8/22/2022 10:16:30 AM' => '2022-08-22 10:16:30',
        ];

        foreach ($formats as $input => $expected) {
            $dt = \DateTime::createFromFormat('n/j/Y g:i:s A', $input);
            $this->assertNotFalse($dt, "Failed to parse: $input");
            $this->assertEquals($expected, $dt->format('Y-m-d H:i:s'), "Mismatch for: $input");
        }
    }

    // ----- Config Constants Tests -----

    public function testContentInventoryConstantsDefined(): void
    {
        // Backwards-compat aliases still work
        $this->assertTrue(defined('LEARNING_INVENTORY_DB_PATH'));
        $this->assertTrue(defined('LEARNING_INVENTORY_SCAN_ROOT'));
        $this->assertTrue(defined('LEARNING_INVENTORY_BASE_URL'));
        // New constants
        $this->assertTrue(defined('CONTENT_INVENTORY_DB_PATH'));
        $this->assertTrue(defined('CONTENT_INVENTORY_SOURCES'));
    }

    public function testContentInventoryDbPathContainsDbFile(): void
    {
        $this->assertStringEndsWith('content_inventory.db', CONTENT_INVENTORY_DB_PATH);
    }

    public function testContentInventorySourcesConfigured(): void
    {
        $sources = CONTENT_INVENTORY_SOURCES;
        $this->assertIsArray($sources);
        $this->assertArrayHasKey('learning', $sources);
        $this->assertArrayHasKey('public', $sources);
        $this->assertArrayHasKey('label', $sources['learning']);
        $this->assertArrayHasKey('base_url', $sources['learning']);
    }

    public function testGetContentInventorySourceReturnsConfig(): void
    {
        $learning = getContentInventorySource('learning');
        $this->assertIsArray($learning);
        $this->assertEquals('Learning (Intranet)', $learning['label']);

        $public = getContentInventorySource('public');
        $this->assertIsArray($public);
        $this->assertEquals('Public (NonSSO)', $public['label']);

        $this->assertNull(getContentInventorySource('nonexistent'));
    }

    // ----- Deletion Queue Tests -----

    public function testDeletionQueueTableExists(): void
    {
        $table = $this->db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='deletion_queue'")->fetchColumn();
        $this->assertEquals('deletion_queue', $table);
    }

    public function testQueueStatusColumnExists(): void
    {
        $columns = $this->db->query("PRAGMA table_info(files)")->fetchAll();
        $columnNames = array_column($columns, 'name');
        $this->assertContains('queue_status', $columnNames);
    }

    public function testFlagFileForDeletion(): void
    {
        $this->insertFile();
        $fileId = (int)$this->db->lastInsertId();

        $this->db->prepare("INSERT INTO deletion_queue (file_id, original_path, size_bytes, reason, flagged_by, batch_id) VALUES (?, ?, ?, ?, ?, ?)")
            ->execute([$fileId, 'E:\\Learning\\test\\file.txt', 1024, 'Obsolete content', 'testuser', 'DEL20260324_ABC123']);

        $this->db->prepare("UPDATE files SET queue_status = 'pending' WHERE id = ?")->execute([$fileId]);

        $queue = $this->db->query("SELECT * FROM deletion_queue WHERE file_id = $fileId")->fetch();
        $this->assertEquals('pending', $queue['status']);
        $this->assertEquals('Obsolete content', $queue['reason']);
        $this->assertEquals('testuser', $queue['flagged_by']);
        $this->assertEquals('DEL20260324_ABC123', $queue['batch_id']);

        $file = $this->db->query("SELECT queue_status FROM files WHERE id = $fileId")->fetch();
        $this->assertEquals('pending', $file['queue_status']);
    }

    public function testApproveQueueItem(): void
    {
        $this->insertFile();
        $fileId = (int)$this->db->lastInsertId();

        $this->db->prepare("INSERT INTO deletion_queue (file_id, original_path, size_bytes, reason, flagged_by) VALUES (?, ?, ?, ?, ?)")
            ->execute([$fileId, 'E:\\Learning\\test\\file.txt', 1024, 'Test', 'flagger']);

        $queueId = (int)$this->db->lastInsertId();

        $this->db->prepare("UPDATE deletion_queue SET status = 'approved', reviewed_by = 'reviewer', reviewed_at = datetime('now') WHERE id = ?")
            ->execute([$queueId]);
        $this->db->prepare("UPDATE files SET queue_status = 'approved' WHERE id = ?")->execute([$fileId]);

        $queue = $this->db->query("SELECT * FROM deletion_queue WHERE id = $queueId")->fetch();
        $this->assertEquals('approved', $queue['status']);
        $this->assertEquals('reviewer', $queue['reviewed_by']);
        $this->assertNotNull($queue['reviewed_at']);
    }

    public function testRejectQueueItemClearsFileStatus(): void
    {
        $this->insertFile();
        $fileId = (int)$this->db->lastInsertId();

        $this->db->prepare("INSERT INTO deletion_queue (file_id, original_path, size_bytes, reason, flagged_by) VALUES (?, ?, ?, ?, ?)")
            ->execute([$fileId, 'E:\\Learning\\test\\file.txt', 1024, 'Test', 'flagger']);
        $this->db->prepare("UPDATE files SET queue_status = 'pending' WHERE id = ?")->execute([$fileId]);

        $queueId = (int)$this->db->lastInsertId();

        // Reject
        $this->db->prepare("UPDATE deletion_queue SET status = 'rejected', reviewed_by = 'reviewer', reviewed_at = datetime('now') WHERE id = ?")
            ->execute([$queueId]);
        $this->db->prepare("UPDATE files SET queue_status = NULL WHERE id = ?")->execute([$fileId]);

        $file = $this->db->query("SELECT queue_status FROM files WHERE id = $fileId")->fetch();
        $this->assertNull($file['queue_status']);
    }

    public function testCompleteQueueItemWithTrashPath(): void
    {
        $this->insertFile();
        $fileId = (int)$this->db->lastInsertId();

        $this->db->prepare("INSERT INTO deletion_queue (file_id, original_path, size_bytes, reason, flagged_by, status) VALUES (?, ?, ?, ?, ?, 'approved')")
            ->execute([$fileId, 'E:\\Learning\\test\\file.txt', 1024, 'Test', 'flagger']);

        $queueId = (int)$this->db->lastInsertId();
        $trashPath = 'E:\\Learning\\_trash\\2026-03-24\\test\\file.txt';

        $this->db->prepare("UPDATE deletion_queue SET status = 'completed', trash_path = ?, completed_at = datetime('now') WHERE id = ?")
            ->execute([$trashPath, $queueId]);
        $this->db->prepare("UPDATE files SET queue_status = 'completed' WHERE id = ?")->execute([$fileId]);

        $queue = $this->db->query("SELECT * FROM deletion_queue WHERE id = $queueId")->fetch();
        $this->assertEquals('completed', $queue['status']);
        $this->assertEquals($trashPath, $queue['trash_path']);
        $this->assertNotNull($queue['completed_at']);
    }

    public function testStatusCheckConstraint(): void
    {
        $this->insertFile();
        $fileId = (int)$this->db->lastInsertId();

        $this->expectException(\PDOException::class);
        $this->db->prepare("INSERT INTO deletion_queue (file_id, original_path, size_bytes, reason, flagged_by, status) VALUES (?, ?, ?, ?, ?, 'invalid_status')")
            ->execute([$fileId, 'E:\\Learning\\test\\file.txt', 1024, 'Test', 'user']);
    }

    public function testBatchGrouping(): void
    {
        $this->insertFile(['full_path' => 'E:\\Learning\\a.txt', 'name' => 'a.txt']);
        $id1 = (int)$this->db->lastInsertId();
        $this->insertFile(['full_path' => 'E:\\Learning\\b.txt', 'name' => 'b.txt']);
        $id2 = (int)$this->db->lastInsertId();
        $this->insertFile(['full_path' => 'E:\\Learning\\c.txt', 'name' => 'c.txt']);
        $id3 = (int)$this->db->lastInsertId();

        $batchId = 'DEL20260324_TEST01';
        foreach ([$id1, $id2] as $fid) {
            $this->db->prepare("INSERT INTO deletion_queue (file_id, original_path, size_bytes, reason, flagged_by, batch_id) VALUES (?, ?, 100, 'Batch test', 'user', ?)")
                ->execute([$fid, "path_$fid", $batchId]);
        }
        // Third file in a different batch
        $this->db->prepare("INSERT INTO deletion_queue (file_id, original_path, size_bytes, reason, flagged_by, batch_id) VALUES (?, ?, 100, 'Other', 'user', 'DEL20260324_OTHER')")
            ->execute([$id3, "path_$id3"]);

        $count = (int)$this->db->prepare("SELECT COUNT(*) FROM deletion_queue WHERE batch_id = ?")->execute([$batchId]) ? $this->db->query("SELECT COUNT(*) FROM deletion_queue WHERE batch_id = '$batchId'")->fetchColumn() : 0;
        $this->assertEquals(2, $count);
    }

    public function testQueueForeignKeyToFiles(): void
    {
        $this->expectException(\PDOException::class);
        $this->db->prepare("INSERT INTO deletion_queue (file_id, original_path, size_bytes, reason, flagged_by) VALUES (?, ?, ?, ?, ?)")
            ->execute([99999, 'nonexistent', 0, 'Test', 'user']);
    }

    public function testFilterFilesExcludesCompleted(): void
    {
        $this->insertFile(['full_path' => 'E:\\Learning\\active.txt', 'name' => 'active.txt']);
        $this->insertFile(['full_path' => 'E:\\Learning\\queued.txt', 'name' => 'queued.txt']);
        $this->db->exec("UPDATE files SET queue_status = 'pending' WHERE name = 'queued.txt'");
        $this->insertFile(['full_path' => 'E:\\Learning\\trashed.txt', 'name' => 'trashed.txt']);
        $this->db->exec("UPDATE files SET queue_status = 'completed' WHERE name = 'trashed.txt'");

        // Query pattern used by files.php — files without completed status
        $count = (int)$this->db->query("SELECT COUNT(*) FROM files WHERE queue_status IS NULL")->fetchColumn();
        $this->assertEquals(1, $count); // only active.txt

        $allCount = (int)$this->db->query("SELECT COUNT(*) FROM files")->fetchColumn();
        $this->assertEquals(3, $allCount);
    }

    public function testOrphanRemovalPreservesQueuedFiles(): void
    {
        $this->insertFile(['full_path' => 'E:\\Learning\\normal.txt', 'name' => 'normal.txt']);
        $this->insertFile(['full_path' => 'E:\\Learning\\queued.txt', 'name' => 'queued.txt']);

        // Set both to an old scan timestamp, then mark one as queued
        $this->db->exec("UPDATE files SET last_scanned_at = '2020-01-01 00:00:00'");
        $this->db->exec("UPDATE files SET queue_status = 'approved' WHERE name = 'queued.txt'");

        // Simulate scanner orphan removal — cutoff after the scan timestamp
        $this->db->prepare("DELETE FROM files WHERE last_scanned_at < ? AND queue_status IS NULL")
            ->execute(['2026-01-01 00:00:00']);

        $remaining = $this->db->query("SELECT name FROM files")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertCount(1, $remaining);
        $this->assertEquals('queued.txt', $remaining[0]);
    }

    public function testTrashRootConstantDefined(): void
    {
        $this->assertTrue(defined('LEARNING_INVENTORY_TRASH_ROOT'));
    }

    // --- Multi-source tests ---

    public function testFilesDefaultToLearningSource(): void
    {
        $this->insertFile(['full_path' => 'E:\\Learning\\test.txt', 'name' => 'test.txt']);
        $row = $this->db->query("SELECT source FROM files WHERE name = 'test.txt'")->fetch();
        $this->assertEquals('learning', $row['source']);
    }

    public function testFilesCanBeInsertedWithPublicSource(): void
    {
        $this->db->prepare("INSERT INTO files (full_path, directory, name, extension, size_bytes, source)
            VALUES (?, ?, ?, ?, ?, ?)")
            ->execute(['E:\\NonSSO\\course\\index.html', 'E:\\NonSSO\\course', 'index.html', '.html', 1024, 'public']);

        $row = $this->db->query("SELECT source, name FROM files WHERE source = 'public'")->fetch();
        $this->assertNotFalse($row);
        $this->assertEquals('index.html', $row['name']);
    }

    public function testSourceFilterIsolatesFiles(): void
    {
        $this->insertFile(['full_path' => 'E:\\Learning\\a.txt', 'name' => 'a.txt']);
        $this->db->prepare("INSERT INTO files (full_path, directory, name, extension, size_bytes, source)
            VALUES (?, ?, ?, ?, ?, ?)")
            ->execute(['E:\\NonSSO\\b.txt', 'E:\\NonSSO', 'b.txt', '.txt', 500, 'public']);

        $learningCount = (int) $this->db->query("SELECT COUNT(*) FROM files WHERE source = 'learning'")->fetchColumn();
        $publicCount = (int) $this->db->query("SELECT COUNT(*) FROM files WHERE source = 'public'")->fetchColumn();
        $allCount = (int) $this->db->query("SELECT COUNT(*) FROM files")->fetchColumn();

        $this->assertEquals(1, $learningCount);
        $this->assertEquals(1, $publicCount);
        $this->assertEquals(2, $allCount);
    }

    public function testSummaryTablesIncludeSourceDimension(): void
    {
        $this->insertFile([
            'full_path' => 'E:\\Learning\\doc.pdf',
            'name' => 'doc.pdf',
            'extension' => '.pdf',
            'size_bytes' => 1000,
            'root_folder' => 'Courses',
        ]);
        $this->db->prepare("INSERT INTO files (full_path, directory, name, extension, size_bytes, root_folder, source, modified_at, accessed_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute(['E:\\NonSSO\\page.html', 'E:\\NonSSO', 'page.html', '.html', 2000, 'site', 'public', '2025-06-15', '2025-06-15']);

        // Rebuild summaries (same logic as migration)
        $this->db->exec("DELETE FROM summary_by_extension");
        $this->db->exec("INSERT INTO summary_by_extension (source, extension, file_count, total_size_bytes)
            SELECT source, COALESCE(NULLIF(extension, ''), '(none)'), COUNT(*), SUM(size_bytes) FROM files GROUP BY source, extension");

        $this->db->exec("DELETE FROM summary_by_folder");
        $this->db->exec("INSERT INTO summary_by_folder (source, root_folder, file_count, total_size_bytes)
            SELECT source, root_folder, COUNT(*), SUM(size_bytes) FROM files GROUP BY source, root_folder");

        // Verify source isolation in summaries
        $learningExt = $this->db->query("SELECT * FROM summary_by_extension WHERE source = 'learning'")->fetchAll();
        $publicExt = $this->db->query("SELECT * FROM summary_by_extension WHERE source = 'public'")->fetchAll();
        $this->assertCount(1, $learningExt);
        $this->assertCount(1, $publicExt);
        $this->assertEquals('.pdf', $learningExt[0]['extension']);
        $this->assertEquals('.html', $publicExt[0]['extension']);

        $learningFolder = $this->db->query("SELECT * FROM summary_by_folder WHERE source = 'learning'")->fetchAll();
        $publicFolder = $this->db->query("SELECT * FROM summary_by_folder WHERE source = 'public'")->fetchAll();
        $this->assertCount(1, $learningFolder);
        $this->assertCount(1, $publicFolder);
        $this->assertEquals('Courses', $learningFolder[0]['root_folder']);
        $this->assertEquals('site', $publicFolder[0]['root_folder']);
    }

    public function testScanRunsRecordSource(): void
    {
        $this->db->exec("INSERT INTO scan_runs (started_at, completed_at, scan_type, files_scanned, source)
            VALUES ('2025-01-01', '2025-01-01', 'full', 100, 'learning')");
        $this->db->exec("INSERT INTO scan_runs (started_at, completed_at, scan_type, files_scanned, source)
            VALUES ('2025-01-02', '2025-01-02', 'full', 50, 'public')");

        $runs = $this->db->query("SELECT source, files_scanned FROM scan_runs ORDER BY started_at")->fetchAll();
        $this->assertCount(2, $runs);
        $this->assertEquals('learning', $runs[0]['source']);
        $this->assertEquals('public', $runs[1]['source']);
    }

    public function testDeletionQueueIncludesSource(): void
    {
        $this->insertFile(['full_path' => 'E:\\Learning\\old.swf', 'name' => 'old.swf']);
        $fileId = (int) $this->db->lastInsertId();

        $this->db->prepare("INSERT INTO deletion_queue (file_id, original_path, size_bytes, status, reason, flagged_by, source)
            VALUES (?, ?, ?, 'pending', 'dead tech', 'testuser', 'learning')")
            ->execute([$fileId, 'E:\\Learning\\old.swf', 1024]);

        $row = $this->db->query("SELECT source FROM deletion_queue WHERE file_id = {$fileId}")->fetch();
        $this->assertEquals('learning', $row['source']);
    }

    public function testOrphanRemovalScopedToSource(): void
    {
        // Insert files in two different sources
        $this->insertFile(['full_path' => 'E:\\Learning\\old.txt', 'name' => 'old.txt']);
        $this->db->prepare("INSERT INTO files (full_path, directory, name, extension, size_bytes, source, last_scanned_at)
            VALUES (?, ?, ?, ?, ?, ?, ?)")
            ->execute(['E:\\NonSSO\\old.html', 'E:\\NonSSO', 'old.html', '.html', 100, 'public', '2020-01-01 00:00:00']);

        // Set learning file to old scan timestamp
        $this->db->exec("UPDATE files SET last_scanned_at = '2020-01-01 00:00:00' WHERE source = 'learning'");

        // Orphan removal scoped to 'learning' source only
        $this->db->prepare("DELETE FROM files WHERE source = ? AND last_scanned_at < ? AND queue_status IS NULL")
            ->execute(['learning', '2026-01-01 00:00:00']);

        $remaining = $this->db->query("SELECT source, name FROM files ORDER BY source")->fetchAll();
        $this->assertCount(1, $remaining);
        $this->assertEquals('public', $remaining[0]['source']);
        $this->assertEquals('old.html', $remaining[0]['name']);
    }

    public function testGetContentInventorySourceKeys(): void
    {
        $keys = getContentInventorySourceKeys();
        $this->assertContains('learning', $keys);
        $this->assertContains('public', $keys);
    }
}
