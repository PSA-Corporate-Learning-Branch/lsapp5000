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

        $this->assertSame(200, $response['status']);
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
}
