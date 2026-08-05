<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;

class ReconfirmationTest extends TestCase
{
    /** Opens the database by path (CLI tool or second connection), so needs a file (#387). */
    protected bool $usesFileDatabase = true;

    private PDO $nlDb;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');

        $this->nlDb = new PDO('sqlite::memory:');
        $this->nlDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->nlDb->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->nlDb->exec("
            CREATE TABLE newsletters (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                type TEXT DEFAULT 'newsletter',
                form_id TEXT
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
            CREATE INDEX idx_subscriptions_reconfirm
                ON subscriptions(newsletter_id, status, reconfirm_stage);
            CREATE UNIQUE INDEX idx_subscriptions_reconfirm_token
                ON subscriptions(reconfirm_token);
        ");

        $this->nlDb->exec(
            "INSERT INTO newsletters (id, name, type, form_id)
             VALUES (1, 'Test Newsletter', 'newsletter', 'abc-123-def')"
        );
        $this->nlDb->exec("INSERT INTO newsletters (id, name, type) VALUES (2, 'One-Off Send', 'one-off')");

        require_once __DIR__ . '/../../newsletters/includes/reconfirmation.php';
    }

    protected function tearDown(): void
    {
        unset($this->nlDb);
        parent::tearDown();
    }

    private function insertSubscriber(
        string $email,
        int $newsletterId,
        string $confirmedAt,
        int $stage = 0,
        ?string $token = null,
        ?string $tokenCreatedAt = null
    ): int {
        $now = date('Y-m-d H:i:s');
        $this->nlDb->prepare("
            INSERT INTO subscriptions
                (email, status, source, newsletter_id,
                 created_at, updated_at, confirmed_at,
                 reconfirm_stage, reconfirm_token,
                 reconfirm_token_created_at)
            VALUES (?, 'active', 'form', ?, ?, ?, ?, ?, ?, ?)
        ")->execute([
            $email, $newsletterId, $now, $now,
            $confirmedAt, $stage, $token, $tokenCreatedAt,
        ]);
        return (int) $this->nlDb->lastInsertId();
    }

    // ── Skip conditions ─────────────────────────────────────────

    public function testNoReconfirmForOneOffNewsletter(): void
    {
        $confirmedAt = date('Y-m-d H:i:s', strtotime('-7 months'));
        $this->insertSubscriber('user@example.com', 2, $confirmedAt);

        $result = processReconfirmationStage($this->nlDb, 'user@example.com', 2, 'one-off');

        $this->assertEquals('none', $result['action']);
        $this->assertEquals(0, $result['stage']);
    }

    public function testNoReconfirmIfConfirmedWithinSixMonths(): void
    {
        $confirmedAt = date('Y-m-d H:i:s', strtotime('-3 months'));
        $this->insertSubscriber('user@example.com', 1, $confirmedAt);

        $result = processReconfirmationStage($this->nlDb, 'user@example.com', 1, 'newsletter');

        $this->assertEquals('none', $result['action']);
        $this->assertEquals(0, $result['stage']);
    }

    public function testNoReconfirmForNonexistentSubscriber(): void
    {
        $result = processReconfirmationStage($this->nlDb, 'nobody@example.com', 1, 'newsletter');

        $this->assertEquals('none', $result['action']);
    }

    // ── Stage transitions ───────────────────────────────────────

    public function testAdvancesToStage1AfterSixMonths(): void
    {
        $confirmedAt = date('Y-m-d H:i:s', strtotime('-7 months'));
        $this->insertSubscriber('user@example.com', 1, $confirmedAt);

        $result = processReconfirmationStage($this->nlDb, 'user@example.com', 1, 'newsletter');

        $this->assertEquals('banner_soft', $result['action']);
        $this->assertEquals(1, $result['stage']);
        $this->assertNotNull($result['token']);

        // Verify DB was updated
        $sub = $this->nlDb->query(
            "SELECT reconfirm_stage, reconfirm_token
             FROM subscriptions WHERE email = 'user@example.com'"
        )->fetch();
        $this->assertEquals(1, (int) $sub['reconfirm_stage']);
        $this->assertEquals($result['token'], $sub['reconfirm_token']);
    }

    public function testAdvancesToStage2FromStage1(): void
    {
        $confirmedAt = date('Y-m-d H:i:s', strtotime('-7 months'));
        $token = bin2hex(random_bytes(32));
        $tokenCreatedAt = date('Y-m-d H:i:s', strtotime('-2 days'));
        $this->insertSubscriber('user@example.com', 1, $confirmedAt, 1, $token, $tokenCreatedAt);

        $result = processReconfirmationStage($this->nlDb, 'user@example.com', 1, 'newsletter');

        $this->assertEquals('banner_warning', $result['action']);
        $this->assertEquals(2, $result['stage']);
        $this->assertEquals($token, $result['token']); // token reused

        $sub = $this->nlDb->query(
            "SELECT reconfirm_stage FROM subscriptions
             WHERE email = 'user@example.com'"
        )->fetch();
        $this->assertEquals(2, (int) $sub['reconfirm_stage']);
    }

