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
        $this->assertSame('TEST001', $row['idir']);
        $this->assertSame(1, (int)$row['person_id']);
    }

    public function testAddPartnerContactDropsUnknownRole(): void
    {
        addPartnerContact($this->db, 50, ['name' => 'No Role', 'role' => 'Director']);
        $row = $this->db->query("SELECT role FROM partner_contacts WHERE name = 'No Role'")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('', $row['role']);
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
        $this->assertSame('TEST002', $row['idir']);
        $this->assertSame(2, (int)$row['person_id'], 'person_id must be recomputed from the new IDIR');
    }

    public function testUpdatePartnerContactClearsPersonIdForUnknownIdir(): void
    {
        $id = $this->insertContact(50, 'Internal', 'TEST001', 1);
        updatePartnerContact($this->db, 50, $id, ['name' => 'Internal', 'idir' => 'nobody']);
        $row = $this->fetchContact($id);
        $this->assertNull($row['person_id']);
    }

    public function testUpdatePartnerContactDropsUnknownRole(): void
    {
        $id = $this->insertContact(50, 'X', '', null, 'CLP Admin');
        updatePartnerContact($this->db, 50, $id, ['name' => 'X', 'role' => 'Whatever']);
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
}
