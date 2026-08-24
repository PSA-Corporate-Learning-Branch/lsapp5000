<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;
use PDO;

/**
 * partner_contacts.person_id — the link the LearningHUB authorizes through.
 *
 * This file used to describe the dual-identity design: a contact carried its own
 * idir/name/email/title, and person_id was populated opportunistically with
 *
 *     (SELECT id FROM people WHERE idir = ? COLLATE NOCASE)
 *
 * One of its tests — testInsertWithUnknownIdirLeavesPersonIdNull — asserted that
 * an unrecognised IDIR *leaves person_id NULL*. That was not a specification, it
 * was the bug: hubGetUserPartners() and hubCanManagePartner() INNER JOIN people
 * on that column, so such a contact looked complete and granted nothing. It is
 * how 48 contacts, including CIRMO's administrator, were approved and locked
 * out (#453).

 * Since phase 3b the column is NOT NULL, the duplicated identity is gone, and
 * these pin what actually matters: the link exists, resolves, and is audited.
 */
class PartnerContactsPersonIdTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->db->exec("INSERT INTO partners (id, name, slug, status) VALUES (50, 'Link Partner', 'link-partner', 'active')");
    }

    private function addContact(int $personId, string $role = 'CLP Admin'): int
    {
        $this->db->prepare(
            "INSERT INTO partner_contacts (partner_id, person_id, role, added_at)
             VALUES (50, ?, ?, datetime('now', 'localtime'))"
        )->execute([$personId, $role]);

        return (int)$this->db->lastInsertId();
    }

    public function testPersonIdIsPresentAndNotNullable(): void
    {
        $byName = [];
        foreach ($this->db->query("PRAGMA table_info(partner_contacts)")->fetchAll(PDO::FETCH_ASSOC) as $col) {
            $byName[$col['name']] = $col;
        }

        $this->assertArrayHasKey('person_id', $byName);
        $this->assertSame('INTEGER', strtoupper($byName['person_id']['type']));
        $this->assertSame(1, (int)$byName['person_id']['notnull'], 'a contact must always resolve to a person');
    }

    /**
     * The exact query hubCanManagePartner() runs. If this returns zero the person
     * is locked out, whatever the contact row looks like — so it is the assertion
     * that would have caught the original bug.
     */
    public function testTheContactSatisfiesTheHubAuthorizationJoin(): void
    {
        $this->addContact(1);

        $stmt = $this->db->prepare(
            "SELECT COUNT(*) FROM partner_contacts pc
               INNER JOIN people pe ON pe.id = pc.person_id
              WHERE pc.partner_id = ? AND pe.idir = ? COLLATE NOCASE AND pc.retired_at IS NULL"
        );
        $stmt->execute([50, 'TEST001']);

        $this->assertSame(1, (int)$stmt->fetchColumn());
    }

    public function testRetiringAContactRevokesAuthorization(): void
    {
        $id = $this->addContact(1);
        $this->db->exec("UPDATE partner_contacts SET retired_at = datetime('now') WHERE id = $id");

        $stmt = $this->db->prepare(
            "SELECT COUNT(*) FROM partner_contacts pc
               INNER JOIN people pe ON pe.id = pc.person_id
              WHERE pc.partner_id = ? AND pe.idir = ? COLLATE NOCASE AND pc.retired_at IS NULL"
        );
        $stmt->execute([50, 'TEST001']);

        $this->assertSame(0, (int)$stmt->fetchColumn());
    }

    public function testAuditCapturesTheLinkAndTheRole(): void
    {
        $this->db->exec("DELETE FROM audit_log WHERE entity_type = 'partner_contacts'");
        $this->addContact(2, 'CLP Committee member');

        $row = $this->db->query("
            SELECT context_json FROM audit_log
            WHERE entity_type = 'partner_contacts' AND action = 'insert'
            ORDER BY id DESC LIMIT 1
        ")->fetch(PDO::FETCH_ASSOC);

        $this->assertNotFalse($row, 'an insert audit row must exist');
        $ctx = json_decode((string)$row['context_json'], true);

        $this->assertSame(2, (int)$ctx['person_id'], 'the audit must record who was linked');
        $this->assertSame(50, (int)$ctx['partner_id']);
        $this->assertSame('CLP Committee member', $ctx['role']);
        $this->assertArrayNotHasKey('name', $ctx, 'the dropped identity columns must be gone from the trigger too');
        $this->assertArrayNotHasKey('idir', $ctx);
    }

    public function testIdentityResolvesThroughTheJoin(): void
    {
        $this->addContact(1);

        $row = $this->db->query("
            SELECT pe.name AS person_name, pe.idir AS person_idir
            FROM partner_contacts pc
            INNER JOIN people pe ON pe.id = pc.person_id
            WHERE pc.partner_id = 50
        ")->fetch(PDO::FETCH_ASSOC);

        $this->assertSame('TEST001', $row['person_idir']);
        $this->assertNotSame('', (string)$row['person_name']);
    }
}
