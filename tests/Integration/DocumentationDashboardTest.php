<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

class DocumentationDashboardTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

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
        // The dashboard reuses the shared docs sidebar (#361) — same search box and
        // menu as every other docs page — with the section nav folded in.
        $this->assertStringContainsString('id="docsSidebar"', $response['body']);
        $this->assertStringContainsString('name="q"', $response['body']);
        $this->assertStringContainsString('role="search"', $response['body']);
        // The progressive-disclosure section nav is present with all four sections.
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

    public function testLinkageNamesLinkToTheirPages(): void
    {
        require_once __DIR__ . '/../../includes/documentation_section_service.php';
        // A function with an active linked doc (700), a doc-less function (702), and a
        // team-scoped section — so all three linkage cards have a name to link.
        $this->db->exec("INSERT INTO github_docs (path, name, directory, title, content, sha, synced_at) VALUES ('docs/guides/x.md','x.md','docs/guides','Guide X','','s','2026-07-01 09:00:00')");
        $this->db->exec("INSERT INTO functions (id, category, name) VALUES (700, 'Ops', 'Sync coordinator')");
        $this->db->exec("INSERT INTO functions_documentation (function_id, doc_path) VALUES (700, 'docs/guides/x.md')");
        $this->db->exec("INSERT INTO functions (id, category, name) VALUES (702, 'Gov', 'Privacy')");
        $sec = createDocumentationSection($this->db, 'Ops Handbook')['id'];
        addDocumentationSectionPage($this->db, $sec, 'docs/guides/x.md');
        setDocumentationSectionTeams($this->db, $sec, ['Operations']);

        $response = $this->dash(['section' => 'linkages']);

        $this->assertPageRenders($response);
        // The function with docs and the coverage-gap function both link to the map.
        $this->assertStringContainsString('function-map.php?id=700', $response['body']);
        $this->assertStringContainsString('function-map.php?id=702', $response['body']);
        // The team links to its card on the teams page.
        $this->assertStringContainsString('teams.php#team-Operations', $response['body']);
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
        $this->assertStringNotContainsString('id="docsSidebar"', $response['body']);
        // The nav active-state is kept in sync out of band.
        $this->assertStringContainsString('hx-swap-oob', $response['body']);
    }
}
