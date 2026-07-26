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

    /** @param array<string,string> $get @param array<string,string> $server */
    private function dash(array $get = [], array $server = []): array
    {
        return $this->requestPage(
            'documentation/dashboard.php',
            $get,
            [],
            array_merge(['REMOTE_USER' => 'IDIR\\TEST001'], $server)
        );
    }

    public function testDefaultSectionIsOverviewWithNav(): void
    {
        $response = $this->dash();

        $this->assertPageRenders($response);
        // The progressive-disclosure section nav is present with all four sections.
        $this->assertStringContainsString('id="docsDashSidebar"', $response['body']);
        $this->assertStringContainsString('Ownership', $response['body']);
        $this->assertStringContainsString('Linkages', $response['body']);
        // Overview shows the stat tiles + the folder breakdown...
        $this->assertStringContainsString('Pages by folder', $response['body']);
        // ...but not another section's widgets — that's the whole point of #357.
        $this->assertStringNotContainsString('Docs by function', $response['body']);
        $this->assertStringNotContainsString('Recently updated', $response['body']);
    }

    public function testOwnershipSectionRendersOwnerWidgets(): void
    {
        $response = $this->dash(['section' => 'ownership']);

        $this->assertPageRenders($response);
        $this->assertStringContainsString('Unowned pages', $response['body']);
        $this->assertStringContainsString('Recent ownership claims', $response['body']);
        $this->assertStringNotContainsString('Docs by function', $response['body']);
    }

    public function testActivitySectionRendersActivityWidgets(): void
    {
        $response = $this->dash(['section' => 'activity']);

        $this->assertPageRenders($response);
        $this->assertStringContainsString('Recently updated', $response['body']);
        $this->assertStringContainsString('Longest since updated', $response['body']);
        $this->assertStringContainsString('Most bookmarked', $response['body']);
    }

    public function testLinkagesSectionRendersLinkageWidgets(): void
    {
        $response = $this->dash(['section' => 'linkages']);

        $this->assertPageRenders($response);
        $this->assertStringContainsString('Docs by function', $response['body']);
        $this->assertStringContainsString('Functions without docs', $response['body']);
        $this->assertStringContainsString('Docs by team', $response['body']);
    }

    public function testUnknownSectionFallsBackToOverview(): void
    {
        $response = $this->dash(['section' => 'bogus']);

        $this->assertPageRenders($response);
        $this->assertStringContainsString('Pages by folder', $response['body']);
        $this->assertStringNotContainsString('Docs by function', $response['body']);
    }

    public function testHtmxRequestReturnsMainFragmentWithoutSidebar(): void
    {
        $response = $this->dash(
            ['section' => 'ownership'],
            ['HTTP_HX_REQUEST' => 'true']
        );

        $this->assertPageRenders($response);
        // The swapped main panel + its content come back...
        $this->assertStringContainsString('id="dashboard-main"', $response['body']);
        $this->assertStringContainsString('Unowned pages', $response['body']);
        // ...but the full-page chrome (the sidebar aside) is not re-sent.
        $this->assertStringNotContainsString('id="docsDashSidebar"', $response['body']);
        // The nav active-state is kept in sync out of band.
        $this->assertStringContainsString('hx-swap-oob', $response['body']);
    }
}
