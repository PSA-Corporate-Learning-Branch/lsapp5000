<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;
use PDO;

class PartnerContactsPersonIdTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->db->exec("INSERT INTO partners (id, name, slug, status) VALUES (50, 'Pilot Partner', 'pilot', 'active')");
    }

    public function testSchemaHasPersonId(): void
    {
        $cols = $this->db->query("PRAGMA table_info(partner_contacts)")->fetchAll(PDO::FETCH_ASSOC);
        $byName = [];
        foreach ($cols as $c) {
            $byName[$c['name']] = $c;
        }
        $this->assertArrayHasKey('person_id', $byName);
        $this->assertSame('INTEGER', strtoupper($byName['person_id']['type']));
    }

    public function testInsertWithKnownIdirPopulatesPersonId(): void
    {
        // Simulates the partners/index.php INSERT flow with a TEST001 contact
        $this->db->exec("
            INSERT INTO partner_contacts (partner_id, name, email, title, idir, person_id, added_at)
            VALUES (50, 'Test One', 'test1@example.com', 'Lead', 'TEST001',
                (SELECT id FROM people WHERE IDIR = 'TEST001' COLLATE NOCASE),
                datetime('now', 'localtime'))
        ");

        $row = $this->db->query("SELECT idir, person_id FROM partner_contacts WHERE name = 'Test One'")->fetch();
        $this->assertSame('TEST001', $row['idir']);
        $this->assertSame(1, (int)$row['person_id']);
    }

    public function testInsertWithUnknownIdirLeavesPersonIdNull(): void
    {
        // External contact who doesn't have a row in people — person_id stays NULL
        $this->db->exec("
            INSERT INTO partner_contacts (partner_id, name, email, title, idir, person_id, added_at)
            VALUES (50, 'External Person', 'ext@example.com', 'Director', 'externaluser',
                (SELECT id FROM people WHERE IDIR = 'externaluser' COLLATE NOCASE),
                datetime('now', 'localtime'))
        ");

        $row = $this->db->query("SELECT idir, person_id FROM partner_contacts WHERE name = 'External Person'")->fetch();
        $this->assertSame('externaluser', $row['idir']);
        $this->assertNull($row['person_id']);
    }

    public function testAuditCapturesPersonId(): void
    {
        $this->db->exec("DELETE FROM audit_log WHERE entity_type = 'partner_contacts'");

        $this->db->exec("
            INSERT INTO partner_contacts (partner_id, name, email, title, idir, person_id, added_at)
            VALUES (50, 'Audit Probe', 'probe@example.com', 'Audit', 'TEST002',
                (SELECT id FROM people WHERE IDIR = 'TEST002' COLLATE NOCASE),
                datetime('now', 'localtime'))
        ");

        $row = $this->db->query("
            SELECT context_json FROM audit_log
            WHERE entity_type = 'partner_contacts' AND action = 'insert'
            ORDER BY id DESC LIMIT 1
        ")->fetch();

        $ctx = json_decode($row['context_json'], true);
        $this->assertSame('TEST002', $ctx['idir']);
        $this->assertSame(2, $ctx['person_id']);
    }

    public function testJoinViaPersonIdResolves(): void
    {
        $this->db->exec("
            INSERT INTO partner_contacts (partner_id, name, email, title, idir, person_id, added_at)
            VALUES (50, 'Test Join', 'join@example.com', 'Lead', 'TEST003',
                (SELECT id FROM people WHERE IDIR = 'TEST003' COLLATE NOCASE),
                datetime('now', 'localtime'))
        ");

        $row = $this->db->query("
            SELECT pc.name AS contact_name, p.IDIR AS person_idir
            FROM partner_contacts pc
            JOIN people p ON p.id = pc.person_id
            WHERE pc.name = 'Test Join'
        ")->fetch();

        $this->assertSame('Test Join', $row['contact_name']);
        $this->assertSame('TEST003', $row['person_idir']);
    }
}
