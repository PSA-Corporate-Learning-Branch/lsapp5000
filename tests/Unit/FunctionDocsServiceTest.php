<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

class FunctionDocsServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../includes/function_docs_service.php';

        $this->db->exec("INSERT INTO functions (id, category, name) VALUES (700, 'Ops', 'Sync coordinator')");
        $this->db->exec("INSERT INTO functions (id, category, name) VALUES (701, 'Ops', 'Facilities contact')");
        $this->db->exec(
            "INSERT INTO github_docs (path, name, directory, title, content, sha) VALUES " .
            "('docs/guides/data-sync.md', 'data-sync.md', 'docs/guides', 'Data Sync', '', 's1')," .
            "('docs/guides/venues.md', 'venues.md', 'docs/guides', 'Venues', '', 's2')"
        );
    }

    public function testListDocumentationFunctions(): void
    {
        addFunctionDocumentation($this->db, 700, 'docs/guides/data-sync.md');
        addFunctionDocumentation($this->db, 701, 'docs/guides/data-sync.md');

        $result = listDocumentationFunctions($this->db, 'docs/guides/data-sync.md');

        // Ordered by category then name.
        $this->assertSame(['Facilities contact', 'Sync coordinator'], array_column($result, 'name'));
    }

    public function testAddThenList(): void
    {
        $result = addFunctionDocumentation($this->db, 700, 'docs/guides/data-sync.md');
        $this->assertTrue($result['ok']);
        $list = listFunctionDocumentation($this->db, 700);
        $this->assertCount(1, $list);
        $this->assertSame('docs/guides/data-sync.md', $list[0]['doc_path']);
        $this->assertSame('Data Sync', $list[0]['title']);
        $this->assertTrue($list[0]['exists']);
    }

    public function testAddRejectsUnknownDoc(): void
    {
        $result = addFunctionDocumentation($this->db, 700, 'docs/guides/nonexistent.md');
        $this->assertFalse($result['ok']);
        $this->assertCount(0, listFunctionDocumentation($this->db, 700));
    }

    public function testAddIsIdempotent(): void
    {
        addFunctionDocumentation($this->db, 700, 'docs/guides/data-sync.md');
        addFunctionDocumentation($this->db, 700, 'docs/guides/data-sync.md');
        $this->assertCount(1, listFunctionDocumentation($this->db, 700));
    }

    public function testRemove(): void
    {
        addFunctionDocumentation($this->db, 700, 'docs/guides/data-sync.md');
        $result = removeFunctionDocumentation($this->db, 700, 'docs/guides/data-sync.md');
        $this->assertTrue($result['ok']);
        $this->assertCount(0, listFunctionDocumentation($this->db, 700));
    }

    public function testListIsAlphabeticalByTitle(): void
    {
        addFunctionDocumentation($this->db, 700, 'docs/guides/venues.md');
        addFunctionDocumentation($this->db, 700, 'docs/guides/data-sync.md');
        $titles = array_column(listFunctionDocumentation($this->db, 700), 'title');
        $this->assertSame(['Data Sync', 'Venues'], $titles);
    }

    public function testLinksAreScopedPerFunction(): void
    {
        addFunctionDocumentation($this->db, 700, 'docs/guides/data-sync.md');
        $this->assertCount(0, listFunctionDocumentation($this->db, 701));
    }

    public function testListFlagsStaleAfterDocRemoved(): void
    {
        addFunctionDocumentation($this->db, 700, 'docs/guides/data-sync.md');
        $this->db->exec("DELETE FROM github_docs WHERE path = 'docs/guides/data-sync.md'");
        $list = listFunctionDocumentation($this->db, 700);
        $this->assertCount(1, $list);
        $this->assertFalse($list[0]['exists']);
        $this->assertNotSame('', $list[0]['title']);
    }

    public function testAddAndRemoveAreAudited(): void
    {
        addFunctionDocumentation($this->db, 700, 'docs/guides/data-sync.md');
        removeFunctionDocumentation($this->db, 700, 'docs/guides/data-sync.md');
        $events = $this->db->query(
            "SELECT event_type FROM audit_log WHERE entity_type = 'functions_documentation' ORDER BY id"
        )->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame(
            ['functions_documentation.inserted', 'functions_documentation.deleted'],
            $events
        );
    }

    public function testRenameCascades(): void
    {
        addFunctionDocumentation($this->db, 700, 'docs/guides/data-sync.md');
        addFunctionDocumentation($this->db, 701, 'docs/guides/data-sync.md');
        $moved = renameFunctionDocumentation($this->db, 'docs/guides/data-sync.md', 'docs/guides/elm-sync.md');
        $this->assertSame(2, $moved);
        $paths = array_column(listFunctionDocumentation($this->db, 700), 'doc_path');
        $this->assertSame(['docs/guides/elm-sync.md'], $paths);
    }
}
