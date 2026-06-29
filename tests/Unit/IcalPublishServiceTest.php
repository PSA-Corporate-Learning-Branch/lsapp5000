<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

/**
 * Unit tests for the calendar feed publisher.
 *
 * The publisher rebuilds a single self-contained artifact from the live token
 * table + class data. These tests verify what lands in (and stays out of) that
 * artifact, and that it carries no secret or identifying data.
 */
class IcalPublishServiceTest extends TestCase
{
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
        $this->publishDir = sys_get_temp_dir() . '/ical-pub-' . bin2hex(random_bytes(4));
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

    /** @return array<string,mixed> the decoded artifact */
    private function publishAndLoad(): array
    {
        $result = publishCalendarFeeds($this->db, $this->publishDir);
        return json_decode((string)file_get_contents($result['path']), true);
    }

    public function testArtifactContainsActiveTokenAndScopeBody(): void
    {
        $r = calendarTokenGenerate($this->db, 1, 'firehose', 'x');

        $data = $this->publishAndLoad();
        $hash = hash('sha256', $r['plaintext']);
        $this->assertArrayHasKey($hash, $data['tokens']);
        $this->assertSame('firehose', $data['tokens'][$hash]['scope']);
        $this->assertArrayHasKey('firehose', $data['bodies']);
        $this->assertStringContainsString('UID:FUT-C1@', $data['bodies']['firehose']);
    }

    public function testArtifactCarriesNoPlaintextOrPersonId(): void
    {
        $r = calendarTokenGenerate($this->db, 1, 'firehose');
        $json = (string)file_get_contents(publishCalendarFeeds($this->db, $this->publishDir)['path']);

        $this->assertStringNotContainsString($r['plaintext'], $json);
        $this->assertStringNotContainsString('person_id', $json);
    }

    public function testRevokedTokenDropsOutOnRepublish(): void
    {
        $r = calendarTokenGenerate($this->db, 1, 'firehose');
        $hash = hash('sha256', $r['plaintext']);
        $this->assertArrayHasKey($hash, $this->publishAndLoad()['tokens']);

        calendarTokenRevoke($this->db, (int)$r['id'], 1);
        $this->assertArrayNotHasKey($hash, $this->publishAndLoad()['tokens']);
    }

    public function testBodiesBuiltOnlyForSubscribedScopes(): void
    {
        calendarTokenGenerate($this->db, 1, 'team:Operations');

        $data = $this->publishAndLoad();
        $this->assertArrayHasKey('team:Operations', $data['bodies']);
        $this->assertArrayNotHasKey('firehose', $data['bodies']);
    }

    public function testEmptyTokenSetProducesValidArtifact(): void
    {
        $data = $this->publishAndLoad();
        // (object)[] serialises to {} and decodes to an empty array.
        $this->assertSame([], $data['tokens']);
        $this->assertSame([], $data['bodies']);
    }
}
