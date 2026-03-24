<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PDO;

class LearningInventoryTest extends TestCase
{
    private PDO $db;
    private string $dbPath;

    protected function setUp(): void
    {
        parent::setUp();

        require_once __DIR__ . '/../../includes/config.php';

        // Use a temporary database for tests
        $this->dbPath = sys_get_temp_dir() . '/learning_inventory_test_' . uniqid() . '.db';
        define('LEARNING_INVENTORY_DB_PATH_TEST', $this->dbPath);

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
            last_scanned_at TEXT NOT NULL DEFAULT (datetime('now'))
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
            scan_root TEXT
        )");

        $this->db->exec("CREATE TABLE summary_by_extension (
            extension TEXT PRIMARY KEY, file_count INTEGER NOT NULL, total_size_bytes INTEGER NOT NULL
        )");
        $this->db->exec("CREATE TABLE summary_by_folder (
            root_folder TEXT PRIMARY KEY, file_count INTEGER NOT NULL, total_size_bytes INTEGER NOT NULL
        )");
        $this->db->exec("CREATE TABLE summary_by_modified_year (
            modified_year TEXT PRIMARY KEY, file_count INTEGER NOT NULL, total_size_bytes INTEGER NOT NULL
        )");
        $this->db->exec("CREATE TABLE summary_by_accessed_year (
            accessed_year TEXT PRIMARY KEY, file_count INTEGER NOT NULL, total_size_bytes INTEGER NOT NULL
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
        $this->db->exec("INSERT INTO summary_by_extension (extension, file_count, total_size_bytes)
            SELECT COALESCE(NULLIF(extension, ''), '(none)'), COUNT(*), SUM(size_bytes) FROM files GROUP BY extension");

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
        $this->db->exec("INSERT INTO summary_by_folder (root_folder, file_count, total_size_bytes)
            SELECT root_folder, COUNT(*), SUM(size_bytes) FROM files GROUP BY root_folder");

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
        $this->db->exec("INSERT INTO summary_by_modified_year (modified_year, file_count, total_size_bytes)
            SELECT substr(modified_at, 1, 4), COUNT(*), SUM(size_bytes) FROM files GROUP BY substr(modified_at, 1, 4)");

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

    public function testLearningInventoryConstantsDefined(): void
    {
        $this->assertTrue(defined('LEARNING_INVENTORY_DB_PATH'));
        $this->assertTrue(defined('LEARNING_INVENTORY_SCAN_ROOT'));
        $this->assertTrue(defined('LEARNING_INVENTORY_BASE_URL'));
    }

    public function testLearningInventoryDbPathContainsDbFile(): void
    {
        $this->assertStringEndsWith('learning_inventory.db', LEARNING_INVENTORY_DB_PATH);
    }
}
