<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

class DevelopmentPartnersTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    public function testCreatePagePersistsPartnerAndRedirects(): void
    {
        $response = $this->requestPage(
            'partners-development/create.php',
            [],
            [
                'csrf_token' => 'partner-create-csrf',
                'name' => 'Created Via Form',
                'status' => 'active',
                'type' => 'external',
                'description' => 'Created through controller flow',
                'url' => 'https://partner.example.com',
                'contact_name' => 'Pat Owner',
                'contact_email' => 'pat.owner@example.com',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'partner-create-csrf']
        );

        $partner = $this->db->query("
            SELECT name, status, type, description, url, contact_name, contact_email
            FROM development_partners
            WHERE name = 'Created Via Form'
        ")->fetch();

        $this->assertSame(302, $response['status']);
        $this->assertSame('Created Via Form', $partner['name'] ?? null);
        $this->assertSame('external', $partner['type'] ?? null);
        $this->assertSame('pat.owner@example.com', $partner['contact_email'] ?? null);
    }

    public function testCreatePageShowsValidationErrorAndDoesNotPersistInvalidPartner(): void
    {
        $response = $this->requestPage(
            'partners-development/create.php',
            [],
            [
                'csrf_token' => 'partner-invalid-csrf',
                'name' => 'Broken Partner',
                'status' => 'broken',
                'type' => 'development',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'partner-invalid-csrf']
        );

        $this->assertSame(200, $response['status']);
        $this->assertStringContainsString('Invalid status.', $response['body']);
        $this->assertFalse($this->partnerExistsByName('Broken Partner'));
    }

    public function testEditPageRendersLinkedCoursesAndMetadata(): void
    {
        $response = $this->requestPage(
            'partners-development/edit.php',
            ['id' => 1],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002']
        );

        $this->assertSame(200, $response['status']);
        $this->assertStringContainsString('Edit Development Partner', $response['body']);
        $this->assertStringContainsString('Test Dev Partner', $response['body']);
        $this->assertStringContainsString('Test Course 1', $response['body']);
    }

    public function testEditPageUpdatesPartnerAndRedirects(): void
    {
        $response = $this->requestPage(
            'partners-development/edit.php',
            ['id' => 1],
            [
                'csrf_token' => 'partner-edit-csrf',
                'id' => 1,
                'name' => 'Edited Partner',
                'status' => 'inactive',
                'type' => 'government',
                'description' => 'Updated through edit form',
                'url' => 'https://edited.example.com',
                'contact_name' => 'Edited Contact',
                'contact_email' => 'edited@example.com',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'partner-edit-csrf']
        );

        $partner = $this->db->query("
            SELECT name, status, type, description, url, contact_name, contact_email
            FROM development_partners WHERE id = 1
        ")->fetch();

        $this->assertSame(302, $response['status']);
        $this->assertSame('Edited Partner', $partner['name'] ?? null);
        $this->assertSame('inactive', $partner['status'] ?? null);
        $this->assertSame('government', $partner['type'] ?? null);
        $this->assertSame('edited@example.com', $partner['contact_email'] ?? null);
    }

    public function testIndexDeleteBlocksPartnersWithLinkedCourses(): void
    {
        $response = $this->requestPage(
            'partners-development/index.php',
            [],
            [
                'csrf_token' => 'partner-delete-blocked-csrf',
                'action' => 'delete',
                'id' => 1,
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'partner-delete-blocked-csrf']
        );

        $this->assertSame(200, $response['status']);
        $this->assertStringContainsString('Cannot delete: this partner is linked to 1 course(s).', $response['body']);
        $this->assertTrue($this->partnerExistsById(1));
    }

    public function testIndexDeleteRemovesUnlinkedPartner(): void
    {
        $this->db->exec("
            INSERT INTO development_partners (id, status, type, name)
            VALUES (99, 'active', 'external', 'Disposable Partner')
        ");

        $response = $this->requestPage(
            'partners-development/index.php',
            [],
            [
                'csrf_token' => 'partner-delete-csrf',
                'action' => 'delete',
                'id' => 99,
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'partner-delete-csrf']
        );

        $this->assertSame(200, $response['status']);
        $this->assertStringContainsString('Development partner deleted.', $response['body']);
        $this->assertFalse($this->partnerExistsById(99));
    }
    private function partnerExistsById(int $id): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM development_partners WHERE id = ?');
        $stmt->execute([$id]);
        return (bool) $stmt->fetchColumn();
    }

    private function partnerExistsByName(string $name): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM development_partners WHERE name = ?');
        $stmt->execute([$name]);
        return (bool) $stmt->fetchColumn();
    }
}
