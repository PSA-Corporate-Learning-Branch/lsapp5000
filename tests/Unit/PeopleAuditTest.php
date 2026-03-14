<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

class PeopleAuditTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');

        $GLOBALS['db'] = $this->db;
        global $db;
        $db = $this->db;

        require_once __DIR__ . '/../../includes/config.php';
    }

    public function testPeopleTableHasAuditColumns(): void
    {
        $columns = $this->db->query("PRAGMA table_info(people)")->fetchAll(\PDO::FETCH_ASSOC);
        $columnNames = array_column($columns, 'name');

        $this->assertContains('last_audited_at', $columnNames);
        $this->assertContains('audit_flag', $columnNames);
    }

    public function testNewPeopleHaveNullAuditFields(): void
    {
        $person = $this->db->query("SELECT last_audited_at, audit_flag FROM people WHERE IDIR = 'TEST001'")->fetch();
        $this->assertNull($person['last_audited_at']);
        $this->assertNull($person['audit_flag']);
    }

    public function testUpdateLastAuditedAt(): void
    {
        $this->db->exec("UPDATE people SET last_audited_at = datetime('now') WHERE IDIR = 'TEST001'");

        $person = $this->db->query("SELECT last_audited_at FROM people WHERE IDIR = 'TEST001'")->fetch();
        $this->assertNotNull($person['last_audited_at']);
    }

    public function testSetAuditFlag(): void
    {
        $this->db->exec("UPDATE people SET audit_flag = 'not_found' WHERE IDIR = 'TEST001'");

        $person = $this->db->query("SELECT audit_flag FROM people WHERE IDIR = 'TEST001'")->fetch();
        $this->assertEquals('not_found', $person['audit_flag']);
    }

    public function testClearAuditFlag(): void
    {
        $this->db->exec("UPDATE people SET audit_flag = 'not_found' WHERE IDIR = 'TEST001'");
        $this->db->exec("UPDATE people SET audit_flag = NULL WHERE IDIR = 'TEST001'");

        $person = $this->db->query("SELECT audit_flag FROM people WHERE IDIR = 'TEST001'")->fetch();
        $this->assertNull($person['audit_flag']);
    }

    public function testSelectStaleRecordsNeverAudited(): void
    {
        // All test users have NULL last_audited_at, so all should be returned
        $stale = $this->db->query("
            SELECT IDIR FROM people
            WHERE last_audited_at IS NULL
            ORDER BY Name ASC
        ")->fetchAll(\PDO::FETCH_COLUMN);

        $this->assertCount(3, $stale);
    }

    public function testSelectStaleRecordsWithCutoff(): void
    {
        // Mark one as recently audited
        $this->db->exec("UPDATE people SET last_audited_at = datetime('now') WHERE IDIR = 'TEST001'");
        // Mark another as audited long ago
        $this->db->exec("UPDATE people SET last_audited_at = datetime('now', '-60 days') WHERE IDIR = 'TEST002'");
        // Leave TEST003 as NULL

        $cutoff = date('Y-m-d H:i:s', strtotime('-30 days'));
        $stmt = $this->db->prepare("
            SELECT IDIR FROM people
            WHERE last_audited_at IS NULL OR last_audited_at < :cutoff
            ORDER BY
                CASE WHEN last_audited_at IS NULL THEN 0 ELSE 1 END,
                last_audited_at ASC
        ");
        $stmt->execute([':cutoff' => $cutoff]);
        $stale = $stmt->fetchAll(\PDO::FETCH_COLUMN);

        // TEST003 (NULL) should come first, then TEST002 (60 days ago)
        // TEST001 (just now) should NOT be included
        $this->assertCount(2, $stale);
        $this->assertEquals('TEST003', $stale[0]); // NULL first
        $this->assertEquals('TEST002', $stale[1]); // oldest next
    }

    public function testBatchLimitRespected(): void
    {
        $stmt = $this->db->prepare("
            SELECT IDIR FROM people
            WHERE last_audited_at IS NULL
            LIMIT :limit
        ");
        $stmt->bindValue(':limit', 2, \PDO::PARAM_INT);
        $stmt->execute();
        $batch = $stmt->fetchAll(\PDO::FETCH_COLUMN);

        $this->assertCount(2, $batch);
    }

    public function testUpdateFieldsAndAuditTimestamp(): void
    {
        $stmt = $this->db->prepare("
            UPDATE people
            SET Name = :name, Email = :email, Title = :title, Phone = :phone,
                last_audited_at = datetime('now'), audit_flag = :flag
            WHERE IDIR = :idir
        ");
        $stmt->execute([
            ':idir' => 'TEST001',
            ':name' => 'Updated Name',
            ':email' => 'updated@gov.bc.ca',
            ':title' => 'New Title',
            ':phone' => '250/555-0000',
            ':flag' => null,
        ]);

        $person = $this->db->query("SELECT * FROM people WHERE IDIR = 'TEST001'")->fetch();
        $this->assertEquals('Updated Name', $person['Name']);
        $this->assertEquals('updated@gov.bc.ca', $person['Email']);
        $this->assertEquals('New Title', $person['Title']);
        $this->assertNotNull($person['last_audited_at']);
        $this->assertNull($person['audit_flag']);
    }

    public function testFlaggedCountQuery(): void
    {
        $this->db->exec("UPDATE people SET audit_flag = 'not_found' WHERE IDIR = 'TEST001'");
        $this->db->exec("UPDATE people SET audit_flag = 'not_found' WHERE IDIR = 'TEST002'");

        $flagged = $this->db->query("SELECT COUNT(*) FROM people WHERE audit_flag IS NOT NULL")->fetchColumn();
        $this->assertEquals(2, $flagged);
    }
}
