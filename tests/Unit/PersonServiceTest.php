<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/person_service.php';

class PersonServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    private function fetchPerson(int $id): ?array
    {
        $stmt = $this->db->prepare("SELECT id, IDIR, Name FROM people WHERE id = ?");
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function testRenameUpdatesPeopleIdir(): void
    {
        $result = renamePersonIdir($this->db, 1, 'TEST001A', 'TEST002');
        $this->assertSame('success', $result['type']);
        $this->assertSame('TEST001', $result['old_idir']);
        $this->assertSame('TEST001A', $result['new_idir']);

        $person = $this->fetchPerson(1);
        $this->assertSame('TEST001A', $person['IDIR']);
    }

    public function testRenameCascadesToCoursesCourseOwnerAndRequestedBy(): void
    {
        $this->db->exec("UPDATE courses SET CourseOwner = 'TEST001', RequestedBy = 'TEST001' WHERE CourseID = 'COURSE001'");
        $this->db->exec("UPDATE courses SET CourseOwner = 'OTHER999', RequestedBy = 'OTHER999' WHERE CourseID = 'COURSE002'");

        $result = renamePersonIdir($this->db, 1, 'TEST001A', 'TEST002');
        $this->assertSame('success', $result['type']);

        $row = $this->db->query("SELECT CourseOwner, RequestedBy FROM courses WHERE CourseID = 'COURSE001'")->fetch();
        $this->assertSame('TEST001A', $row['CourseOwner']);
        $this->assertSame('TEST001A', $row['RequestedBy']);

        $row = $this->db->query("SELECT CourseOwner, RequestedBy FROM courses WHERE CourseID = 'COURSE002'")->fetch();
        $this->assertSame('OTHER999', $row['CourseOwner']);
        $this->assertSame('OTHER999', $row['RequestedBy']);
    }

    public function testRenameCascadesToClassesRequestedByAndShipper(): void
    {
        $this->db->exec("UPDATE classes SET RequestedBy = 'TEST001', Shipper = 'TEST001' WHERE ClassID = 'CLASS001'");
        $this->db->exec("UPDATE classes SET RequestedBy = 'OTHER999', Shipper = 'OTHER999' WHERE ClassID = 'CLASS002'");

        renamePersonIdir($this->db, 1, 'TEST001A', 'TEST002');

        $row = $this->db->query("SELECT RequestedBy, Shipper FROM classes WHERE ClassID = 'CLASS001'")->fetch();
        $this->assertSame('TEST001A', $row['RequestedBy']);
        $this->assertSame('TEST001A', $row['Shipper']);

        $row = $this->db->query("SELECT RequestedBy, Shipper FROM classes WHERE ClassID = 'CLASS002'")->fetch();
        $this->assertSame('OTHER999', $row['RequestedBy']);
        $this->assertSame('OTHER999', $row['Shipper']);
    }

    public function testRenameUpdatesPartnerContactsForLinkedPerson(): void
    {
        $this->db->exec("INSERT INTO partners (id, name) VALUES (1, 'Test Partner')");
        $this->db->exec("INSERT INTO partner_contacts (partner_id, idir, person_id, name) VALUES (1, 'TEST001', 1, 'Internal Contact')");
        $this->db->exec("INSERT INTO partner_contacts (partner_id, idir, person_id, name) VALUES (1, 'TEST001', NULL, 'External Contact')");

        renamePersonIdir($this->db, 1, 'TEST001A', 'TEST002');

        $internal = $this->db->query("SELECT idir FROM partner_contacts WHERE name = 'Internal Contact'")->fetchColumn();
        $external = $this->db->query("SELECT idir FROM partner_contacts WHERE name = 'External Contact'")->fetchColumn();
        $this->assertSame('TEST001A', $internal);
        $this->assertSame('TEST001', $external);
    }

    public function testRenameCascadeIsCaseInsensitive(): void
    {
        $this->db->exec("UPDATE courses SET CourseOwner = 'test001' WHERE CourseID = 'COURSE001'");

        renamePersonIdir($this->db, 1, 'TEST001A', 'TEST002');

        $owner = $this->db->query("SELECT CourseOwner FROM courses WHERE CourseID = 'COURSE001'")->fetchColumn();
        $this->assertSame('TEST001A', $owner);
    }

    public function testRenameDoesNotRewriteAuditLogActor(): void
    {
        $this->db->exec("INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor) VALUES ('change', 'people', 'TEST001', 'update', 'TEST001')");

        renamePersonIdir($this->db, 1, 'TEST001A', 'TEST002');

        $count = $this->db->query("SELECT COUNT(*) FROM audit_log WHERE actor = 'TEST001'")->fetchColumn();
        $this->assertGreaterThan(0, (int)$count, 'Historical audit_log.actor rows must remain unchanged');
    }

    public function testRenameWritesExplicitAuditEvent(): void
    {
        renamePersonIdir($this->db, 1, 'TEST001A', 'TEST002');

        $row = $this->db->query("SELECT actor, entity_id, context_json FROM audit_log WHERE action = 'rename_idir' ORDER BY id DESC LIMIT 1")->fetch();
        $this->assertNotFalse($row, 'rename_idir audit row must be written');
        $this->assertSame('TEST002', $row['actor']);
        $this->assertSame('1', (string)$row['entity_id']);
        $context = json_decode($row['context_json'], true);
        $this->assertSame('TEST001', $context['old']);
        $this->assertSame('TEST001A', $context['new']);
    }

    public function testRenameRejectsDuplicateIdirCaseInsensitive(): void
    {
        $result = renamePersonIdir($this->db, 1, 'test002', 'TEST002');
        $this->assertSame('danger', $result['type']);

        $person = $this->fetchPerson(1);
        $this->assertSame('TEST001', $person['IDIR'], 'IDIR must not change on validation failure');
    }

    public function testRenameRejectsEmptyIdir(): void
    {
        $result = renamePersonIdir($this->db, 1, '', 'TEST002');
        $this->assertSame('danger', $result['type']);
        $this->assertSame('TEST001', $this->fetchPerson(1)['IDIR']);
    }

    public function testRenameRejectsInvalidFormat(): void
    {
        $result = renamePersonIdir($this->db, 1, 'has spaces', 'TEST002');
        $this->assertSame('danger', $result['type']);
        $this->assertSame('TEST001', $this->fetchPerson(1)['IDIR']);
    }

    public function testRenameRejectsNoOpSameIdir(): void
    {
        $result = renamePersonIdir($this->db, 1, 'TEST001', 'TEST002');
        $this->assertSame('danger', $result['type']);
    }

    public function testRenameRejectsUnknownPerson(): void
    {
        $result = renamePersonIdir($this->db, 9999, 'NEWIDIR', 'TEST002');
        $this->assertSame('danger', $result['type']);
    }

    public function testRenameRollsBackOnFailure(): void
    {
        $this->db->exec("UPDATE courses SET CourseOwner = 'TEST001' WHERE CourseID = 'COURSE001'");

        $result = renamePersonIdir($this->db, 1, 'test002', 'TEST002');
        $this->assertSame('danger', $result['type']);

        $owner = $this->db->query("SELECT CourseOwner FROM courses WHERE CourseID = 'COURSE001'")->fetchColumn();
        $this->assertSame('TEST001', $owner, 'Cascade must roll back when validation rejects the rename');
    }
}
