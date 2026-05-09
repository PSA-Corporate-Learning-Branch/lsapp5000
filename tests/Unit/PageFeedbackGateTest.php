<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use DateTimeImmutable;

class PageFeedbackGateTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['db'] = $this->db;
        if (!defined('APP_ENCRYPTION_KEY')) {
            define('APP_ENCRYPTION_KEY', base64_encode(str_repeat('k', SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
        }
        require_once __DIR__ . '/../../includes/page_feedback_service.php';
    }

    public function testDefaultsToAcceptingNew(): void
    {
        $this->assertTrue(pageFeedbackIsAcceptingNew());
        $this->assertNull(pageFeedbackCloseAt());
        $this->assertSame(PAGE_FEEDBACK_DEFAULT_CLOSED_MESSAGE, pageFeedbackClosedMessage());
    }

    public function testSetAcceptingPersists(): void
    {
        pageFeedbackSetAcceptingNew(false);
        $this->assertFalse(pageFeedbackIsAcceptingNew());

        pageFeedbackSetAcceptingNew(true);
        $this->assertTrue(pageFeedbackIsAcceptingNew());
    }

    public function testCustomClosedMessageRoundTrips(): void
    {
        pageFeedbackSetClosedMessage('Triage in progress until Friday.');
        $this->assertSame('Triage in progress until Friday.', pageFeedbackClosedMessage());

        pageFeedbackSetClosedMessage('   ');
        $this->assertSame(PAGE_FEEDBACK_DEFAULT_CLOSED_MESSAGE, pageFeedbackClosedMessage());
    }

    public function testProcessAutoCloseDoesNothingBeforeCloseAt(): void
    {
        pageFeedbackSetAcceptingNew(true);
        pageFeedbackSetCloseAt('2099-01-01 09:00:00');

        $result = pageFeedbackProcessAutoClose(new DateTimeImmutable('2026-05-08 10:00:00'));

        $this->assertFalse($result['closed']);
        $this->assertSame('not_yet', $result['reason']);
        $this->assertTrue(pageFeedbackIsAcceptingNew());
        $this->assertSame('2099-01-01 09:00:00', pageFeedbackCloseAt());
    }

    public function testProcessAutoCloseFlipsOffAndClearsCloseAtWhenPast(): void
    {
        pageFeedbackSetAcceptingNew(true);
        pageFeedbackSetCloseAt('2026-05-08 09:00:00');

        $result = pageFeedbackProcessAutoClose(new DateTimeImmutable('2026-05-08 09:30:00'));

        $this->assertTrue($result['closed']);
        $this->assertSame('scheduled', $result['reason']);
        $this->assertFalse(pageFeedbackIsAcceptingNew());
        $this->assertNull(pageFeedbackCloseAt());
    }

    public function testProcessAutoCloseClearsCloseAtIfAlreadyClosed(): void
    {
        pageFeedbackSetAcceptingNew(false);
        pageFeedbackSetCloseAt('2026-05-08 09:00:00');

        $result = pageFeedbackProcessAutoClose(new DateTimeImmutable('2026-05-08 09:30:00'));

        $this->assertFalse($result['closed']);
        $this->assertSame('already_closed', $result['reason']);
        $this->assertFalse(pageFeedbackIsAcceptingNew());
        $this->assertNull(pageFeedbackCloseAt());
    }

    public function testProcessAutoCloseReportsInvalidTimestamp(): void
    {
        pageFeedbackSetAcceptingNew(true);
        // setAppSetting directly so we can store a malformed value.
        require_once __DIR__ . '/../../includes/app_settings.php';
        setAppSetting(PAGE_FEEDBACK_CLOSE_AT_KEY, 'not-a-date');

        $result = pageFeedbackProcessAutoClose(new DateTimeImmutable('2026-05-08 09:30:00'));

        $this->assertFalse($result['closed']);
        $this->assertSame('invalid_close_at', $result['reason']);
        $this->assertTrue(pageFeedbackIsAcceptingNew());
    }
}
