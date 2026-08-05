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

    public function testListPersonFunctionsWithDocs(): void
    {
        $this->db->exec("INSERT INTO people (id, idir, name) VALUES (900, 'ALICE', 'Alice')");
        // Alice is assigned to 700 (which has a doc) and 701 (no docs yet).
        $this->db->exec("INSERT INTO functions_people (function_id, person_id) VALUES (700, 900)");
        $this->db->exec("INSERT INTO functions_people (function_id, person_id) VALUES (701, 900)");
        addFunctionDocumentation($this->db, 700, 'docs/guides/data-sync.md');

        $result = listPersonFunctionsWithDocs($this->db, 900);

        // Only the function that actually has a doc is returned; 701 (no docs) is omitted.
        $this->assertSame(['Sync coordinator'], array_column($result, 'name'));
        $this->assertSame(['docs/guides/data-sync.md'], array_column($result[0]['docs'], 'path'));
        $this->assertSame('Data Sync', $result[0]['docs'][0]['title']);
    }

    public function testListPersonFunctionsExcludesArchivedDocsAndOtherPeople(): void
    {
        $this->db->exec("INSERT INTO people (id, idir, name) VALUES (900, 'ALICE', 'Alice')");
        $this->db->exec("INSERT INTO people (id, idir, name) VALUES (901, 'BOB', 'Bob')");
        $this->db->exec("INSERT INTO github_docs (path, name, directory, title, content, sha) VALUES ('docs/archive/old.md','old.md','docs/archive','Old','','s9')");
        // Alice → 700, linked only to an archived doc. Bob → 701 (should not appear).
        $this->db->exec("INSERT INTO functions_people (function_id, person_id) VALUES (700, 900)");
        $this->db->exec("INSERT INTO functions_people (function_id, person_id) VALUES (701, 901)");
        addFunctionDocumentation($this->db, 700, 'docs/archive/old.md');

        $result = listPersonFunctionsWithDocs($this->db, 900);

        // 700 has only an archived doc (excluded) → no active docs, so it drops out;
        // 701 belongs to Bob. Nothing to show.
        $this->assertSame([], $result);
    }
}
