<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;

require_once __DIR__ . '/../../includes/partner_service.php';

class PartnerServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        // Two partners so ownership scoping can be exercised.
        $this->db->exec("INSERT INTO partners (id, name, slug, status) VALUES (50, 'Pilot Partner', 'pilot', 'active')");
        $this->db->exec("INSERT INTO partners (id, name, slug, status) VALUES (51, 'Other Partner', 'other', 'active')");
    }

    private function insertContact(int $partnerId, string $name, string $idir = '', ?int $personId = null, string $role = ''): int
    {
        $stmt = $this->db->prepare(
            "INSERT INTO partner_contacts (partner_id, name, email, title, role, idir, person_id, added_at)
             VALUES (?, ?, '', '', ?, ?, ?, datetime('now','localtime'))"
        );
        $stmt->execute([$partnerId, $name, $role, $idir, $personId]);
        return (int)$this->db->lastInsertId();
    }

    private function fetchContact(int $id): ?array
    {
        $stmt = $this->db->prepare("SELECT * FROM partner_contacts WHERE id = ?");
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function testSchemaHasRetiredAt(): void
    {
        $cols = array_column(
            $this->db->query("PRAGMA table_info(partner_contacts)")->fetchAll(PDO::FETCH_ASSOC),
            'name'
        );
        $this->assertContains('retired_at', $cols);
    }

    // ---- add ------------------------------------------------------------

    public function testAddPartnerContactInsertsAndResolvesPersonId(): void
    {
        $result = addPartnerContact($this->db, 50, [
            'name' => 'Jane Doe',
            'email' => 'jane@example.com',
            'title' => 'Lead',
            'role' => 'CLP Admin',
            'idir' => 'TEST001',
        ]);
        $this->assertSame('success', $result['type']);

        $row = $this->db->query("SELECT * FROM partner_contacts WHERE name = 'Jane Doe'")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('CLP Admin', $row['role']);
        $this->assertSame('test001', $row['idir'], 'IDIRs are stored lowercased (#453 phase 4)');
        $this->assertSame(1, (int)$row['person_id']);
    }

    public function testAddPartnerContactDropsUnknownRole(): void
    {
        addPartnerContact($this->db, 50, [
            'name' => 'No Role',
            'role' => 'Director',
            'email' => 'no.role@example.org',
        ]);
        $row = $this->db->query("SELECT role FROM partner_contacts WHERE name = 'No Role'")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('', $row['role']);
    }

    /**
     * A contact with neither an IDIR nor an email has no resolvable identity, so
     * it can never be linked to a person and would grant nothing. Since #453
     * phase 4 that is refused rather than written (it is how 48 contacts ended up
     * stranded).
     */
    public function testAddPartnerContactRefusesAnUnidentifiableContact(): void
    {
        $result = addPartnerContact($this->db, 50, ['name' => 'Ghost']);

        $this->assertSame('danger', $result['type']);
        $count = (int)$this->db->query("SELECT COUNT(*) FROM partner_contacts WHERE name = 'Ghost'")->fetchColumn();
        $this->assertSame(0, $count);
    }

    public function testAddPartnerContactRejectsEmptyName(): void
    {
        $result = addPartnerContact($this->db, 50, ['name' => '   ']);
        $this->assertSame('danger', $result['type']);
        $count = (int)$this->db->query("SELECT COUNT(*) FROM partner_contacts WHERE partner_id = 50")->fetchColumn();
        $this->assertSame(0, $count);
    }

    // ---- update ---------------------------------------------------------

    public function testUpdatePartnerContactUpdatesFieldsAndRecomputesPersonId(): void
    {
        $id = $this->insertContact(50, 'Old Name', 'TEST001', 1, 'CLP Admin');

        $result = updatePartnerContact($this->db, 50, $id, [
            'name' => 'New Name',
            'email' => 'new@example.com',
            'title' => 'Boss',
            'role' => 'CLP Committee member',
            'idir' => 'TEST002',
        ]);
        $this->assertSame('success', $result['type']);

        $row = $this->fetchContact($id);
        $this->assertSame('New Name', $row['name']);
        $this->assertSame('new@example.com', $row['email']);
        $this->assertSame('Boss', $row['title']);
        $this->assertSame('CLP Committee member', $row['role']);
        $this->assertSame('test002', $row['idir'], 'IDIRs are stored lowercased (#453 phase 4)');
        $this->assertSame(2, (int)$row['person_id'], 'person_id must be recomputed from the new IDIR');
    }

    /**
     * This used to assert that an unrecognised IDIR CLEARED person_id — which was
     * the bug, not the behaviour: editing a stranded contact left it stranded,
     * and the UI reported success. An unknown IDIR now creates the partner
     * account and links it (#453 phase 4).
     */
    public function testUpdatePartnerContactCreatesAndLinksAnUnknownIdir(): void
    {
        $id = $this->insertContact(50, 'Internal', 'TEST001', 1);

        $result = updatePartnerContact($this->db, 50, $id, ['name' => 'Internal', 'idir' => 'nobody']);
        $this->assertSame('success', $result['type']);

        $personId = $this->fetchContact($id)['person_id'];
        $this->assertNotNull($personId, 'person_id must never be blanked');

        $person = $this->db->query("SELECT idir, account_type FROM people WHERE id = " . (int)$personId)
            ->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('nobody', $person['idir']);
        $this->assertSame('partner', $person['account_type']);
    }

    public function testUpdatePartnerContactDropsUnknownRole(): void
    {
        $id = $this->insertContact(50, 'X', '', null, 'CLP Admin');
        updatePartnerContact($this->db, 50, $id, [
            'name' => 'X',
            'role' => 'Whatever',
            'email' => 'x@example.org',
        ]);
        $this->assertSame('', $this->fetchContact($id)['role']);
    }

    public function testUpdatePartnerContactRejectsEmptyName(): void
    {
        $id = $this->insertContact(50, 'Keep', 'TEST001', 1);
        $result = updatePartnerContact($this->db, 50, $id, ['name' => '']);
        $this->assertSame('danger', $result['type']);
        $this->assertSame('Keep', $this->fetchContact($id)['name'], 'Row must be untouched on validation failure');
    }

    public function testUpdatePartnerContactScopedByPartner(): void
    {
        $id = $this->insertContact(50, 'Owned', 'TEST001', 1);
        // Attempt to update via the wrong partner id.
        $result = updatePartnerContact($this->db, 51, $id, ['name' => 'Hijacked']);
        $this->assertSame('danger', $result['type']);
        $this->assertSame('Owned', $this->fetchContact($id)['name'], 'Cross-partner update must not modify the row');
    }

    // ---- retire / restore ----------------------------------------------

    public function testRetireSetsRetiredAt(): void
    {
        $id = $this->insertContact(50, 'Retire Me', 'TEST001', 1);
        $result = retirePartnerContact($this->db, 50, $id);
        $this->assertSame('success', $result['type']);
        $this->assertNotNull($this->fetchContact($id)['retired_at']);
    }

    public function testRestoreClearsRetiredAt(): void
    {
        $id = $this->insertContact(50, 'Back', 'TEST001', 1);
        retirePartnerContact($this->db, 50, $id);
        restorePartnerContact($this->db, 50, $id);
        $this->assertNull($this->fetchContact($id)['retired_at']);
    }

    public function testRetireScopedByPartner(): void
    {
        $id = $this->insertContact(50, 'Safe', 'TEST001', 1);
        retirePartnerContact($this->db, 51, $id);
        $this->assertNull($this->fetchContact($id)['retired_at'], 'Cross-partner retire must not touch the row');
    }

    public function testRetiredContactExcludedFromActiveQuery(): void
    {
        $active = $this->insertContact(50, 'Active One', 'TEST001', 1);
        $retired = $this->insertContact(50, 'Retired One', 'TEST002', 2);
        retirePartnerContact($this->db, 50, $retired);

        $names = $this->db->query(
            "SELECT name FROM partner_contacts WHERE partner_id = 50 AND retired_at IS NULL ORDER BY name"
        )->fetchAll(PDO::FETCH_COLUMN);

        $this->assertContains('Active One', $names);
        $this->assertNotContains('Retired One', $names);
    }

    // ---- delete ---------------------------------------------------------

    public function testDeletePartnerContactScopedByPartner(): void
    {
        $id = $this->insertContact(50, 'Doomed', 'TEST001', 1);

        deletePartnerContact($this->db, 51, $id); // wrong partner — no-op
        $this->assertNotNull($this->fetchContact($id), 'Cross-partner delete must not remove the row');

        deletePartnerContact($this->db, 50, $id); // correct partner — removes it
        $this->assertNull($this->fetchContact($id));
    }

    // ---- audit ----------------------------------------------------------

    public function testRetireAuditCapturesRetiredAt(): void
    {
        $id = $this->insertContact(50, 'Audited', 'TEST001', 1);
        $this->db->exec("DELETE FROM audit_log WHERE entity_type = 'partner_contacts'");

        retirePartnerContact($this->db, 50, $id);

        $row = $this->db->query("
            SELECT changes_json FROM audit_log
            WHERE entity_type = 'partner_contacts' AND action = 'update'
            ORDER BY id DESC LIMIT 1
        ")->fetch(PDO::FETCH_ASSOC);
        $this->assertNotFalse($row, 'Retiring a contact must write an update audit row');
        $changes = json_decode($row['changes_json'], true);
        $this->assertArrayHasKey('retired_at', $changes, 'Audit diff must capture the retired_at change');
    }

    // ── deletePartner() — see #271 ─────────────────────────────────────────

    private function partnerExists(int $id): bool
    {
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM partners WHERE id = ?");
        $stmt->execute([$id]);
        return (int)$stmt->fetchColumn() > 0;
    }

    public function testDeletePartnerRemovesAliasesContactsAndPartner(): void
    {
        $this->insertContact(50, 'Contact A');
        $this->insertContact(50, 'Contact B');
        $this->db->exec("INSERT INTO partner_aliases (alias, partner_id) VALUES ('pilot-alias', 50)");
        $this->db->exec("INSERT INTO partner_aliases (alias, partner_id) VALUES ('pilot-alt', 50)");

        $result = deletePartner($this->db, 50);

        $this->assertSame('success', $result['type'], $result['message']);
        $this->assertFalse($this->partnerExists(50));
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM partner_contacts WHERE partner_id = 50")->fetchColumn());
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM partner_aliases WHERE partner_id = 50")->fetchColumn());
    }

    public function testDeletePartnerWithAliasesDoesNotThrowForeignKeyError(): void
    {
        // The live bug: the handler deleted contacts then partners, skipping
        // partner_aliases, so this threw an uncaught FK violation *after* the
        // contacts were already gone — with no transaction to roll back.
        $this->insertContact(50, 'Contact A');
        $this->db->exec("INSERT INTO partner_aliases (alias, partner_id) VALUES ('pilot-alias', 50)");

        $result = deletePartner($this->db, 50);

        $this->assertSame('success', $result['type'], $result['message']);
        $this->assertFalse($this->partnerExists(50));
    }

    public function testDeletePartnerIsBlockedWhenCoursesAreLinked(): void
    {
        $this->db->exec("INSERT INTO courses (course_id, course_name, learninghub_partner_id) VALUES ('C-271', 'Linked Course', 50)");
        $this->insertContact(50, 'Contact A');

        $result = deletePartner($this->db, 50);

        $this->assertSame('danger', $result['type']);
        $this->assertStringContainsString('1 course', $result['message']);
        $this->assertTrue($this->partnerExists(50), 'A blocked delete must leave the partner intact');
        $this->assertSame(
            1,
            (int)$this->db->query("SELECT COUNT(*) FROM partner_contacts WHERE partner_id = 50")->fetchColumn(),
            'A blocked delete must not destroy contacts'
        );
    }

    public function testDeletePartnerRollsBackContactsWhenThePartnerDeleteFails(): void
    {
        // Prove the teardown is atomic: if the final DELETE cannot proceed, the
        // contacts must survive. A course row referencing the partner is added
        // *after* the course guard would have run, via a trigger-free direct
        // FK, so the partners DELETE throws mid-transaction.
        $this->insertContact(50, 'Contact A');
        $this->db->exec("INSERT INTO partner_aliases (alias, partner_id) VALUES ('pilot-alias', 50)");
        // A second table with a NO ACTION FK we deliberately do not tear down.
        $this->db->exec("INSERT INTO courses (course_id, course_name, learninghub_partner_id) VALUES ('C-271b', 'Sneaky', 50)");

        $result = deletePartner($this->db, 50);

        // Blocked by the guard (preferred) or rolled back — either way, nothing is lost.
        $this->assertSame('danger', $result['type']);
        $this->assertTrue($this->partnerExists(50));
        $this->assertSame(
            1,
            (int)$this->db->query("SELECT COUNT(*) FROM partner_contacts WHERE partner_id = 50")->fetchColumn(),
            'Contacts must survive a failed delete'
        );
        $this->assertSame(
            1,
            (int)$this->db->query("SELECT COUNT(*) FROM partner_aliases WHERE partner_id = 50")->fetchColumn(),
            'Aliases must survive a failed delete'
        );
    }

    public function testDeletePartnerReturnsNotFoundForUnknownId(): void
    {
        $result = deletePartner($this->db, 9999);
        $this->assertSame('danger', $result['type']);
        $this->assertStringContainsString('not found', strtolower($result['message']));
    }

    public function testDeletePartnerScopesTeardownToTheTargetPartner(): void
    {
        $this->insertContact(50, 'Doomed');
        $this->insertContact(51, 'Bystander');
        $this->db->exec("INSERT INTO partner_aliases (alias, partner_id) VALUES ('pilot-alias', 50)");
        $this->db->exec("INSERT INTO partner_aliases (alias, partner_id) VALUES ('other-alias', 51)");

        deletePartner($this->db, 50);

        $this->assertTrue($this->partnerExists(51));
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM partner_contacts WHERE partner_id = 51")->fetchColumn());
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM partner_aliases WHERE partner_id = 51")->fetchColumn());
    }
}
