<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;

class PeopleSurrogateIdTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->db->exec("DELETE FROM audit_log");
    }

    public function testPeopleTableHasIdColumn(): void
    {
        $columns = $this->db->query("PRAGMA table_info(people)")->fetchAll(PDO::FETCH_ASSOC);
        $names = array_column($columns, 'name');
        $this->assertContains('id', $names, 'people table must have an id column');

        $idCol = null;
        foreach ($columns as $col) {
            if ($col['name'] === 'id') {
                $idCol = $col;
                break;
            }
        }
        $this->assertEquals('INTEGER', strtoupper($idCol['type']));
    }

    public function testIdColumnHasUniqueIndex(): void
    {
        // Phase E (people): indexes live on `_people` (the view has none).
        $indexes = $this->db->query("PRAGMA index_list(_people)")->fetchAll(PDO::FETCH_ASSOC);
        $found = false;
        foreach ($indexes as $idx) {
            if ((int)$idx['unique'] !== 1) {
                continue;
            }
            $cols = $this->db->query("PRAGMA index_info(" . $this->db->quote($idx['name']) . ")")->fetchAll(PDO::FETCH_ASSOC);
            $colNames = array_map(fn($c) => $c['name'], $cols);
            if ($colNames === ['id']) {
                $found = true;
                break;
            }
        }
        $this->assertTrue($found, 'people.id must have a UNIQUE index');
    }

    public function testIdirHasCaseInsensitiveUniqueness(): void
    {
        $this->db->exec("INSERT INTO people (IDIR, id, Name) VALUES ('ahaggett', 1, 'Allan')");

        $this->expectException(\PDOException::class);
        $this->db->exec("INSERT INTO people (IDIR, id, Name) VALUES ('AHaggett', 2, 'Allan2')");
    }

    public function testInsertWithExplicitIdWorks(): void
    {
        $this->db->exec("INSERT INTO people (IDIR, id, Name) VALUES ('alice', 100, 'Alice')");
        $row = $this->db->query("SELECT id FROM people WHERE IDIR = 'alice'")->fetch();
        $this->assertEquals(100, $row['id']);
    }

    public function testDuplicateIdRejected(): void
    {
        $this->db->exec("INSERT INTO people (IDIR, id, Name) VALUES ('alice', 100, 'Alice')");

        $this->expectException(\PDOException::class);
        $this->db->exec("INSERT INTO people (IDIR, id, Name) VALUES ('bob', 100, 'Bob')");
    }

    public function testAuditInsertIncludesId(): void
    {
        $this->db->exec("INSERT INTO people (IDIR, id, Name) VALUES ('alice', 100, 'Alice')");

        $row = $this->db->query("SELECT * FROM audit_log WHERE entity_type = 'people' AND action = 'insert' ORDER BY id DESC LIMIT 1")->fetch();
        $this->assertNotFalse($row);

        // Phase E (people): audit JSON uses snake_case keys.
        $ctx = json_decode($row['context_json'], true);
        $this->assertArrayHasKey('id', $ctx);
        $this->assertEquals(100, $ctx['id']);
        $this->assertEquals('alice', $ctx['idir']);
    }

    public function testAuditUpdateCapturesIdirRename(): void
    {
        $this->db->exec("INSERT INTO people (IDIR, id, Name) VALUES ('oldidir', 100, 'Person')");
        $this->db->exec("DELETE FROM audit_log");

        $this->db->exec("UPDATE people SET IDIR = 'newidir' WHERE id = 100");

        $row = $this->db->query("SELECT * FROM audit_log WHERE entity_type = 'people' AND action = 'update' ORDER BY id DESC LIMIT 1")->fetch();
        $this->assertNotFalse($row);

        $changes = json_decode($row['changes_json'], true);
        $this->assertArrayHasKey('idir', $changes);
        $this->assertEquals('oldidir', $changes['idir']['old']);
        $this->assertEquals('newidir', $changes['idir']['new']);
        // id should NOT be in the diff because it didn't change
        $this->assertArrayNotHasKey('id', $changes);
    }

    public function testAuditDeleteIncludesId(): void
    {
        $this->db->exec("INSERT INTO people (IDIR, id, Name) VALUES ('alice', 100, 'Alice')");
        $this->db->exec("DELETE FROM audit_log");

        $this->db->exec("DELETE FROM people WHERE id = 100");

        $row = $this->db->query("SELECT * FROM audit_log WHERE entity_type = 'people' AND action = 'delete' ORDER BY id DESC LIMIT 1")->fetch();
        $this->assertNotFalse($row);

        $ctx = json_decode($row['context_json'], true);
        $this->assertEquals(100, $ctx['id']);
        $this->assertEquals('alice', $ctx['idir']);
    }

    public function testIdirRenameDoesNotChangeId(): void
    {
        $this->db->exec("INSERT INTO people (IDIR, id, Name) VALUES ('oldidir', 100, 'Person')");

        $this->db->exec("UPDATE people SET IDIR = 'newidir' WHERE id = 100");

        $row = $this->db->query("SELECT id, IDIR FROM people WHERE id = 100")->fetch();
        $this->assertEquals(100, $row['id']);
        $this->assertEquals('newidir', $row['IDIR']);
    }
}
