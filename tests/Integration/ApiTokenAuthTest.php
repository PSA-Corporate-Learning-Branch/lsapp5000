<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

class ApiTokenAuthTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->db->exec("
            UPDATE people
            SET role_level = CASE IDIR
                WHEN 'TEST001' THEN 0
                WHEN 'TEST002' THEN 1
                ELSE role_level
            END,
            Super = CASE IDIR
                WHEN 'TEST002' THEN '0'
                ELSE Super
            END
        ");
        $this->db->exec("
            INSERT INTO people (IDIR, Role, Name, Email, Status, Super, Title, role_level)
            VALUES ('TESTSUPER', 'Admin', 'Test Super', 'super@example.com', 'Active', '1', 'Super User', 2)
        ");
        $this->db->exec("
            INSERT INTO saved_queries (name, description, sql_text, parameters_json, created_by, updated_by)
            VALUES ('Token Query', 'For token auth tests', 'SELECT IDIR FROM people ORDER BY IDIR', '[]', 'TESTSUPER', 'TESTSUPER')
        ");
    }

    private function insertToken(string $idir, string $token, ?string $expiresAt = null, int $rateLimit = 60): int
    {
        $personIdStmt = $this->db->prepare("SELECT id FROM people WHERE IDIR = :idir COLLATE NOCASE");
        $personIdStmt->execute([':idir' => $idir]);
        $personId = (int)$personIdStmt->fetchColumn();

        $stmt = $this->db->prepare("
            INSERT INTO api_tokens (token_hash, person_id, name, expires_at, rate_limit)
            VALUES (?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            hash('sha256', $token),
            $personId,
            'Test Token',
            $expiresAt,
            $rateLimit,
        ]);

        return (int)$this->db->lastInsertId();
    }

    public function testValidBearerTokenAuthenticatesAndUpdatesLastUsed(): void
    {
        $token = 'valid-token-123';
        $tokenId = $this->insertToken('TEST001', $token);

        $response = $this->requestPage(
            'api/people.php',
            [],
            [],
            [
                'REMOTE_USER' => '',
                'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
            ]
        );
        $body = json_decode($response['body'], true);

        $lastUsed = $this->db->query("SELECT last_used_at FROM api_tokens WHERE id = {$tokenId}")->fetchColumn();
        $rateCount = $this->db->query("SELECT request_count FROM api_rate_limits WHERE token_id = {$tokenId}")->fetchColumn();

        $this->assertSame(200, $response['status']);
        $this->assertIsArray($body['data'] ?? null);
        $this->assertNotFalse($lastUsed);
        $this->assertSame('1', (string)$rateCount);
    }

    public function testExpiredBearerTokenIsRejected(): void
    {
        $token = 'expired-token-123';
        $this->insertToken('TEST001', $token, '2000-01-01 00:00:00');

        $response = $this->requestPage(
            'api/people.php',
            [],
            [],
            [
                'REMOTE_USER' => '',
                'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
            ]
        );
        $body = json_decode($response['body'], true);

        $this->assertSame(401, $response['status']);
        $this->assertSame('API token has expired', $body['error']['message'] ?? null);
    }

    public function testLowPrivilegeBearerTokenCannotAccessSuperOnlyEndpoint(): void
    {
        $token = 'basic-token-123';
        $this->insertToken('TEST001', $token);

        $response = $this->requestPage(
            'api/saved-queries.php',
            [],
            [],
            [
                'REMOTE_USER' => '',
                'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
            ]
        );
        $body = json_decode($response['body'], true);

        $this->assertSame(403, $response['status']);
        $this->assertSame('Superadmin access required', $body['error']['message'] ?? null);
    }

    public function testBearerTokenAuthFailsWhenPersonIsInactive(): void
    {
        // Phase 4 (issue #78): person_id is now NOT NULL, so the orphan case
        // is impossible. Equivalent guarantee: a token whose person row is
        // not Active must not authenticate.
        $token = 'inactive-token-123';
        $personId = (int)$this->db->query("SELECT id FROM people WHERE IDIR = 'TEST001'")->fetchColumn();
        $this->db->prepare("UPDATE people SET Status = 'Inactive' WHERE id = ?")->execute([$personId]);

        $stmt = $this->db->prepare("
            INSERT INTO api_tokens (token_hash, person_id, name, rate_limit)
            VALUES (?, ?, ?, ?)
        ");
        $stmt->execute([hash('sha256', $token), $personId, 'Inactive Token', 60]);

        $response = $this->requestPage(
            'api/people.php',
            [],
            [],
            [
                'REMOTE_USER' => '',
                'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
            ]
        );
        $body = json_decode($response['body'], true);

        $this->assertSame(401, $response['status']);
        $this->assertSame('Invalid or expired API token', $body['error']['message'] ?? null);
    }

    public function testBearerTokenRateLimitIsEnforced(): void
    {
        $token = 'rate-limit-token-123';
        $tokenId = $this->insertToken('TEST001', $token, null, 2);

        $first = $this->requestPage(
            'api/people.php',
            [],
            [],
            [
                'REMOTE_USER' => '',
                'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
            ]
        );
        $second = $this->requestPage(
            'api/people.php',
            [],
            [],
            [
                'REMOTE_USER' => '',
                'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
            ]
        );
        $third = $this->requestPage(
            'api/people.php',
            [],
            [],
            [
                'REMOTE_USER' => '',
                'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
            ]
        );
        $thirdBody = json_decode($third['body'], true);
        $rateCount = $this->db->query("SELECT request_count FROM api_rate_limits WHERE token_id = {$tokenId}")->fetchColumn();

        $this->assertSame(200, $first['status']);
        $this->assertSame(200, $second['status']);
        $this->assertSame(429, $third['status']);
        $this->assertSame('Rate limit exceeded. Max 2 requests per minute.', $thirdBody['error']['message'] ?? null);
        $this->assertSame('2', (string)$rateCount);
    }
}
