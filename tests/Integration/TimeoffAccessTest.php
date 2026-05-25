<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

class TimeoffAccessTest extends TestCase
{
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
}
