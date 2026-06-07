<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use InvalidArgumentException;

/**
 * Unit tests for the calendar subscription token service.
 *
 * Covers secure generation (hash-at-rest, plaintext shown once), scope
 * validation, per-owner revoke scoping, listing without the hash, and the
 * publish query that decides which tokens are "live" (excludes revoked,
 * expired, and inactive-person tokens).
 */
class CalendarTokenServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        require_once __DIR__ . '/../../includes/calendar_token_service.php';
    }

    private function activePersonId(): int
    {
        return 1; // TEST001, status 'Active' (basic_data.sql)
    }

    /** @return list<string> token_hash values currently considered live */
    private function publishHashes(): array
    {
        return array_column(calendarTokensForPublish($this->db), 'token_hash');
    }

    public function testGenerateReturns64CharHexAndStoresOnlyHash(): void
    {
        $result = calendarTokenGenerate($this->db, $this->activePersonId(), 'firehose', 'My laptop');

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $result['plaintext']);

        // Only the sha256 hash is stored — never the plaintext.
        $stored = $this->db->query("SELECT token_hash FROM calendar_tokens WHERE id = " . (int)$result['id'])->fetchColumn();
        $this->assertSame(hash('sha256', $result['plaintext']), $stored);
        $this->assertNotSame($result['plaintext'], $stored);
    }

    public function testGenerateRejectsInvalidScope(): void
    {
        $this->expectException(InvalidArgumentException::class);
        calendarTokenGenerate($this->db, $this->activePersonId(), 'everything');
    }

    public function testGenerateStoresCourseAndTeamScopes(): void
    {
        $course = calendarTokenGenerate($this->db, $this->activePersonId(), 'course:88');
        $team = calendarTokenGenerate($this->db, $this->activePersonId(), 'team:Operations');

        $this->assertSame('course:88', $this->db->query("SELECT scope FROM calendar_tokens WHERE id = " . (int)$course['id'])->fetchColumn());
        $this->assertSame('team:Operations', $this->db->query("SELECT scope FROM calendar_tokens WHERE id = " . (int)$team['id'])->fetchColumn());
    }

    public function testForPublishIncludesActiveTokenWithScopeAndExpiry(): void
    {
        $result = calendarTokenGenerate($this->db, $this->activePersonId(), 'firehose');

        $rows = calendarTokensForPublish($this->db);
        $match = array_values(array_filter($rows, fn ($r) => $r['token_hash'] === hash('sha256', $result['plaintext'])));
        $this->assertCount(1, $match);
        $this->assertSame('firehose', $match[0]['scope']);
        $this->assertNotNull($match[0]['expires_at']); // default rolling 12-month expiry
    }

    public function testForPublishExcludesRevoked(): void
    {
        $result = calendarTokenGenerate($this->db, $this->activePersonId(), 'firehose');
        $hash = hash('sha256', $result['plaintext']);
        $this->assertContains($hash, $this->publishHashes());

        $this->assertTrue(calendarTokenRevoke($this->db, (int)$result['id'], $this->activePersonId()));
        $this->assertNotContains($hash, $this->publishHashes());
    }

    public function testForPublishExcludesExpired(): void
    {
        $result = calendarTokenGenerate($this->db, $this->activePersonId(), 'firehose', null, '-1 day');
        $this->assertNotContains(hash('sha256', $result['plaintext']), $this->publishHashes());
    }

    public function testForPublishExcludesInactivePerson(): void
    {
        $this->db->exec("INSERT INTO people (id, idir, name, status, role_level) VALUES (99, 'GONE99', 'Departed Person', 'Inactive', 0)");
        $result = calendarTokenGenerate($this->db, 99, 'firehose');
        $this->assertNotContains(hash('sha256', $result['plaintext']), $this->publishHashes());
    }

    public function testNeverExpiresWhenIntervalIsNull(): void
    {
        $result = calendarTokenGenerate($this->db, $this->activePersonId(), 'firehose', null, null);
        $this->assertNull($result['expires_at']);
        $this->assertContains(hash('sha256', $result['plaintext']), $this->publishHashes());
    }

    public function testRevokeOnlyAffectsOwnTokens(): void
    {
        $result = calendarTokenGenerate($this->db, $this->activePersonId(), 'firehose');
        $id = (int)$result['id'];

        // A different person cannot revoke it.
        $this->assertFalse(calendarTokenRevoke($this->db, $id, 2));
        $this->assertNull($this->db->query("SELECT revoked_at FROM calendar_tokens WHERE id = $id")->fetchColumn());

        // The owner can.
        $this->assertTrue(calendarTokenRevoke($this->db, $id, $this->activePersonId()));
        $this->assertNotNull($this->db->query("SELECT revoked_at FROM calendar_tokens WHERE id = $id")->fetchColumn());
    }

    public function testListReturnsOwnTokensWithoutHash(): void
    {
        $a = calendarTokenGenerate($this->db, $this->activePersonId(), 'firehose', 'Outlook');
        calendarTokenGenerate($this->db, $this->activePersonId(), 'team:Operations', 'Phone');
        calendarTokenGenerate($this->db, 2, 'firehose'); // another person's token

        $list = calendarTokenList($this->db, $this->activePersonId());
        $this->assertCount(2, $list);
        foreach ($list as $row) {
            $this->assertArrayNotHasKey('token_hash', $row);
            $this->assertArrayHasKey('active', $row);
        }

        // Revoked tokens are still listed, but flagged inactive.
        calendarTokenRevoke($this->db, (int)$a['id'], $this->activePersonId());
        $list = calendarTokenList($this->db, $this->activePersonId());
        $revoked = array_values(array_filter($list, fn ($r) => (int)$r['id'] === (int)$a['id']))[0];
        $this->assertFalse((bool)$revoked['active']);
    }

    public function testAuditRowWrittenWithoutTokenHash(): void
    {
        $result = calendarTokenGenerate($this->db, $this->activePersonId(), 'firehose');

        $context = $this->db->query(
            "SELECT context_json FROM audit_log WHERE entity_type = 'calendar_tokens' AND action = 'insert' ORDER BY id DESC LIMIT 1"
        )->fetchColumn();
        $this->assertIsString($context);
        $this->assertStringNotContainsString($result['plaintext'], $context);
        $this->assertStringNotContainsString('token_hash', $context);
    }
}
