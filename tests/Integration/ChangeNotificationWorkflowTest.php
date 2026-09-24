<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;
use PDO;

class ChangeNotificationWorkflowTest extends TestCase
{
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->db->exec("INSERT INTO functions (id, category, name) VALUES (27, 'Test', 'Developer Pool')");
        $this->db->exec('INSERT INTO functions_people (function_id, person_id) VALUES (27, 1)');
        $this->db->exec("UPDATE email_templates SET recipient_function_id = 27 WHERE slug = 'course-change-created-pool'");
    }

    private function createRequest(array $extra = []): string
    {
        $response = $this->requestPage('course-changes/controller.php', post: array_replace([
            'action' => 'create', 'csrf_token' => 'test-csrf', 'courseid' => 'COURSE001',
            'category' => 'Content Update', 'description' => 'Fix a guide', 'scope' => 'Minor',
            'assign_to' => 'TEST001', 'from_wizard' => '1', 'notify_emails' => ['test1@example.com'],
        ], $extra), session: ['csrf_token' => 'test-csrf']);
        $this->assertSame(302, $response['status']);
        $this->assertEmpty($response['session']['error'] ?? null);
        return (string)$this->db->query('SELECT changeid FROM courses_changes ORDER BY rowid DESC LIMIT 1')->fetchColumn();
    }

    public function testCreationOwnCommentAndFullEditShareOneSummary(): void
    {
        $id = $this->createRequest();
        $this->assertSame(1, (int)$this->db->query('SELECT COUNT(*) FROM change_notification_bundles')->fetchColumn());
        $due = (int)$this->db->query('SELECT due_at FROM change_notification_bundles')->fetchColumn();
        $comment = $this->requestPage('course-changes/add-comment.php', post: [
            'csrf_token' => 'test-csrf', 'changeid' => $id, 'comment' => 'My own follow-up',
        ], server: ['HTTP_ACCEPT' => 'application/json'], session: ['csrf_token' => 'test-csrf']);
        $this->assertTrue(json_decode($comment['body'], true)['success']);
        $edit = $this->requestPage('course-changes/controller.php', post: [
            'action' => 'update', 'csrf_token' => 'test-csrf', 'changeid' => $id,
            'assign_to' => 'TEST001', 'category' => 'Content Update', 'description' => 'Fix a guide',
            'scope' => 'Minor', 'urgent' => '1', 'progress' => 'In Progress',
        ], session: ['csrf_token' => 'test-csrf']);
        $this->assertSame(302, $edit['status']);
        $this->assertEmpty($edit['session']['error'] ?? null);
        $bundle = $this->db->query("SELECT * FROM change_notification_bundles WHERE recipient_email = 'test1@example.com'")->fetch();
        $this->assertSame($due, (int)$bundle['due_at']);
        $payload = json_decode($bundle['payload_json'], true);
        $this->assertSame(1, $payload['urgent']);
        $this->assertSame('In Progress', $payload['progress']);
        $this->assertSame('My own follow-up', array_values($payload['comments'])[0]['preview']);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM email_queue')->fetchColumn());
    }

    public function testUncheckingEveryRecipientAlsoSuppressesSubmitterAndPool(): void
    {
        $this->createRequest(['notify_emails' => []]);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM change_notification_bundles')->fetchColumn());
    }

    public function testWizardDisplaysEachAddressOnlyOnce(): void
    {
        $response = $this->requestPage('course-changes/create.php', get: ['courseid' => 'COURSE001', 'step' => '8'], session: [
            'change_request_draft' => [
                'courseid' => 'COURSE001', 'category' => 'Content Update', 'scope' => 'Minor',
                'description' => 'Fix guide', 'assign_to' => 'TEST001',
            ],
        ]);
        $this->assertSame(200, $response['status']);
        $this->assertSame(1, substr_count($response['body'], 'id="notify_' . md5('test1@example.com') . '"'));
        $this->assertStringContainsString('after about 10 minutes', $response['body']);
    }

    public function testTwoProcessorsCannotQueueTheSameBundleTwice(): void
    {
        $this->createRequest();
        $this->db->exec('UPDATE change_notification_bundles SET window_start = 0, due_at = 1');
        $script = tempnam(sys_get_temp_dir(), 'lsapp-bundle-worker-');
        file_put_contents($script, <<<'WORKER'
<?php
require $argv[1] . '/tests/bootstrap.php';
require $argv[1] . '/includes/email_service.php';
require $argv[1] . '/includes/digest_service.php';
$db = new PDO('sqlite:' . $argv[2], null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('PRAGMA busy_timeout = 5000');
$result = processChangeNotificationBundles($db);
echo json_encode($result);
exit($result['failed'] ? 1 : 0);
WORKER
        );
        $workers = [];
        try {
            for ($i = 0; $i < 2; $i++) {
                $process = proc_open([PHP_BINARY, $script, dirname(__DIR__, 2), $this->dbPath()], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
                $this->assertIsResource($process);
                $workers[] = [$process, $pipes];
            }
            foreach ($workers as [$process, $pipes]) {
                $output = stream_get_contents($pipes[1]);
                $error = stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $this->assertSame(0, proc_close($process), $error . $output);
            }
            $this->assertSame(1, (int)$this->db->query('SELECT COUNT(*) FROM email_queue')->fetchColumn());
            $this->assertSame('queued', $this->db->query('SELECT status FROM change_notification_bundles')->fetchColumn());
        } finally {
            unlink($script);
        }
    }
}
