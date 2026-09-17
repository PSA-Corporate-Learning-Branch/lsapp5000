<?php

namespace App\Tests\Unit;

use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

class NewsletterSyncTest extends TestCase
{
    private PDO $db;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../../newsletters/includes/subscription_sync.php';
        require_once __DIR__ . '/../../newsletters/includes/subscription_history_repair.php';
        $this->db = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->db->exec("PRAGMA foreign_keys = ON;
            CREATE TABLE newsletters (id INTEGER PRIMARY KEY);
            INSERT INTO newsletters VALUES (1), (2);
            CREATE TABLE subscriptions (
                id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL, newsletter_id INTEGER NOT NULL,
                status TEXT, source TEXT, confirmed_at TEXT, created_at TEXT, updated_at TEXT,
                reconfirm_stage INTEGER DEFAULT 0, reconfirm_token TEXT, reconfirm_token_created_at TEXT,
                UNIQUE(email, newsletter_id)
            );
            CREATE TABLE subscription_history (
                id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT, newsletter_id INTEGER,
                action TEXT, timestamp TEXT, submission_id TEXT, raw_data TEXT
            );
            CREATE TABLE last_sync (
                id INTEGER PRIMARY KEY, newsletter_id INTEGER, last_sync_timestamp TEXT,
                sync_type TEXT, records_processed INTEGER, created_at TEXT
            );");
    }

    private function event(string $id, string $action = 'subscribe', string $date = '2026-01-01T12:00:00-08:00', string $email = 'person@example.com'): array
    {
        return ['email' => $email, 'action' => $action, 'form' => ['confirmationId' => $id, 'submittedAt' => $date]];
    }

    private function sync(array $events, int $newsletterId = 1): array
    {
        return syncNewsletterSubmissions($this->db, $newsletterId, 'form-one', $events);
    }

    private function subscriberStatus(): string
    {
        return $this->db->query('SELECT status FROM subscriptions WHERE newsletter_id = 1')->fetchColumn();
    }

