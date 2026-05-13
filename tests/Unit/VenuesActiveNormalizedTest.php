<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;
use PDOException;

class VenuesActiveNormalizedTest extends TestCase
{
    public function testActiveColumnIsIntegerWithCheckAndDefaultZero(): void
    {
        $columns = $this->db->query("PRAGMA table_info(venues)")->fetchAll(PDO::FETCH_ASSOC);
        $active = null;
        foreach ($columns as $col) {
            if ($col['name'] === 'Active') {
                $active = $col;
                break;
            }
        }

        $this->assertNotNull($active, 'venues.Active column should exist');
        $this->assertSame('INTEGER', strtoupper($active['type']));
        $this->assertSame('0', (string)$active['dflt_value']);
        $this->assertSame(1, (int)$active['notnull']);

        $sql = $this->db->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='venues'")->fetchColumn();
        $this->assertMatchesRegularExpression(
            '/Active\s+INTEGER\s+NOT\s+NULL\s+DEFAULT\s+0\s+CHECK\s*\(\s*Active\s+IN\s*\(\s*0\s*,\s*1\s*\)\s*\)/i',
            $sql,
            'Active CHECK constraint should match (0, 1)'
        );
    }

    public function testDefaultValueIsZero(): void
    {
        $this->db->exec("INSERT INTO venues (VenueName) VALUES ('default-test')");
        $id = (int)$this->db->lastInsertId();

        $val = $this->db->query("SELECT Active FROM venues WHERE VenueID = $id")->fetchColumn();
        $this->assertSame(0, (int)$val);

        $this->db->exec("DELETE FROM venues WHERE VenueID = $id");
    }

    public function testCanSetToOne(): void
    {
        $this->db->prepare("INSERT INTO venues (VenueName, Active) VALUES (?, ?)")
            ->execute(['set-to-1 test', 1]);
        $id = (int)$this->db->lastInsertId();

        $val = $this->db->query("SELECT Active FROM venues WHERE VenueID = $id")->fetchColumn();
        $this->assertSame(1, (int)$val);

        $this->db->exec("DELETE FROM venues WHERE VenueID = $id");
    }

    public function testInvalidValueIsRejected(): void
    {
        $stmt = $this->db->prepare("INSERT INTO venues (VenueName, Active) VALUES (?, ?)");

        $this->expectException(PDOException::class);
        $this->expectExceptionMessageMatches('/CHECK constraint failed/i');

        $stmt->execute(['should fail', 'TRUE']);
    }
}
