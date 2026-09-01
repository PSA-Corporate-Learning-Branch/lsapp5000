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

        $sr = $this->db->query("SELECT * FROM classes_changes WHERE class_id = 'CLASS001'")->fetch();
        $this->assertSame('Date', $sr['request_type']);
        $this->assertSame('Please reschedule', $sr['request']);
        $this->assertSame('Pending', $sr['status']);
        $this->assertSame(1, (int)$sr['requested_by_person_id']);
    }

    public function testCreateServiceRequestInvalidType(): void
    {
        $result = createServiceRequest($this->db, 'CLASS001', 'Invalid', 'Text', 'TEST001', '');
        $this->assertSame('', $result['message']);
        $this->assertSame('', $result['type']);
        $count = (int)$this->db->query("SELECT COUNT(*) FROM classes_changes WHERE class_id = 'CLASS001'")->fetchColumn();
        $this->assertSame(0, $count);
    }

    public function testCreateServiceRequestEmptyText(): void
    {
        $result = createServiceRequest($this->db, 'CLASS001', 'Cancel', '', 'TEST001', '');
        $this->assertSame('', $result['message']);
        $this->assertSame('', $result['type']);
        $count = (int)$this->db->query("SELECT COUNT(*) FROM classes_changes WHERE class_id = 'CLASS001'")->fetchColumn();
        $this->assertSame(0, $count);
    }

    public function testCompleteServiceRequest(): void
    {
        createServiceRequest($this->db, 'CLASS001', 'Other', 'Help needed', 'TEST001', '');
        $sr = $this->db->query("SELECT id FROM classes_changes WHERE class_id = 'CLASS001'")->fetch();

        $result = completeServiceRequest($this->db, 'CLASS001', $sr['id'], 'Done', 'TEST002');
        $this->assertSame('Service request marked complete.', $result['message']);

        $updated = $this->db->prepare("SELECT status, completed_by_person_id FROM classes_changes WHERE id = ?");
        $updated->execute([$sr['id']]);
        $row = $updated->fetch();
        $this->assertSame('Completed', $row['status']);
        $this->assertSame(2, (int)$row['completed_by_person_id']);
    }

    public function testDeleteServiceRequest(): void
    {
        createServiceRequest($this->db, 'CLASS001', 'Venue', 'Wrong room', 'TEST001', '');
        $sr = $this->db->query("SELECT id FROM classes_changes WHERE class_id = 'CLASS001'")->fetch();

        $result = deleteServiceRequest($this->db, 'CLASS001', $sr['id']);
        $this->assertSame('Service request deleted.', $result['message']);

        $count = $this->db->query("SELECT COUNT(*) FROM classes_changes WHERE class_id = 'CLASS001'")->fetchColumn();
        $this->assertSame(0, (int)$count);
    }

    // ── Notes ────────────────────────────────────────────────────────────

    public function testCreateClassNote(): void
    {
        $result = createClassNote($this->db, 'CLASS001', 'A class note', 'TEST001');
        $this->assertSame('Note added.', $result['message']);

        $note = $this->db->query("SELECT note, noted_by_person_id FROM classes_notes WHERE class_id = 'CLASS001'")->fetch();
        $this->assertSame('A class note', $note['note']);
        $this->assertSame(1, (int)$note['noted_by_person_id']);
    }

    public function testCreateClassNoteEmptyReturnsEmpty(): void
    {
        $result = createClassNote($this->db, 'CLASS001', '', 'TEST001');
        $this->assertSame('', $result['message']);
    }

    public function testDeleteClassNote(): void
    {
        createClassNote($this->db, 'CLASS001', 'To delete', 'TEST001');
        $note = $this->db->query("SELECT id FROM classes_notes WHERE class_id = 'CLASS001'")->fetch();

        $result = deleteClassNote($this->db, 'CLASS001', $note['id']);
        $this->assertSame('Note deleted.', $result['message']);
    }

    // ── Facilitator / Assigned List ──────────────────────────────────────

    private function classFacilitatorIdirs(string $classId): array
    {
        $stmt = $this->db->prepare(
            "SELECT p.IDIR FROM classes_people cp JOIN people p ON p.id = cp.person_id"
            . " WHERE cp.class_id = ? AND cp.role = 'Facilitator' AND cp.ended_at IS NULL"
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

    /**
     * #486 added a distinct message when the row was already there. Without it the
     * picker said "Facilitator added." for a no-op, which reads as a successful
     * second assignment.
     */
    public function testAddingTheSameFacilitatorTwiceSaysNothingHappened(): void
    {
        updateClassIdirList($this->db, 'CLASS001', 'Facilitating', 'TEST001', 'add');

        $result = updateClassIdirList($this->db, 'CLASS001', 'Facilitating', 'TEST001', 'add');
        $this->assertSame('Facilitator already added.', $result['message']);
        $this->assertSame('warning', $result['type']);
    }

    /**
     * The other half of the same problem: a remove that matched no row still
     * reported "Facilitator removed." A stale htmx fragment, or two people acting
     * on the same class, both land here.
     */
    public function testRemovingSomeoneWhoIsNotAFacilitatorSaysNothingHappened(): void
    {
        updateClassIdirList($this->db, 'CLASS001', 'Facilitating', 'TEST001', 'add');

        $result = updateClassIdirList($this->db, 'CLASS001', 'Facilitating', 'TEST002', 'remove');
        $this->assertSame('That person was not a facilitator on this class.', $result['message']);

        // and the real facilitator is untouched
        $this->assertContains('TEST001', $this->classFacilitatorIdirs('CLASS001'));
    }

    public function testRemovingSomeoneWhoIsNotTheAssignedAdminSaysNothingHappened(): void
    {
        updateClassIdirList($this->db, 'CLASS001', 'Assigned', 'TEST001', 'add');

        $result = updateClassIdirList($this->db, 'CLASS001', 'Assigned', 'TEST002', 'remove');
        $this->assertSame('That person was not the assigned admin for this class.', $result['message']);

        $stillAssigned = $this->db->query(
            "SELECT assigned_person_id FROM classes WHERE class_id = 'CLASS001'"
        )->fetchColumn();
        $this->assertSame(1, (int)$stillAssigned, 'the real assigned admin was cleared');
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

    public function testAddFacilitatorAcceptsPersonId(): void
    {
        // #108: the picker submits a people.id rather than an idir.
        $result = updateClassIdirList($this->db, 'CLASS001', 'Facilitating', '1', 'add');
        $this->assertSame('Facilitator added.', $result['message']);
        $this->assertContains('TEST001', $this->classFacilitatorIdirs('CLASS001'));
    }

    public function testAddFacilitatorUnknownTokenReturnsNotFound(): void
    {
        $result = updateClassIdirList($this->db, 'CLASS001', 'Facilitating', 'NOBODY', 'add');
        $this->assertSame('Person not found.', $result['message']);
        $this->assertSame('danger', $result['type']);
    }

    public function testAddExternalFacilitatorViaShellPerson(): void
    {
        // #108: external facilitators are created as shell people rows and then
        // assigned by their new people.id.
        $extId = findOrCreateExternalPerson($this->db, 'Outside Expert', 'expert@vendor.com', 'TEST002');
        $result = updateClassIdirList($this->db, 'CLASS001', 'Facilitating', (string)$extId, 'add');
        $this->assertSame('Facilitator added.', $result['message']);

        $row = $this->db->query(
            "SELECT p.is_external FROM classes_people cp JOIN people p ON p.id = cp.person_id
             WHERE cp.class_id = 'CLASS001' AND cp.person_id = $extId"
        )->fetch();
        $this->assertNotFalse($row, 'external facilitator should be assigned');
        $this->assertSame(1, (int)$row['is_external']);
    }

    // ── setClassFacilitators (multi-picker) ──────────────────────────────────

    public function testSetClassFacilitatorsAcceptsPeopleIdArray(): void
    {
        // The multi-picker submits Facilitating[] = people.ids. (#108)
        setClassFacilitators($this->db, 'CLASS001', ['2', '3']);
        $ids = $this->db->query(
            "SELECT person_id FROM classes_people WHERE class_id = 'CLASS001' AND role = 'Facilitator' ORDER BY person_id"
        )->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame([2, 3], array_map('intval', $ids));
    }

    public function testSetClassFacilitatorsStillAcceptsLegacyIdirString(): void
    {
        // The claim path / seed still pass a space-separated idir string.
        setClassFacilitators($this->db, 'CLASS001', 'TEST002 TEST003');
        $count = (int) $this->db->query(
            "SELECT COUNT(*) FROM classes_people WHERE class_id = 'CLASS001' AND role = 'Facilitator'"
        )->fetchColumn();
        $this->assertSame(2, $count);
    }

    public function testSetClassFacilitatorsDedupesAndSkipsBlanks(): void
    {
        setClassFacilitators($this->db, 'CLASS001', ['2', '', '2', '3']);
        $ids = $this->db->query(
            "SELECT person_id FROM classes_people WHERE class_id = 'CLASS001' AND role = 'Facilitator' ORDER BY person_id"
        )->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame([2, 3], array_map('intval', $ids));
    }

    public function testSetClassFacilitatorsEmptyArrayClears(): void
    {
        setClassFacilitators($this->db, 'CLASS001', ['2']);
        setClassFacilitators($this->db, 'CLASS001', []);
        $count = (int) $this->db->query(
            "SELECT COUNT(*) FROM classes_people WHERE class_id = 'CLASS001' AND role = 'Facilitator'"
        )->fetchColumn();
        $this->assertSame(0, $count);
    }
}
