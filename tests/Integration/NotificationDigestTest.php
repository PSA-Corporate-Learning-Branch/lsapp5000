<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;
use PDO;

class NotificationDigestTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');

        require_once __DIR__ . '/../../includes/email_service.php';
        require_once __DIR__ . '/../../includes/digest_service.php';

        $GLOBALS['db'] = $this->db;
        global $db;
        $db = $this->db;

        // All digest-eligible templates need non-empty bodies so rendering works
        $this->db->exec("
            UPDATE email_templates
            SET body_html = '<p>Event for {{course_name}}</p>',
                body_text = 'Event for {{course_name}}'
            WHERE body_html = '' OR body_html IS NULL
        ");
    }

    // ── Schema ──────────────────────────────────────────────────

    public function testPeopleHasEmailNotificationModeColumn(): void
    {
        $cols = $this->db->query("PRAGMA table_info(people)")->fetchAll();
        $names = array_column($cols, 'name');
        $this->assertContains('email_notification_mode', $names);

        $default = $this->db->query("SELECT email_notification_mode FROM people WHERE IDIR = 'TEST001'")->fetchColumn();
        $this->assertSame('instant', $default, 'New column must default to instant');
    }

    public function testEmailTemplatesHasAllowDailyDigestColumn(): void
    {
        $cols = $this->db->query("PRAGMA table_info(email_templates)")->fetchAll();
        $names = array_column($cols, 'name');
        $this->assertContains('allow_daily_digest', $names);
    }

    public function testNotificationDigestItemsTableExists(): void
    {
        $name = $this->db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='notification_digest_items'")->fetchColumn();
        $this->assertSame('notification_digest_items', $name);
    }

    public function testEmailLogAcceptsDeferredStatus(): void
    {
        $this->db->exec("
            INSERT INTO email_log (event_trigger, template_slug, recipients, subject, body_preview, status)
            VALUES ('course.change.comment', 'course-change-comment', 't@x', 'Test', 'preview', 'deferred')
        ");
        $row = $this->db->query("SELECT status FROM email_log ORDER BY id DESC LIMIT 1")->fetch();
        $this->assertSame('deferred', $row['status']);
    }

    public function testDigestTemplateIsSeeded(): void
    {
        $row = $this->db->query("
            SELECT slug, event_trigger, recipient_type, is_active, allow_daily_digest
            FROM email_templates WHERE slug = 'daily-notification-digest'
        ")->fetch();
        $this->assertNotFalse($row, 'daily-notification-digest template must be seeded');
        $this->assertSame('notifications.daily_digest', $row['event_trigger']);
        $this->assertSame('dynamic', $row['recipient_type']);
        $this->assertSame(1, (int)$row['is_active']);
        $this->assertSame(0, (int)$row['allow_daily_digest']);
    }

    public function testInitialAllowlistIsSeeded(): void
    {
        $allowed = $this->db->query("
            SELECT slug FROM email_templates WHERE allow_daily_digest = 1 ORDER BY slug
        ")->fetchAll(PDO::FETCH_COLUMN);

        $this->assertSame([
            'content-scan-changes',
            'course-change-closed',
            'course-change-comment',
            'course-change-progress',
            'course-requested-team-notify',
            'course-updated-team-notify',
            'documentation-page-updated',
            'elm-sync-new-course',
            'page-feedback-closed-submitter',
            'page-feedback-mention',
        ], $allowed);
    }

    public function testAuditTriggerIncludesEmailNotificationMode(): void
    {
        $this->db->exec("UPDATE people SET email_notification_mode = 'daily_digest' WHERE IDIR = 'TEST001'");
        $row = $this->db->query("
            SELECT changes_json FROM audit_log
            WHERE event_type = 'people.updated' AND entity_id = 'TEST001'
            ORDER BY id DESC LIMIT 1
        ")->fetch();

        $this->assertNotFalse($row, 'Update should fire audit trigger');
        $diff = json_decode($row['changes_json'], true);
        $this->assertIsArray($diff);
        $this->assertArrayHasKey('email_notification_mode', $diff);
        $this->assertSame('daily_digest', $diff['email_notification_mode']['new']);
    }

    public function testAuditTriggerIncludesAllowDailyDigest(): void
    {
        $this->db->exec("UPDATE email_templates SET allow_daily_digest = 1 WHERE slug = 'partner-request-confirmation'");
        $row = $this->db->query("
            SELECT changes_json FROM audit_log
            WHERE event_type = 'email_templates.updated'
            ORDER BY id DESC LIMIT 1
        ")->fetch();

        $this->assertNotFalse($row);
        $diff = json_decode($row['changes_json'], true);
        $this->assertArrayHasKey('allow_daily_digest', $diff);
        $this->assertSame(1, (int)$diff['allow_daily_digest']['new']);
    }

    // ── Scheduler registration ──────────────────────────────────

    public function testDailyDigestScheduledTaskIsRegistered(): void
    {
        $row = $this->db->query("
            SELECT key, schedule FROM scheduled_tasks WHERE key = 'daily_notification_digest'
        ")->fetch();
        $this->assertNotFalse($row);
        $this->assertSame('* * * * *', $row['schedule']);
    }

    // ── findActivePersonByEmail() ───────────────────────────────

    public function testFindActivePersonByEmailReturnsOneMatch(): void
    {
        $person = findActivePersonByEmail($this->db, 'test1@example.com');
        $this->assertIsArray($person);
        $this->assertSame('TEST001', $person['idir']);
    }

    public function testFindActivePersonByEmailReturnsNullForNoMatch(): void
    {
        $this->assertNull(findActivePersonByEmail($this->db, 'nobody@elsewhere.com'));
    }

    public function testFindActivePersonByEmailReturnsNullForInactive(): void
    {
        $this->db->exec("UPDATE people SET Status = 'Inactive' WHERE IDIR = 'TEST001'");
        $this->assertNull(findActivePersonByEmail($this->db, 'test1@example.com'));
    }

    public function testFindActivePersonByEmailReturnsNullOnAmbiguity(): void
    {
        $this->db->exec("
            INSERT INTO people (IDIR, Name, Email, Status, role_level)
            VALUES ('DUP001', 'Dup One', 'shared@example.com', 'Active', 0),
                   ('DUP002', 'Dup Two', 'shared@example.com', 'Active', 0)
        ");
        $this->assertNull(findActivePersonByEmail($this->db, 'shared@example.com'));
    }

    // ── resolveDeliveryMode() ───────────────────────────────────

    public function testResolveDeliveryModeReturnsInstantForNonDigestTemplate(): void
    {
        $tpl = ['slug' => 'partner-request-confirmation', 'allow_daily_digest' => 0];
        $this->db->exec("UPDATE people SET email_notification_mode = 'daily_digest' WHERE IDIR = 'TEST001'");

        $this->assertSame('instant', resolveDeliveryMode($this->db, $tpl, 'test1@example.com'));
    }

    public function testResolveDeliveryModeReturnsInstantForExternalRecipient(): void
    {
        $tpl = ['slug' => 'course-change-comment', 'allow_daily_digest' => 1];
        $this->assertSame('instant', resolveDeliveryMode($this->db, $tpl, 'external@elsewhere.com'));
    }

    public function testResolveDeliveryModeReturnsInstantWhenPreferenceIsInstant(): void
    {
        $tpl = ['slug' => 'course-change-comment', 'allow_daily_digest' => 1];
        // TEST001 defaults to 'instant'
        $this->assertSame('instant', resolveDeliveryMode($this->db, $tpl, 'test1@example.com'));
    }

    public function testResolveDeliveryModeReturnsDigestWhenAllConditionsMet(): void
    {
        $tpl = ['slug' => 'course-change-comment', 'allow_daily_digest' => 1];
        $this->db->exec("UPDATE people SET email_notification_mode = 'daily_digest' WHERE IDIR = 'TEST001'");

        $this->assertSame('digest', resolveDeliveryMode($this->db, $tpl, 'test1@example.com'));
    }

    // ── triggerEmailEvent routing ───────────────────────────────

    public function testTriggerEmailEventStagesDigestItemForOptedInRecipient(): void
    {
        $this->db->exec("UPDATE people SET email_notification_mode = 'daily_digest' WHERE IDIR = 'TEST001'");
        $this->db->exec("UPDATE email_templates SET allow_daily_digest = 1 WHERE slug = 'course-updated-telemetry'");

        // Use course.updated event, with TEST001 assigned to the Telemetry function
        $this->db->exec("INSERT OR IGNORE INTO functions (id, category, name) VALUES (36, 'Telemetry', 'Telemetry Monitoring')");
        $this->db->exec("DELETE FROM functions_people WHERE function_id = 36");
        $this->db->exec("INSERT INTO functions_people (function_id, person_id) VALUES (36, 1)");
        $this->db->exec("UPDATE email_templates SET recipient_function_id = 36 WHERE slug = 'course-updated-telemetry'");

        // Disable the other two course.updated templates so they don't interfere
        $this->db->exec("UPDATE email_templates SET is_active = 0 WHERE slug IN ('course-updated-team-notify','course-updated-confirmation')");

        $beforeQueue = (int)$this->db->query("SELECT COUNT(*) FROM email_queue")->fetchColumn();

        triggerEmailEvent('course.updated', [
            'course_name' => 'Leadership 101',
            'course_url' => 'https://example.com/course/COURSE001',
            'submitter_email' => 'editor@example.com',
        ]);

        $afterQueue = (int)$this->db->query("SELECT COUNT(*) FROM email_queue")->fetchColumn();
        $this->assertSame($beforeQueue, $afterQueue, 'Opted-in recipient should NOT land in email_queue');

        $digestItems = $this->db->query("
            SELECT p.IDIR AS person_idir, ndi.recipient_email, ndi.template_slug, ndi.event_trigger, ndi.status
            FROM notification_digest_items ndi
            JOIN people p ON p.id = ndi.person_id
            WHERE p.IDIR = 'TEST001'
        ")->fetchAll();

        $this->assertCount(1, $digestItems, 'Exactly one digest item should be staged');
        $this->assertSame('test1@example.com', $digestItems[0]['recipient_email']);
        $this->assertSame('course-updated-telemetry', $digestItems[0]['template_slug']);
        $this->assertSame('pending', $digestItems[0]['status']);
    }

    public function testTriggerEmailEventQueuesForInstantRecipient(): void
    {
        // TEST001 stays at default 'instant'
        $this->db->exec("UPDATE email_templates SET allow_daily_digest = 1 WHERE slug = 'course-change-comment'");

        triggerEmailEvent('course.change.comment', [
            'course_name' => 'Leadership 101',
            'category' => 'Typo',
        ], ['test1@example.com']);

        $queue = $this->db->query("SELECT recipient_email FROM email_queue WHERE recipient_email = 'test1@example.com'")->fetchAll();
        $this->assertNotEmpty($queue);

        $digest = (int)$this->db->query("SELECT COUNT(*) FROM notification_digest_items")->fetchColumn();
        $this->assertSame(0, $digest);
    }

    public function testTriggerEmailEventSplitsMixedRecipients(): void
    {
        // TEST001 opts in; TEST002 stays instant; TEST003 stays instant
        $this->db->exec("UPDATE people SET email_notification_mode = 'daily_digest' WHERE IDIR = 'TEST001'");
        $this->db->exec("UPDATE email_templates SET allow_daily_digest = 1 WHERE slug = 'course-change-comment'");

        triggerEmailEvent('course.change.comment', [
            'course_name' => 'Leadership 101',
            'category' => 'Typo',
        ], ['test1@example.com', 'test2@example.com', 'test3@example.com', 'external@elsewhere.com']);

        $digestEmails = $this->db->query("SELECT recipient_email FROM notification_digest_items")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame(['test1@example.com'], $digestEmails);

        $queuedEmails = $this->db->query("
            SELECT recipient_email FROM email_queue WHERE subject LIKE '%Typo%'
            ORDER BY recipient_email
        ")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame(['external@elsewhere.com', 'test2@example.com', 'test3@example.com'], $queuedEmails);
    }

    public function testTriggerEmailEventIgnoresPreferenceForNonDigestEligibleTemplate(): void
    {
        // Even if person opts in, a template without the flag stays instant
        $this->db->exec("UPDATE people SET email_notification_mode = 'daily_digest' WHERE IDIR = 'TEST001'");
        // course-change-comment has allow_daily_digest=1 by default from the seed;
        // explicitly turn it off for this test
        $this->db->exec("UPDATE email_templates SET allow_daily_digest = 0 WHERE slug = 'course-change-comment'");

        triggerEmailEvent('course.change.comment', [
            'course_name' => 'X',
            'category' => 'Y',
        ], ['test1@example.com']);

        $digest = (int)$this->db->query("SELECT COUNT(*) FROM notification_digest_items")->fetchColumn();
        $this->assertSame(0, $digest);

        $queue = (int)$this->db->query("SELECT COUNT(*) FROM email_queue WHERE recipient_email = 'test1@example.com'")->fetchColumn();
        $this->assertSame(1, $queue);
    }

    public function testTriggerEmailEventLogsDeferredStatus(): void
    {
        $this->db->exec("UPDATE people SET email_notification_mode = 'daily_digest' WHERE IDIR = 'TEST001'");
        $this->db->exec("UPDATE email_templates SET allow_daily_digest = 1 WHERE slug = 'course-change-comment'");

        triggerEmailEvent('course.change.comment', [
            'course_name' => 'X', 'category' => 'Y',
        ], ['test1@example.com']);

        $statuses = $this->db->query("
            SELECT status FROM email_log
            WHERE template_slug = 'course-change-comment'
        ")->fetchAll(PDO::FETCH_COLUMN);

        $this->assertContains('deferred', $statuses);
    }

    // ── processDailyDigests() ───────────────────────────────────

    public function testProcessDailyDigestsBundlesPersonItemsIntoOneQueueRow(): void
    {
        $this->db->exec("UPDATE people SET email_notification_mode = 'daily_digest' WHERE IDIR = 'TEST001'");

        $today = date('Y-m-d');
        $this->stageItem('TEST001', 'test1@example.com', 'course-change-comment', 'course.change.comment', 'Comment on Leadership 101', $today);
        $this->stageItem('TEST001', 'test1@example.com', 'course-change-progress', 'course.change.progress', 'Progress on Leadership 101', $today);
        $this->stageItem('TEST001', 'test1@example.com', 'course-change-closed', 'course.change.closed', 'Closed: Leadership 101', $today);

        $stats = processDailyDigests($this->db, $today);
        $this->assertSame(1, $stats['sent']);

        $queueRows = $this->db->query("
            SELECT recipient_email, subject, body_html FROM email_queue
            WHERE recipient_email = 'test1@example.com'
        ")->fetchAll();

        $this->assertCount(1, $queueRows, 'Three items -> one digest email');
        $this->assertStringContainsString('3 updates', $queueRows[0]['subject']);
        $this->assertStringContainsString('Course change comments', $queueRows[0]['body_html']);
        $this->assertStringContainsString('Course change progress', $queueRows[0]['body_html']);

        $batched = $this->db->query("
            SELECT status, email_queue_id FROM notification_digest_items
        ")->fetchAll();
        foreach ($batched as $row) {
            $this->assertSame('batched', $row['status']);
            $this->assertNotNull($row['email_queue_id']);
        }
    }

    public function testProcessDailyDigestsDoesNotReprocessBatched(): void
    {
        $today = date('Y-m-d');
        $this->stageItem('TEST001', 'test1@example.com', 'course-change-comment', 'course.change.comment', 'First', $today);
        processDailyDigests($this->db, $today);

        $beforeQueue = (int)$this->db->query("SELECT COUNT(*) FROM email_queue")->fetchColumn();
        $stats = processDailyDigests($this->db, $today);
        $afterQueue = (int)$this->db->query("SELECT COUNT(*) FROM email_queue")->fetchColumn();

        $this->assertSame(0, $stats['sent']);
        $this->assertSame($beforeQueue, $afterQueue);
    }

    public function testProcessDailyDigestsSkipsPeopleWithNoPendingItems(): void
    {
        $today = date('Y-m-d');
        $stats = processDailyDigests($this->db, $today);
        $this->assertSame(0, $stats['sent']);
        $queueCount = (int)$this->db->query("SELECT COUNT(*) FROM email_queue")->fetchColumn();
        $this->assertSame(0, $queueCount);
    }

    public function testProcessDailyDigestsSendsItemsLeftOverFromAnEarlierDay(): void
    {
        // This test used to assert the opposite ("ignores items for other
        // dates"), which conflated two different cases and pinned a bug in
        // place. An item is stamped with the date it was staged, but the
        // processor only runs at one configured minute per day — so everything
        // staged after that minute already belongs to a date whose run has
        // been and gone. Ignoring earlier dates did not defer those
        // notifications, it dropped them: a staged item has already been
        // withheld from instant delivery, and nothing else ever sends it.
        // The build spec (daily-email-digest-build-spec-2026-04-23.md) does not
        // contemplate the late-staging window at all.
        $yesterday = date('Y-m-d', strtotime('-1 day'));
        $today = date('Y-m-d');
        $this->stageItem('TEST001', 'test1@example.com', 'course-change-comment', 'course.change.comment', 'Yesterday item', $yesterday);

        $stats = processDailyDigests($this->db, $today);
        $this->assertSame(1, $stats['sent']);
    }

    public function testProcessDailyDigestsIgnoresItemsForFutureDates(): void
    {
        // The half of the old assertion that was right: a future-dated item is
        // not due yet, so sweeping must look backwards only.
        $tomorrow = date('Y-m-d', strtotime('+1 day'));
        $today = date('Y-m-d');
        $this->stageItem('TEST001', 'test1@example.com', 'course-change-comment', 'course.change.comment', 'Tomorrow item', $tomorrow);

        $stats = processDailyDigests($this->db, $today);
        $this->assertSame(0, $stats['sent']);
    }

    public function testProcessDailyDigestsRejectsInsertWithoutPersonId(): void
    {
        // Phase 4 of issue #78: person_id is now NOT NULL. The orphan case
        // is impossible — the schema rejects an INSERT that omits person_id.
        $today = date('Y-m-d');
        $templateId = (int)$this->db->query("SELECT id FROM email_templates WHERE slug = 'course-change-comment'")->fetchColumn();

        $this->expectException(\PDOException::class);
        $this->db->prepare("
            INSERT INTO notification_digest_items
                (person_id, recipient_email, template_id, template_slug, event_trigger,
                 source_subject, source_body_text, source_body_html, context_json, digest_date, status)
            VALUES (NULL, 'test1@example.com', ?, 'course-change-comment', 'course.change.comment',
                'Orphan', 'Orphan', '<p>Orphan</p>', ?, ?, 'pending')
        ")->execute([$templateId, json_encode(['course_name' => 'X']), $today]);
    }

    // ── helpers ─────────────────────────────────────────────────

    private function stageItem(string $idir, string $email, string $slug, string $event, string $subject, string $date): void
    {
        $templateId = (int)$this->db->query("SELECT id FROM email_templates WHERE slug = " . $this->db->quote($slug))->fetchColumn();
        $personIdStmt = $this->db->prepare("SELECT id FROM people WHERE IDIR = :idir COLLATE NOCASE");
        $personIdStmt->execute([':idir' => $idir]);
        $personId = (int)$personIdStmt->fetchColumn();

        $this->db->prepare("
            INSERT INTO notification_digest_items
                (person_id, recipient_email, template_id, template_slug, event_trigger,
                 source_subject, source_body_text, source_body_html, context_json, digest_date, status)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending')
        ")->execute([
            $personId, $email, $templateId ?: null, $slug, $event,
            $subject, strip_tags($subject), "<p>$subject</p>",
            json_encode(['course_name' => 'Leadership 101', 'course_url' => 'https://example.com/c']),
            $date,
        ]);
    }
}
