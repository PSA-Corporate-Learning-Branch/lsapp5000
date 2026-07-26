<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

class DocumentationDashboardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    public function testDashboardRendersFunctionAndTeamWidgets(): void
    {
        // Any signed-in user can view the dashboard.
        $response = $this->requestPage(
            'documentation/dashboard.php',
            [],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST001']
        );

        $this->assertPageRenders($response);
        $this->assertStringContainsString('Docs by function', $response['body']);
        $this->assertStringContainsString('Functions without docs', $response['body']);
        $this->assertStringContainsString('Docs by team', $response['body']);
    }
}
