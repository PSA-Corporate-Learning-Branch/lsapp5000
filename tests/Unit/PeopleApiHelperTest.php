<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

class PeopleApiHelperTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');

        $GLOBALS['db'] = $this->db;
        global $db;
        $db = $this->db;

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        session_start();
        $_SESSION = [];
        unset($_SERVER['REMOTE_USER']);
        unset($_SERVER['PHP_AUTH_USER']);

        require_once __DIR__ . '/../../includes/config.php';
        require_once __DIR__ . '/../../includes/auth.php';
        require_once __DIR__ . '/../../includes/people_api_helpers.php';

        $this->db->exec("UPDATE _people SET role_level = 1, super = '0' WHERE idir = 'TEST002'");
        $this->db->exec("
            INSERT INTO _people (idir, role, name, email, status, super, title, role_level)
            VALUES ('TESTSUPER', 'Admin', 'Super User', 'super@example.com', 'Active', '1', 'Superadmin', 2)
        ");
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        unset($_SERVER['REMOTE_USER']);
        unset($_SERVER['PHP_AUTH_USER']);
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        parent::tearDown();
    }

    private function samplePerson(): array
    {
        return [
            'idir' => 'TEST001',
            'name' => 'Test User 1',
            'preferred_name' => 'Tester',
            'first_name' => 'Test',
            'last_name' => 'User',
            'email' => 'test1@example.com',
            'status' => 'Active',
            'title' => 'Instructor',
            'role' => 'Instructor',
            'team_name' => 'Team Alpha',
            'phone' => '555-1111',
            'pronouns' => 'they/them',
            'colors' => 'blue',
            'director' => 'Director Name',
            'role_level' => 2,
            'super' => '1',
            'guid' => 'GUID-123',
            'audit_flag' => 'not_found',
            'last_audited_at' => '2026-04-01 10:00:00',
            'level1_program' => 'Program',
            'level2_division' => 'Division',
            'level3_branch' => 'Branch',
            'jobcode_desc' => 'Band 3',
            'github_handle' => 'tester',
            'contractor_org' => 'Contractor Inc',
            'profile_image' => 'test.jpg',
            'istore' => 'yes',
            'kepler' => 'yes',
        ];
    }

    public function testOrdinaryUserListResponseExcludesSensitiveFields(): void
    {
        $_SERVER['REMOTE_USER'] = 'IDIR\\TEST003';
        $filtered = filterPersonForResponse($this->samplePerson(), false);

        $this->assertArrayHasKey('email', $filtered);
        $this->assertArrayNotHasKey('phone', $filtered);
        $this->assertArrayNotHasKey('guid', $filtered);
        $this->assertArrayNotHasKey('role_level', $filtered);
        $this->assertArrayNotHasKey('audit_flag', $filtered);
    }

    public function testSelfDetailResponseIncludesPersonalFieldsButNotSuperFields(): void
    {
        $_SERVER['REMOTE_USER'] = 'IDIR\\TEST001';
        $filtered = filterPersonForResponse($this->samplePerson(), true);

        $this->assertSame('555-1111', $filtered['phone']);
        $this->assertSame('they/them', $filtered['pronouns']);
        $this->assertArrayNotHasKey('guid', $filtered);
        $this->assertArrayNotHasKey('audit_flag', $filtered);
        $this->assertArrayNotHasKey('role_level', $filtered);
    }

    public function testAdminDetailResponseIncludesAdminFieldsButNotSuperOnlyFields(): void
    {
        $_SERVER['REMOTE_USER'] = 'IDIR\\TEST002';
        isAuthenticated();

        $filtered = filterPersonForResponse($this->samplePerson(), true);

        $this->assertSame('Director Name', $filtered['director']);
        $this->assertSame('Branch', $filtered['level3_branch']);
        $this->assertSame(2, $filtered['role_level']);
        $this->assertSame('555-1111', $filtered['phone']);
        $this->assertArrayNotHasKey('guid', $filtered);
        $this->assertArrayNotHasKey('audit_flag', $filtered);
    }

    public function testSuperDetailResponseIncludesSensitiveFields(): void
    {
        $_SERVER['REMOTE_USER'] = 'IDIR\\TESTSUPER';
        isAuthenticated();

        $filtered = filterPersonForResponse($this->samplePerson(), true);

        $this->assertSame('GUID-123', $filtered['guid']);
        $this->assertSame('not_found', $filtered['audit_flag']);
        $this->assertSame('Program', $filtered['level1_program']);
        $this->assertSame('tester', $filtered['github_handle']);
    }
}
