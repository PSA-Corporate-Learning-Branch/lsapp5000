<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;
use PDO;

class ExportsAndAuditTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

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

    public function testSavedQueryCsvExportWritesAuditEvent(): void
    {
        $stmt = $this->db->prepare("
            INSERT INTO saved_queries (name, description, sql_text, parameters_json, created_by, updated_by)
            VALUES (?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            'All People Export',
            'CSV export',
            'SELECT idir, name FROM people ORDER BY idir',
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

        $this->assertPageRenders($response);
        $this->assertStringContainsString('idir,name', $response['body']);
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
            INSERT INTO courses_changes (changeid, courseid, category, description, created_by_id)
            VALUES ('CHGTEST001', 'COURSE001', 'Content Update', 'Attachment test', 1)
        ");
        $stmt = $this->db->prepare("
            INSERT INTO courses_changes_files (changeid, filename, original_filename, uploaded_by_id)
            VALUES (?, ?, ?, ?)
        ");
        $stmt->execute(['CHGTEST001', $storedName, 'briefing-note.txt', 1]);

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

        $this->assertPageRenders($response);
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

        $this->assertPageRenders($response);
        $this->assertStringContainsString('"Full Path",Directory,Name,Extension,"Size (bytes)"', $response['body']);
        $this->assertStringContainsString('guide.pdf', $response['body']);
        $this->assertSame('export_csv', $audit['action'] ?? null);
        $this->assertSame('TESTSUPER', $audit['actor'] ?? null);
        $this->assertStringContainsString('"folder":"Policies"', $audit['context_json'] ?? '');
    }

    /**
     * Regression for #199: the github_issue_* columns on courses_changes must
     * exist in the canonical schema AND be captured by the audit triggers. The
     * original migration (migrate_change_request_github.php) added the columns
     * to live DBs but never updated schema.sql/setup.sql or the trigger
     * json_object() lists, so changes to those fields went unaudited.
     */
    public function testCoursesChangesGithubIssueColumnsAreAudited(): void
    {
        $this->db->exec("
            INSERT INTO courses_changes
                (changeid, courseid, category, description, created_by_id, github_issue_number, github_issue_url)
            VALUES
                ('CHGGH001', 'COURSE001', 'Content Update', 'Github audit test', 1,
                 42, 'https://github.com/org/repo/issues/42')
        ");

        $insert = $this->db->query("
            SELECT context_json
            FROM audit_log
            WHERE event_type = 'courses_changes.inserted' AND entity_id = 'CHGGH001'
            ORDER BY id DESC LIMIT 1
        ")->fetch();
        $insertCtx = json_decode($insert['context_json'] ?? '{}', true);

        $this->assertSame(42, $insertCtx['github_issue_number'] ?? null);
        $this->assertSame('https://github.com/org/repo/issues/42', $insertCtx['github_issue_url'] ?? null);

        // Updating the issue link must appear in the update diff.
        $this->db->exec("
            UPDATE courses_changes
            SET github_issue_number = 99, github_issue_url = 'https://github.com/org/repo/issues/99'
            WHERE changeid = 'CHGGH001'
        ");

        $update = $this->db->query("
            SELECT changes_json
            FROM audit_log
            WHERE event_type = 'courses_changes.updated' AND entity_id = 'CHGGH001'
            ORDER BY id DESC LIMIT 1
        ")->fetch();
        $changes = json_decode($update['changes_json'] ?? '{}', true);

        $this->assertArrayHasKey('github_issue_url', $changes);
        $this->assertSame('https://github.com/org/repo/issues/99', $changes['github_issue_url']['new'] ?? null);
        $this->assertArrayHasKey('github_issue_number', $changes);
        $this->assertSame(99, $changes['github_issue_number']['new'] ?? null);
    }

    /**
     * Regression for #108: courses_changes.assign_to_id (the people(id) assignee
     * FK that replaced the legacy free-text assign_to) must be captured by the
     * audit triggers — both the insert snapshot and the update diff. CLAUDE.md's
     * audit-trigger rule warns that a renamed column silently vanishes from the
     * json_object() lists otherwise, and there was no test guarding the rename.
     */
    public function testCoursesChangesAssignToIdIsAudited(): void
    {
        $this->db->exec("
            INSERT INTO courses_changes
                (changeid, courseid, category, description, created_by_id, assign_to_id)
            VALUES
                ('CHGASG001', 'COURSE001', 'Content Update', 'Assignee audit test', 1, 1)
        ");

        $insert = $this->db->query("
            SELECT context_json
            FROM audit_log
            WHERE event_type = 'courses_changes.inserted' AND entity_id = 'CHGASG001'
            ORDER BY id DESC LIMIT 1
        ")->fetch();
        $insertCtx = json_decode($insert['context_json'] ?? '{}', true);

        $this->assertArrayHasKey('assign_to_id', $insertCtx, 'insert snapshot must capture the assignee FK');
        $this->assertSame(1, $insertCtx['assign_to_id'] ?? null);

        // Reassigning to a different person must appear in the update diff.
        $this->db->exec("
            UPDATE courses_changes SET assign_to_id = 2 WHERE changeid = 'CHGASG001'
        ");

        $update = $this->db->query("
            SELECT changes_json
            FROM audit_log
            WHERE event_type = 'courses_changes.updated' AND entity_id = 'CHGASG001'
            ORDER BY id DESC LIMIT 1
        ")->fetch();
        $changes = json_decode($update['changes_json'] ?? '{}', true);

        $this->assertArrayHasKey('assign_to_id', $changes, 'reassignment must be audited in the update diff');
        $this->assertSame(1, $changes['assign_to_id']['old'] ?? null);
        $this->assertSame(2, $changes['assign_to_id']['new'] ?? null);
    }
}
