<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;
use PDO;

class FileFlowsRequestTest extends TestCase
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

    private function createNewsletterDb(): string
    {
        $dbPath = __DIR__ . '/../tmp/newsletter-' . bin2hex(random_bytes(8)) . '.sqlite';
        $this->cleanupPaths[] = $dbPath;

        $db = new PDO('sqlite:' . $dbPath);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $db->exec('PRAGMA foreign_keys = ON');
        $db->exec("
            CREATE TABLE newsletters (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL
            );
            CREATE TABLE subscriptions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                email TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT 'active',
                source TEXT,
                newsletter_id INTEGER NOT NULL,
                created_at TEXT,
                updated_at TEXT,
                last_audited_at TEXT,
                audit_flag TEXT,
                confirmed_at TEXT,
                reconfirm_stage INTEGER DEFAULT 0,
                reconfirm_token TEXT,
                reconfirm_token_created_at TEXT
            );
            CREATE TABLE subscription_history (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                email TEXT NOT NULL,
                newsletter_id INTEGER NOT NULL,
                action TEXT NOT NULL,
                timestamp TEXT,
                submission_id TEXT,
                raw_data TEXT
            );
        ");
        $db->exec("INSERT INTO newsletters (id, name) VALUES (1, 'Test Newsletter')");

        return $dbPath;
    }

    public function testQueryEditorIncludesNewsletterSchemaAndAutocomplete(): void
    {
        $this->db->exec("UPDATE people SET role_level = 2, Super = '1' WHERE IDIR = 'TEST002'");
        $newsletterDbPath = $this->createNewsletterDb();
        $response = $this->requestPage(
            'queries/create.php',
            server: ['REMOTE_USER' => 'IDIR\\TEST002'],
            env: ['LSAPP_TEST_NEWSLETTER_DB_PATH' => $newsletterDbPath]
        );
        $this->assertSame(200, $response['status']);
        $this->assertStringContainsString('data-insert="newsletters.subscriptions"', $response['body']);
        $this->assertStringContainsString('data-insert="newsletters.subscription_history"', $response['body']);
        $this->assertStringContainsString('"newsletters.subscriptions":["id","email","status"', $response['body']);
    }

    /** Stores a minimal valid JPEG as TEST001's profile photo; returns its bytes. */
    private function storeTestProfileJpeg(): string
    {
        $uploadDir = \UPLOADS_DIR . 'profile-images' . DIRECTORY_SEPARATOR;
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0777, true);
        }

        $jpeg = (string)hex2bin('ffd8ffe000104a46494600010100000100010000ffdb004300010101010101010101010101010101010101010101010101010101010101010101010101010101010101010101010101010101010101010101010101010101ffc0000b080001000101011100ffc40014000100000000000000000000000000000000ffda0008010100003f00d2cf20ffd9');
        $filename = 'TEST001_' . bin2hex(random_bytes(4)) . '.jpg';
        $path = $uploadDir . $filename;
        file_put_contents($path, $jpeg);
        $this->cleanupPaths[] = $path;

        $stmt = $this->db->prepare("UPDATE people SET profile_image = ? WHERE IDIR = 'TEST001'");
        $stmt->execute([$filename]);

        return $jpeg;
    }

    public function testProfileImageServesStoredJpeg(): void
    {
        $jpeg = $this->storeTestProfileJpeg();

        $response = $this->requestPage(
            'profile-image.php',
            ['id' => 'TEST001'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST001']
        );

        $this->assertPageRenders($response);
        $this->assertSame($jpeg, $response['body']);
    }

    /**
     * Prod regression (2026-11-24): a BOM-saved include on the server put
     * EF BB BF in the output buffer ahead of the JPEG, so browsers reported
     * "the image contains errors". The response must be the file's bytes only.
     */
    public function testProfileImageDiscardsStrayOutputBeforeJpeg(): void
    {
        $jpeg = $this->storeTestProfileJpeg();

        $response = $this->requestPage(
            'profile-image.php',
            ['id' => 'TEST001'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST001'],
            [],
            ['LSAPP_TEST_STRAY_OUTPUT_HEX' => 'efbbbf']
        );

        $this->assertPageRenders($response);
        $this->assertSame(bin2hex($jpeg), bin2hex((string)$response['body']));
    }

    public function testNewsletterCsvImportProcessesValidUpload(): void
    {
        $newsletterDbPath = $this->createNewsletterDb();
        $csvPath = __DIR__ . '/../tmp/subscribers-' . bin2hex(random_bytes(8)) . '.csv';
        file_put_contents($csvPath, "Email Address\none@example.com\ntwo@example.com\n");
        $this->cleanupPaths[] = $csvPath;

        $response = $this->requestPage(
            'newsletters/import_csv.php',
            ['newsletter_id' => '1'],
            ['csrf_token' => 'newsletter-csrf'],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'newsletter-csrf'],
            ['LSAPP_TEST_NEWSLETTER_DB_PATH' => $newsletterDbPath],
            'POST',
            null,
            [
                'csv_file' => [
                    'name' => 'subscribers.csv',
                    'type' => 'text/csv',
                    'tmp_name' => $csvPath,
                    'error' => UPLOAD_ERR_OK,
                    'size' => filesize($csvPath),
                ],
            ]
        );

        $nlDb = new PDO('sqlite:' . $newsletterDbPath);
        $nlDb->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $subscriptions = $nlDb->query("SELECT email, status, source FROM subscriptions ORDER BY email")->fetchAll();
        $historyCount = (int)$nlDb->query("SELECT COUNT(*) FROM subscription_history")->fetchColumn();

        $this->assertPageRenders($response);
        $this->assertStringContainsString('Import complete.', $response['body']);
        $this->assertStringContainsString('Import Results', $response['body']);
        $this->assertCount(2, $subscriptions);
        $this->assertSame('one@example.com', $subscriptions[0]['email']);
        $this->assertSame('active', $subscriptions[0]['status']);
        $this->assertSame('csv', $subscriptions[0]['source']);
        $this->assertSame(2, $historyCount);
    }

    public function testCourseChangeCreateRejectsUnsafeLinkScheme(): void
    {
        $response = $this->requestPage(
            'course-changes/controller.php',
            [],
            [
                'action' => 'create',
                'courseid' => 'COURSE001',
                'category' => 'Content Update',
                'description' => 'Legitimate change request description',
                'scope' => 'Minor',
                'approval_status' => 'Not Required',
                'hyperlinks' => ['javascript:alert(1)'],
                'descriptions' => ['Malicious'],
                'csrf_token' => 'change-csrf',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST001'],
            ['csrf_token' => 'change-csrf']
        );

        $count = (int)$this->db->query("SELECT COUNT(*) FROM courses_changes")->fetchColumn();

        $this->assertSame(302, $response['status']);
        $this->assertSame(0, $count);
        $this->assertSame('One or more links use an invalid or unsafe URL.', $response['session']['error'] ?? null);
    }
}
