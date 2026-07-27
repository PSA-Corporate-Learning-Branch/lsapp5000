<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;

class DocumentationSectionServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../includes/config.php';
        require_once __DIR__ . '/../../includes/documentation_section_service.php';
        $GLOBALS['db'] = $this->db;

        // A small team hierarchy: Coaching is a child of Leaders; Governance is
        // unrelated. Distinct ids avoid colliding with the seeded fixture teams.
        $this->db->exec(
            "INSERT OR IGNORE INTO teams (id, name, parent_team_id, is_branch, sort_order) VALUES
                ('T_LEAD', 'Leaders', NULL, 1, 1),
                ('T_COACH', 'Coaching', 'T_LEAD', 0, 2),
                ('T_GOV', 'Governance', NULL, 1, 3)"
        );
        foreach (['a', 'b', 'c'] as $i => $slug) {
            $stmt = $this->db->prepare(
                "INSERT INTO github_docs (path, name, directory, title, content, sha, size, synced_at)
                 VALUES (:p, :n, 'docs', :t, '# x', 'sha', 4, '2026-07-25 00:00:00')"
            );
            $stmt->execute([
                ':p' => "docs/$slug.md",
                ':n' => "$slug.md",
                ':t' => 'Doc ' . strtoupper($slug),
            ]);
        }
    }

    public function testCreateAndListSection(): void
    {
        $created = createDocumentationSection($this->db, 'Getting Started', 'The basics');
        $this->assertTrue($created['ok']);
        $this->assertGreaterThan(0, $created['id']);

        $sections = listDocumentationSections($this->db);
        $this->assertCount(1, $sections);
        $this->assertSame('Getting Started', $sections[0]['name']);
        $this->assertSame(0, $sections[0]['page_count']);
        $this->assertSame([], $sections[0]['teams']);
    }

    public function testCreateRejectsBlankName(): void
    {
        $created = createDocumentationSection($this->db, '   ');
        $this->assertFalse($created['ok']);
        $this->assertSame('name_required', $created['error']);
    }

    public function testUpdateSection(): void
    {
        $id = createDocumentationSection($this->db, 'Old')['id'];
        $this->assertTrue(updateDocumentationSection($this->db, $id, 'New name', 'desc')['ok']);
        $sections = listDocumentationSections($this->db);
        $this->assertSame('New name', $sections[0]['name']);
    }

    public function testSetAndGetSectionPagesPreservesOrder(): void
    {
        $id = createDocumentationSection($this->db, 'Ops')['id'];
        setDocumentationSectionPages($this->db, $id, ['docs/b.md', 'docs/a.md']);

        $pages = getDocumentationSectionPages($this->db, $id);
        $this->assertSame(['docs/b.md', 'docs/a.md'], array_column($pages, 'path'));
        $this->assertSame(['Doc B', 'Doc A'], array_column($pages, 'title'));

        // Re-setting replaces the previous set.
        setDocumentationSectionPages($this->db, $id, ['docs/c.md']);
        $this->assertSame(['docs/c.md'], array_column(getDocumentationSectionPages($this->db, $id), 'path'));
    }

    public function testAddAndRemoveSectionPageIncrementally(): void
    {
        $id = createDocumentationSection($this->db, 'Ops')['id'];
        addDocumentationSectionPage($this->db, $id, 'docs/a.md');
        addDocumentationSectionPage($this->db, $id, 'docs/b.md');
        addDocumentationSectionPage($this->db, $id, 'docs/a.md'); // dupe ignored

        $this->assertSame(['docs/a.md', 'docs/b.md'], array_column(getDocumentationSectionPages($this->db, $id), 'path'));

        removeDocumentationSectionPage($this->db, $id, 'docs/a.md');
        $this->assertSame(['docs/b.md'], array_column(getDocumentationSectionPages($this->db, $id), 'path'));
    }

    public function testSetSectionTeamsKeepsOnlyRealTeams(): void
    {
        $id = createDocumentationSection($this->db, 'Leaders stuff')['id'];
        setDocumentationSectionTeams($this->db, $id, ['T_LEAD', 'NOT_A_TEAM']);

        $this->assertSame(['T_LEAD'], getDocumentationSectionTeams($this->db, $id));
    }

    public function testDeleteSectionRemovesPagesAndTeams(): void
    {
        $id = createDocumentationSection($this->db, 'Doomed')['id'];
        setDocumentationSectionPages($this->db, $id, ['docs/a.md']);
        setDocumentationSectionTeams($this->db, $id, ['T_LEAD']);

        deleteDocumentationSection($this->db, $id);

        $this->assertSame([], listDocumentationSections($this->db));
        $this->assertSame(
            0,
            (int)$this->db->query('SELECT COUNT(*) FROM doc_section_pages')->fetchColumn()
        );
        $this->assertSame(
            0,
            (int)$this->db->query('SELECT COUNT(*) FROM doc_section_teams')->fetchColumn()
        );
    }

    public function testResolveTeamAndAncestorsRollsUp(): void
    {
        $this->assertSame(['T_COACH', 'T_LEAD'], resolveTeamAndAncestors($this->db, 'T_COACH'));
        $this->assertSame(['T_LEAD'], resolveTeamAndAncestors($this->db, 'T_LEAD'));
        $this->assertSame([], resolveTeamAndAncestors($this->db, null));
        $this->assertSame([], resolveTeamAndAncestors($this->db, ''));
    }

    public function testViewerSeesGlobalPlusOwnAndAncestorTeamSections(): void
    {
        $global = createDocumentationSection($this->db, 'Everyone')['id'];
        setDocumentationSectionPages($this->db, $global, ['docs/a.md']);

        $leaders = createDocumentationSection($this->db, 'Leaders')['id'];
        setDocumentationSectionPages($this->db, $leaders, ['docs/b.md']);
        setDocumentationSectionTeams($this->db, $leaders, ['T_LEAD']);

        // Coaching is a child of Leaders → sees both.
        $coach = array_column(getDocumentationSectionsForViewer($this->db, 'T_COACH'), 'name');
        $this->assertSame(['Everyone', 'Leaders'], $coach);

        // Governance is unrelated → global only.
        $gov = array_column(getDocumentationSectionsForViewer($this->db, 'T_GOV'), 'name');
        $this->assertSame(['Everyone'], $gov);

        // No team → global only.
        $none = array_column(getDocumentationSectionsForViewer($this->db, null), 'name');
        $this->assertSame(['Everyone'], $none);

        // seeAll (admin/preview) → everything, regardless of team.
        $all = array_column(getDocumentationSectionsForViewer($this->db, 'T_GOV', true), 'name');
        $this->assertSame(['Everyone', 'Leaders'], $all);
    }

    public function testSectionPagesExcludeArchived(): void
    {
        $id = createDocumentationSection($this->db, 'Ops')['id'];
        $this->db->exec(
            "INSERT INTO github_docs (path, name, directory, title, content, sha, size, synced_at)
             VALUES ('docs/archive/old.md', 'old.md', 'docs/archive', 'Old Doc', '# x', 'sha', 4, '2026-07-25 00:00:00')"
        );
        addDocumentationSectionPage($this->db, $id, 'docs/a.md');
        addDocumentationSectionPage($this->db, $id, 'docs/archive/old.md');

        // Archived pages are invisible in-app — never featured, even if referenced.
        $this->assertSame(['docs/a.md'], array_column(getDocumentationSectionPages($this->db, $id), 'path'));
    }

    public function testListSectionsForPageWithTeamScope(): void
    {
        $global = createDocumentationSection($this->db, 'Global')['id'];
        addDocumentationSectionPage($this->db, $global, 'docs/a.md');
        $team = createDocumentationSection($this->db, 'Team')['id'];
        addDocumentationSectionPage($this->db, $team, 'docs/a.md');
        setDocumentationSectionTeams($this->db, $team, ['T_LEAD']);

        $byName = array_column(listDocumentationSectionsForPage($this->db, 'docs/a.md'), 'team_scoped', 'name');

        $this->assertArrayHasKey('Global', $byName);
        $this->assertArrayHasKey('Team', $byName);
        $this->assertFalse($byName['Global']);
        $this->assertTrue($byName['Team']);
    }

    public function testDocPickerExcludesArchivedPages(): void
    {
        $this->db->exec(
            "INSERT INTO github_docs (path, name, directory, title, content, sha, size, synced_at)
             VALUES ('docs/archive/old.md', 'old.md', 'docs/archive', 'Old Archived', '# x', 'sha', 4, '2026-07-25 00:00:00')"
        );

        $html = docPickerField($this->db, ['name' => 'doc_path']);

        $this->assertStringContainsString('docs/a.md', $html);
        $this->assertStringNotContainsString('docs/archive/old.md', $html);
        $this->assertStringNotContainsString('Old Archived', $html);
    }

    public function testViewerExcludesEmptySections(): void
    {
        $empty = createDocumentationSection($this->db, 'Empty')['id'];
        setDocumentationSectionTeams($this->db, $empty, ['T_GOV']);

        $this->assertSame([], getDocumentationSectionsForViewer($this->db, 'T_GOV'));
    }

    public function testListTeamsForPageUnionsSectionScopesAndDedupes(): void
    {
        // a.md is in a section scoped to Leaders + Coaching, and a global section.
        $scoped = createDocumentationSection($this->db, 'Leadership')['id'];
        addDocumentationSectionPage($this->db, $scoped, 'docs/a.md');
        setDocumentationSectionTeams($this->db, $scoped, ['T_LEAD', 'T_COACH']);
        $global = createDocumentationSection($this->db, 'Everyone Stuff')['id'];
        addDocumentationSectionPage($this->db, $global, 'docs/a.md');

        $teams = array_column(listDocumentationTeamsForPage($this->db, 'docs/a.md'), 'name');

        // The team-scoped section's teams (ordered by name); the global one adds none.
        $this->assertSame(['Coaching', 'Leaders'], $teams);
    }

    public function testListTeamsForPageEmptyForGlobalOnly(): void
    {
        $global = createDocumentationSection($this->db, 'Global')['id'];
        addDocumentationSectionPage($this->db, $global, 'docs/b.md');

        $this->assertSame([], listDocumentationTeamsForPage($this->db, 'docs/b.md'));
    }
}
