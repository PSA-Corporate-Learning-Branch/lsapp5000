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

    public function testApiTokensSchemaAfterPhase4(): void
    {
        // Phase 4 of issue #78: idir column dropped, person_id is NOT NULL.
        $columns = $this->db->query("PRAGMA table_info(api_tokens)")->fetchAll(PDO::FETCH_ASSOC);
        $byName = [];
        foreach ($columns as $c) {
            $byName[$c['name']] = $c;
        }

        $this->assertArrayNotHasKey('idir', $byName, 'api_tokens.idir must be dropped in Phase 4');
        $this->assertArrayHasKey('person_id', $byName);
        $this->assertSame(1, (int)$byName['person_id']['notnull'], 'person_id must be NOT NULL after Phase 4');
    }

    public function testCreateTokenWritesPersonIdOnly(): void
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

        $row = $this->db->query("SELECT person_id FROM api_tokens WHERE id = " . (int)$body['data']['id'])->fetch();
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
        $this->assertArrayNotHasKey('idir', $ctx, 'audit context must not record legacy idir after Phase 4');
    }

    public function testIdirRenameDoesNotBreakTokenJoin(): void
    {
        // The whole point of issue #78: a person renaming their IDIR
        // must not break references. Create a token, rename the IDIR,
        // confirm the join still resolves.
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
            json_encode(['name' => 'Rename Probe'])
        );
        $this->assertSame(201, $response['status']);
        $tokenId = (int)json_decode($response['body'], true)['data']['id'];

        $this->db->exec("UPDATE people SET IDIR = 'TESTSUPER2' WHERE id = 10");

        $row = $this->db->query("
            SELECT p.IDIR AS resolved_idir
            FROM api_tokens t
            JOIN people p ON p.id = t.person_id
            WHERE t.id = $tokenId
        ")->fetch();

        $this->assertSame('TESTSUPER2', $row['resolved_idir']);
    }
}
