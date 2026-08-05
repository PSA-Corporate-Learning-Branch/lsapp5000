<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

class DocumentationSectionsTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->db->exec(
            "INSERT INTO github_docs (path, name, directory, title, content, sha, size, synced_at)
             VALUES ('docs/guides/x.md', 'x.md', 'docs/guides', 'Guide X', '# x', 'sha', 4, '2026-07-25 00:00:00')"
        );
    }

    public function testNonAdminIsForbidden(): void
    {
        $response = $this->requestPage(
            'documentation/sections.php',
            [],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST001']
        );

        $this->assertSame(403, $response['status']);
    }

    public function testAdminSeesSectionsAdmin(): void
    {
        $response = $this->requestPage(
            'documentation/sections.php',
            [],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002']
        );

        $this->assertPageRenders($response);
        $this->assertStringContainsString('Documentation sections', $response['body']);
        $this->assertStringContainsString('New section', $response['body']);
        // The sections admin carries the standard docs sidebar (#356).
        $this->assertStringContainsString('id="docsSidebar"', $response['body']);
        $this->assertStringContainsString('/documentation/dashboard.php', $response['body']);
    }

    public function testLandingFeaturesGlobalSectionButNotOtherTeams(): void
    {
        require_once __DIR__ . '/../../includes/documentation_section_service.php';

        $global = createDocumentationSection($this->db, 'Getting Started')['id'];
        addDocumentationSectionPage($this->db, $global, 'docs/guides/x.md');

        $this->db->exec(
            "INSERT INTO github_docs (path, name, directory, title, content, sha, size, synced_at)
             VALUES ('docs/guides/ops.md', 'ops.md', 'docs/guides', 'Ops Runbook', '# x', 'sha', 4, '2026-07-25 00:00:00')"
        );
        $ops = createDocumentationSection($this->db, 'Operations Only')['id'];
        addDocumentationSectionPage($this->db, $ops, 'docs/guides/ops.md');
        setDocumentationSectionTeams($this->db, $ops, ['Operations']);

        $response = $this->requestPage(
            'documentation/index.php',
            [],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002']
        );

        $this->assertPageRenders($response);
        // Global section is featured for everyone.
        $this->assertStringContainsString('Getting Started', $response['body']);
        $this->assertStringContainsString('Guide X', $response['body']);
        // TEST002 is not on the Operations team, so that section is not *featured* —
        // it must not render as a collapsible section card. It may still surface as a
        // plain label in the browse-everything "Browse by type" table (nothing is
        // hidden elsewhere, #372), so match the featured-summary form specifically.
        $this->assertDoesNotMatchRegularExpression('/<summary[^>]*>\s*Operations Only/', $response['body']);
    }

    public function testLandingExpandsCuratedSectionsAndCollapsesTypeBrowse(): void
    {
        require_once __DIR__ . '/../../includes/documentation_section_service.php';
        // A curated (global) section; its page also lives in the docs/guides folder.
        $id = createDocumentationSection($this->db, 'Getting Started')['id'];
        addDocumentationSectionPage($this->db, $id, 'docs/guides/x.md');

        $response = $this->requestPage('documentation/index.php', [], [], ['REMOTE_USER' => 'IDIR\\TEST002']);

        $this->assertPageRenders($response);
        // Curated sections are expanded (details open).
        $this->assertStringContainsString('<details class="border rounded mb-2 bg-body-tertiary" open>', $response['body']);
        // The raw-folder "Browse the docs" outline is retired (#367 Phase 2), replaced
        // by a collapsed "Browse by type" facet using the type label (Guide, not guides).
        $this->assertStringNotContainsString('Browse the docs', $response['body']);
        $this->assertStringContainsString('Browse by type', $response['body']);
        $this->assertStringContainsString('<details class="border rounded mb-2 bg-body-tertiary">', $response['body']);
    }

    public function testLandingShowsUnfiledBucketAndTypeLabel(): void
    {
        // A reference-type doc (its label "Reference" is distinct from any title) with
        // no function/section — so it lands in Unfiled and under the Reference type.
        $this->db->exec(
            "INSERT INTO github_docs (path, name, directory, title, content, sha, synced_at)
             VALUES ('docs/reference/api.md', 'api.md', 'docs/reference', 'API Notes', '', 'sref', '2026-07-25 00:00:00')"
        );

        $response = $this->requestPage('documentation/index.php', [], [], ['REMOTE_USER' => 'IDIR\\TEST002']);

        $this->assertPageRenders($response);
        // Unfiled bucket lists the unlabelled pages (setUp's Guide X + this API doc),
        // now grouped by type rather than one flat list (#372).
        $this->assertStringContainsString('Unfiled', $response['body']);
        $this->assertStringContainsString('grouped by type', $response['body']);
        $this->assertStringContainsString('API Notes', $response['body']);
        // Browse-by-type groups by the registry label (Reference), not the folder slug.
        $this->assertStringContainsString('Browse by type', $response['body']);
        $this->assertStringContainsString('Reference', $response['body']);
    }

    public function testBrowseByTypeRendersSortableTableWithLinkages(): void
    {
        require_once __DIR__ . '/../../includes/documentation_section_service.php';
        require_once __DIR__ . '/../../includes/function_docs_service.php';

        // Guide X gains a team-scoped section and a linked function so the
        // Browse-by-type table can populate all three columns (#372).
        $sec = createDocumentationSection($this->db, 'Runbooks')['id'];
        addDocumentationSectionPage($this->db, $sec, 'docs/guides/x.md');
        setDocumentationSectionTeams($this->db, $sec, ['Operations']);
        $this->db->exec("INSERT INTO functions (id, category, name) VALUES (760, 'Ops', 'Incident Response')");
        addFunctionDocumentation($this->db, 760, 'docs/guides/x.md');

        $response = $this->requestPage('documentation/index.php', [], [], ['REMOTE_USER' => 'IDIR\\TEST002']);

        $this->assertPageRenders($response);
        // The Browse-by-type body is a sortable table with the three columns (#372).
        $this->assertStringContainsString('Browse by type', $response['body']);
        $this->assertStringContainsString('data-sortable', $response['body']);
        $this->assertStringContainsString('data-sort-key="name"', $response['body']);
        $this->assertStringContainsString('data-sort-key="context"', $response['body']);
        $this->assertStringContainsString('data-sort-key="function"', $response['body']);
        // Guide X's row carries its section, its section's team, and its function.
        $this->assertStringContainsString('Runbooks', $response['body']);
        $this->assertStringContainsString('Operations &amp; Technology', $response['body']);
        $this->assertStringContainsString('Incident Response', $response['body']);
    }

    public function testSearchResultsRenderAsCards(): void
    {
        // A search hit renders as its own card, not a run-together list-group item (#372).
        $this->db->exec(
            "INSERT INTO github_docs (path, name, directory, title, content, sha, size, synced_at)
             VALUES ('docs/guides/searchme.md', 'searchme.md', 'docs/guides', 'Findable Guide', 'a unique needle phrase', 'shs', 20, '2026-07-25 00:00:00')"
        );

        $response = $this->requestPage('documentation/index.php', ['q' => 'needle'], [], ['REMOTE_USER' => 'IDIR\\TEST002']);

        $this->assertPageRenders($response);
        $this->assertStringContainsString('Findable Guide', $response['body']);
        $this->assertStringContainsString('card doc-search-result', $response['body']);
    }

    public function testBookmarksWidgetShowsActiveButNotArchived(): void
    {
        require_once __DIR__ . '/../../includes/documentation_bookmark_service.php';
        $this->db->exec(
            "INSERT INTO github_docs (path, name, directory, title, content, sha, size, synced_at)
             VALUES ('docs/archive/old.md', 'old.md', 'docs/archive', 'Archived Bookmark', '# x', 'sha', 4, '2026-07-25 00:00:00')"
        );
        addDocumentationBookmark($this->db, 'TEST002', 'docs/guides/x.md');
        addDocumentationBookmark($this->db, 'TEST002', 'docs/archive/old.md');

        $response = $this->requestPage('documentation/index.php', [], [], ['REMOTE_USER' => 'IDIR\\TEST002']);

        $this->assertPageRenders($response);
        $this->assertStringContainsString('Your bookmarks', $response['body']);
        // Archived bookmarks are excluded from the widget, per the invariant.
        $this->assertStringNotContainsString('Archived Bookmark', $response['body']);
    }

    public function testReadmeNotRenderedOnLanding(): void
    {
        $this->db->exec(
            "INSERT INTO github_docs (path, name, directory, title, content, sha, size, synced_at)
             VALUES ('docs/README.md', 'README.md', 'docs', 'Docs Home', 'WELCOME_BLURB_XYZ', 'sha', 20, '2026-07-25 00:00:00')"
        );

        $response = $this->requestPage('documentation/index.php', [], [], ['REMOTE_USER' => 'IDIR\\TEST002']);

        $this->assertPageRenders($response);
        // The generated landing replaced the README dump — its body isn't shown.
        $this->assertStringNotContainsString('WELCOME_BLURB_XYZ', $response['body']);
    }

    public function testBookmarksWidgetHiddenWithoutBookmarks(): void
    {
        $response = $this->requestPage('documentation/index.php', [], [], ['REMOTE_USER' => 'IDIR\\TEST002']);

        $this->assertPageRenders($response);
        $this->assertStringNotContainsString('Your bookmarks', $response['body']);
    }

    public function testLandingShowsViewerFunctionsColumn(): void
    {
        require_once __DIR__ . '/../../includes/function_docs_service.php';
        // A function assigned to the viewer (TEST001), with a linked active doc (#363).
        $this->db->exec("INSERT INTO github_docs (path, name, directory, title, content, sha, synced_at) VALUES ('docs/guides/fx.md','fx.md','docs/guides','Function Doc','','sfx','2026-07-01 09:00:00')");
        $this->db->exec("INSERT INTO functions (id, category, name) VALUES (750, 'Ops', 'Release Coordinator')");
        $this->db->exec("INSERT INTO functions_people (function_id, person_id) SELECT 750, id FROM people WHERE idir = 'TEST001'");
        addFunctionDocumentation($this->db, 750, 'docs/guides/fx.md');

        $response = $this->requestPage('documentation/index.php', [], [], ['REMOTE_USER' => 'IDIR\\TEST001']);

        $this->assertPageRenders($response);
        // The viewer's functions column appears, listing the function and its doc.
        $this->assertStringContainsString('Your functions', $response['body']);
        $this->assertStringContainsString('Release Coordinator', $response['body']);
        $this->assertStringContainsString('Function Doc', $response['body']);
        // The function name links to the function map.
        $this->assertStringContainsString('function-map.php?id=750', $response['body']);
    }

    public function testArchivedDocExcludedFromSearch(): void
    {
        $this->db->exec(
            "INSERT INTO github_docs (path, name, directory, title, content, sha, size, synced_at) VALUES
                ('docs/guides/plan.md', 'plan.md', 'docs/guides', 'Active Plan', 'Active Plan content', 'sha', 20, '2026-07-25 00:00:00'),
                ('docs/archive/secret.md', 'secret.md', 'docs/archive', 'Secret Plan', 'Secret Plan content', 'sha', 20, '2026-07-25 00:00:00')"
        );

        $response = $this->requestPage('documentation/index.php', ['q' => 'Plan'], [], ['REMOTE_USER' => 'IDIR\\TEST002']);

        $this->assertPageRenders($response);
        $this->assertStringContainsString('Active Plan', $response['body']);
        $this->assertStringNotContainsString('Secret Plan', $response['body']);
    }

    public function testArchivedDocExcludedFromFolderOutline(): void
    {
        $this->db->exec(
            "INSERT INTO github_docs (path, name, directory, title, content, sha, size, synced_at)
             VALUES ('docs/archive/old.md', 'old.md', 'docs/archive', 'Archived Runbook', '# x', 'sha', 4, '2026-07-25 00:00:00')"
        );

        $response = $this->requestPage('documentation/index.php', [], [], ['REMOTE_USER' => 'IDIR\\TEST002']);

        $this->assertPageRenders($response);
        // The archive folder and its pages never appear in the landing outline.
        $this->assertStringNotContainsString('Archived Runbook', $response['body']);
        $this->assertStringNotContainsString('?dir=docs/archive', $response['body']);
    }

    public function testBrowsingIntoArchiveRedirects(): void
    {
        $response = $this->requestPage(
            'documentation/index.php',
            ['dir' => 'docs/archive'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002']
        );

        $this->assertContains($response['status'], [302, 303]);
    }

    public function testLandingShowsByFunctionGroup(): void
    {
        require_once __DIR__ . '/../../includes/function_docs_service.php';
        $this->db->exec("INSERT INTO functions (id, category, name) VALUES (610, 'Ops', 'Scheduling')");
        addFunctionDocumentation($this->db, 610, 'docs/guides/x.md');

        $response = $this->requestPage('documentation/index.php', [], [], ['REMOTE_USER' => 'IDIR\\TEST002']);

        $this->assertPageRenders($response);
        $this->assertStringContainsString('By function', $response['body']);
        $this->assertStringContainsString('Scheduling', $response['body']);
    }

    public function testDocPageShowsFunctionAndSectionBadges(): void
    {
        require_once __DIR__ . '/../../includes/documentation_section_service.php';
        require_once __DIR__ . '/../../includes/function_docs_service.php';

        $this->db->exec("INSERT INTO functions (id, category, name) VALUES (600, 'Ops', 'Coordinating')");
        addFunctionDocumentation($this->db, 600, 'docs/guides/x.md');
        $sec = createDocumentationSection($this->db, 'Handbook')['id'];
        addDocumentationSectionPage($this->db, $sec, 'docs/guides/x.md');

        $response = $this->requestPage(
            'documentation/github-doc.php',
            ['path' => 'docs/guides/x.md'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002']
        );

        $this->assertPageRenders($response);
        // Functions & sections are surfaced prominently in the header (#370) — the
        // old "Functions:" / "Sections:" labels are gone; the names carry it, and the
        // function name links to the function map.
        $this->assertStringContainsString('Coordinating', $response['body']);
        $this->assertStringContainsString('function-map.php?id=600', $response['body']);
        $this->assertStringContainsString('Handbook', $response['body']);
        $this->assertStringNotContainsString('Functions:', $response['body']);
        // The page's type is shown too (#370) — x.md lives in docs/guides → "Guide".
        $this->assertStringContainsString('>Type</span>', $response['body']);
    }

    public function testDocPageShowsTypeWhenUnfiled(): void
    {
        // A page with no function/section still shows its Type (from its path).
        $this->db->exec(
            "INSERT INTO github_docs (path, name, directory, title, content, sha, synced_at)
             VALUES ('docs/reference/api.md', 'api.md', 'docs/reference', 'API Notes', '', 'sref', '2026-07-25 00:00:00')"
        );

        $response = $this->requestPage(
            'documentation/github-doc.php',
            ['path' => 'docs/reference/api.md'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002']
        );

        $this->assertPageRenders($response);
        $this->assertStringContainsString('>Type</span>', $response['body']);
        $this->assertStringContainsString('Reference', $response['body']);
        // No function/section → the Unfiled hint sits below the Type.
        $this->assertStringContainsString('Unfiled — not yet linked', $response['body']);
    }

    public function testDocViewerHeaderMovesContextToSidebar(): void
    {
        $response = $this->requestPage(
            'documentation/github-doc.php',
            ['path' => 'docs/guides/x.md'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002']
        );

        $this->assertPageRenders($response);
        // Sync + the Actions menu live in the sidebar now (#370)...
        $this->assertStringContainsString('Actions', $response['body']);
        // ...with the year abbreviated (setUp seeds x.md synced 2026-07-25)...
        $this->assertStringContainsString("'26", $response['body']);
        // ...the folder-revealing breadcrumb is gone...
        $this->assertStringNotContainsString('aria-label="breadcrumb"', $response['body']);
        // ...and Bookmark stays in the main content.
        $this->assertStringContainsString('doc-bookmark-form', $response['body']);
    }

    public function testDocPageHeaderShowsTeamFromSectionScope(): void
    {
        require_once __DIR__ . '/../../includes/documentation_section_service.php';
        // A section scoped to the Operations team; the page joins it.
        $sec = createDocumentationSection($this->db, 'Ops Handbook')['id'];
        addDocumentationSectionPage($this->db, $sec, 'docs/guides/x.md');
        setDocumentationSectionTeams($this->db, $sec, ['Operations']);

        $response = $this->requestPage(
            'documentation/github-doc.php',
            ['path' => 'docs/guides/x.md'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002']
        );

        $this->assertPageRenders($response);
        // The header's Team line resolves the section's team scope and links to it (#370).
        $this->assertStringContainsString('teams.php#team-Operations', $response['body']);
    }

    public function testAdminAddsAndRemovesFunctionFromPage(): void
    {
        $this->db->exec("INSERT INTO functions (id, category, name) VALUES (620, 'Ops', 'Onboarding')");
        $post = fn (array $extra): array => array_merge(['csrf_token' => 'valid-csrf'], $extra);

        $this->requestPage(
            'documentation/github-doc.php',
            ['path' => 'docs/guides/x.md'],
            $post(['action' => 'add_function', 'function_id' => '620']),
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'valid-csrf'],
            [],
            'POST'
        );
        $this->assertNotFalse(
            $this->db->query("SELECT 1 FROM functions_documentation WHERE function_id = 620 AND doc_path = 'docs/guides/x.md'")->fetchColumn()
        );

        $this->requestPage(
            'documentation/github-doc.php',
            ['path' => 'docs/guides/x.md'],
            $post(['action' => 'remove_function', 'function_id' => '620']),
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'valid-csrf'],
            [],
            'POST'
        );
        $this->assertSame(
            0,
            (int)$this->db->query("SELECT COUNT(*) FROM functions_documentation WHERE function_id = 620")->fetchColumn()
        );
    }

    public function testAdminAddsToSectionFromPage(): void
    {
        require_once __DIR__ . '/../../includes/documentation_section_service.php';
        $sec = createDocumentationSection($this->db, 'Handbook')['id'];

        $this->requestPage(
            'documentation/github-doc.php',
            ['path' => 'docs/guides/x.md'],
            ['csrf_token' => 'valid-csrf', 'action' => 'add_section', 'section_id' => (string)$sec],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'valid-csrf'],
            [],
            'POST'
        );

        $this->assertSame(
            ['docs/guides/x.md'],
            array_column(getDocumentationSectionPages($this->db, $sec), 'path')
        );
    }

    public function testNonAdminCannotAssignFromPage(): void
    {
        $this->db->exec("INSERT INTO functions (id, category, name) VALUES (621, 'Ops', 'Nope')");

        $this->requestPage(
            'documentation/github-doc.php',
            ['path' => 'docs/guides/x.md'],
            ['csrf_token' => 'valid-csrf', 'action' => 'add_function', 'function_id' => '621'],
            ['REMOTE_USER' => 'IDIR\\TEST001'],
            ['csrf_token' => 'valid-csrf'],
            [],
            'POST'
        );

        $this->assertSame(
            0,
            (int)$this->db->query("SELECT COUNT(*) FROM functions_documentation WHERE function_id = 621")->fetchColumn()
        );
    }

    public function testLinksSectionShownInlineForAdmin(): void
    {
        $this->db->exec("INSERT INTO functions (id, category, name) VALUES (622, 'Ops', 'Something')");

        $response = $this->requestPage(
            'documentation/github-doc.php',
            ['path' => 'docs/guides/x.md'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002']
        );

        $this->assertPageRenders($response);
        // Links management is now inline in the sidebar, not a popover (#370).
        $this->assertStringNotContainsString('docLinksPopover', $response['body']);
        $this->assertStringContainsString('Add a function', $response['body']);
    }

    public function testAdminCreatesSection(): void
    {
        $this->requestPage(
            'documentation/sections.php',
            [],
            [
                'csrf_token' => 'valid-csrf',
                'action' => 'create_section',
                'name' => 'Onboarding',
                'description' => 'Start here',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'valid-csrf'],
            [],
            'POST'
        );

        $row = $this->db->query("SELECT name, description FROM doc_sections WHERE name = 'Onboarding'")->fetch();
        $this->assertNotFalse($row, 'The section should have been created.');
        $this->assertSame('Start here', $row['description']);
    }

    public function testSidebarRendersOnLanding(): void
    {
        $response = $this->requestPage('documentation/index.php', [], [], ['REMOTE_USER' => 'IDIR\\TEST002']);

        $this->assertPageRenders($response);
        // The standard app-sidebar is present with search and the hub menu (#356).
        $this->assertStringContainsString('id="docsSidebar"', $response['body']);
        $this->assertStringContainsString('name="q"', $response['body']);
        $this->assertStringContainsString('/documentation/dashboard.php', $response['body']);
        // Admins get the Sections management link.
        $this->assertStringContainsString('/documentation/sections.php', $response['body']);
    }

    public function testSidebarRendersOnDocPage(): void
    {
        $response = $this->requestPage(
            'documentation/github-doc.php',
            ['path' => 'docs/guides/x.md'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002']
        );

        $this->assertPageRenders($response);
        // Doc pages carry the same sidebar as the rest of the app (#356).
        $this->assertStringContainsString('id="docsSidebar"', $response['body']);
        $this->assertStringContainsString('/documentation/dashboard.php', $response['body']);
    }

    public function testSidebarMenuGatedForNonAdmin(): void
    {
        $response = $this->requestPage('documentation/index.php', [], [], ['REMOTE_USER' => 'IDIR\\TEST001']);

        $this->assertPageRenders($response);
        // Everyone gets the sidebar with search + Dashboard...
        $this->assertStringContainsString('id="docsSidebar"', $response['body']);
        $this->assertStringContainsString('/documentation/dashboard.php', $response['body']);
        // ...but the admin-only Sections management link is withheld.
        $this->assertStringNotContainsString('/documentation/sections.php', $response['body']);
    }

    public function testHomeNavHighlightsOnlyWhenNotSearching(): void
    {
        // Landing (no query) → Documentation home is the active menu item.
        $landing = $this->requestPage('documentation/index.php', [], [], ['REMOTE_USER' => 'IDIR\\TEST002']);
        $this->assertPageRenders($landing);
        $this->assertStringContainsString('/documentation/" class="list-group-item list-group-item-action active"', $landing['body']);

        // Searching is its own state (#370) → no menu item stays active.
        $search = $this->requestPage('documentation/index.php', ['q' => 'guide'], [], ['REMOTE_USER' => 'IDIR\\TEST002']);
        $this->assertPageRenders($search);
        $this->assertStringNotContainsString('list-group-item-action active', $search['body']);
    }

    public function testLongTeamSectionCollapsedByDefault(): void
    {
        require_once __DIR__ . '/../../includes/documentation_section_service.php';
        // 4 docs for a big section (>3) and 2 for a small one (<=3).
        foreach (range(1, 4) as $i) {
            $this->db->exec("INSERT INTO github_docs (path, name, directory, title, content, sha, synced_at) VALUES ('docs/guides/big$i.md', 'big$i.md', 'docs/guides', 'Big Doc $i', '', 'sb$i', '2026-07-25 00:00:00')");
        }
        foreach (range(1, 2) as $i) {
            $this->db->exec("INSERT INTO github_docs (path, name, directory, title, content, sha, synced_at) VALUES ('docs/guides/small$i.md', 'small$i.md', 'docs/guides', 'Small Doc $i', '', 'ss$i', '2026-07-25 00:00:00')");
        }
        $big = createDocumentationSection($this->db, 'Big Ops')['id'];
        foreach (range(1, 4) as $i) {
            addDocumentationSectionPage($this->db, $big, "docs/guides/big$i.md");
        }
        setDocumentationSectionTeams($this->db, $big, ['Operations']);
        $small = createDocumentationSection($this->db, 'Small Ops')['id'];
        foreach (range(1, 2) as $i) {
            addDocumentationSectionPage($this->db, $small, "docs/guides/small$i.md");
        }
        setDocumentationSectionTeams($this->db, $small, ['Operations']);

        // TEST003's Role is Operations, so both sections appear under "For …".
        $response = $this->requestPage('documentation/index.php', [], [], ['REMOTE_USER' => 'IDIR\\TEST003']);
        $this->assertPageRenders($response);

        // >3 pages → collapsed (no `open`); <=3 → open (#370).
        $this->assertMatchesRegularExpression(
            '/<details class="border rounded mb-2 bg-body-tertiary">\s*<summary[^>]*>\s*Big Ops/',
            $response['body']
        );
        $this->assertMatchesRegularExpression(
            '/<details class="border rounded mb-2 bg-body-tertiary" open>\s*<summary[^>]*>\s*Small Ops/',
            $response['body']
        );
    }
}