    public function testUnsubscribesFromStage2(): void
    {
        $confirmedAt = date('Y-m-d H:i:s', strtotime('-8 months'));
        $token = bin2hex(random_bytes(32));
        $tokenCreatedAt = date('Y-m-d H:i:s', strtotime('-3 days'));
        $this->insertSubscriber('user@example.com', 1, $confirmedAt, 2, $token, $tokenCreatedAt);

        $result = processReconfirmationStage($this->nlDb, 'user@example.com', 1, 'newsletter');

        $this->assertEquals('unsubscribe', $result['action']);
        $this->assertEquals(3, $result['stage']);

        $sub = $this->nlDb->query(
            "SELECT status, reconfirm_stage, reconfirm_token
             FROM subscriptions WHERE email = 'user@example.com'"
        )->fetch();
        $this->assertEquals('unsubscribed', $sub['status']);
        $this->assertEquals(0, (int) $sub['reconfirm_stage']);
        $this->assertNull($sub['reconfirm_token']);
    }

    // ── 24-hour rapid-send guard ────────────────────────────────

    public function testRapidSendGuardPreventsDoubleAdvance(): void
    {
        $confirmedAt = date('Y-m-d H:i:s', strtotime('-7 months'));
        $token = bin2hex(random_bytes(32));
        $tokenCreatedAt = date('Y-m-d H:i:s', strtotime('-1 hour'));
        $id = $this->insertSubscriber('user@example.com', 1, $confirmedAt, 1, $token, $tokenCreatedAt);

        // Simulate a recent stage advance in history (less than 24h ago)
        $this->nlDb->prepare("
            INSERT INTO subscription_history (email, newsletter_id, action, timestamp, submission_id, raw_data)
            VALUES (?, 1, 'reconfirm_stage_1', ?, 'system', ?)
        ")->execute(['user@example.com', date('Y-m-d H:i:s', strtotime('-1 hour')), json_encode(['stage' => 1])]);

        $result = processReconfirmationStage($this->nlDb, 'user@example.com', 1, 'newsletter');

        // Should NOT advance to stage 2 — keep showing stage 1 banner
        $this->assertEquals('banner_soft', $result['action']);
        $this->assertEquals(1, $result['stage']);
        $this->assertEquals($token, $result['token']);
    }

    public function testAdvancesAfter24HourGuardExpires(): void
    {
        $confirmedAt = date('Y-m-d H:i:s', strtotime('-7 months'));
        $token = bin2hex(random_bytes(32));
        $tokenCreatedAt = date('Y-m-d H:i:s', strtotime('-2 days'));
        $this->insertSubscriber('user@example.com', 1, $confirmedAt, 1, $token, $tokenCreatedAt);

        // Simulate a stage advance > 24h ago
        $this->nlDb->prepare("
            INSERT INTO subscription_history (email, newsletter_id, action, timestamp, submission_id, raw_data)
            VALUES (?, 1, 'reconfirm_stage_1', ?, 'system', ?)
        ")->execute(['user@example.com', date('Y-m-d H:i:s', strtotime('-2 days')), json_encode(['stage' => 1])]);

        $result = processReconfirmationStage($this->nlDb, 'user@example.com', 1, 'newsletter');

        $this->assertEquals('banner_warning', $result['action']);
        $this->assertEquals(2, $result['stage']);
    }

    // ── Token management ────────────────────────────────────────

    public function testTokenIs64HexChars(): void
    {
        $confirmedAt = date('Y-m-d H:i:s', strtotime('-7 months'));
        $this->insertSubscriber('user@example.com', 1, $confirmedAt);

        $result = processReconfirmationStage($this->nlDb, 'user@example.com', 1, 'newsletter');

        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $result['token']);
    }

    public function testTokenReusedBetweenStage1And2(): void
    {
        $confirmedAt = date('Y-m-d H:i:s', strtotime('-7 months'));
        $originalToken = bin2hex(random_bytes(32));
        $tokenCreatedAt = date('Y-m-d H:i:s', strtotime('-2 days'));
        $this->insertSubscriber('user@example.com', 1, $confirmedAt, 1, $originalToken, $tokenCreatedAt);

        $result = processReconfirmationStage($this->nlDb, 'user@example.com', 1, 'newsletter');

        $this->assertEquals($originalToken, $result['token']);
    }

    // ── Banner rendering ────────────────────────────────────────

    public function testSoftBannerContainsConfirmLink(): void
    {
        $token = bin2hex(random_bytes(32));
        $html = renderReconfirmationBanner(1, $token);

        $this->assertStringContainsString('confirm.php?token=' . $token, $html);
        $this->assertStringContainsString('Still reading?', $html);
        $this->assertStringNotContainsString('Action required', $html);
    }

    public function testWarningBannerContainsStrongerLanguage(): void
    {
        $token = bin2hex(random_bytes(32));
        $html = renderReconfirmationBanner(2, $token);

        $this->assertStringContainsString('confirm.php?token=' . $token, $html);
        $this->assertStringContainsString('Action required', $html);
        $this->assertStringContainsString('removed from the mailing list', $html);
    }

    public function testBannerInjectedAfterEmailBodyTd(): void
    {
        $token = bin2hex(random_bytes(32));
        $banner = renderReconfirmationBanner(1, $token);
        $emailHtml = '<html><body><td class="email-body"><p>Newsletter content</p></td></body></html>';

        $result = injectReconfirmationBanner($emailHtml, $banner);

        $this->assertStringContainsString('<td class="email-body">' . $banner, $result);
        $this->assertStringContainsString('<p>Newsletter content</p>', $result);
    }

    public function testBannerPrependedWhenNoEmailBodyClass(): void
    {
        $token = bin2hex(random_bytes(32));
        $banner = renderReconfirmationBanner(1, $token);
        $emailHtml = '<html><body><p>Plain content</p></body></html>';

        $result = injectReconfirmationBanner($emailHtml, $banner);

        // Banner should be prepended before the existing content
        $bannerPos = strpos($result, 'Still reading?');
        $contentPos = strpos($result, 'Plain content');
        $this->assertLessThan($contentPos, $bannerPos);
    }

    public function testPlainTextBannerContainsUrl(): void
    {
        $token = bin2hex(random_bytes(32));
        $text = renderReconfirmationBannerText(1, $token);

        $this->assertStringContainsString('confirm.php?token=' . $token, $text);
        $this->assertStringContainsString('CONFIRM', $text);
    }

    // ── Unsubscribe notice ──────────────────────────────────────

    public function testUnsubscribeNoticeContainsFormLink(): void
    {
        $html = renderUnsubscribeNoticeHtml('Test Newsletter', 'abc-123-def');

        $this->assertStringContainsString('unsubscribed', $html);
        $this->assertStringContainsString('abc-123-def', $html);
        $this->assertStringContainsString('re-subscribe', strtolower($html));
    }

    public function testUnsubscribeNoticeWithoutFormId(): void
    {
        $html = renderUnsubscribeNoticeHtml('Test Newsletter', null);

        $this->assertStringContainsString('unsubscribed', $html);
        $this->assertStringNotContainsString('submit.digital.gov.bc.ca', $html);
    }

    public function testUnsubscribeNoticeTextContainsNewsletterName(): void
    {
        $text = renderUnsubscribeNoticeText('Weekly Digest', 'form-xyz');

        $this->assertStringContainsString('Weekly Digest', $text);
        $this->assertStringContainsString('unsubscribed', strtolower($text));
        $this->assertStringContainsString('form-xyz', $text);
    }

    // ── Subscription history logging ────────────────────────────

    public function testStage1AdvanceLogsToHistory(): void
    {
        $confirmedAt = date('Y-m-d H:i:s', strtotime('-7 months'));
        $this->insertSubscriber('user@example.com', 1, $confirmedAt);

        processReconfirmationStage($this->nlDb, 'user@example.com', 1, 'newsletter');

        $history = $this->nlDb->query(
            "SELECT * FROM subscription_history
             WHERE action = 'reconfirm_stage_1'"
        )->fetch();
        $this->assertNotFalse($history);
        $this->assertEquals('user@example.com', $history['email']);
        $this->assertEquals(1, (int) $history['newsletter_id']);
        $this->assertEquals('system', $history['submission_id']);
    }

    public function testStage2AdvanceLogsToHistory(): void
    {
        $confirmedAt = date('Y-m-d H:i:s', strtotime('-7 months'));
        $token = bin2hex(random_bytes(32));
        $tokenCreatedAt = date('Y-m-d H:i:s', strtotime('-2 days'));
        $this->insertSubscriber('user@example.com', 1, $confirmedAt, 1, $token, $tokenCreatedAt);

        processReconfirmationStage($this->nlDb, 'user@example.com', 1, 'newsletter');

        $history = $this->nlDb->query(
            "SELECT * FROM subscription_history
             WHERE action = 'reconfirm_stage_2'"
        )->fetch();
        $this->assertNotFalse($history);
    }

    public function testUnsubscribeLogsReasonToHistory(): void
    {
        $confirmedAt = date('Y-m-d H:i:s', strtotime('-8 months'));
        $token = bin2hex(random_bytes(32));
        $tokenCreatedAt = date('Y-m-d H:i:s', strtotime('-3 days'));
        $this->insertSubscriber('user@example.com', 1, $confirmedAt, 2, $token, $tokenCreatedAt);

        processReconfirmationStage($this->nlDb, 'user@example.com', 1, 'newsletter');

        $history = $this->nlDb->query(
            "SELECT * FROM subscription_history
             WHERE action = 'unsubscribe'
             AND submission_id = 'reconfirm-expired'"
        )->fetch();
        $this->assertNotFalse($history);
        $data = json_decode($history['raw_data'], true);
        $this->assertEquals('reconfirmation_expired', $data['reason']);
    }

    // ── Multiple newsletters ────────────────────────────────────

    public function testReconfirmationIsPerNewsletter(): void
    {
        $confirmedAt = date('Y-m-d H:i:s', strtotime('-7 months'));
        $this->insertSubscriber('user@example.com', 1, $confirmedAt);

        $recentConfirm = date('Y-m-d H:i:s', strtotime('-1 month'));
        // Insert into a different newsletter (id=3, type=newsletter)
        $this->nlDb->exec("INSERT INTO newsletters (id, name, type) VALUES (3, 'Other Newsletter', 'newsletter')");
        $this->insertSubscriber('user@example.com', 3, $recentConfirm);

        $result1 = processReconfirmationStage($this->nlDb, 'user@example.com', 1, 'newsletter');
        $result3 = processReconfirmationStage($this->nlDb, 'user@example.com', 3, 'newsletter');

        $this->assertEquals('banner_soft', $result1['action']); // 7 months old
        $this->assertEquals('none', $result3['action']); // 1 month old
    }

    // ── CSV Import unsubscribe protection ───────────────────────────────

    public function testCsvImportSkipsUnsubscribedSubscribers(): void
    {
        $now = date('Y-m-d H:i:s');

        // Create an active subscriber and an unsubscribed one
        $this->nlDb->prepare(
            "INSERT INTO subscriptions (email, status, source, newsletter_id, created_at, updated_at, confirmed_at)
             VALUES (?, 'active', 'form', 1, ?, ?, ?)"
        )->execute(['active@example.com', $now, $now, $now]);

        $this->nlDb->prepare(
            "INSERT INTO subscriptions (email, status, source, newsletter_id, created_at, updated_at, confirmed_at)
             VALUES (?, 'unsubscribed', 'form', 1, ?, ?, ?)"
        )->execute(['unsub@example.com', $now, $now, $now]);

        // Simulate the CSV import logic (mirrors newsletters/import_csv.php)
        $checkStmt = $this->nlDb->prepare("SELECT status FROM subscriptions WHERE email = ? AND newsletter_id = ?");
        $updateStmt = $this->nlDb->prepare("UPDATE subscriptions SET status = 'active', confirmed_at = ?, updated_at = ? WHERE email = ? AND newsletter_id = ?");

        $emails = ['active@example.com', 'unsub@example.com', 'new@example.com'];
        $stats = ['added' => 0, 'skipped' => 0, 'skipped_unsubscribed' => 0, 'reactivated' => 0];

        foreach ($emails as $email) {
            $checkStmt->execute([$email, 1]);
            $existing = $checkStmt->fetch();

            if ($existing) {
                if ($existing['status'] === 'unsubscribed') {
                    $stats['skipped_unsubscribed']++;
                } elseif ($existing['status'] !== 'active') {
                    $updateStmt->execute([$now, $now, $email, 1]);
                    $stats['reactivated']++;
                } else {
                    $stats['skipped']++;
                }
            } else {
                $this->nlDb->prepare(
                    "INSERT INTO subscriptions (email, status, source, newsletter_id, confirmed_at, created_at, updated_at)
                     VALUES (?, 'active', 'csv', 1, ?, ?, ?)"
                )->execute([$email, $now, $now, $now]);
                $stats['added']++;
            }
        }

        // Unsubscribed user must stay unsubscribed
        $unsub = $this->nlDb->prepare("SELECT status FROM subscriptions WHERE email = ? AND newsletter_id = ?");
        $unsub->execute(['unsub@example.com', 1]);
        $this->assertSame('unsubscribed', $unsub->fetchColumn());

        $this->assertSame(1, $stats['skipped_unsubscribed']);
        $this->assertSame(1, $stats['skipped']);
        $this->assertSame(1, $stats['added']);
        $this->assertSame(0, $stats['reactivated']);
    }
}
