<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

class ApiWriteEndpointsTest extends TestCase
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
            VALUES ('TESTSUPER', 'Admin', 'super@example.com', 'super@example.com', 'Active', '1', 'Super User', 2)
        ");
    }

    public function testSessionUserCanCreateTokenViaJsonPost(): void
    {
        $response = $this->requestPage(
            'api/tokens.php',
            [],
            [],
            [
                'REMOTE_USER' => 'IDIR\\TEST001',
                'HTTP_X_CSRF_TOKEN' => 'token-csrf',
                'CONTENT_TYPE' => 'application/json',
            ],
            ['csrf_token' => 'token-csrf'],
            [],
            'POST',
            json_encode([
                'name' => 'CLI Access',
                'expires_at' => '2030-01-01 00:00:00',
                'rate_limit' => 15,
            ])
        );
        $body = json_decode($response['body'], true);

        $tokenRow = $this->db->query("
            SELECT p.IDIR AS idir, t.name, t.expires_at, t.rate_limit, t.token_hash
            FROM api_tokens t
            JOIN people p ON p.id = t.person_id
            WHERE p.IDIR = 'TEST001'
            ORDER BY t.id DESC
            LIMIT 1
        ")->fetch();

        $this->assertSame(201, $response['status']);
        $this->assertSame('CLI Access', $body['data']['name'] ?? null);
        $this->assertSame(15, $body['data']['rate_limit'] ?? null);
        $this->assertSame('TEST001', $tokenRow['idir'] ?? null);
        $this->assertSame('CLI Access', $tokenRow['name'] ?? null);
        $this->assertSame('2030-01-01 00:00:00', $tokenRow['expires_at'] ?? null);
        $this->assertSame(15, (int)($tokenRow['rate_limit'] ?? 0));
        $this->assertSame(hash('sha256', $body['data']['token'] ?? ''), $tokenRow['token_hash'] ?? null);
    }

    public function testSessionUserCannotDeleteAnotherUsersToken(): void
    {
        $personId = (int)$this->db->query("SELECT id FROM people WHERE IDIR = 'TEST002'")->fetchColumn();
        $stmt = $this->db->prepare("
            INSERT INTO api_tokens (token_hash, person_id, name, rate_limit)
            VALUES (?, ?, ?, ?)
        ");
        $stmt->execute([hash('sha256', 'other-token'), $personId, 'Admin Token', 60]);
        $tokenId = (int)$this->db->lastInsertId();

        $response = $this->requestPage(
            'api/tokens.php',
            ['id' => (string)$tokenId],
            [],
            [
                'REMOTE_USER' => 'IDIR\\TEST001',
                'HTTP_X_CSRF_TOKEN' => 'delete-csrf',
                'CONTENT_TYPE' => 'application/json',
            ],
            ['csrf_token' => 'delete-csrf'],
            [],
            'DELETE'
        );
        $body = json_decode($response['body'], true);
        $remaining = $this->db->query("SELECT COUNT(*) FROM api_tokens WHERE id = {$tokenId}")->fetchColumn();

        $this->assertSame(404, $response['status']);
        $this->assertSame('Token not found or access denied', $body['error']['message'] ?? null);
        $this->assertSame('1', (string)$remaining);
    }

    public function testAdminCanCreateTopicViaJsonPost(): void
    {
        $response = $this->requestPage(
            'api/topics.php',
            [],
            [],
            [
                'REMOTE_USER' => 'IDIR\\TEST002',
                'HTTP_X_CSRF_TOKEN' => 'topic-csrf',
                'CONTENT_TYPE' => 'application/json',
            ],
            ['csrf_token' => 'topic-csrf'],
            [],
            'POST',
            json_encode([
                'name' => 'Service Design',
                'description' => 'Human-centred service design',
                'display_order' => 205,
            ])
        );
        $body = json_decode($response['body'], true);
        $topic = $this->db->query("
            SELECT name, slug, description, display_order
            FROM topics
            WHERE name = 'Service Design'
        ")->fetch();

        $this->assertSame(200, $response['status']);
        $this->assertSame('Service Design', $body['data']['name'] ?? null);
        $this->assertSame('service-design', $body['data']['slug'] ?? null);
        $this->assertSame('Human-centred service design', $topic['description'] ?? null);
        $this->assertSame(205, (int)($topic['display_order'] ?? 0));
    }

    public function testAdminCannotDeleteTopicWithLinkedCourses(): void
    {
        $response = $this->requestPage(
            'api/topics.php',
            ['id' => '13'],
            [],
            [
                'REMOTE_USER' => 'IDIR\\TEST002',
                'HTTP_X_CSRF_TOKEN' => 'topic-delete-csrf',
                'CONTENT_TYPE' => 'application/json',
            ],
            ['csrf_token' => 'topic-delete-csrf'],
            [],
            'DELETE'
        );
        $body = json_decode($response['body'], true);
        $topicExists = $this->db->query("SELECT COUNT(*) FROM topics WHERE id = 13")->fetchColumn();

        $this->assertSame(409, $response['status']);
        $this->assertSame('Cannot delete topic: 1 course(s) still linked', $body['error']['message'] ?? null);
        $this->assertSame('1', (string)$topicExists);
    }
}
