<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

/**
 * Digest staging and processing.
 *
 * The rule that matters here: an item staged into notification_digest_items is
 * a notification that has ALREADY been withheld from instant delivery. If a
 * digest run never picks it up, the notification is not delayed — it is lost,
 * silently and permanently. Nothing else ever sends it.
 */
class DigestServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../includes/digest_service.php';
        $this->seedDigestTemplate();
    }

    public function testProcessesItemsStagedToday(): void
    {
        $personId = $this->makeDigestPerson('digestuser', 'digestuser@gov.bc.ca');
        $this->stageItemOn($personId, 'digestuser@gov.bc.ca', date('Y-m-d'));

        $stats = processDailyDigests($this->db, date('Y-m-d'));

        $this->assertSame(1, $stats['sent']);
        $this->assertSame('batched', $this->statusOfItems($personId));
    }

    public function testProcessesItemsStagedOnAnEarlierDay(): void
    {
        // Anything staged after the send minute gets stamped with that day's
        // date and the next run only ever looked at its own date, so a 7.5-hour
        // window of notifications every day was orphaned forever.
        $personId = $this->makeDigestPerson('lateuser', 'lateuser@gov.bc.ca');
        $this->stageItemOn($personId, 'lateuser@gov.bc.ca', '2026-07-01');

        $stats = processDailyDigests($this->db, '2026-07-02');

        $this->assertSame(1, $stats['sent'], 'yesterday\'s late items must still go out');
        $this->assertSame('batched', $this->statusOfItems($personId));
    }

    public function testBundlesBacklogAndTodayIntoOneEmail(): void
    {
        $personId = $this->makeDigestPerson('mixeduser', 'mixeduser@gov.bc.ca');
        $this->stageItemOn($personId, 'mixeduser@gov.bc.ca', '2026-06-30');
        $this->stageItemOn($personId, 'mixeduser@gov.bc.ca', '2026-07-01');
        $this->stageItemOn($personId, 'mixeduser@gov.bc.ca', '2026-07-02');

        $stats = processDailyDigests($this->db, '2026-07-02');

        $this->assertSame(1, $stats['sent'], 'one digest per person, not one per date');
        $queued = (int)$this->db->query("SELECT COUNT(*) FROM email_queue")->fetchColumn();
        $this->assertSame(1, $queued);

        $batched = (int)$this->db->query(
            "SELECT COUNT(*) FROM notification_digest_items WHERE status = 'batched'"
        )->fetchColumn();
        $this->assertSame(3, $batched, 'every outstanding item should be consumed');
    }

    public function testDoesNotProcessItemsStagedForALaterDay(): void
    {
        // A future-dated item is not yet due; sweeping forward would send early.
        $personId = $this->makeDigestPerson('futureuser', 'futureuser@gov.bc.ca');
        $this->stageItemOn($personId, 'futureuser@gov.bc.ca', '2026-07-03');

        $stats = processDailyDigests($this->db, '2026-07-02');

        $this->assertSame(0, $stats['sent']);
        $this->assertSame('pending', $this->statusOfItems($personId));
    }

    public function testLeavesNoPendingItemsBehindAfterARun(): void
    {
        // The invariant, stated directly: after a run, nothing outstanding is
        // left stranded in the past.
        $a = $this->makeDigestPerson('user_a', 'user_a@gov.bc.ca');
        $b = $this->makeDigestPerson('user_b', 'user_b@gov.bc.ca');
        $this->stageItemOn($a, 'user_a@gov.bc.ca', '2026-06-28');
        $this->stageItemOn($b, 'user_b@gov.bc.ca', '2026-07-01');
        $this->stageItemOn($b, 'user_b@gov.bc.ca', '2026-07-02');

        processDailyDigests($this->db, '2026-07-02');

        $stranded = (int)$this->db->query(
            "SELECT COUNT(*) FROM notification_digest_items
             WHERE status = 'pending' AND digest_date <= '2026-07-02'"
        )->fetchColumn();
        $this->assertSame(0, $stranded, 'no item may be left pending with a past digest_date');
    }

    public function testStageDigestItemStampsToday(): void
    {
        $personId = $this->makeDigestPerson('stampuser', 'stampuser@gov.bc.ca');
        $person = ['id' => $personId, 'email' => 'stampuser@gov.bc.ca'];
        $template = ['id' => null, 'slug' => 'course-updated', 'event_trigger' => 'course.updated'];

        stageDigestItem($this->db, $person, $template, 'Subject', 'text', '<p>html</p>', []);

        $stamped = $this->db->query(
            "SELECT digest_date FROM notification_digest_items ORDER BY id DESC LIMIT 1"
        )->fetchColumn();
        $this->assertSame(date('Y-m-d'), $stamped);
    }

    // ── helpers ────────────────────────────────────────────

    private function seedDigestTemplate(): void
    {
        $exists = $this->db->query(
            "SELECT COUNT(*) FROM email_templates WHERE slug = 'daily-notification-digest'"
        )->fetchColumn();
        if ((int)$exists > 0) {
            return;
        }
        $this->db->prepare("
            INSERT INTO email_templates (slug, name, event_trigger, subject, body_text, body_html, recipient_type, is_active)
            VALUES ('daily-notification-digest', 'Daily Digest', 'notifications.daily_digest',
                    'Your digest ({{item_count}})', '{{digest_body}}', '{{digest_body}}', 'dynamic', 1)
        ")->execute();
    }

    private function makeDigestPerson(string $idir, string $email): int
    {
        $this->db->prepare("
            INSERT INTO people (idir, name, email, status, role_level, email_notification_mode)
            VALUES (?, ?, ?, 'Active', 0, 'daily_digest')
        ")->execute([$idir, ucfirst($idir), $email]);

        return (int)$this->db->lastInsertId();
    }

    private function stageItemOn(int $personId, string $email, string $digestDate): void
    {
        $this->db->prepare("
            INSERT INTO notification_digest_items
                (person_id, recipient_email, template_id, template_slug, event_trigger,
                 source_subject, source_body_text, source_body_html, context_json, digest_date)
            VALUES (?, ?, NULL, 'course-updated', 'course.updated', 'A course changed',
                    'body text', '<p>body html</p>', '{}', ?)
        ")->execute([$personId, $email, $digestDate]);
    }

    private function statusOfItems(int $personId): string
    {
        return (string)$this->db->query(
            "SELECT DISTINCT status FROM notification_digest_items WHERE person_id = $personId"
        )->fetchColumn();
    }
}
