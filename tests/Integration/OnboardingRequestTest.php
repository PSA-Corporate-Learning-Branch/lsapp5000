<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

class OnboardingRequestTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    public function testInvalidCsrfBlocksOnboardingPostBeforeRequestCreation(): void
    {
        $response = $this->requestPage(
            'onboarding.php',
            [],
            ['csrf_token' => 'invalid-csrf'],
            ['REMOTE_USER' => 'IDIR\\NEWUSER'],
            ['csrf_token' => 'valid-csrf']
        );

        $requestCount = (int)$this->db->query("SELECT COUNT(*) FROM access_requests WHERE idir = 'NEWUSER'")->fetchColumn();

        $this->assertSame(403, $response['status']);
        $this->assertStringContainsString('Security Token Invalid', $response['body']);
        $this->assertSame(0, $requestCount);
    }

    public function testPendingRequestStateRendersWithoutDemographicApi(): void
    {
        $stmt = $this->db->prepare("
            INSERT INTO access_requests (idir, name, email, title, phone, department, division, branch, api_response_json, status)
            VALUES ('NEWUSER', 'New User', 'new.user@gov.bc.ca', 'Analyst', '', 'PSA', 'Corporate Learning', 'Corp Learning - Ops & Tech', '{}', 'Pending')
        ");
        $stmt->execute();

        $response = $this->requestPage(
            'onboarding.php',
            [],
            [],
            ['REMOTE_USER' => 'IDIR\\NEWUSER']
        );

        $this->assertPageRenders($response);
        $this->assertStringContainsString('Access Request Pending', $response['body']);
        $this->assertStringContainsString('new.user@gov.bc.ca', $response['body']);
    }

    public function testExistingUserMatchesCaseInsensitivelyAndSkipsOnboarding(): void
    {
        $stmt = $this->db->prepare("
            INSERT INTO people (IDIR, Role, Name, Email, Status, Super, role_level, Title)
            VALUES ('clan', 'Instructor', 'Clan User', 'clan@example.com', 'Active', '0', 0, 'Facilitator')
        ");
        $stmt->execute();

        $response = $this->requestPage(
            'onboarding.php',
            [],
            [],
            ['REMOTE_USER' => 'IDIR\\CLAN']
        );

        $this->assertSame(302, $response['status']);
        $this->assertSame('', $response['body']);
    }
}
