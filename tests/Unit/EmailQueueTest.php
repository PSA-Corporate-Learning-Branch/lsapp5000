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

        require_once __DIR__ . '/../../includes/email_service.php';

        // Set global $db AFTER require_once, since db_connection.php overwrites it
        $GLOBALS['db'] = $this->db;
        global $db;
        $db = $this->db;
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

    // ── Email redirect for newsletters ────────────────────────

    public function testGetEmailRedirectListReturnsEmptyByDefault(): void
    {
        $this->assertSame([], getEmailRedirectList());
    }

    public function testGetEmailRedirectListReadsFromAppSettings(): void
    {
        $this->db->exec("INSERT OR REPLACE INTO app_settings (key, value) VALUES ('email_redirect', 'dev@example.com, test@example.com')");
        $list = getEmailRedirectList();
        $this->assertSame(['dev@example.com', 'test@example.com'], $list);
    }

    public function testEmailRedirectSwapsRecipientAndPrefixesSubject(): void
    {
        // Simulate what newsletters/process_email_queue.php does
        $this->db->exec("INSERT OR REPLACE INTO app_settings (key, value) VALUES ('email_redirect', 'dev@example.com')");

        $originalRecipient = 'real-subscriber@gov.bc.ca';
        $originalSubject = 'Weekly Newsletter';

        $sendTo = [$originalRecipient];
        $subject = $originalSubject;
        $redirectList = getEmailRedirectList();
        if ($redirectList) {
            $subject = '[TEST → ' . $originalRecipient . '] ' . $subject;
            $sendTo = $redirectList;
        }

        $this->assertSame(['dev@example.com'], $sendTo);
        $this->assertSame('[TEST → real-subscriber@gov.bc.ca] Weekly Newsletter', $subject);
    }

    public function testNoRedirectSendsToOriginalRecipient(): void
    {
        // No redirect configured — app_settings empty
        $originalRecipient = 'real-subscriber@gov.bc.ca';
        $subject = 'Weekly Newsletter';

        $sendTo = [$originalRecipient];
        $redirectList = getEmailRedirectList();
        if ($redirectList) {
            $subject = '[TEST → ' . $originalRecipient . '] ' . $subject;
            $sendTo = $redirectList;
        }

        $this->assertSame(['real-subscriber@gov.bc.ca'], $sendTo);
        $this->assertSame('Weekly Newsletter', $subject);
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

    // ── triggerEmailEvent → queue integration ──────────────────

    public function testTriggerEmailEventQueuesInsteadOfSendingInline(): void
    {
        // Set up a template with submitter recipient type
        $this->db->exec("
            UPDATE email_templates
            SET body_html = '<p>Hello {{partner_name}}</p>',
                body_text = 'Hello {{partner_name}}'
            WHERE slug = 'partner-request-confirmation'
        ");

        $results = triggerEmailEvent('partner.requested', [
            'partner_name' => 'Acme Corp',
            'submitter_email' => 'submitter@example.com',
        ]);

        // Should have queued results (not skipped due to missing CHES)
        $queued = array_filter($results, fn($r) => $r['status'] === 'queued');
        $this->assertNotEmpty($queued, 'At least one template should be queued');

        // Verify rows landed in email_queue
        $queueRows = $this->db->query("SELECT * FROM email_queue WHERE status = 'pending'")->fetchAll();
        $this->assertGreaterThan(0, count($queueRows));

        // Find the submitter's queued row
        $submitterRows = array_filter($queueRows, fn($r) => $r['recipient_email'] === 'submitter@example.com');
        $this->assertNotEmpty($submitterRows, 'Submitter should have a queued email');

        $row = array_values($submitterRows)[0];
        $this->assertNotEmpty($row['subject']);
        $this->assertNotEmpty($row['body_text']);
    }

    public function testTriggerEmailEventQueuesOneRowPerRecipient(): void
    {
        // Use the superusers template — TEST002 is a superuser in basic_data
        $this->db->exec("
            UPDATE email_templates
            SET body_html = '<p>Partner: {{partner_name}}</p>',
                body_text = 'Partner: {{partner_name}}'
            WHERE slug = 'partner-request-team-notify'
        ");

        // Add a second superuser so we get multiple recipients
        $this->db->exec("
            INSERT INTO people (IDIR, Role, Name, Email, Status, Super, role_level, Title)
            VALUES ('SUPER2', 'Admin', 'Super Two', 'super2@example.com', 'Active', '1', 2, 'Admin')
        ");

        $results = triggerEmailEvent('partner.requested', [
            'partner_name' => 'Test Partner',
            'submitter_email' => 'sub@example.com',
        ]);

        // Count queue rows for the superuser template
        $count = (int) $this->db->query("SELECT COUNT(*) FROM email_queue")->fetchColumn();
        // At least 2 queue rows (one per superuser) + 1 for the submitter confirmation
        $this->assertGreaterThanOrEqual(3, $count, 'Should queue one row per recipient');
    }

    public function testTriggerEmailEventLogsQueuedStatus(): void
    {
        $this->db->exec("
            UPDATE email_templates
            SET body_html = '<p>Hello</p>', body_text = 'Hello'
            WHERE slug = 'partner-request-confirmation'
        ");

        triggerEmailEvent('partner.requested', [
            'partner_name' => 'Test',
            'submitter_email' => 'log-test@example.com',
        ]);

        // email_log should record 'queued' status, not 'sent' or 'skipped'
        $logRows = $this->db->query("
            SELECT status FROM email_log
            WHERE template_slug = 'partner-request-confirmation'
        ")->fetchAll();

        $this->assertNotEmpty($logRows);
        $this->assertEquals('queued', $logRows[0]['status']);
    }

    public function testTriggerEmailEventStoresContextJsonInQueue(): void
    {
        $this->db->exec("
            UPDATE email_templates
            SET body_html = '<p>Hi</p>', body_text = 'Hi'
            WHERE slug = 'partner-request-confirmation'
        ");

        triggerEmailEvent('partner.requested', [
            'partner_name' => 'Context Corp',
            'submitter_email' => 'ctx@example.com',
        ]);

        $row = $this->db->query("
            SELECT context_json FROM email_queue
            WHERE recipient_email = 'ctx@example.com'
        ")->fetch();

        $this->assertNotNull($row['context_json']);
        $context = json_decode($row['context_json'], true);
        $this->assertEquals('partner.requested', $context['event_trigger']);
        $this->assertEquals('partner-request-confirmation', $context['template_slug']);
    }

    public function testTriggerEmailEventSkipsTemplatesWithNoRecipients(): void
    {
        // dynamic template with no dynamic recipients passed
        $this->db->exec("
            UPDATE email_templates
            SET body_html = '<p>Hi</p>', body_text = 'Hi'
            WHERE slug = 'partner-approved-welcome'
        ");

        $results = triggerEmailEvent('partner.approved', [
            'partner_name' => 'Test',
        ]);

        $skipped = array_filter($results, fn($r) => $r['status'] === 'skipped');
        $this->assertNotEmpty($skipped, 'Template with no recipients should still be skipped');
    }

    public function testTriggerEmailEventReturnsSummaryWithQueuedCount(): void
    {
        $this->db->exec("
            UPDATE email_templates
            SET body_html = '<p>Hi</p>', body_text = 'Hi'
            WHERE slug = 'partner-request-confirmation'
        ");

        $results = triggerEmailEvent('partner.requested', [
            'partner_name' => 'Summary Test',
            'submitter_email' => 'sum@example.com',
        ]);

        $summary = summarizeEmailTriggerResults($results);
        $this->assertStringContainsString('queued', $summary);
    }
}
