<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

/**
 * The /scheduling/ sub-app ships hidden behind the scheduling_enabled toggle.
 * While it is off, only super users may reach it (to preview before launch);
 * everyone else — including plain admins — gets a 403. Flipping the toggle on
 * opens it to all authorised roles.
 */
class SchedulingGateAccessTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->loadFixture('scheduling_data.sql');
    }

    private function enableScheduling(): void
    {
        $this->db->exec("INSERT OR REPLACE INTO app_settings (key, value) VALUES ('scheduling_enabled', '1')");
    }

    public function testAdminBlockedWhenSchedulingDisabled(): void
    {
        // Default OFF (no app_settings row). Promote TEST001 to a plain admin so
        // they clear requireAuth(1) and actually reach the scheduling gate.
        $this->db->exec("UPDATE people SET role_level = 1 WHERE IDIR = 'TEST001'");

        $response = $this->requestPage(
            'scheduling/index.php',
            [],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST001']
        );

        $this->assertSame(403, $response['status']);
        $this->assertStringContainsString('Scheduling Unavailable', $response['body']);
    }

    public function testSuperCanPreviewWhenSchedulingDisabled(): void
    {
        // TEST002 is role_level 2 (super) — preview access while the flag is OFF.
        $response = $this->requestPage(
            'scheduling/index.php',
            [],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002']
        );

        $this->assertNotSame(403, $response['status']);
        $this->assertContains($response['status'], [200, 302, 303]);
        $this->assertStringNotContainsString('Scheduling Unavailable', $response['body']);
    }

    public function testAdminReachesSchedulingWhenEnabled(): void
    {
        $this->enableScheduling();
        $this->db->exec("UPDATE people SET role_level = 1 WHERE IDIR = 'TEST001'");

        $response = $this->requestPage(
            'scheduling/index.php',
            [],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST001']
        );

        $this->assertNotSame(403, $response['status']);
        $this->assertContains($response['status'], [200, 302, 303]);
        $this->assertStringNotContainsString('Scheduling Unavailable', $response['body']);
    }
}
