<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

/**
 * Phase E people compatibility view: the legacy PascalCase column names on
 * `people` must continue to work via the view + INSTEAD OF triggers while
 * readers migrate to `_people` + snake_case in batched PRs.
 */
class PeoplePascalCaseCompatibilityViewTest extends TestCase
{
    public function testViewExposesLegacyPascalCaseColumnsForSelect(): void
    {
        $this->db->exec("INSERT INTO _people (idir, id, name, email, role, status, title) "
            . "VALUES ('TEST001', 9001, 'Pat Tester', 'pat@test.gov.bc.ca', 'Operations', 'A', 'Engineer')");

        $row = $this->db->query("SELECT IDIR, Name, Email, Role, Status, Title FROM people WHERE IDIR = 'TEST001'")
            ->fetch();

        $this->assertSame('TEST001', $row['IDIR']);
        $this->assertSame('Pat Tester', $row['Name']);
        $this->assertSame('pat@test.gov.bc.ca', $row['Email']);
        $this->assertSame('Operations', $row['Role']);
        $this->assertSame('A', $row['Status']);
        $this->assertSame('Engineer', $row['Title']);
    }

    public function testViewExposesAllPascalCaseAliasesIncludingGuidAndIStore(): void
    {
        $this->db->exec("INSERT INTO _people (idir, name, super, director, pronouns, colors, istore, guid, phone) "
            . "VALUES ('TEST002', 'Alex', 'yes', 'TESTDIR', 'they/them', 'blue', 'enrolled', '00000000-0000-0000-0000-000000000002', '555')");

        $row = $this->db->query("SELECT Super, Director, Pronouns, Colors, iStore, GUID, Phone FROM people WHERE IDIR = 'TEST002'")
            ->fetch();

        $this->assertSame('yes', $row['Super']);
        $this->assertSame('TESTDIR', $row['Director']);
        $this->assertSame('they/them', $row['Pronouns']);
        $this->assertSame('blue', $row['Colors']);
        $this->assertSame('enrolled', $row['iStore']);
        $this->assertSame('00000000-0000-0000-0000-000000000002', $row['GUID']);
        $this->assertSame('555', $row['Phone']);
    }

    public function testInsertThroughViewWritesToShadowTable(): void
    {
        $this->db->exec("INSERT INTO people (IDIR, Name, Email, Role, Status, Title, iStore, GUID) "
            . "VALUES ('TEST003', 'Sam', 's@x', 'Operations', 'A', 'Lead', 'no', 'g-3')");

        $row = $this->db->query("SELECT idir, name, email, role, status, title, istore, guid FROM _people WHERE idir = 'TEST003'")
            ->fetch();

        $this->assertSame('TEST003', $row['idir']);
        $this->assertSame('Sam', $row['name']);
        $this->assertSame('s@x', $row['email']);
        $this->assertSame('Operations', $row['role']);
        $this->assertSame('A', $row['status']);
        $this->assertSame('Lead', $row['title']);
        $this->assertSame('no', $row['istore']);
        $this->assertSame('g-3', $row['guid']);
    }

    public function testUpdateThroughViewWritesToShadowTable(): void
    {
        $this->db->exec("INSERT INTO _people (idir, name, email) VALUES ('TEST004', 'Old', 'old@x')");

        $this->db->exec("UPDATE people SET Name = 'New', Email = 'new@x', Title = 'Director' WHERE IDIR = 'TEST004'");

        $row = $this->db->query("SELECT name, email, title FROM _people WHERE idir = 'TEST004'")->fetch();
        $this->assertSame('New', $row['name']);
        $this->assertSame('new@x', $row['email']);
        $this->assertSame('Director', $row['title']);
    }

    public function testDeleteThroughViewWritesToShadowTable(): void
    {
        $this->db->exec("INSERT INTO _people (idir, name) VALUES ('TEST005', 'Doomed')");
        $this->assertSame('1', (string) $this->db->query("SELECT COUNT(*) FROM _people WHERE idir = 'TEST005'")->fetchColumn());

        $this->db->exec("DELETE FROM people WHERE IDIR = 'TEST005'");

        $this->assertSame('0', (string) $this->db->query("SELECT COUNT(*) FROM _people WHERE idir = 'TEST005'")->fetchColumn());
    }

    public function testAuditTriggersFireOnShadowTableWithSnakeCaseJsonKeys(): void
    {
        $this->db->exec("INSERT INTO _people (idir, name, email, role) VALUES ('TEST006', 'Audit', 'a@x', 'Operations')");

        $context = $this->db->query("SELECT context_json FROM audit_log WHERE event_type = 'people.inserted' AND entity_id = 'TEST006'")
            ->fetchColumn();
        $this->assertNotFalse($context, 'people.inserted audit_log row should exist');

        $decoded = json_decode((string) $context, true);
        $this->assertIsArray($decoded);
        $this->assertArrayHasKey('idir', $decoded);
        $this->assertArrayHasKey('name', $decoded);
        $this->assertArrayHasKey('email', $decoded);
        $this->assertArrayHasKey('role', $decoded);
        $this->assertArrayHasKey('istore', $decoded);
        $this->assertArrayHasKey('guid', $decoded);
        $this->assertArrayNotHasKey('IDIR', $decoded);
        $this->assertArrayNotHasKey('Name', $decoded);
        $this->assertArrayNotHasKey('iStore', $decoded);
        $this->assertArrayNotHasKey('GUID', $decoded);
    }

    public function testIdirNocaseUniqueIndexIsEnforced(): void
    {
        $this->db->exec("INSERT INTO _people (idir, name) VALUES ('TEST007', 'First')");

        $this->expectException(\PDOException::class);
        $this->db->exec("INSERT INTO _people (idir, name) VALUES ('test007', 'Duplicate')");
    }
}
