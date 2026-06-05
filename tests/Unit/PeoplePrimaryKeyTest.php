<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;

/**
 * Phase 6 (issue #78): people.id is the formal PRIMARY KEY.
 *
 * Promotes the surrogate `id` from `INTEGER UNIQUE` (nullable, manually
 * assigned) to `INTEGER PRIMARY KEY AUTOINCREMENT` (rowid alias, auto-assigned),
 * and demotes `idir` from PRIMARY KEY to a plain `NOT NULL` natural key whose
 * case-insensitive uniqueness is enforced by idx_people_idir_nocase.
 */
class PeoplePrimaryKeyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->db->exec("DELETE FROM audit_log");
    }

    private function colInfo(string $name): ?array
    {
        $columns = $this->db->query("PRAGMA table_info(people)")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($columns as $col) {
            if ($col['name'] === $name) {
                return $col;
            }
        }
        return null;
    }

    public function testIdIsThePrimaryKey(): void
    {
        $id = $this->colInfo('id');
        $idir = $this->colInfo('idir');
        $this->assertNotNull($id, 'people.id column must exist');
        $this->assertNotNull($idir, 'people.idir column must exist');
        $this->assertSame(1, (int)$id['pk'], 'people.id must be the primary key');
        $this->assertSame(0, (int)$idir['pk'], 'people.idir must no longer be the primary key');
    }

    public function testIdirIsNotNull(): void
    {
        $idir = $this->colInfo('idir');
        $this->assertSame(1, (int)$idir['notnull'], 'people.idir must be NOT NULL');

        $this->expectException(\PDOException::class);
        $this->db->exec("INSERT INTO people (idir, name) VALUES (NULL, 'No IDIR')");
    }

    public function testInsertWithoutIdAutoAssignsId(): void
    {
        $this->db->exec("INSERT INTO people (idir, name, status) VALUES ('autoid', 'Auto Id', 'Active')");
        $row = $this->db->query("SELECT id FROM people WHERE idir = 'autoid'")->fetch();
        $this->assertNotNull($row['id'], 'id must be auto-assigned when omitted');
        $this->assertGreaterThan(0, (int)$row['id']);
    }

    public function testSequentialInsertsGetAscendingIds(): void
    {
        $this->db->exec("INSERT INTO people (idir, name) VALUES ('first', 'First')");
        $first = (int)$this->db->query("SELECT id FROM people WHERE idir = 'first'")->fetchColumn();

        $this->db->exec("INSERT INTO people (idir, name) VALUES ('second', 'Second')");
        $second = (int)$this->db->query("SELECT id FROM people WHERE idir = 'second'")->fetchColumn();

        $this->assertGreaterThan($first, $second, 'auto-assigned ids must increase');
    }

    public function testExplicitIdStillHonored(): void
    {
        $this->db->exec("INSERT INTO people (idir, id, name) VALUES ('explicit', 500, 'Explicit')");
        $row = $this->db->query("SELECT id FROM people WHERE idir = 'explicit'")->fetch();
        $this->assertSame(500, (int)$row['id']);
    }

    public function testIdirRemainsCaseInsensitivelyUnique(): void
    {
        $this->db->exec("INSERT INTO people (idir, name) VALUES ('CaseTest', 'One')");
        $this->expectException(\PDOException::class);
        $this->db->exec("INSERT INTO people (idir, name) VALUES ('casetest', 'Two')");
    }
}
