<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

class DocumentationDashboardServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../includes/documentation_dashboard_service.php';

        // People (owners / bookmarkers).
        $this->db->exec("INSERT INTO people (id, idir, name) VALUES (900, 'ALICE', 'Alice A')");
        $this->db->exec("INSERT INTO people (id, idir, name) VALUES (901, 'BOB', 'Bob B')");

        // github_docs: three active pages (two folders) + one archived.
        $this->db->exec(
            "INSERT INTO github_docs (path, name, directory, title, content, sha, synced_at) VALUES " .
            "('docs/guides/courses.md', 'courses.md', 'docs/guides', 'Courses', '', 's1', '2026-07-01 09:00:00')," .
            "('docs/guides/venues.md', 'venues.md', 'docs/guides', 'Venues', '', 's2', '2026-07-20 09:00:00')," .
            "('docs/reference/schema.md', 'schema.md', 'docs/reference', 'Schema', '', 's3', '2026-07-10 09:00:00')," .
            "('docs/archive/old.md', 'old.md', 'docs/archive', 'Old', '', 's4', '2026-07-25 09:00:00')"
        );

        // Owners: Alice owns 2 active, Bob owns 1.
        $this->db->exec("INSERT INTO documentation_page_owners (doc_path, person_id, claimed_at) VALUES ('docs/guides/courses.md', 900, '2026-07-21 10:00:00')");
        $this->db->exec("INSERT INTO documentation_page_owners (doc_path, person_id, claimed_at) VALUES ('docs/guides/venues.md', 900, '2026-07-22 10:00:00')");
        $this->db->exec("INSERT INTO documentation_page_owners (doc_path, person_id, claimed_at) VALUES ('docs/reference/schema.md', 901, '2026-07-23 10:00:00')");

        // Bookmarks: courses bookmarked twice, schema once.
        $this->db->exec("INSERT INTO documentation_bookmarks (person_id, doc_path) VALUES (900, 'docs/guides/courses.md')");
        $this->db->exec("INSERT INTO documentation_bookmarks (person_id, doc_path) VALUES (901, 'docs/guides/courses.md')");
        $this->db->exec("INSERT INTO documentation_bookmarks (person_id, doc_path) VALUES (901, 'docs/reference/schema.md')");

        // One function link.
        $this->db->exec("INSERT INTO functions (id, category, name) VALUES (700, 'Ops', 'Sync coordinator')");
        $this->db->exec("INSERT INTO functions_documentation (function_id, doc_path) VALUES (700, 'docs/guides/courses.md')");
    }

    public function testDocsByFunctionListsActiveDocsPerFunction(): void
    {
        $result = documentationDashboardDocsByFunction($this->db);

        $this->assertCount(1, $result);
        $this->assertSame('Sync coordinator', $result[0]['name']);
        $this->assertSame('Ops', $result[0]['category']);
        $this->assertSame(['docs/guides/courses.md'], array_column($result[0]['docs'], 'path'));
    }

    public function testDocsByFunctionExcludesArchivedOnlyAndDoclessFunctions(): void
    {
        // 701 links only an archived doc; 702 has no docs. Neither should appear.
        $this->db->exec("INSERT INTO functions (id, category, name) VALUES (701, 'Ops', 'Archivist')");
        $this->db->exec("INSERT INTO functions_documentation (function_id, doc_path) VALUES (701, 'docs/archive/old.md')");
        $this->db->exec("INSERT INTO functions (id, category, name) VALUES (702, 'Gov', 'Privacy')");

        $names = array_column(documentationDashboardDocsByFunction($this->db), 'name');

        $this->assertContains('Sync coordinator', $names);
        $this->assertNotContains('Archivist', $names);
        $this->assertNotContains('Privacy', $names);
    }

    public function testFunctionsWithoutDocsIsACoverageGap(): void
    {
        $this->db->exec("INSERT INTO functions (id, category, name) VALUES (701, 'Ops', 'Archivist')");
        $this->db->exec("INSERT INTO functions_documentation (function_id, doc_path) VALUES (701, 'docs/archive/old.md')");
        $this->db->exec("INSERT INTO functions (id, category, name) VALUES (702, 'Gov', 'Privacy')");

        $names = array_column(documentationDashboardFunctionsWithoutDocs($this->db), 'name');

        // 700 has an active doc → not a gap; 701 (archived-only) and 702 (none) are.
        $this->assertNotContains('Sync coordinator', $names);
        $this->assertContains('Archivist', $names);
        $this->assertContains('Privacy', $names);
    }

    public function testFunctionsWithoutDocsIncludesFunctionId(): void
    {
        // The id lets the dashboard link each coverage-gap function to the function map.
        $this->db->exec("INSERT INTO functions (id, category, name) VALUES (702, 'Gov', 'Privacy')");

        $privacy = null;
        foreach (documentationDashboardFunctionsWithoutDocs($this->db) as $row) {
            if ($row['name'] === 'Privacy') {
                $privacy = $row;
                break;
            }
        }
        $this->assertNotNull($privacy);
        $this->assertSame(702, $privacy['id']);
    }

    public function testDocsByTeamCountsSectionsAndActiveDocs(): void
    {
        $this->db->exec("INSERT OR IGNORE INTO teams (id, name, is_branch, sort_order) VALUES ('T_OPS', 'Ops Team', 1, 1)");
        $this->db->exec("INSERT INTO doc_sections (id, name, sort_order) VALUES (500, 'Runbooks', 1)");
        $this->db->exec("INSERT INTO doc_section_teams (section_id, team_id) VALUES (500, 'T_OPS')");
        $this->db->exec(
            "INSERT INTO doc_section_pages (section_id, doc_path, sort_order) VALUES
                (500, 'docs/guides/courses.md', 0),
                (500, 'docs/reference/schema.md', 1),
                (500, 'docs/archive/old.md', 2)"
        );

        $result = documentationDashboardDocsByTeam($this->db);

        $this->assertCount(1, $result);
        $this->assertSame('T_OPS', $result[0]['team_id']);
        $this->assertSame(1, $result[0]['section_count']);
        $this->assertSame(2, $result[0]['doc_count']); // archived page excluded
    }

    public function testStats(): void
    {
        $stats = documentationDashboardStats($this->db);
        $this->assertSame(3, $stats['total'], 'active pages only');
        $this->assertSame(2, $stats['folders']);
        $this->assertSame(3, $stats['owned']);
        $this->assertSame(0, $stats['unowned']);
        $this->assertSame(3, $stats['bookmarks']);
        $this->assertSame(1, $stats['function_linked']);
        $this->assertSame(1, $stats['archived']);
    }

    public function testStatsCountsUnowned(): void
    {
        $this->db->exec("INSERT INTO github_docs (path, name, directory, title, content, sha) VALUES ('docs/guides/orphan.md', 'orphan.md', 'docs/guides', 'Orphan', '', 's9')");
        $stats = documentationDashboardStats($this->db);
        $this->assertSame(4, $stats['total']);
        $this->assertSame(1, $stats['unowned']);
    }

    public function testRecentlyUpdatedNewestFirstExcludesArchive(): void
    {
        $recent = documentationDashboardRecentlyUpdated($this->db, 10);
        $titles = array_column($recent, 'title');
        // Venues (Jul 20) > Schema (Jul 10) > Courses (Jul 01); archive excluded.
        $this->assertSame(['Venues', 'Schema', 'Courses'], $titles);
    }

    public function testStalestOldestFirst(): void
    {
        $stale = documentationDashboardStalest($this->db, 10);
        $this->assertSame('Courses', $stale[0]['title']);
    }

    public function testRecentClaimsNewestFirst(): void
    {
        $claims = documentationDashboardRecentClaims($this->db, 10);
        $this->assertSame('docs/reference/schema.md', $claims[0]['doc_path']);
        $this->assertSame('Bob B', $claims[0]['owner_name']);
    }

    public function testOwnersLeaderboard(): void
    {
        $board = documentationDashboardOwnersLeaderboard($this->db, 10);
        $this->assertSame('Alice A', $board[0]['name']);
        $this->assertSame(2, $board[0]['count']);
        $this->assertSame('Bob B', $board[1]['name']);
        $this->assertSame(1, $board[1]['count']);
    }

    public function testUnownedPagesExcludesOwnedAndArchive(): void
    {
        $this->db->exec("INSERT INTO github_docs (path, name, directory, title, content, sha) VALUES ('docs/guides/orphan.md', 'orphan.md', 'docs/guides', 'Orphan', '', 's9')");
        $unowned = documentationDashboardUnownedPages($this->db, 50);
        $this->assertSame(['docs/guides/orphan.md'], array_column($unowned, 'path'));
    }

    public function testMostBookmarked(): void
    {
        $top = documentationDashboardMostBookmarked($this->db, 10);
        $this->assertSame('docs/guides/courses.md', $top[0]['doc_path']);
        $this->assertSame(2, $top[0]['count']);
    }

    public function testByFolderExcludesArchive(): void
    {
        $folders = documentationDashboardByFolder($this->db);
        $byDir = [];
        foreach ($folders as $f) {
            $byDir[$f['directory']] = $f['count'];
        }
        $this->assertSame(['docs/guides' => 2, 'docs/reference' => 1], $byDir);
    }

    // --- Progressive-disclosure section registry + loaders (#357) ---

    public function testSectionsRegistryHasTheFourSections(): void
    {
        $sections = documentationDashboardSections();

        $this->assertSame(['overview', 'ownership', 'activity', 'linkages'], array_keys($sections));
        foreach ($sections as $section) {
            $this->assertArrayHasKey('label', $section);
            $this->assertArrayHasKey('icon', $section);
            $this->assertArrayHasKey('description', $section);
        }
    }

    public function testLoadSectionOverviewReturnsFoldersOnly(): void
    {
        $data = documentationDashboardLoadSection($this->db, 'overview');

        $this->assertArrayHasKey('byFolder', $data);
        // Overview does not carry the heavier per-section datasets.
        $this->assertArrayNotHasKey('owners', $data);
        $this->assertArrayNotHasKey('docsByFunction', $data);
    }

    public function testLoadSectionOwnershipReturnsOwnerDatasetsOnly(): void
    {
        $data = documentationDashboardLoadSection($this->db, 'ownership');

        $this->assertArrayHasKey('owners', $data);
        $this->assertArrayHasKey('claims', $data);
        $this->assertArrayHasKey('unowned', $data);
        // It must NOT pull the activity or linkage datasets.
        $this->assertArrayNotHasKey('recentlyUpdated', $data);
        $this->assertArrayNotHasKey('docsByFunction', $data);
    }

    public function testLoadSectionActivityReturnsActivityDatasetsOnly(): void
    {
        $data = documentationDashboardLoadSection($this->db, 'activity');

        $this->assertArrayHasKey('recentlyUpdated', $data);
        $this->assertArrayHasKey('stalest', $data);
        $this->assertArrayHasKey('mostBookmarked', $data);
        $this->assertArrayNotHasKey('owners', $data);
    }

    public function testLoadSectionLinkagesReturnsLinkageDatasetsOnly(): void
    {
        $data = documentationDashboardLoadSection($this->db, 'linkages');

        $this->assertArrayHasKey('docsByFunction', $data);
        $this->assertArrayHasKey('functionsWithoutDocs', $data);
        $this->assertArrayHasKey('docsByTeam', $data);
        $this->assertArrayNotHasKey('owners', $data);
    }

    public function testLoadSectionUnknownReturnsEmpty(): void
    {
        $this->assertSame([], documentationDashboardLoadSection($this->db, 'bogus'));
    }

    public function testUnfiledPagesExcludesLabelledArchivedAndReadme(): void
    {
        // From setUp: courses.md is function-linked (700). Section venues.md, and add
        // a README — both must be excluded, leaving only the unlabelled schema.md.
        require_once __DIR__ . '/../../includes/documentation_section_service.php';
        $sec = createDocumentationSection($this->db, 'Handbook')['id'];
        addDocumentationSectionPage($this->db, $sec, 'docs/guides/venues.md');
        $this->db->exec("INSERT INTO github_docs (path, name, directory, title, content, sha) VALUES ('docs/README.md','README.md','docs','Readme','','sr')");

        $unfiled = array_column(documentationUnfiledPages($this->db), 'path');

        // courses=function-linked, venues=sectioned, old.md=archived, README=excluded.
        $this->assertSame(['docs/reference/schema.md'], $unfiled);
    }

    public function testDocsWithLinkagesFlattensSectionsTeamsAndFunctions(): void
    {
        // Give courses.md a team-scoped section (team from the seeded 'Operations')
        // on top of its function link (700 from setUp). schema.md stays unlabelled.
        require_once __DIR__ . '/../../includes/documentation_section_service.php';
        $sec = createDocumentationSection($this->db, 'Handbook')['id'];
        addDocumentationSectionPage($this->db, $sec, 'docs/guides/courses.md');
        setDocumentationSectionTeams($this->db, $sec, ['Operations']);

        $byPath = [];
        foreach (documentationDocsWithLinkages($this->db) as $r) {
            $byPath[$r['path']] = $r;
        }

        // Archived + README excluded; the three active pages are present.
        $this->assertArrayHasKey('docs/guides/courses.md', $byPath);
        $this->assertArrayNotHasKey('docs/archive/old.md', $byPath);

        // courses.md carries its section, its section's team, and its function.
        $this->assertSame(['Handbook'], $byPath['docs/guides/courses.md']['sections']);
        $this->assertSame(['Operations & Technology'], $byPath['docs/guides/courses.md']['teams']);
        $this->assertSame(['Sync coordinator'], $byPath['docs/guides/courses.md']['functions']);

        // An unlabelled page returns empty linkage lists (its cells render as —).
        $this->assertSame([], $byPath['docs/reference/schema.md']['sections']);
        $this->assertSame([], $byPath['docs/reference/schema.md']['teams']);
        $this->assertSame([], $byPath['docs/reference/schema.md']['functions']);
    }
}