    private function history(string $action, string $id, string $date, string $source = 'chefs-sync'): void
    {
        $this->db->prepare('INSERT INTO subscription_history
            (email, newsletter_id, action, timestamp, submission_id, raw_data) VALUES (?, 1, ?, ?, ?, ?)')
            ->execute(['person@example.com', $action, $date, $id, json_encode(['source' => $source])]);
    }

    public function testRepeatedExportsOnlyCountActualTransitions(): void
    {
        $events = [
            $this->event('a'),
            $this->event('b', email: 'two@example.com'),
            $this->event('c', email: 'three@example.com'),
        ];
        $this->assertSame(3, $this->sync($events)['subscribed']);
        $this->assertSame(0, $this->sync($events)['subscribed']);
        $this->assertSame(0, $this->sync($events)['subscribed']);
        $this->assertSame(3, (int)$this->db->query('SELECT COUNT(*) FROM subscription_history')->fetchColumn());
        $this->assertSame(3, (int)$this->db->query('SELECT COUNT(*) FROM subscriptions')->fetchColumn());
    }

    public function testNoOpInputsAreConsumedAndCannotUndoLaterUnsubscribe(): void
    {
        $events = [$this->event('a'), $this->event('b', date: '2026-01-02T12:00:00-08:00')];
        $this->assertSame(1, $this->sync($events)['subscribed']);
        $this->db->exec("UPDATE subscriptions SET status = 'unsubscribed', updated_at = '2026-01-03 12:00:00'");
        $this->history('unsubscribe', 'manual-web-ui', '2026-01-03 12:00:00', 'manual');
        $this->assertSame(0, $this->sync($events)['subscribed']);
        $this->assertSame('unsubscribed', $this->subscriberStatus());
        $this->assertSame(1, $this->sync([$this->event('c', date: '2026-01-04T12:00:00-08:00')])['subscribed']);
    }

    public function testNewestSourceActionWinsRegardlessOfExportOrder(): void
    {
        $result = $this->sync([
            $this->event('b', 'unsubscribe', '2026-01-02T12:00:00-08:00'),
            $this->event('a'),
        ]);
        $this->assertSame(1, $result['subscribed']);
        $this->assertSame(1, $result['unsubscribed']);
        $this->assertSame('unsubscribed', $this->subscriberStatus());
        // A genuinely later source event can arrive after an earlier sync, even if its date precedes that sync.
        $this->assertSame(1, $this->sync([$this->event('c', date: '2026-01-03T12:00:00-08:00')])['subscribed']);
        $this->assertSame(0, $this->sync([$this->event('older', 'unsubscribe', '2026-01-01T13:00:00-08:00')])['unsubscribed']);
        $this->assertSame('active', $this->subscriberStatus());
    }

    public function testInitialUnsubscribeDoesNotCountAsRemovalButAllowsLaterConsent(): void
    {
        $result = $this->sync([$this->event('a', 'unsubscribe')]);
        $this->assertSame(0, $result['unsubscribed']);
        $this->assertSame('unsubscribed', $this->subscriberStatus());
        $this->assertSame(1, $this->sync([$this->event('b', date: '2026-01-02T12:00:00-08:00')])['subscribed']);
    }

    public function testLegacyHistoryAndDeletedAddressesAreNotReplayed(): void
    {
        $this->history('subscribe', 'api-sync', '2026-01-02 12:00:00');
        $this->history('deleted', 'admin-delete', '2026-01-03 12:00:00', 'manual');
        $this->assertSame(0, $this->sync([$this->event('a')])['subscribed']);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM subscriptions')->fetchColumn());
        $this->assertSame(1, $this->sync([$this->event('b', date: '2026-01-04T12:00:00-08:00')])['subscribed']);
    }

    public function testUndatedAndIdlessInputsAreConservativeAndIdempotent(): void
    {
        $event = ['emailAddress' => ' Person@Example.com ', 'subscriptionAction' => 'subscribe'];
        $this->assertSame(1, $this->sync([$event, $event])['subscribed']);
        $this->db->exec("UPDATE subscriptions SET status = 'unsubscribed'");
        $this->assertSame(0, $this->sync([$event, $event + ['confirmationId' => 'new-id']])['subscribed']);
        $this->assertSame('unsubscribed', $this->subscriberStatus());
    }

    public function testStableIdsAreScopedToNewsletter(): void
    {
        $this->assertSame(1, $this->sync([$this->event('a')])['subscribed']);
        $this->assertSame(1, $this->sync([$this->event('a')], 2)['subscribed']);
    }

    public function testLargeExportCountsOnlyFourteenNewSubscribers(): void
    {
        $events = [];
        $insert = $this->db->prepare("INSERT INTO subscriptions
            (email, newsletter_id, status, source, updated_at) VALUES (?, 1, 'active', 'manual', '2025-12-01 12:00:00')");
        for ($i = 0; $i < 488; $i++) {
            $email = "person$i@example.com";
            $events[] = $this->event("submission-$i", email: $email);
            if ($i < 474) {
                $insert->execute([$email]);
            }
        }
        $result = $this->sync($events);
        $this->assertSame(488, $result['processed']);
        $this->assertSame(14, $result['subscribed']);
        $this->assertSame(14, (int)$this->db->query('SELECT COUNT(*) FROM subscription_history')->fetchColumn());
        $this->assertSame(0, $this->sync($events)['subscribed']);
    }

    public function testLegacyFlatIdsAndUndatedNewIdsCannotOverrideLocalRemoval(): void
    {
        $this->history('subscribe', 'old-id', '2026-01-01 12:00:00');
        $this->history('deleted', 'admin-delete', '2026-01-02 12:00:00', 'manual');
        $result = $this->sync([
            ['email' => 'person@example.com', 'confirmationId' => 'old-id'],
            ['email' => 'person@example.com', 'confirmationId' => 'new-id'],
        ]);
        $this->assertSame(0, $result['subscribed']);
        $this->assertSame(2, $result['skipped']);
    }

    public function testLocalActionWinsWhenTimestampMatchesSource(): void
    {
        $this->history('deleted', 'admin-delete', '2026-01-01 12:00:00', 'manual');
        $this->assertSame(0, $this->sync([$this->event('a')])['subscribed']);
    }

    public function testInvalidInputsNeverSubscribe(): void
    {
        $result = $this->sync([
            'bad', ['email' => ['bad']], $this->event('a', 'unknown'),
            $this->event('b', date: 'nonsense'), $this->event('c', date: '2099-01-01T00:00:00Z'),
            $this->event('d', email: 'not-an-email'),
        ]);
        $this->assertSame(6, $result['skipped']);
        $this->assertSame(0, $result['subscribed']);
    }

    public function testFailureRollsBackSubscriptionHistoryAndConsumedInput(): void
    {
        ensureNewsletterSyncSchema($this->db);
        $this->db->exec("CREATE TRIGGER fail_sync BEFORE INSERT ON last_sync BEGIN SELECT RAISE(ABORT, 'test failure'); END");
        try {
            $this->sync([$this->event('a')]);
            $this->fail('Expected sync failure');
        } catch (PDOException $e) {
            $this->assertStringContainsString('test failure', $e->getMessage());
        }
        foreach (['subscriptions', 'subscription_history', 'newsletter_sync_submissions'] as $table) {
            $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM $table")->fetchColumn());
        }
        $this->db->exec('DROP TRIGGER fail_sync');
        $this->assertSame(1, $this->sync([$this->event('a')])['subscribed']);
    }

    public function testRepairArchivesOnlyRedundantSyncActivityAndPreservesReplayProtection(): void
    {
        $this->history('subscribe', 'first', '2026-01-01 12:00:00');
        $this->history('subscribe', 'second', '2026-01-02 12:00:00');
        $this->history('subscribe', 'api-sync', '2026-01-03 12:00:00');
        $this->history('unsubscribe', 'manual-web-ui', '2026-01-04 12:00:00', 'manual');
        $this->history('unsubscribe', 'api-sync', '2026-01-05 12:00:00');
        $this->history('subscribe', 'new-consent', '2026-01-06 12:00:00');
        $this->history('deleted', 'admin-delete', '2026-01-07 12:00:00', 'manual');
        $before = $this->db->query('SELECT * FROM subscription_history WHERE id IN (2, 3, 5)')->fetchAll();
        $this->assertSame([2, 3, 5], findRedundantNewsletterHistory($this->db));
        $this->assertSame(7, (int)$this->db->query('SELECT COUNT(*) FROM subscription_history')->fetchColumn());
        $this->assertSame(3, repairNewsletterHistory($this->db));
        $this->assertSame($before, $this->db->query('SELECT id, email, newsletter_id, action, timestamp, submission_id, raw_data FROM newsletter_history_archive')->fetchAll());
        $this->assertSame(0, repairNewsletterHistory($this->db));
        $this->assertSame(0, $this->sync([$this->event('second', date: '2026-01-08T12:00:00-08:00')])['subscribed']);
    }

    public function testRepairScopeAndAtomicRollback(): void
    {
        $this->history('subscribe', 'a', '2026-01-01 12:00:00');
        $this->history('subscribe', 'a', '2026-01-02 12:00:00');
        $this->assertSame([], findRedundantNewsletterHistory($this->db, 2));
        $this->db->exec("CREATE TRIGGER fail_repair BEFORE DELETE ON subscription_history BEGIN SELECT RAISE(ABORT, 'test repair failure'); END");
        try {
            repairNewsletterHistory($this->db, 1);
            $this->fail('Expected repair failure');
        } catch (PDOException $e) {
            $this->assertStringContainsString('test repair failure', $e->getMessage());
        }
        $this->assertSame(2, (int)$this->db->query('SELECT COUNT(*) FROM subscription_history')->fetchColumn());
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM sqlite_master WHERE name = 'newsletter_history_archive'")->fetchColumn());
    }
}
