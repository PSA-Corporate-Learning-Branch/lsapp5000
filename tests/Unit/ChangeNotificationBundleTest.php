<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;

class ChangeNotificationBundleTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        require_once __DIR__ . '/../../includes/email_service.php';
        require_once __DIR__ . '/../../includes/digest_service.php';
        $GLOBALS['db'] = $this->db;
        $this->db->exec("INSERT INTO courses_changes (changeid, courseid, category, description, scope, created_by_id, assign_to_id)
            VALUES ('BUNDLE-1', 'COURSE001', 'Content', 'Fix guide', 'Minor', 1, 1),
                   ('BUNDLE-2', 'COURSE001', 'Content', 'Fix guide', 'Minor', 1, 1)");
    }

    private function context(array $extra = []): array
    {
        return array_replace([
            'changeid' => 'BUNDLE-1', 'course_name' => 'Test Course', 'category' => 'Content',
            'scope' => 'Minor', 'creator_name' => 'Test User 1', 'submitter_email' => 'test1@example.com',
            'assignee_name' => 'Test User 1', 'assignee_email' => 'test1@example.com',
            'view_url' => 'https://example.com/request', 'description_preview' => 'Fix guide',
        ], $extra);
    }

    private function stage(string $event, array $extra = [], int $now = 1000, string $email = 'test1@example.com'): int
    {
        return stageChangeNotification($this->db, ['event_trigger' => $event], $this->context($extra), $email, $now);
    }

    private function queuedBody(): string
    {
        return (string)$this->db->query('SELECT body_text FROM email_queue ORDER BY id LIMIT 1')->fetchColumn();
    }

    public function testSubmitterAssigneePoolAndStakeholderShareOneSummary(): void
    {
        $this->db->exec("INSERT INTO functions (id, category, name) VALUES (27, 'Test', 'Pool')");
        $this->db->exec('INSERT INTO functions_people (function_id, person_id) VALUES (27, 1)');
        $this->db->exec("UPDATE email_templates SET recipient_function_id = 27 WHERE slug = 'course-change-created-pool'");
        triggerEmailEvent('course.change.created', $this->context(), ['test1@example.com'], $this->db);
        triggerEmailEvent('course.change.created.stakeholder', $this->context(), ['TEST1@example.com'], $this->db);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM email_queue')->fetchColumn());
        $this->assertSame(1, (int)$this->db->query('SELECT COUNT(*) FROM change_notification_bundles')->fetchColumn());
        $due = (int)$this->db->query('SELECT due_at FROM change_notification_bundles')->fetchColumn();
        $this->assertSame(0, processChangeNotificationBundles($this->db, $due - 1)['queued']);
        $this->assertSame(1, processChangeNotificationBundles($this->db, $due)['queued']);
        $this->assertStringContainsString('Your change request was created', $this->queuedBody());
        $this->assertStringContainsString('Assigned to you.', $this->queuedBody());
        $this->assertSame(0, processChangeNotificationBundles($this->db, $due + 1)['queued']);
    }

    public function testFixedWindowPreservesFirstAndFinalStatusAndDistinctComments(): void
    {
        $id = $this->stage('course.change.created');
        $this->assertSame($id, $this->stage('course.change.progress', ['previous_progress' => 'Not Started', 'progress' => 'In Progress'], 1200));
        $this->stage('course.change.comment', ['comment_id' => 1, 'commenter_name' => 'Alex', 'comment_preview' => 'Ready'], 1300);
        $this->stage('course.change.comment', ['comment_id' => 1, 'commenter_name' => 'Alex', 'comment_preview' => 'Ready'], 1300);
        $this->stage('course.change.comment', ['comment_id' => 2, 'commenter_name' => 'Alex', 'comment_preview' => 'Ready'], 1400);
        $this->stage('course.change.closed', ['previous_progress' => 'In Progress', 'progress' => 'Closed'], 1599);
        $this->assertSame(1600, (int)$this->db->query('SELECT due_at FROM change_notification_bundles')->fetchColumn());
        processChangeNotificationBundles($this->db, 1600);
        $body = $this->queuedBody();
        $this->assertStringContainsString('Status: Not Started → Closed', $body);
        $this->assertStringNotContainsString('In Progress', $body);
        $this->assertStringContainsString('2 comments added.', $body);
        $this->assertSame(2, substr_count($body, 'Alex: Ready'));
        $this->assertSame(1, substr_count($body, 'Status:'), 'The final status should not be repeated beside its transition');
        $reverted = renderChangeNotification([
            'course_name' => 'Test', 'progress' => 'Not Started',
            'changes' => ['progress' => ['from' => 'Not Started', 'to' => 'Not Started']],
        ], 'test1@example.com');
        $this->assertStringContainsString('Status: Not Started', $reverted['text']);
        $this->assertStringNotContainsString('→', $reverted['text']);
    }

    public function testBoundaryAndSeparateRecipientsAndRequestsGetSeparateWindows(): void
    {
        $first = $this->stage('course.change.created');
        $this->stage('course.change.created', ['changeid' => 'BUNDLE-2']);
        $this->stage('course.change.created', email: 'test2@example.com');
        $next = $this->stage('course.change.progress', ['progress' => 'Closed'], 1600);
        $this->assertNotSame($first, $next);
        $this->assertSame(3, processChangeNotificationBundles($this->db, 1600)['queued']);
        $this->assertSame(1, processChangeNotificationBundles($this->db, 2200)['queued']);
    }

    public function testOwnCommentEnrichesExistingSummaryWithoutCreatingANewRecipient(): void
    {
        $this->stage('course.change.created', now: time());
        triggerEmailEvent('course.change.comment', $this->context([
            'comment_id' => 1, 'commenter_name' => 'Test User 1', 'comment_preview' => 'My own comment',
        ]), [], $this->db);
        $this->assertSame(1, (int)$this->db->query('SELECT COUNT(*) FROM change_notification_bundles')->fetchColumn());
        processChangeNotificationBundles($this->db, time() + 601);
        $this->assertStringContainsString('My own comment', $this->queuedBody());
    }

    public function testLaterAssignmentUpdatesOriginalRecipientsWithoutExtendingWindow(): void
    {
        $this->stage('course.change.created', now: time());
        triggerEmailEvent('course.change.assigned', $this->context([
            'assignee_name' => 'Test User 2', 'assignee_email' => 'test2@example.com', 'previous_assignee_name' => 'Test User 1',
        ]), ['test2@example.com'], $this->db);
        processChangeNotificationBundles($this->db, time() + 601);
        $this->assertStringContainsString('Assigned to: Test User 2', $this->queuedBody());
        $this->assertStringNotContainsString('Assigned to you.', $this->queuedBody());
    }

    public function testDailyDigestReceivesOneSemanticSummaryAndPreferenceAtDeliveryIsRespected(): void
    {
        $this->stage('course.change.created');
        $this->stage('course.change.comment', ['comment_id' => 1, 'comment_preview' => 'A useful update']);
        $this->db->exec("UPDATE people SET email_notification_mode = 'daily_digest' WHERE id = 1");
        $this->assertSame(1, processChangeNotificationBundles($this->db, 1600)['digest']);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM email_queue')->fetchColumn());
        $items = $this->db->query('SELECT * FROM notification_digest_items')->fetchAll();
        $this->assertCount(1, $items);
        $this->assertStringContainsString('A useful update', renderDigestBodies($items)['text']);
        processDailyDigests($this->db, date('Y-m-d'));
        $this->assertStringContainsString('A useful update', $this->queuedBody());
    }

    public function testDryRunIsReadOnlyAndQueueFailureCanBeRetried(): void
    {
        $this->stage('course.change.created');
        $before = $this->db->query('SELECT * FROM change_notification_bundles')->fetchAll();
        $this->assertSame(1, processChangeNotificationBundles($this->db, 1600, true)['queued']);
        $this->assertSame($before, $this->db->query('SELECT * FROM change_notification_bundles')->fetchAll());
        $this->db->exec("CREATE TRIGGER fail_queue BEFORE INSERT ON email_queue BEGIN SELECT RAISE(ABORT, 'queue unavailable'); END");
        $this->assertSame(1, processChangeNotificationBundles($this->db, 1600)['failed']);
        $this->assertSame('pending', $this->db->query('SELECT status FROM change_notification_bundles')->fetchColumn());
        $this->db->exec('DROP TRIGGER fail_queue');
        $this->assertSame(1, processChangeNotificationBundles($this->db, 1600)['queued']);
        $this->assertSame(1, (int)$this->db->query('SELECT COUNT(*) FROM email_queue')->fetchColumn());
    }

    public function testInactiveRecipientAndDeletedRequestAreSkipped(): void
    {
        $this->stage('course.change.created');
        $this->stage('course.change.created', ['changeid' => 'BUNDLE-2'], email: 'test2@example.com');
        $this->db->exec("UPDATE people SET status = 'Inactive' WHERE id = 1");
        $this->db->exec("DELETE FROM courses_changes WHERE changeid = 'BUNDLE-2'");
        $this->assertSame(2, processChangeNotificationBundles($this->db, 1600)['skipped']);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM email_queue')->fetchColumn());
    }

    public function testFailureAfterQueueInsertRollsBackAndMixedCaseAddressKeepsDailyPreference(): void
    {
        $this->stage('course.change.created');
        $this->db->exec("CREATE TRIGGER fail_bundle BEFORE UPDATE ON change_notification_bundles
            WHEN NEW.status = 'queued' BEGIN SELECT RAISE(ABORT, 'cannot mark queued'); END");
        $this->assertSame(1, processChangeNotificationBundles($this->db, 1600)['failed']);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM email_queue')->fetchColumn());
        $this->db->exec('DROP TRIGGER fail_bundle');
        $this->db->exec("UPDATE people SET email = 'TEST1@example.com', email_notification_mode = 'daily_digest' WHERE id = 1");
        $this->assertSame(1, processChangeNotificationBundles($this->db, 1600)['digest']);
        $this->assertSame(1, (int)$this->db->query('SELECT COUNT(*) FROM notification_digest_items')->fetchColumn());
    }

    public function testRecipientChoicesAndDisabledTemplatesAreHonoured(): void
    {
        triggerEmailEvent('course.change.created', $this->context(['recipient_allowlist' => []]), ['test1@example.com'], $this->db);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM change_notification_bundles')->fetchColumn());
        $this->db->exec("UPDATE email_templates SET is_active = 0 WHERE event_trigger = 'course.change.created'");
        triggerEmailEvent('course.change.created', $this->context(), ['test1@example.com'], $this->db);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM change_notification_bundles')->fetchColumn());
    }

    public function testSummaryEscapesUntrustedTextAndDoesNotLinkUnsafeUrl(): void
    {
        $bodies = renderChangeNotification([
            'course_name' => '<script>bad()</script>', 'view_url' => 'javascript:bad()',
            'comments' => [['author' => '<img>', 'preview' => '<svg onload=bad()>']],
        ], 'test1@example.com');
        $this->assertStringNotContainsString('<script>', $bodies['html']);
        $this->assertStringNotContainsString('<svg', $bodies['html']);
        $this->assertStringNotContainsString('href=', $bodies['html']);
        $this->assertStringContainsString('&lt;svg', $bodies['html']);
    }
}
