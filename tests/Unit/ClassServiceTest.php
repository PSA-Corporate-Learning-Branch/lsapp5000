<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/class_service.php';

class ClassServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    // ── Service Requests ─────────────────────────────────────────────────

    public function testCreateServiceRequest(): void
    {
        $result = createServiceRequest($this->db, 'CLASS001', 'Date', 'Please reschedule', 'TEST001', '');
        $this->assertSame('Service request submitted.', $result['message']);
        $this->assertSame('success', $result['type']);

        $sr = $this->db->query("SELECT * FROM classes_changes WHERE ClassID = 'CLASS001'")->fetch();
        $this->assertSame('Date', $sr['RequestType']);
        $this->assertSame('Please reschedule', $sr['Request']);
        $this->assertSame('Pending', $sr['Status']);
    }

    public function testCreateServiceRequestInvalidType(): void
    {
        $result = createServiceRequest($this->db, 'CLASS001', 'Invalid', 'Text', 'TEST001', '');
        $this->assertSame('', $result['message']);
        $this->assertSame('', $result['type']);
        $count = (int)$this->db->query("SELECT COUNT(*) FROM classes_changes WHERE ClassID = 'CLASS001'")->fetchColumn();
        $this->assertSame(0, $count);
    }

    public function testCreateServiceRequestEmptyText(): void
    {
        $result = createServiceRequest($this->db, 'CLASS001', 'Cancel', '', 'TEST001', '');
        $this->assertSame('', $result['message']);
        $this->assertSame('', $result['type']);
        $count = (int)$this->db->query("SELECT COUNT(*) FROM classes_changes WHERE ClassID = 'CLASS001'")->fetchColumn();
        $this->assertSame(0, $count);
    }

    public function testCompleteServiceRequest(): void
    {
        createServiceRequest($this->db, 'CLASS001', 'Other', 'Help needed', 'TEST001', '');
        $sr = $this->db->query("SELECT creqID FROM classes_changes WHERE ClassID = 'CLASS001'")->fetch();

        $result = completeServiceRequest($this->db, 'CLASS001', $sr['creqID'], 'Done', 'TEST002');
        $this->assertSame('Service request marked complete.', $result['message']);

        $updated = $this->db->prepare("SELECT Status, CompletedBy FROM classes_changes WHERE creqID = ?");
        $updated->execute([$sr['creqID']]);
        $row = $updated->fetch();
        $this->assertSame('Completed', $row['Status']);
        $this->assertSame('TEST002', $row['CompletedBy']);
    }

    public function testDeleteServiceRequest(): void
    {
        createServiceRequest($this->db, 'CLASS001', 'Venue', 'Wrong room', 'TEST001', '');
        $sr = $this->db->query("SELECT creqID FROM classes_changes WHERE ClassID = 'CLASS001'")->fetch();

        $result = deleteServiceRequest($this->db, 'CLASS001', $sr['creqID']);
        $this->assertSame('Service request deleted.', $result['message']);

        $count = $this->db->query("SELECT COUNT(*) FROM classes_changes WHERE ClassID = 'CLASS001'")->fetchColumn();
        $this->assertSame(0, (int)$count);
    }

    // ── Notes ────────────────────────────────────────────────────────────

    public function testCreateClassNote(): void
    {
        $result = createClassNote($this->db, 'CLASS001', 'A class note', 'TEST001');
        $this->assertSame('Note added.', $result['message']);

        $note = $this->db->query("SELECT Note, NotedBy FROM classes_notes WHERE ClassID = 'CLASS001'")->fetch();
        $this->assertSame('A class note', $note['Note']);
        $this->assertSame('TEST001', $note['NotedBy']);
    }

    public function testCreateClassNoteEmptyReturnsEmpty(): void
    {
        $result = createClassNote($this->db, 'CLASS001', '', 'TEST001');
        $this->assertSame('', $result['message']);
    }

    public function testDeleteClassNote(): void
    {
        createClassNote($this->db, 'CLASS001', 'To delete', 'TEST001');
        $note = $this->db->query("SELECT creqID FROM classes_notes WHERE ClassID = 'CLASS001'")->fetch();

        $result = deleteClassNote($this->db, 'CLASS001', $note['creqID']);
        $this->assertSame('Note deleted.', $result['message']);
    }

    // ── Facilitator / Assigned List ──────────────────────────────────────

    private function classFacilitatorIdirs(string $classId): array
    {
        $stmt = $this->db->prepare(
            "SELECT p.IDIR FROM classes_people cp JOIN people p ON p.id = cp.person_id"
            . " WHERE cp.ClassID = ? AND cp.Role = 'Facilitator' AND cp.ended_at IS NULL"
        );
        $stmt->execute([$classId]);
        return $stmt->fetchAll(\PDO::FETCH_COLUMN);
    }

    public function testAddFacilitator(): void
    {
        $result = updateClassIdirList($this->db, 'CLASS001', 'Facilitating', 'TEST001', 'add');
        $this->assertSame('Facilitator added.', $result['message']);

        $this->assertContains('TEST001', $this->classFacilitatorIdirs('CLASS001'));
    }

    public function testAddFacilitatorNoDuplicate(): void
    {
        updateClassIdirList($this->db, 'CLASS001', 'Facilitating', 'TEST001', 'add');
        updateClassIdirList($this->db, 'CLASS001', 'Facilitating', 'TEST001', 'add');

        $idirs = $this->classFacilitatorIdirs('CLASS001');
        $this->assertSame(1, count(array_filter($idirs, fn($i) => $i === 'TEST001')));
    }

    public function testRemoveFacilitator(): void
    {
        updateClassIdirList($this->db, 'CLASS001', 'Facilitating', 'TEST001', 'add');
        updateClassIdirList($this->db, 'CLASS001', 'Facilitating', 'TEST002', 'add');

        $result = updateClassIdirList($this->db, 'CLASS001', 'Facilitating', 'TEST001', 'remove');
        $this->assertSame('Facilitator removed.', $result['message']);

        $idirs = $this->classFacilitatorIdirs('CLASS001');
        $this->assertNotContains('TEST001', $idirs);
        $this->assertContains('TEST002', $idirs);
    }

    public function testAddAssigned(): void
    {
        $result = updateClassIdirList($this->db, 'CLASS001', 'Assigned', 'TEST001', 'add');
        $this->assertSame('Admin assigned.', $result['message']);
    }

    public function testRemoveAssigned(): void
    {
        updateClassIdirList($this->db, 'CLASS001', 'Assigned', 'TEST001', 'add');
        $result = updateClassIdirList($this->db, 'CLASS001', 'Assigned', 'TEST001', 'remove');
        $this->assertSame('Admin removed.', $result['message']);
    }

    public function testInvalidFieldReturnsEmpty(): void
    {
        $result = updateClassIdirList($this->db, 'CLASS001', 'BadField', 'TEST001', 'add');
        $this->assertSame('', $result['message']);
    }
}
