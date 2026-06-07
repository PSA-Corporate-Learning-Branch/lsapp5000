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
}
