<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;

class EmailQueueTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');

        $GLOBALS['db'] = $this->db;
        global $db;
        $db = $this->db;

        require_once __DIR__ . '/../../includes/email_service.php';
    }

    // ── Table schema ────────────────────────────────────────────

    public function testEmailQueueTableExists(): void
    {
        $table = $this->db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='email_queue'")->fetchColumn();
        $this->assertEquals('email_queue', $table);
    }

    public function testEmailQueueDefaultValues(): void
    {
        $this->db->exec("INSERT INTO email_queue (recipient_email, subject, body_text) VALUES ('test@example.com', 'Test', 'body')");
        $row = $this->db->query("SELECT * FROM email_queue ORDER BY id DESC LIMIT 1")->fetch();

        $this->assertEquals('pending', $row['status']);
        $this->assertEquals(0, $row['attempts']);
        $this->assertEquals(3, $row['max_attempts']);
        $this->assertNotNull($row['created_at']);
        $this->assertNull($row['sent_at']);
    }

    public function testEmailQueueStatusCheckConstraint(): void
    {
        $this->expectException(\PDOException::class);
        $this->db->exec("INSERT INTO email_queue (recipient_email, subject, body_text, status) VALUES ('test@example.com', 'Test', 'body', 'invalid')");
    }

    public function testEmailQueueAcceptsAllValidStatuses(): void
    {
        foreach (['pending', 'sent', 'failed'] as $status) {
            $this->db->prepare("INSERT INTO email_queue (recipient_email, subject, body_text, status) VALUES (?, ?, ?, ?)")
                ->execute(["test-{$status}@example.com", 'Test', 'body', $status]);
        }

        $count = (int) $this->db->query("SELECT COUNT(*) FROM email_queue")->fetchColumn();
        $this->assertEquals(3, $count);
    }

    // ── queueEmail() function ───────────────────────────────────

    public function testQueueEmailInsertsRecord(): void
    {
        $id = queueEmail($this->db, 'alice@example.com', 'Alice', 'Hello', 'Plain text body');

        $this->assertGreaterThan(0, $id);

        $row = $this->db->query("SELECT * FROM email_queue WHERE id = $id")->fetch();
        $this->assertEquals('alice@example.com', $row['recipient_email']);
        $this->assertEquals('Alice', $row['recipient_name']);
        $this->assertEquals('Hello', $row['subject']);
        $this->assertEquals('Plain text body', $row['body_text']);
        $this->assertEquals('pending', $row['status']);
    }

    public function testQueueEmailWithHtmlAndContext(): void
    {
        $context = json_encode(['template' => 'welcome', 'course' => 'TEST001']);
        $id = queueEmail($this->db, 'bob@example.com', 'Bob', 'Welcome', 'text', '<p>html</p>', $context);

        $row = $this->db->query("SELECT * FROM email_queue WHERE id = $id")->fetch();
        $this->assertEquals('<p>html</p>', $row['body_html']);
        $this->assertEquals($context, $row['context_json']);
    }

    public function testQueueEmailTrimsWhitespace(): void
    {
        $id = queueEmail($this->db, '  alice@example.com  ', '  Alice  ', 'Test', 'body');
        $row = $this->db->query("SELECT * FROM email_queue WHERE id = $id")->fetch();

        $this->assertEquals('alice@example.com', $row['recipient_email']);
        $this->assertEquals('Alice', $row['recipient_name']);
    }

    public function testQueueMultipleEmails(): void
    {
        queueEmail($this->db, 'a@example.com', '', 'Sub 1', 'body 1');
        queueEmail($this->db, 'b@example.com', '', 'Sub 2', 'body 2');
        queueEmail($this->db, 'c@example.com', '', 'Sub 3', 'body 3');

        $count = (int) $this->db->query("SELECT COUNT(*) FROM email_queue WHERE status = 'pending'")->fetchColumn();
        $this->assertEquals(3, $count);
    }

    // ── processEmailQueue() function ────────────────────────────

    public function testProcessEmptyQueueReturnsZeros(): void
    {
        $stats = processEmailQueue($this->db, 30, true);

        $this->assertEquals(0, $stats['sent']);
        $this->assertEquals(0, $stats['failed']);
        $this->assertEquals(0, $stats['skipped']);
        $this->assertEmpty($stats['errors']);
    }

    public function testProcessQueueDryRunCountsButDoesNotSend(): void
    {
        queueEmail($this->db, 'a@example.com', 'A', 'Test', 'body');
        queueEmail($this->db, 'b@example.com', 'B', 'Test', 'body');

        $stats = processEmailQueue($this->db, 30, true);

        $this->assertEquals(2, $stats['sent']);

        // Emails should still be pending (dry run doesn't update status)
        $pending = (int) $this->db->query("SELECT COUNT(*) FROM email_queue WHERE status = 'pending'")->fetchColumn();
        $this->assertEquals(2, $pending);
    }

    public function testProcessQueueRespectsBatchSize(): void
    {
        for ($i = 0; $i < 5; $i++) {
            queueEmail($this->db, "user{$i}@example.com", '', 'Test', 'body');
        }

        $stats = processEmailQueue($this->db, 2, true);
        $this->assertEquals(2, $stats['sent']);
    }

    public function testProcessQueueSkipsExhaustedRetries(): void
    {
        $this->db->exec("INSERT INTO email_queue (recipient_email, subject, body_text, status, attempts, max_attempts) VALUES ('fail@example.com', 'Fail', 'body', 'pending', 3, 3)");

        $stats = processEmailQueue($this->db, 30, true);
        $this->assertEquals(0, $stats['sent']);
    }

    // ── email_log status ────────────────────────────────────────

    public function testEmailLogAcceptsQueuedStatus(): void
    {
        $this->db->exec("
            INSERT INTO email_log (event_trigger, template_slug, recipients, subject, body_preview, status)
            VALUES ('test', 'test-slug', 'test@example.com', 'Test', 'preview', 'queued')
        ");

        $row = $this->db->query("SELECT status FROM email_log ORDER BY id DESC LIMIT 1")->fetch();
        $this->assertEquals('queued', $row['status']);
    }
}
