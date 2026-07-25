<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

class DocumentationBookmarkServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Required in setUp, not at file scope, to avoid the db_connection
        // clobber landmine. The service pulls only config.php.
        require_once __DIR__ . '/../../includes/documentation_bookmark_service.php';

        $this->db->exec("INSERT INTO people (id, idir, name) VALUES (900, 'BMARK01', 'Book Marker')");
        $this->db->exec("INSERT INTO people (id, idir, name) VALUES (901, 'BMARK02', 'Other Person')");
        $this->db->exec(
            "INSERT INTO github_docs (path, name, directory, title, content, sha) VALUES " .
            "('docs/guides/courses.md', 'courses.md', 'docs/guides', 'Courses', '', 'sha1')," .
            "('docs/guides/people-and-teams.md', 'people-and-teams.md', 'docs/guides', 'People and Teams', '', 'sha2')"
        );
    }

    public function testAddThenIsBookmarked(): void
    {
        $this->assertFalse(isDocumentationBookmarked($this->db, 'BMARK01', 'docs/guides/courses.md'));
        $result = addDocumentationBookmark($this->db, 'BMARK01', 'docs/guides/courses.md');
        $this->assertTrue($result['ok']);
        $this->assertTrue(isDocumentationBookmarked($this->db, 'BMARK01', 'docs/guides/courses.md'));
    }

    public function testAddIsIdempotent(): void
    {
        addDocumentationBookmark($this->db, 'BMARK01', 'docs/guides/courses.md');
        addDocumentationBookmark($this->db, 'BMARK01', 'docs/guides/courses.md');
        $count = (int)$this->db->query(
            "SELECT COUNT(*) FROM documentation_bookmarks WHERE person_id = 900"
        )->fetchColumn();
        $this->assertSame(1, $count);
    }

    public function testRemove(): void
    {
        addDocumentationBookmark($this->db, 'BMARK01', 'docs/guides/courses.md');
        $result = removeDocumentationBookmark($this->db, 'BMARK01', 'docs/guides/courses.md');
        $this->assertTrue($result['ok']);
        $this->assertFalse(isDocumentationBookmarked($this->db, 'BMARK01', 'docs/guides/courses.md'));
    }

    public function testToggleFlipsState(): void
    {
        $first = toggleDocumentationBookmark($this->db, 'BMARK01', 'docs/guides/courses.md');
        $this->assertTrue($first['ok']);
        $this->assertTrue($first['bookmarked']);
        $second = toggleDocumentationBookmark($this->db, 'BMARK01', 'docs/guides/courses.md');
        $this->assertFalse($second['bookmarked']);
    }

    public function testBookmarksAreScopedPerPerson(): void
    {
        addDocumentationBookmark($this->db, 'BMARK01', 'docs/guides/courses.md');
        $this->assertFalse(isDocumentationBookmarked($this->db, 'BMARK02', 'docs/guides/courses.md'));
    }

    public function testListReturnsLiveTitleNewestFirst(): void
    {
        addDocumentationBookmark($this->db, 'BMARK01', 'docs/guides/courses.md');
        addDocumentationBookmark($this->db, 'BMARK01', 'docs/guides/people-and-teams.md');
        $list = listDocumentationBookmarks($this->db, 'BMARK01');
        $this->assertCount(2, $list);
        // Newest first: people-and-teams was added last.
        $this->assertSame('docs/guides/people-and-teams.md', $list[0]['doc_path']);
        $this->assertSame('People and Teams', $list[0]['title']);
        $this->assertTrue($list[0]['exists']);
    }

    public function testListFlagsStaleBookmark(): void
    {
        // A bookmark whose doc no longer exists in github_docs (renamed/removed).
        addDocumentationBookmark($this->db, 'BMARK01', 'docs/guides/gone.md');
        $list = listDocumentationBookmarks($this->db, 'BMARK01');
        $this->assertCount(1, $list);
        $this->assertFalse($list[0]['exists']);
        // Falls back to a readable title derived from the path.
        $this->assertNotSame('', $list[0]['title']);
    }

    public function testRenameCascadesToBookmarks(): void
    {
        addDocumentationBookmark($this->db, 'BMARK01', 'docs/guides/courses.md');
        addDocumentationBookmark($this->db, 'BMARK02', 'docs/guides/courses.md');
        $moved = renameDocumentationBookmarks($this->db, 'docs/guides/courses.md', 'docs/guides/course-catalog.md');
        $this->assertSame(2, $moved);
        $this->assertFalse(isDocumentationBookmarked($this->db, 'BMARK01', 'docs/guides/courses.md'));
        $this->assertTrue(isDocumentationBookmarked($this->db, 'BMARK01', 'docs/guides/course-catalog.md'));
        $this->assertTrue(isDocumentationBookmarked($this->db, 'BMARK02', 'docs/guides/course-catalog.md'));
    }

    public function testUnknownIdirIsRejected(): void
    {
        $result = addDocumentationBookmark($this->db, 'NOSUCHUSER', 'docs/guides/courses.md');
        $this->assertFalse($result['ok']);
    }

    public function testDashboardWidgetLoadsAndRendersLinks(): void
    {
        require_once __DIR__ . '/../../includes/dashboard/_doc-bookmarks.php';
        addDocumentationBookmark($this->db, 'BMARK01', 'docs/guides/courses.md');
        $ctx = ['base' => '/lsapp', 'user' => ['idir' => 'BMARK01'], 'weekOffset' => 0, 'tax' => 'audiences'];

        $data = dashboardLoadDocBookmarks($this->db, $ctx);
        $this->assertCount(1, $data['bookmarks']);

        ob_start();
        dashboardRenderDocBookmarks($data, $ctx);
        $html = (string)ob_get_clean();
        $this->assertStringContainsString('Courses', $html);
        $this->assertStringContainsString('/documentation/github-doc.php?path=', $html);
    }

    public function testDashboardWidgetRendersEmptyState(): void
    {
        require_once __DIR__ . '/../../includes/dashboard/_doc-bookmarks.php';
        $ctx = ['base' => '/lsapp', 'user' => ['idir' => 'BMARK02'], 'weekOffset' => 0, 'tax' => 'audiences'];

        $data = dashboardLoadDocBookmarks($this->db, $ctx);
        ob_start();
        dashboardRenderDocBookmarks($data, $ctx);
        $html = (string)ob_get_clean();
        $this->assertStringContainsString('No bookmarks yet', $html);
    }

    public function testRenameMergesWhenTargetAlreadyBookmarked(): void
    {
        // Person already has both the old and the new path bookmarked; the
        // rename must not violate the (person_id, doc_path) primary key.
        addDocumentationBookmark($this->db, 'BMARK01', 'docs/guides/courses.md');
        addDocumentationBookmark($this->db, 'BMARK01', 'docs/guides/people-and-teams.md');
        $moved = renameDocumentationBookmarks($this->db, 'docs/guides/courses.md', 'docs/guides/people-and-teams.md');
        // One row collapses into the existing one; no crash, no duplicate.
        $count = (int)$this->db->query(
            "SELECT COUNT(*) FROM documentation_bookmarks WHERE person_id = 900"
        )->fetchColumn();
        $this->assertSame(1, $count);
        $this->assertIsInt($moved);
    }
}
