<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

class ApiAdminSpecializedRequestTest extends TestCase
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
            INSERT INTO partners (id, name, slug, description, link, employee_facing_contact, status)
            VALUES
                (10, 'Active Partner', 'active-partner', 'Active partner description', 'https://partner.example.com', 'team@example.com', 'active'),
                (11, 'Inactive Partner', 'inactive-partner', 'Inactive partner description', 'https://inactive.example.com', 'old@example.com', 'inactive')
        ");
        $this->db->exec("
            INSERT INTO partner_contacts (partner_id, idir, email, name, title, role, added_at)
            VALUES (10, 'TEST001', 'test1@example.com', 'Test User 1', 'Facilitator', 'Lead', '2026-04-01')
        ");

        $this->db->exec("
            INSERT INTO access_requests (idir, name, email, title, department, division, branch, api_response_json, status)
            VALUES ('NEWUSER', 'New User', 'new.user@gov.bc.ca', 'Analyst', 'PSA', 'Corporate Learning', 'Ops', '{}', 'Pending')
        ");
    }

    public function testAdminCanApproveAccessRequestViaJsonPatch(): void
    {
        $requestId = (int)$this->db->query("SELECT id FROM access_requests WHERE idir = 'NEWUSER'")->fetchColumn();

        $response = $this->requestPage(
            'api/access-requests.php',
            ['id' => (string)$requestId],
            [],
            [
                'REMOTE_USER' => 'IDIR\\TEST002',
                'HTTP_X_CSRF_TOKEN' => 'access-csrf',
                'CONTENT_TYPE' => 'application/json',
            ],
            ['csrf_token' => 'access-csrf'],
            [],
            'PATCH',
            json_encode(['status' => 'Approved'])
        );
        $body = json_decode($response['body'], true);
        $row = $this->db->query("SELECT status, reviewed_by FROM access_requests WHERE id = {$requestId}")->fetch();

        $this->assertSame(200, $response['status']);
        $this->assertSame('Approved', $body['data']['status'] ?? null);
        $this->assertSame('Approved', $row['status'] ?? null);
        $this->assertSame('TEST002', $row['reviewed_by'] ?? null);
    }

    public function testAdminCanCreateAndUpdateVenueViaJsonApi(): void
    {
        $create = $this->requestPage(
            'api/venues.php',
            [],
            [],
            [
                'REMOTE_USER' => 'IDIR\\TEST002',
                'HTTP_X_CSRF_TOKEN' => 'venue-create-csrf',
                'CONTENT_TYPE' => 'application/json',
            ],
            ['csrf_token' => 'venue-create-csrf'],
            [],
            'POST',
            json_encode([
                'VenueName' => 'North Campus',
                'City' => 'Prince George',
                'Address' => '123 Testing Ave',
                'Active' => 'Active',
            ])
        );
        $createBody = json_decode($create['body'], true);
        $venueId = (string)($createBody['data']['VenueID'] ?? '');

        $update = $this->requestPage(
            'api/venues.php',
            ['id' => $venueId],
            [],
            [
                'REMOTE_USER' => 'IDIR\\TEST002',
                'HTTP_X_CSRF_TOKEN' => 'venue-update-csrf',
                'CONTENT_TYPE' => 'application/json',
            ],
            ['csrf_token' => 'venue-update-csrf'],
            [],
            'PATCH',
            json_encode([
                'City' => 'Kamloops',
                'UnionStatus' => 'Union',
            ])
        );
        $updateBody = json_decode($update['body'], true);
        $row = $this->db->query("SELECT City, UnionStatus FROM venues WHERE VenueID = {$venueId}")->fetch();

        $this->assertSame(200, $create['status']);
        $this->assertSame('North Campus', $createBody['data']['VenueName'] ?? null);
        $this->assertSame(200, $update['status']);
        $this->assertSame('Kamloops', $updateBody['data']['City'] ?? null);
        $this->assertSame('Kamloops', $row['City'] ?? null);
        $this->assertSame('Union', $row['UnionStatus'] ?? null);
    }

    public function testOrdinaryUserCannotFetchInactivePartnerButAdminCanUpdatePartner(): void
    {
        $ordinary = $this->requestPage(
            'api/partners.php',
            ['id' => '11'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST001']
        );
        $ordinaryBody = json_decode($ordinary['body'], true);

        $adminUpdate = $this->requestPage(
            'api/partners.php',
            ['id' => '10'],
            [],
            [
                'REMOTE_USER' => 'IDIR\\TEST002',
                'HTTP_X_CSRF_TOKEN' => 'partner-csrf',
                'CONTENT_TYPE' => 'application/json',
            ],
            ['csrf_token' => 'partner-csrf'],
            [],
            'PATCH',
            json_encode([
                'description' => 'Updated partner description',
                'status' => 'inactive',
            ])
        );
        $adminBody = json_decode($adminUpdate['body'], true);
        $partner = $this->db->query("SELECT description, status FROM partners WHERE id = 10")->fetch();

        $this->assertSame(404, $ordinary['status']);
        $this->assertSame('Partner not found', $ordinaryBody['error']['message'] ?? null);
        $this->assertSame(200, $adminUpdate['status']);
        $this->assertSame('Updated partner description', $adminBody['data']['description'] ?? null);
        $this->assertSame('inactive', $partner['status'] ?? null);
    }

    public function testAdminCanCreateAndDeleteDevelopmentPartner(): void
    {
        $create = $this->requestPage(
            'api/development-partners.php',
            [],
            [],
            [
                'REMOTE_USER' => 'IDIR\\TEST002',
                'HTTP_X_CSRF_TOKEN' => 'devpartner-create-csrf',
                'CONTENT_TYPE' => 'application/json',
            ],
            ['csrf_token' => 'devpartner-create-csrf'],
            [],
            'POST',
            json_encode([
                'name' => 'New Dev Partner',
                'description' => 'Created via API test',
                'status' => 'active',
                'type' => 'consulting',
                'contact_name' => 'Alex Example',
            ])
        );
        $createBody = json_decode($create['body'], true);
        $devPartnerId = (int)($createBody['data']['id'] ?? 0);

        $delete = $this->requestPage(
            'api/development-partners.php',
            ['id' => (string)$devPartnerId],
            [],
            [
                'REMOTE_USER' => 'IDIR\\TEST002',
                'HTTP_X_CSRF_TOKEN' => 'devpartner-delete-csrf',
                'CONTENT_TYPE' => 'application/json',
            ],
            ['csrf_token' => 'devpartner-delete-csrf'],
            [],
            'DELETE'
        );
        $deleteBody = json_decode($delete['body'], true);
        $remaining = $this->db->query("SELECT COUNT(*) FROM development_partners WHERE id = {$devPartnerId}")->fetchColumn();

        $this->assertSame(200, $create['status']);
        $this->assertSame('New Dev Partner', $createBody['data']['name'] ?? null);
        $this->assertSame(200, $delete['status']);
        $this->assertSame('Development partner deleted', $deleteBody['data']['message'] ?? null);
        $this->assertSame('0', (string)$remaining);
    }
}
