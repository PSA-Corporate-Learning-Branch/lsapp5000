<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

class TimeoffAccessTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->loadFixture('vacation_data.sql');
    }

    public function testBranchTeamMemberCanAccessTeamCalendar(): void
    {
        $response = $this->requestPage(
            'timeoff/index.php',
            [],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST001']
        );

        $this->assertPageRenders($response);
        $this->assertStringContainsString('Leave Calendar', $response['body']);
    }

    public function testUserWithoutBranchTeamCannotAccessTeamCalendar(): void
    {
        $this->db->exec("UPDATE people SET Role = NULL WHERE IDIR = 'TEST001'");

        $response = $this->requestPage(
            'timeoff/index.php',
            [],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST001']
        );

        $this->assertSame(403, $response['status']);
        $this->assertStringContainsString('Team Calendar Unavailable', $response['body']);
    }

    public function testInactiveUserCannotAccessTeamCalendar(): void
    {
        $this->db->exec("UPDATE people SET Status = 'Inactive' WHERE IDIR = 'TEST001'");

        $response = $this->requestPage(
            'timeoff/index.php',
            [],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST001']
        );

        $this->assertSame(403, $response['status']);
        $this->assertStringContainsString('Team Calendar Unavailable', $response['body']);
    }

    public function testUserOnNonBranchTeamCannotAccessTeamCalendar(): void
    {
        $this->db->exec("INSERT OR IGNORE INTO teams (id, name, is_branch, sort_order) VALUES ('NonBranch', 'Non-Branch Team', 0, 99)");
        $this->db->exec("UPDATE people SET Role = 'NonBranch' WHERE IDIR = 'TEST001'");

        $response = $this->requestPage(
            'timeoff/index.php',
            [],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST001']
        );

        $this->assertSame(403, $response['status']);
        $this->assertStringContainsString('Team Calendar Unavailable', $response['body']);
    }

    public function testMyLeavePageAccessibleWithoutBranchTeam(): void
    {
        $this->db->exec("UPDATE people SET Role = NULL WHERE IDIR = 'TEST001'");

        $response = $this->requestPage(
            'timeoff/my.php',
            [],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST001']
        );

        $this->assertPageRenders($response);
        $this->assertStringContainsString('My Time Off', $response['body']);
    }

    public function testAdminPageRejectsRegularUser(): void
    {
        $response = $this->requestPage(
            'timeoff/admin.php',
            [],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST001']
        );

        $this->assertSame(403, $response['status']);
    }

    public function testAdminPageAccessibleForAdmin(): void
    {
        $response = $this->requestPage(
            'timeoff/admin.php',
            [],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002']
        );

        $this->assertPageRenders($response);
    }

    public function testTeamCalendarShowsLeaveEntriesForMonth(): void
    {
        $response = $this->requestPage(
            'timeoff/index.php',
            ['year' => '2026', 'month' => '4'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST001']
        );

        $this->assertPageRenders($response);
        $this->assertStringContainsString('April 2026', $response['body']);
        $this->assertStringContainsString('Test User 1', $response['body']);
    }

    public function testTeamCalendarShowsHolidays(): void
    {
        $response = $this->requestPage(
            'timeoff/index.php',
            ['year' => '2026', 'month' => '4'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST001']
        );

        $this->assertPageRenders($response);
        $this->assertStringContainsString('Good Friday', $response['body']);
    }

    public function testTeamCalendarFiltersByTeam(): void
    {
        $response = $this->requestPage(
            'timeoff/index.php',
            ['year' => '2026', 'month' => '4', 'team' => 'Employees'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST001']
        );

        $this->assertPageRenders($response);
        $this->assertStringContainsString('Test User 2', $response['body']);
        $this->assertStringNotContainsString('Test User 3', $response['body']);
    }

    public function testTeamCalendarHidesLeaveTypeNames(): void
    {
        $response = $this->requestPage(
            'timeoff/index.php',
            ['year' => '2026', 'month' => '4'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST001']
        );

        $this->assertPageRenders($response);
        // Type names/codes must not leak on the team calendar.
        $this->assertStringNotContainsString('Vacation', $response['body']);
        $this->assertStringContainsString('Out of office', $response['body']);
    }

    // ── Vacation dashboard access ───────────────────────────────────────

    public function testDashboardRejectsRegularUser(): void
    {
        $response = $this->requestPage(
            'timeoff/dashboard.php',
            [],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST001']
        );

        $this->assertSame(403, $response['status']);
        $this->assertStringContainsString('Vacation Dashboard Unavailable', $response['body']);
    }

    public function testDashboardAccessibleForSuper(): void
    {
        // TEST002 is role_level 2
        $response = $this->requestPage(
            'timeoff/dashboard.php',
            ['year' => '2026'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002']
        );

        $this->assertPageRenders($response);
        $this->assertStringContainsString('Vacation Dashboard', $response['body']);
    }

    public function testDashboardAccessibleForDirector(): void
    {
        $this->db->exec("UPDATE people SET director = 'Director' WHERE IDIR = 'TEST001'");

        $response = $this->requestPage(
            'timeoff/dashboard.php',
            ['year' => '2026'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST001']
        );

        $this->assertPageRenders($response);
        // Types ARE shown on the dashboard
        $this->assertStringContainsString('Vacation', $response['body']);
    }
}
