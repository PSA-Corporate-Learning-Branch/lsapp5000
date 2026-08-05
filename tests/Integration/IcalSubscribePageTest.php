<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

/**
 * Integration tests for the calendar subscription management page
 * (documentation/ical-subscribe.php).
 *
 * Confirms the page no longer instructs users to embed credentials, that it
 * issues tokens, and that revoke is scoped to the owner. Token changes trigger
 * a republish; the page's publish dir is redirected to a temp dir via env so
 * tests don't touch real storage.
 */
class IcalSubscribePageTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    private string $publishDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        require_once __DIR__ . '/../../includes/calendar_token_service.php';
        $this->publishDir = sys_get_temp_dir() . '/ical-page-' . bin2hex(random_bytes(4));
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

    public function testPageRendersWithoutCredentialInstructions(): void
    {
        $resp = $this->requestPage(
            'documentation/ical-subscribe.php',
            [],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST001']
        );

        $this->assertSame(200, $resp['status']);
        $this->assertStringContainsString('Subscribe to Class Calendar', $resp['body']);
        $this->assertStringContainsString('Create a subscription link', $resp['body']);
        // No credential-in-URL guidance survives. (The page may still reassure
        // users it is *not* their network password, so assert on the
        // unambiguous artifacts of the old approach.)
        $this->assertStringNotContainsString('YOUR_PASSWORD', $resp['body']);
        $this->assertStringNotContainsString(':YOUR_PASSWORD@', $resp['body']);
        $this->assertStringNotContainsString('include your credentials in the URL', $resp['body']);
    }

    public function testGenerateCreatesTokenAndRevealsUrlOnce(): void
    {
        $resp = $this->requestPage(
            'documentation/ical-subscribe.php',
            [],
            ['action' => 'generate', 'scope' => 'firehose', 'label' => 'Laptop', 'csrf_token' => 'valid-csrf'],
            ['REMOTE_USER' => 'IDIR\\TEST001'],
            ['csrf_token' => 'valid-csrf'],
            ['ICAL_PUBLISH_DIR' => $this->publishDir]
        );

        $row = $this->db->query(
            "SELECT scope, person_id, label FROM calendar_tokens ORDER BY id DESC LIMIT 1"
        )->fetch(\PDO::FETCH_ASSOC);
        $this->assertNotFalse($row);
        $this->assertSame('firehose', $row['scope']);
        $this->assertSame(1, (int)$row['person_id']);
        $this->assertSame('Laptop', $row['label']);

        $this->assertStringContainsString('/ical/feed.php?t=', $resp['session']['_ical_reveal'] ?? '');
        $this->assertSame('success', $resp['session']['_flash']['type'] ?? '');
    }

    public function testRevokeMarksOwnTokenRevoked(): void
    {
        $created = calendarTokenGenerate($this->db, 1, 'firehose');

        $this->requestPage(
            'documentation/ical-subscribe.php',
            [],
            ['action' => 'revoke', 'token_id' => (string)$created['id'], 'csrf_token' => 'valid-csrf'],
            ['REMOTE_USER' => 'IDIR\\TEST001'],
            ['csrf_token' => 'valid-csrf'],
            ['ICAL_PUBLISH_DIR' => $this->publishDir]
        );

        $revokedAt = $this->db->query(
            "SELECT revoked_at FROM calendar_tokens WHERE id = " . (int)$created['id']
        )->fetchColumn();
        $this->assertNotNull($revokedAt);
    }

    public function testCannotRevokeAnotherUsersToken(): void
    {
        // Token owned by person 2; person 1 (TEST001) attempts to revoke it.
        $created = calendarTokenGenerate($this->db, 2, 'firehose');

        $this->requestPage(
            'documentation/ical-subscribe.php',
            [],
            ['action' => 'revoke', 'token_id' => (string)$created['id'], 'csrf_token' => 'valid-csrf'],
            ['REMOTE_USER' => 'IDIR\\TEST001'],
            ['csrf_token' => 'valid-csrf'],
            ['ICAL_PUBLISH_DIR' => $this->publishDir]
        );

        $revokedAt = $this->db->query(
            "SELECT revoked_at FROM calendar_tokens WHERE id = " . (int)$created['id']
        )->fetchColumn();
        $this->assertNull($revokedAt);
    }
}
