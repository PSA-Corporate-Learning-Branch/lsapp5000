<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

class PersonEditRequestTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->db->exec("UPDATE people SET role_level = 1, Super = '1' WHERE IDIR = 'TEST002'");
    }

    public function testNonAdminPostCannotTamperDirectoryManagedFields(): void
    {
        $response = $this->requestPage(
            'person_edit.php',
            ['id' => 'TEST001'],
            [
                'csrf_token' => 'valid-csrf',
                'name' => 'Tampered Name',
                'email' => 'tampered@example.com',
                'title' => 'Tampered Title',
                'preferred_name' => 'Tester',
                'phone' => '250-555-0101',
                'pronouns' => 'they/them',
                'github_handle' => 'tester',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST001'],
            ['csrf_token' => 'valid-csrf']
        );

        $person = $this->db->query("
            SELECT Name, Email, Title, preferred_name, Phone, Pronouns, github_handle
            FROM people
            WHERE IDIR = 'TEST001'
        ")->fetch();

        $this->assertSame('Profile updated.', $response['session']['settings_message'] ?? null);
        $this->assertSame('success', $response['session']['settings_message_type'] ?? null);
        $this->assertSame('Test User 1', $person['Name']);
        $this->assertSame('test1@example.com', $person['Email']);
        $this->assertSame('Facilitator', $person['Title']);
        $this->assertSame('Tester', $person['preferred_name']);
        $this->assertSame('250-555-0101', $person['Phone']);
        $this->assertSame('they/them', $person['Pronouns']);
        $this->assertSame('tester', $person['github_handle']);
    }

    public function testInvalidCsrfBlocksProfileEditUpdate(): void
    {
        $response = $this->requestPage(
            'person_edit.php',
            ['id' => 'TEST001'],
            [
                'csrf_token' => 'invalid-csrf',
                'preferred_name' => 'Should Not Persist',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST001'],
            ['csrf_token' => 'valid-csrf']
        );

        $preferredName = $this->db->query("SELECT preferred_name FROM people WHERE IDIR = 'TEST001'")->fetchColumn();

        $this->assertSame(403, $response['status']);
        $this->assertStringContainsString('Security Token Invalid', $response['body']);
        $this->assertNull($preferredName);
    }

    public function testAdminPostCanEditAnotherUsersAdminManagedFields(): void
    {
        $response = $this->requestPage(
            'person_edit.php',
            ['id' => 'TEST001'],
            [
                'csrf_token' => 'admin-csrf',
                'name' => 'Admin Updated User',
                'email' => 'admin.updated@example.com',
                'title' => 'Program Lead',
                'preferred_name' => 'AdminSet',
                'phone' => '250-555-0102',
                'pronouns' => 'she/her',
                'github_handle' => 'adminedit',
                'status' => 'On Hold',
                'role' => 'Operations',
                'director' => 'TEST002',
                'contractor_org' => 'Vendor Inc',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'admin-csrf']
        );

        $person = $this->db->query("
            SELECT Name, Email, Title, preferred_name, Phone, Pronouns, github_handle, Status, Role, Director, contractor_org
            FROM people
            WHERE IDIR = 'TEST001'
        ")->fetch();

        $this->assertSame('Profile updated.', $response['session']['settings_message'] ?? null);
        $this->assertSame('success', $response['session']['settings_message_type'] ?? null);
        $this->assertSame('Admin Updated User', $person['Name']);
        $this->assertSame('admin.updated@example.com', $person['Email']);
        $this->assertSame('Program Lead', $person['Title']);
        $this->assertSame('AdminSet', $person['preferred_name']);
        $this->assertSame('250-555-0102', $person['Phone']);
        $this->assertSame('she/her', $person['Pronouns']);
        $this->assertSame('adminedit', $person['github_handle']);
        $this->assertSame('On Hold', $person['Status']);
        $this->assertSame('Operations', $person['Role']);
        $this->assertSame('TEST002', $person['Director']);
        $this->assertSame('Vendor Inc', $person['contractor_org']);
    }
}
