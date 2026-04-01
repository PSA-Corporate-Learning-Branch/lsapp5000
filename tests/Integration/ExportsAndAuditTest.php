<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;
use PDO;

class ExportsAndAuditTest extends TestCase
{
    private array $cleanupPaths = [];

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../includes/config.php';
        $this->loadFixture('basic_data.sql');
        $this->db->exec("
            UPDATE people
            SET role_level = CASE IDIR
                WHEN 'TEST001' THEN 0
                WHEN 'TEST002' THEN 1
                ELSE role_level
            END,
            Super = CASE IDIR
                WHEN 'TEST002' THEN '0'
                ELSE Super
            END
        ");
        $this->db->exec("
            INSERT INTO people (IDIR, Role, Name, Email, Status, Super, Title, role_level)
            VALUES ('TESTSUPER', 'Admin', 'Test Super', 'super@example.com', 'Active', '1', 'Super User', 2)
        ");
    }

    protected function tearDown(): void
    {
        foreach ($this->cleanupPaths as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        parent::tearDown();
    }

    private function createContentInventoryDb(): string
    {
        $dbPath = __DIR__ . '/../tmp/content-' . bin2hex(random_bytes(8)) . '.sqlite';
        $this->cleanupPaths[] = $dbPath;

        $db = new PDO('sqlite:' . $dbPath);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $db->exec('PRAGMA foreign_keys = ON');
        $db->exec("
            CREATE TABLE files (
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
            )
        ");
        $db->exec("
            INSERT INTO files (
                full_path, directory, name, extension, size_bytes, created_at, modified_at, accessed_at, root_folder, depth, is_junk, is_dead_tech, source
            ) VALUES (
                'E:\\\\Learning\\\\Policies\\\\guide.pdf',
                'E:\\\\Learning\\\\Policies',
                'guide.pdf',
                '.pdf',
                2048,
                '2026-01-01 10:00:00',
                '2026-02-01 10:00:00',
                '2026-03-01 10:00:00',
                'Policies',
                1,
                0,
                0,
                'learning'
            )
        ");

        return $dbPath;
    }

    public function testSavedQueryApiRunWritesAuditEvent(): void
    {
        $stmt = $this->db->prepare("
            INSERT INTO saved_queries (name, description, sql_text, parameters_json, created_by, updated_by)
            VALUES (?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            'People By Status',
            'List people by status',
            'SELECT IDIR, Status FROM people WHERE Status = {status} ORDER BY IDIR',
            json_encode([['name' => 'status', 'default' => 'Active']]),
            'TESTSUPER',
            'TESTSUPER',
        ]);
        $queryId = (int)$this->db->lastInsertId();

        $response = $this->requestPage(
            'api/saved-queries.php',
            ['id' => (string)$queryId, 'run' => '1', 'status' => 'Active'],
            [],
            ['REMOTE_USER' => 'IDIR\\TESTSUPER']
        );
        $body = json_decode($response['body'], true);

        $audit = $this->db->query("
            SELECT action, entity_type, entity_id, actor, context_json
            FROM audit_log
            WHERE event_type = 'access' AND entity_type = 'saved_queries' AND entity_id = '{$queryId}'
            ORDER BY id DESC
            LIMIT 1
        ")->fetch();

        $this->assertSame(200, $response['status']);
        $this->assertSame('People By Status', $body['data']['query_name'] ?? null);
        $this->assertGreaterThanOrEqual(3, $body['data']['row_count'] ?? 0);
        $this->assertSame('execute', $audit['action'] ?? null);
        $this->assertSame('TESTSUPER', $audit['actor'] ?? null);
        $this->assertStringContainsString('"api_auth_mode":"session"', $audit['context_json'] ?? '');
    }

    public function testSavedQueryCsvExportWritesAuditEvent(): void
    {
        $stmt = $this->db->prepare("
            INSERT INTO saved_queries (name, description, sql_text, parameters_json, created_by, updated_by)
            VALUES (?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            'All People Export',
            'CSV export',
            'SELECT IDIR, Name FROM people ORDER BY IDIR',
            json_encode([]),
            'TESTSUPER',
            'TESTSUPER',
        ]);
        $queryId = (int)$this->db->lastInsertId();

        $response = $this->requestPage(
            'queries/export_csv.php',
            ['id' => (string)$queryId],
            [],
            ['REMOTE_USER' => 'IDIR\\TESTSUPER']
        );

        $audit = $this->db->query("
            SELECT action, entity_type, entity_id, actor, context_json
            FROM audit_log
            WHERE event_type = 'access' AND entity_type = 'saved_queries' AND entity_id = '{$queryId}'
            ORDER BY id DESC
            LIMIT 1
        ")->fetch();

        $this->assertSame(200, $response['status']);
        $this->assertStringContainsString('IDIR,Name', $response['body']);
        $this->assertStringContainsString('TEST001,"Test User 1"', $response['body']);
        $this->assertSame('export_csv', $audit['action'] ?? null);
        $this->assertSame('TESTSUPER', $audit['actor'] ?? null);
        $this->assertStringContainsString('All_People_Export_', $audit['context_json'] ?? '');
    }

    public function testCourseChangeDownloadWritesAuditEvent(): void
    {
        $uploadDir = \UPLOADS_DIR . 'course-changes' . DIRECTORY_SEPARATOR;
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0777, true);
        }

        $storedName = 'TESTFILE_' . bin2hex(random_bytes(4)) . '.txt';
        $fullPath = $uploadDir . $storedName;
        file_put_contents($fullPath, "downloaded test content\n");
        $this->cleanupPaths[] = $fullPath;

        $this->db->exec("
            INSERT INTO courses_changes (changeid, courseid, category, description, created_by)
            VALUES ('CHGTEST001', 'COURSE001', 'Content Update', 'Attachment test', 'TEST001')
        ");
        $stmt = $this->db->prepare("
            INSERT INTO courses_changes_files (changeid, filename, original_filename, uploaded_by)
            VALUES (?, ?, ?, ?)
        ");
        $stmt->execute(['CHGTEST001', $storedName, 'briefing-note.txt', 'TEST001']);

        $response = $this->requestPage(
            'course-changes/download-file.php',
            ['file' => $storedName],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST001']
        );

        $audit = $this->db->prepare("
            SELECT action, entity_type, entity_id, actor, context_json
            FROM audit_log
            WHERE event_type = 'access' AND entity_type = 'courses_changes_files' AND entity_id = ?
            ORDER BY id DESC
            LIMIT 1
        ");
        $audit->execute([$storedName]);
        $auditRow = $audit->fetch();

        $this->assertSame(200, $response['status']);
        $this->assertStringContainsString('downloaded test content', $response['body']);
        $this->assertSame('download', $auditRow['action'] ?? null);
        $this->assertSame('TEST001', $auditRow['actor'] ?? null);
        $this->assertStringContainsString('"changeid":"CHGTEST001"', $auditRow['context_json'] ?? '');
    }

    public function testContentInventoryCsvExportWritesAuditEvent(): void
    {
        $contentDbPath = $this->createContentInventoryDb();

        $response = $this->requestPage(
            'content-inventory/export.php',
            ['source' => 'learning', 'folder' => 'Policies'],
            [],
            ['REMOTE_USER' => 'IDIR\\TESTSUPER'],
            [],
            ['LSAPP_TEST_CONTENT_INVENTORY_DB_PATH' => $contentDbPath]
        );

        $audit = $this->db->query("
            SELECT action, entity_type, actor, context_json
            FROM audit_log
            WHERE event_type = 'access' AND entity_type = 'content_inventory'
            ORDER BY id DESC
            LIMIT 1
        ")->fetch();

        $this->assertSame(200, $response['status']);
        $this->assertStringContainsString('"Full Path",Directory,Name,Extension,"Size (bytes)"', $response['body']);
        $this->assertStringContainsString('guide.pdf', $response['body']);
        $this->assertSame('export_csv', $audit['action'] ?? null);
        $this->assertSame('TESTSUPER', $audit['actor'] ?? null);
        $this->assertStringContainsString('"folder":"Policies"', $audit['context_json'] ?? '');
    }
}
