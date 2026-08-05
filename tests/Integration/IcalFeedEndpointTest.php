<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

/**
 * Integration tests for the public, token-gated iCal endpoint (ical/feed.php).
 *
 * The endpoint reads ONLY the published artifact (never the database). Each
 * test publishes the artifact to a temp dir and points the rendered page at it
 * via the ICAL_PUBLISH_DIR env var. Verifies a valid token streams a calendar
 * and every failure mode returns a uniform 404 with no calendar data.
 */
class IcalFeedEndpointTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    private string $token;
    private int $tokenId;
    private string $publishDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        require_once __DIR__ . '/../../includes/ical_publish_service.php';

        $this->db->exec("
            INSERT INTO classes (class_id, course_id, start_date, end_date, venue_id, status, enrolled, max_enroll, delivery_method)
            VALUES ('FUT-C1', 'COURSE001', '2099-07-15 09:00:00', '2099-07-15 12:00:00', 1, 'Active', 5, 20, 'In Person')
        ");

        $this->publishDir = sys_get_temp_dir() . '/ical-feed-' . bin2hex(random_bytes(4));
        $r = calendarTokenGenerate($this->db, 1, 'firehose', 'Test device');
        $this->token = $r['plaintext'];
        $this->tokenId = (int)$r['id'];
    }

    protected function tearDown(): void
    {
        $file = $this->publishDir . DIRECTORY_SEPARATOR . 'feed-data.json';
        if (is_file($file)) {
            unlink($file);
        }
        if (is_dir($this->publishDir)) {
            @rmdir($this->publishDir);
        }
        parent::tearDown();
    }

    private function publish(): void
    {
        publishCalendarFeeds($this->db, $this->publishDir);
    }

    private function fetch(?string $token): array
    {
        $get = $token === null ? [] : ['t' => $token];
        return $this->requestPage('ical/feed.php', $get, [], [], [], ['ICAL_PUBLISH_DIR' => $this->publishDir]);
    }

    public function testValidTokenStreamsCalendar(): void
    {
        $this->publish();
        $resp = $this->fetch($this->token);

        $this->assertSame(200, $resp['status']);
        $this->assertStringContainsString('BEGIN:VCALENDAR', $resp['body']);
        $this->assertStringContainsString('UID:FUT-C1@', $resp['body']);
    }

    public function testUnknownTokenReturns404(): void
    {
        $this->publish();
        $resp = $this->fetch(str_repeat('a', 64));

        $this->assertSame(404, $resp['status']);
        $this->assertStringNotContainsString('BEGIN:VCALENDAR', $resp['body']);
    }

    public function testMissingTokenReturns404(): void
    {
        $this->publish();
        $this->assertSame(404, $this->fetch(null)['status']);
    }

    public function testRevokedTokenReturns404AfterRepublish(): void
    {
        $this->publish();
        $this->assertSame(200, $this->fetch($this->token)['status']);

        calendarTokenRevoke($this->db, $this->tokenId, 1);
        $this->publish();

        $resp = $this->fetch($this->token);
        $this->assertSame(404, $resp['status']);
        $this->assertStringNotContainsString('BEGIN:VCALENDAR', $resp['body']);
    }

    public function testMissingArtifactReturns404(): void
    {
        // Never published — the endpoint must fail closed, not error.
        $this->assertSame(404, $this->fetch($this->token)['status']);
    }

    // ── Host timezone ──────────────────────────────────────
    //
    // feed.php deliberately loads no application code, so it never gets
    // config.php's date_default_timezone_set('America/Vancouver'). Token
    // expiries are written with datetime('now','localtime') — Pacific — so an
    // expiry check using the ambient timezone silently compares Pacific
    // timestamps against whatever the NonSSO host's php.ini says.
    //
    // requestPage() cannot catch this: its render harness requires config.php
    // before including the page, so the endpoint always sees Pacific in tests.
    // These run feed.php the way production does — standalone, no config.php,
    // under an explicit host timezone.

    private function fetchUnderHostTimezone(string $token, string $timezone): string
    {
        $script = sprintf(
            '$_GET["t"] = %s; putenv("ICAL_PUBLISH_DIR=" . %s); include %s;',
            var_export($token, true),
            var_export($this->publishDir, true),
            var_export(dirname(__DIR__, 2) . '/ical/feed.php', true)
        );

        $command = escapeshellarg(PHP_BINARY)
            . ' -d date.timezone=' . escapeshellarg($timezone)
            . ' -r ' . escapeshellarg($script) . ' 2>&1';

        return (string)shell_exec($command);
    }

    public function testUnexpiredTokenIsServedRegardlessOfHostTimezone(): void
    {
        // Expires two hours from now in Pacific. A UTC host reading that
        // timestamp with an ambient date() sees "now" ~7-8h ahead and treats a
        // perfectly live token as expired.
        $r = calendarTokenGenerate($this->db, 1, 'firehose', 'TZ probe', '+2 hours');
        $this->publish();

        foreach (['America/Vancouver', 'UTC', 'Australia/Sydney'] as $tz) {
            $body = $this->fetchUnderHostTimezone($r['plaintext'], $tz);
            $this->assertStringContainsString(
                'BEGIN:VCALENDAR',
                $body,
                "a token with 2 hours left must be served on a host running $tz"
            );
        }
    }

    public function testExpiredTokenIsRejectedRegardlessOfHostTimezone(): void
    {
        // Genuinely lapsed — must 404 everywhere, including a host running
        // behind Pacific, where an ambient date() would still think it's live.
        $r = calendarTokenGenerate($this->db, 1, 'firehose', 'TZ probe', '+2 hours');
        $this->publish();
        $this->db->prepare("UPDATE calendar_tokens SET expires_at = datetime('now','localtime','-1 hour') WHERE id = ?")
            ->execute([(int)$r['id']]);
        // Write the lapsed expiry into the artifact without dropping the token,
        // so the endpoint's own check is what's under test.
        $file = $this->publishDir . DIRECTORY_SEPARATOR . 'feed-data.json';
        $data = json_decode((string)file_get_contents($file), true);
        $hash = hash('sha256', $r['plaintext']);
        $data['tokens'][$hash]['expires'] = date('Y-m-d H:i:s', strtotime('-1 hour'));
        file_put_contents($file, json_encode($data));

        foreach (['America/Vancouver', 'UTC', 'Pacific/Honolulu'] as $tz) {
            $body = $this->fetchUnderHostTimezone($r['plaintext'], $tz);
            $this->assertStringNotContainsString(
                'BEGIN:VCALENDAR',
                $body,
                "an expired token must be refused on a host running $tz"
            );
        }
    }
}
