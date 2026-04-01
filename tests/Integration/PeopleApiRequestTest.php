<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

class PeopleApiRequestTest extends TestCase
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
            END
        ");
        $this->db->exec("
            UPDATE people
            SET first_name = 'Test', last_name = 'User', preferred_name = 'T',
                GUID = 'GUID-123', Pronouns = 'they/them', audit_flag = 'stale',
                level1_program = 'PSA', level2_division = 'Corporate Learning', level3_branch = 'Ops'
            WHERE IDIR = 'TEST001'
        ");
        $this->db->exec("
            INSERT INTO people
                (IDIR, Role, Name, Email, Status, Super, Title, role_level, first_name, last_name, GUID, Pronouns)
            VALUES
                ('TESTSUPER', 'Admin', 'Test Super', 'super@example.com', 'Active', '1', 'Super Admin', 2, 'Test', 'Super', 'GUID-SUPER', 'she/her')
        ");
    }

    public function testPeopleListRequiresAuthentication(): void
    {
        $response = $this->requestPage('api/people.php', [], [], ['REMOTE_USER' => '']);
        $body = json_decode($response['body'], true);

        $this->assertSame(401, $response['status']);
        $this->assertSame('Authentication required', $body['error']['message'] ?? null);
    }

    public function testOrdinaryUserListResponseOmitsSensitiveFields(): void
    {
        $response = $this->requestPage(
            'api/people.php',
            [],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST001']
        );
        $body = json_decode($response['body'], true);

        $this->assertSame(200, $response['status']);
        $this->assertIsArray($body['data'] ?? null);
        $firstRow = $body['data'][0];
        $this->assertArrayHasKey('IDIR', $firstRow);
        $this->assertArrayHasKey('Name', $firstRow);
        $this->assertArrayNotHasKey('GUID', $firstRow);
        $this->assertArrayNotHasKey('audit_flag', $firstRow);
        $this->assertArrayNotHasKey('role_level', $firstRow);
    }

    public function testOrdinaryUserDetailForOtherPersonOmitsSensitiveFields(): void
    {
        $response = $this->requestPage(
            'api/people.php',
            ['id' => 'TEST002'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST001']
        );
        $body = json_decode($response['body'], true);
        $person = $body['data'] ?? [];

        $this->assertSame(200, $response['status']);
        $this->assertSame('TEST002', $person['IDIR'] ?? null);
        $this->assertArrayNotHasKey('GUID', $person);
        $this->assertArrayNotHasKey('audit_flag', $person);
        $this->assertArrayNotHasKey('role_level', $person);
        $this->assertArrayHasKey('courses', $person);
        $this->assertArrayHasKey('functions', $person);
    }

    public function testAdminDetailStillOmitsSuperOnlyFields(): void
    {
        $response = $this->requestPage(
            'api/people.php',
            ['id' => 'TEST001'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002']
        );
        $body = json_decode($response['body'], true);
        $person = $body['data'] ?? [];

        $this->assertSame(200, $response['status']);
        $this->assertSame('they/them', $person['Pronouns'] ?? null);
        $this->assertSame(0, $person['role_level'] ?? null);
        $this->assertArrayNotHasKey('GUID', $person);
        $this->assertArrayNotHasKey('audit_flag', $person);
    }

    public function testSuperDetailIncludesSensitiveFields(): void
    {
        $response = $this->requestPage(
            'api/people.php',
            ['id' => 'TEST001'],
            [],
            ['REMOTE_USER' => 'IDIR\\TESTSUPER']
        );
        $body = json_decode($response['body'], true);
        $person = $body['data'] ?? [];

        $this->assertSame(200, $response['status']);
        $this->assertSame('GUID-123', $person['GUID'] ?? null);
        $this->assertSame('stale', $person['audit_flag'] ?? null);
        $this->assertSame(0, $person['role_level'] ?? null);
    }
}
