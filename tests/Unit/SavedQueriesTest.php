<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

class SavedQueriesTest extends TestCase
{
    /** Opens the database by path (CLI tool or second connection), so needs a file (#387). */
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();

        require_once __DIR__ . '/../../queries/includes/query_helpers.php';

        // Create saved_queries table
        $this->db->exec("CREATE TABLE IF NOT EXISTS saved_queries (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            description TEXT,
            sql_text TEXT NOT NULL,
            parameters_json TEXT,
            created_by TEXT NOT NULL,
            updated_by TEXT,
            created_at TEXT NOT NULL DEFAULT (datetime('now')),
            updated_at TEXT NOT NULL DEFAULT (datetime('now'))
        )");
    }

    private function insertQuery(array $overrides = []): int
    {
        $defaults = [
            'name' => 'Test Query',
            'description' => 'A test query',
            'sql_text' => 'SELECT Name, Email FROM people WHERE Status = \'Active\'',
            'parameters_json' => '[]',
            'created_by' => 'testuser',
        ];
        $data = array_merge($defaults, $overrides);

        $this->db->prepare("INSERT INTO saved_queries (name, description, sql_text, parameters_json, created_by) VALUES (?, ?, ?, ?, ?)")
            ->execute([$data['name'], $data['description'], $data['sql_text'], $data['parameters_json'], $data['created_by']]);

        return (int)$this->db->lastInsertId();
    }

    // ----- Schema Tests -----

    public function testSavedQueriesTableExists(): void
    {
        $table = $this->db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='saved_queries'")->fetchColumn();
        $this->assertEquals('saved_queries', $table);
    }

    public function testInsertAndRetrieveQuery(): void
    {
        $id = $this->insertQuery();

        $query = $this->db->prepare("SELECT * FROM saved_queries WHERE id = ?");
        $query->execute([$id]);
        $row = $query->fetch();

        $this->assertNotFalse($row);
        $this->assertEquals('Test Query', $row['name']);
        $this->assertEquals('testuser', $row['created_by']);
        $this->assertStringContainsString('SELECT', $row['sql_text']);
    }

    public function testUpdateQuery(): void
    {
        $id = $this->insertQuery();

        $this->db->prepare("UPDATE saved_queries SET name = ?, updated_by = ?, updated_at = datetime('now') WHERE id = ?")
            ->execute(['Updated Query', 'editor', $id]);

        $row = $this->db->prepare("SELECT name, updated_by FROM saved_queries WHERE id = ?");
        $row->execute([$id]);
        $row = $row->fetch();

        $this->assertEquals('Updated Query', $row['name']);
        $this->assertEquals('editor', $row['updated_by']);
    }

    public function testDeleteQuery(): void
    {
        $id = $this->insertQuery();

        $this->db->prepare("DELETE FROM saved_queries WHERE id = ?")->execute([$id]);

        $count = (int)$this->db->query("SELECT COUNT(*) FROM saved_queries")->fetchColumn();
        $this->assertEquals(0, $count);
    }

    // ----- SQL Validation Tests -----

    public function testValidateSelectOnlyAcceptsSelect(): void
    {
        $this->assertNull(validateSelectOnly('SELECT * FROM people'));
    }

    public function testValidateSelectOnlyAcceptsCTE(): void
    {
        $this->assertNull(validateSelectOnly('WITH active AS (SELECT * FROM people WHERE Status = \'Active\') SELECT * FROM active'));
    }

    public function testValidateSelectOnlyRejectsInsert(): void
    {
        $error = validateSelectOnly('INSERT INTO people (IDIR) VALUES (\'test\')');
        $this->assertNotNull($error);
        $this->assertStringContainsString('SELECT', $error);
    }

    public function testValidateSelectOnlyRejectsUpdate(): void
    {
        $error = validateSelectOnly('UPDATE people SET Name = \'hacked\'');
        $this->assertNotNull($error);
        $this->assertStringContainsString('SELECT', $error);
    }

    public function testValidateSelectOnlyRejectsWriteKeywordsInSubquery(): void
    {
        // Write keyword inside what looks like a SELECT
        $error = validateSelectOnly('SELECT * FROM people; DELETE FROM people');
        $this->assertNotNull($error);
    }

    public function testValidateSelectOnlyRejectsDelete(): void
    {
        $error = validateSelectOnly('DELETE FROM people');
        $this->assertNotNull($error);
    }

    public function testValidateSelectOnlyRejectsDrop(): void
    {
        $error = validateSelectOnly('DROP TABLE people');
        $this->assertNotNull($error);
    }

    public function testValidateSelectOnlyRejectsPragma(): void
    {
        $error = validateSelectOnly('PRAGMA table_info(people)');
        $this->assertNotNull($error);
    }

    public function testValidateSelectOnlyRejectsEmpty(): void
    {
        $error = validateSelectOnly('');
        $this->assertNotNull($error);
    }

    public function testValidateSelectOnlyAcceptsTrailingSemicolon(): void
    {
        $this->assertNull(validateSelectOnly('SELECT * FROM people;'));
    }

    public function testValidateSelectOnlyRejectsMultipleStatements(): void
    {
        $error = validateSelectOnly('SELECT 1; DROP TABLE people');
        $this->assertNotNull($error);
    }

    // ----- Parameter Extraction Tests -----

    public function testExtractParametersFindsParams(): void
    {
        $params = extractParameters('SELECT * FROM people WHERE Status = {status} AND Role = {team}');
        $this->assertEquals(['status', 'team'], $params);
    }

    public function testExtractParametersNoDuplicates(): void
    {
        $params = extractParameters('SELECT * FROM people WHERE Status = {status} OR Status = {status}');
        $this->assertEquals(['status'], $params);
    }

    public function testExtractParametersNoParams(): void
    {
        $params = extractParameters('SELECT * FROM people');
        $this->assertEmpty($params);
    }

    public function testExtractParametersWithUnderscores(): void
    {
        $params = extractParameters('SELECT * FROM people WHERE Role = {team_name}');
        $this->assertEquals(['team_name'], $params);
    }

    public function testExtractParametersMatchesAllBracedIdentifiers(): void
    {
        $params = extractParameters('SELECT * FROM people WHERE Name = {name} AND json_extract(data, \'$.{key}\')');
        $this->assertContains('name', $params);
        $this->assertContains('key', $params);
    }

    // ----- Parameter Definition Tests -----

    public function testBuildParameterDefinitionsDefaults(): void
    {
        $defs = buildParameterDefinitions(['status', 'team']);

        $this->assertCount(2, $defs);
        $this->assertEquals('status', $defs[0]['name']);
        $this->assertEquals('Status', $defs[0]['label']);
        $this->assertEquals('text', $defs[0]['type']);
        $this->assertEquals('team', $defs[1]['name']);
    }

    public function testBuildParameterDefinitionsPreservesExisting(): void
    {
        $existing = [
            ['name' => 'status', 'label' => 'Employee Status', 'type' => 'select', 'default' => 'Active', 'options' => "Active\nInactive"],
        ];

        $defs = buildParameterDefinitions(['status', 'team'], $existing);

        $this->assertCount(2, $defs);
        $this->assertEquals('Employee Status', $defs[0]['label']);
        $this->assertEquals('select', $defs[0]['type']);
        $this->assertEquals('Active', $defs[0]['default']);
        // New param gets defaults
        $this->assertEquals('Team', $defs[1]['label']);
        $this->assertEquals('text', $defs[1]['type']);
    }

    // ----- Query Execution Tests -----

    public function testExecuteQuerySimple(): void
    {
        $this->loadFixture('basic_data.sql');

        $roDb = $this->db; // Use test DB as read-only stand-in
        $stmt = executeQuery($roDb, 'SELECT name FROM people WHERE status = \'Active\' LIMIT 5', []);
        $results = $stmt->fetchAll();

        $this->assertNotEmpty($results);
        $this->assertArrayHasKey('name', $results[0]);
    }

    public function testExecuteQueryWithParameters(): void
    {
        $this->loadFixture('basic_data.sql');

        $roDb = $this->db;
        $stmt = executeQuery($roDb, 'SELECT name FROM people WHERE status = {status}', ['status' => 'Active']);
        $results = $stmt->fetchAll();

        $this->assertNotEmpty($results);
    }

    public function testExecuteQueryWithLimit(): void
    {
        $this->loadFixture('basic_data.sql');

        $roDb = $this->db;
        $stmt = executeQuery($roDb, 'SELECT Name FROM people', [], 2);
        $results = $stmt->fetchAll();

        $this->assertLessThanOrEqual(2, count($results));
    }

    public function testExecuteQueryDoesNotDoubleLimitIfPresent(): void
    {
        $this->loadFixture('basic_data.sql');

        $roDb = $this->db;
        $stmt = executeQuery($roDb, 'SELECT Name FROM people LIMIT 1', [], 100);
        $results = $stmt->fetchAll();

        // Should respect the SQL's LIMIT 1, not add another
        $this->assertCount(1, $results);
    }

    // ----- CSV Generation Tests -----

    public function testGenerateCSVString(): void
    {
        $this->loadFixture('basic_data.sql');

        $roDb = $this->db;
        $stmt = executeQuery($roDb, 'SELECT idir, name, email FROM people LIMIT 2', []);
        $csv = generateCSVString($stmt);

        $this->assertNotEmpty($csv);
        // Check BOM
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        // Check header row
        $this->assertStringContainsString('idir', $csv);
        $this->assertStringContainsString('name', $csv);
        $this->assertStringContainsString('email', $csv);
    }

    // ----- Read-Only Execution Tests -----

    public function testReadOnlyConnectionRejectsWrite(): void
    {
        $this->loadFixture('basic_data.sql');

        $roDb = new \PDO('sqlite:' . $this->dbPath());
        $roDb->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $roDb->exec('PRAGMA query_only = ON');

        $this->expectException(\PDOException::class);
        $roDb->exec("INSERT INTO people (IDIR, Name, Status) VALUES ('HACK', 'Hacker', 'Active')");
    }

    // ----- Parameters JSON Storage Tests -----

    public function testParametersJsonRoundTrip(): void
    {
        $paramDefs = [
            ['name' => 'status', 'label' => 'Status', 'type' => 'select', 'default' => 'Active', 'options' => "Active\nInactive"],
            ['name' => 'team', 'label' => 'Team', 'type' => 'text', 'default' => '', 'options' => ''],
        ];

        $id = $this->insertQuery(['parameters_json' => json_encode($paramDefs)]);

        $row = $this->db->prepare("SELECT parameters_json FROM saved_queries WHERE id = ?");
        $row->execute([$id]);
        $stored = json_decode($row->fetchColumn(), true);

        $this->assertCount(2, $stored);
        $this->assertEquals('status', $stored[0]['name']);
        $this->assertEquals('select', $stored[0]['type']);
        $this->assertEquals("Active\nInactive", $stored[0]['options']);
    }

    // ----- Attached Schema Tests -----

    public function testGetAttachedSchemasListsTablesAndColumns(): void
    {
        $this->db->exec("ATTACH DATABASE ':memory:' AS surveys");
        $this->db->exec("CREATE TABLE surveys.responses (id INTEGER PRIMARY KEY, class_code TEXT)");
        $this->db->exec("CREATE TABLE surveys.docs_fts_data (id INTEGER)");

        $schemas = getAttachedSchemas($this->db);

        $this->assertArrayHasKey('surveys', $schemas);
        $this->assertArrayHasKey('responses', $schemas['surveys']);
        $this->assertArrayNotHasKey('docs_fts_data', $schemas['surveys'], 'FTS internals should be excluded');
        $this->assertEquals(['id', 'class_code'], array_column($schemas['surveys']['responses'], 'name'));
        $this->assertEquals(1, (int)$schemas['surveys']['responses'][0]['pk']);
    }

    public function testGetAttachedSchemasExcludesMainAndTemp(): void
    {
        $schemas = getAttachedSchemas($this->db);

        $this->assertArrayNotHasKey('main', $schemas);
        $this->assertArrayNotHasKey('temp', $schemas);
        $this->assertSame([], $schemas);
    }

    // ----- Editor Schema Tests -----

    public function testBuildEditorSchemaFlattensMainAndAttached(): void
    {
        $main = [
            'people' => [
                ['name' => 'idir', 'type' => 'TEXT', 'pk' => 1],
                ['name' => 'email', 'type' => 'TEXT', 'pk' => 0],
            ],
        ];
        $attached = [
            'surveys' => [
                'responses' => [
                    ['name' => 'id', 'type' => 'INTEGER', 'pk' => 1],
                    ['name' => 'class_code', 'type' => 'TEXT', 'pk' => 0],
                ],
            ],
        ];

        $editorSchema = buildEditorSchema($main, $attached);

        $this->assertEquals(['idir', 'email'], $editorSchema['people']);
        $this->assertEquals(['id', 'class_code'], $editorSchema['surveys.responses']);
        $this->assertArrayNotHasKey('responses', $editorSchema);
    }

    public function testBuildEditorSchemaEmptyAttached(): void
    {
        $main = ['venues' => [['name' => 'id', 'type' => 'INTEGER', 'pk' => 1]]];

        $editorSchema = buildEditorSchema($main, []);

        $this->assertEquals(['venues' => ['id']], $editorSchema);
    }
}
