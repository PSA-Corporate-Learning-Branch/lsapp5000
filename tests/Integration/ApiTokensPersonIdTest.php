<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;
use PDO;

class ApiTokensPersonIdTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->db->exec("
            INSERT INTO people (id, IDIR, Role, Name, Email, Status, Super, Title, role_level)
            VALUES (10, 'TESTSUPER', 'Admin', 'Test Super', 'super@example.com', 'Active', '1', 'Super User', 2)
        ");
    }

    public function testApiTokensHasPersonIdColumn(): void
    {
        $columns = $this->db->query("PRAGMA table_info(api_tokens)")->fetchAll(PDO::FETCH_ASSOC);
        $names = array_column($columns, 'name');
        $this->assertContains('person_id', $names, 'api_tokens must have a person_id column');
    }

    public function testCreateTokenWritesBothIdirAndPersonId(): void
    {
        $response = $this->requestPage(
            'api/tokens.php',
            [],
            [],
            [
                'REMOTE_USER' => 'IDIR\\TESTSUPER',
                'HTTP_X_CSRF_TOKEN' => 'tok-csrf',
                'CONTENT_TYPE' => 'application/json',
            ],
            ['csrf_token' => 'tok-csrf'],
            [],
            'POST',
            json_encode(['name' => 'Pilot Token', 'rate_limit' => 30])
        );

        $this->assertSame(201, $response['status'], 'unexpected response body: ' . $response['body']);
        $body = json_decode($response['body'], true);
        $this->assertNotEmpty($body['data']['id'] ?? null);

        $row = $this->db->query("SELECT idir, person_id FROM api_tokens WHERE id = " . (int)$body['data']['id'])->fetch();
        $this->assertSame('TESTSUPER', $row['idir']);
        $this->assertSame(10, (int)$row['person_id']);
    }

    public function testAuditLogCapturesPersonId(): void
    {
        $this->db->exec("DELETE FROM audit_log WHERE entity_type = 'api_tokens'");

        $response = $this->requestPage(
            'api/tokens.php',
            [],
            [],
            [
                'REMOTE_USER' => 'IDIR\\TESTSUPER',
                'HTTP_X_CSRF_TOKEN' => 'tok-csrf',
                'CONTENT_TYPE' => 'application/json',
            ],
            ['csrf_token' => 'tok-csrf'],
            [],
            'POST',
            json_encode(['name' => 'Audit Probe', 'rate_limit' => 60])
        );

        $this->assertSame(201, $response['status']);

        $row = $this->db->query("SELECT context_json FROM audit_log WHERE entity_type='api_tokens' AND action='insert' ORDER BY id DESC LIMIT 1")->fetch();
        $this->assertNotFalse($row);

        $ctx = json_decode($row['context_json'], true);
        $this->assertArrayHasKey('person_id', $ctx);
        $this->assertSame(10, $ctx['person_id']);
        $this->assertSame('TESTSUPER', $ctx['idir']);
    }

    public function testPersonIdJoinResolvesToCorrectPerson(): void
    {
        // Confirms the FK to people(id) is wired correctly. Joining via person_id
        // returns the same person as joining via the legacy idir column.
        $response = $this->requestPage(
            'api/tokens.php',
            [],
            [],
            [
                'REMOTE_USER' => 'IDIR\\TESTSUPER',
                'HTTP_X_CSRF_TOKEN' => 'tok-csrf',
                'CONTENT_TYPE' => 'application/json',
            ],
            ['csrf_token' => 'tok-csrf'],
            [],
            'POST',
            json_encode(['name' => 'Join Probe'])
        );
        $this->assertSame(201, $response['status']);
        $body = json_decode($response['body'], true);

        $row = $this->db->query("
            SELECT p_idir.IDIR AS via_idir, p_id.IDIR AS via_id
            FROM api_tokens t
            JOIN people p_idir ON p_idir.IDIR = t.idir
            JOIN people p_id   ON p_id.id    = t.person_id
            WHERE t.id = " . (int)$body['data']['id']
        )->fetch();

        $this->assertSame('TESTSUPER', $row['via_idir']);
        $this->assertSame('TESTSUPER', $row['via_id']);
    }
}
