<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

require_once __DIR__ . '/../../includes/scheduling_service.php';

class SchedulingServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->loadFixture('scheduling_data.sql');
    }

    // ── Term CRUD ────────────────────────────────────────────────────────

    public function testCreateSchedulingTerm(): void
    {
        $result = createSchedulingTerm($this->db, [
            'name' => 'New Term',
            'start_date' => '2027-01-01',
            'end_date' => '2027-04-30',
        ], 'TEST002');

        $this->assertSame('success', $result['type']);
        $this->assertNotNull($result['id']);

        $term = getSchedulingTerm($this->db, $result['id']);
        $this->assertSame('New Term', $term['name']);
        $this->assertSame('draft', $term['status']);
    }

    public function testCreateTermRequiresFields(): void
    {
        $result = createSchedulingTerm($this->db, ['name' => ''], 'TEST002');
        $this->assertSame('danger', $result['type']);
        $this->assertStringContainsString('required', $result['message']);
    }

    public function testUpdateSchedulingTerm(): void
    {
        $result = updateSchedulingTerm($this->db, 1, [
            'name' => 'Renamed Term',
            'start_date' => '2026-05-01',
            'end_date' => '2026-08-31',
            'notes' => 'Updated notes',
        ]);
        $this->assertSame('success', $result['type']);

        $term = getSchedulingTerm($this->db, 1);
        $this->assertSame('Renamed Term', $term['name']);
    }

    public function testDeleteDraftTerm(): void
    {
        $result = deleteSchedulingTerm($this->db, 1);
        $this->assertSame('success', $result['type']);
        $this->assertNull(getSchedulingTerm($this->db, 1));
    }

    public function testDeleteCascadesClasses(): void
    {
        deleteSchedulingTerm($this->db, 1);
        $count = $this->db->query("SELECT COUNT(*) FROM scheduling_classes WHERE term_id = 1")->fetchColumn();
        $this->assertSame(0, (int)$count);
    }

    public function testListTermsWithCounts(): void
    {
        $terms = listSchedulingTerms($this->db);
        $this->assertGreaterThanOrEqual(2, count($terms));

        $draftTerm = array_values(array_filter($terms, fn ($t) => $t['id'] == 1))[0];
        $this->assertSame(2, (int)$draftTerm['class_count']);
        $this->assertSame(2, (int)$draftTerm['assignment_count']);
    }

    // ── Status Transitions ───────────────────────────────────────────────

    public function testOpenDraftTerm(): void
    {
        $result = openTerm($this->db, 1);
        $this->assertSame('success', $result['type']);

        $term = getSchedulingTerm($this->db, 1);
        $this->assertSame('open', $term['status']);
    }

    public function testCannotOpenNonDraftTerm(): void
    {
        $result = openTerm($this->db, 2); // already open
        $this->assertSame('warning', $result['type']);
    }

    public function testFinalizeOpenTerm(): void
    {
        $result = finalizeTerm($this->db, 2);
        $this->assertSame('success', $result['type']);

        $term = getSchedulingTerm($this->db, 2);
        $this->assertSame('finalized', $term['status']);
    }

    public function testCannotFinalizeDraftTerm(): void
    {
        $result = finalizeTerm($this->db, 1);
        $this->assertSame('warning', $result['type']);
    }

    public function testCannotSubmitNonFinalizedTerm(): void
    {
        $result = submitTerm($this->db, 1, 'TEST002'); // draft
        $this->assertSame('warning', $result['type']);
    }

    public function testSubmitFinalizedTermCreatesClasses(): void
    {
        // Finalize term 2 (open) and confirm the facilitator
        finalizeTerm($this->db, 2);
        respondToAssignment($this->db, 3, 'confirmed', '', 'TEST001');

        $result = submitTerm($this->db, 2, 'TEST002');
        $this->assertSame('success', $result['type']);
        $this->assertSame(1, $result['count']);

        // Verify a real class was created
        $cls = $this->db->query(
            "SELECT * FROM classes WHERE Status = 'Requested' ORDER BY ClassID DESC LIMIT 1"
        )->fetch();
        $this->assertNotNull($cls);
        $this->assertSame('COURSE001', $cls['CourseID']);
        $this->assertSame('2026-09-07', $cls['StartDate']);
        $this->assertStringContainsString('TEST001', $cls['Facilitating']);

        // Verify term is now submitted
        $term = getSchedulingTerm($this->db, 2);
        $this->assertSame('submitted', $term['status']);
    }

    public function testCannotDeleteSubmittedTerm(): void
    {
        finalizeTerm($this->db, 2);
        submitTerm($this->db, 2, 'TEST002');

        $result = deleteSchedulingTerm($this->db, 2);
        $this->assertSame('danger', $result['type']);
    }

    // ── Class CRUD ───────────────────────────────────────────────────────

    public function testAddSchedulingClass(): void
    {
        $result = addSchedulingClass($this->db, 1, [
            'CourseID' => 'COURSE001',
            'start_date' => '2026-05-05',
            'start_time' => '09:00',
            'end_time' => '16:30',
            'time_slot' => 1,
            'platform' => 'Teams',
        ], 'TEST002');

        $this->assertSame('success', $result['type']);
        $this->assertNotNull($result['id']);
    }

    public function testAddClassRequiresCourseAndDate(): void
    {
        $result = addSchedulingClass($this->db, 1, [
            'CourseID' => '',
            'start_date' => '',
        ], 'TEST002');
        $this->assertSame('danger', $result['type']);
    }

    public function testDeleteSchedulingClass(): void
    {
        $result = deleteSchedulingClass($this->db, 1);
        $this->assertSame('success', $result['type']);

        $count = $this->db->query("SELECT COUNT(*) FROM scheduling_classes WHERE id = 1")->fetchColumn();
        $this->assertSame(0, (int)$count);
    }

    public function testDeleteClassCascadesAssignments(): void
    {
        deleteSchedulingClass($this->db, 1);
        $count = $this->db->query("SELECT COUNT(*) FROM scheduling_assignments WHERE scheduling_class_id = 1")->fetchColumn();
        $this->assertSame(0, (int)$count);
    }

    public function testGetClassesForWeek(): void
    {
        $classes = getSchedulingClassesForWeek($this->db, 1, '2026-05-04');
        $this->assertArrayHasKey('2026-05-04', $classes);
        $this->assertCount(1, $classes['2026-05-04'][1]); // slot 1
        $this->assertCount(1, $classes['2026-05-04'][2]); // slot 2
    }

    // ── Assignments ──────────────────────────────────────────────────────

    public function testAssignFacilitator(): void
    {
        $result = assignFacilitator($this->db, 2, 'TEST001', 'facilitator', 'TEST002');
        $this->assertSame('success', $result['type']);

        $assignments = getClassAssignments($this->db, 2);
        $this->assertCount(1, $assignments);
        $this->assertSame('TEST001', $assignments[0]['IDIR']);
        $this->assertSame('pending', $assignments[0]['status']);
    }

    public function testAssignDuplicateReturnsWarning(): void
    {
        $result = assignFacilitator($this->db, 1, 'TEST001', 'facilitator', 'TEST002');
        $this->assertSame('warning', $result['type']); // already assigned in fixture
    }

    public function testRemoveFacilitator(): void
    {
        removeFacilitator($this->db, 1, 'TEST001', 'facilitator');
        $assignments = getClassAssignments($this->db, 1);
        $idirs = array_column($assignments, 'IDIR');
        $this->assertNotContains('TEST001', $idirs);
    }

    public function testRespondConfirm(): void
    {
        $result = respondToAssignment($this->db, 1, 'confirmed', 'Looks good', 'TEST001');
        $this->assertSame('success', $result['type']);

        $stmt = $this->db->prepare("SELECT status, response_note FROM scheduling_assignments WHERE id = 1");
        $stmt->execute();
        $row = $stmt->fetch();
        $this->assertSame('confirmed', $row['status']);
        $this->assertSame('Looks good', $row['response_note']);
    }

    public function testRespondDecline(): void
    {
        $result = respondToAssignment($this->db, 1, 'declined', 'Conflict that day', 'TEST001');
        $this->assertSame('warning', $result['type']);
    }

    public function testCannotRespondForOtherUser(): void
    {
        $result = respondToAssignment($this->db, 1, 'confirmed', '', 'TEST002');
        $this->assertSame('danger', $result['type']);
    }

    public function testGetMyAssignments(): void
    {
        $assignments = getMyAssignments($this->db, 'TEST001');
        // TEST001 has assignment in term 2 (open), not term 1 (draft)
        $this->assertCount(1, $assignments);
        $this->assertSame('Open Term Q4 2026', $assignments[0]['term_name']);
    }

    public function testGetTermAssignmentSummary(): void
    {
        respondToAssignment($this->db, 1, 'confirmed', '', 'TEST001');

        $summary = getTermAssignmentSummary($this->db, 1);
        $this->assertSame(1, $summary['confirmed']);
        $this->assertSame(1, $summary['pending']); // TEST003 still pending
        $this->assertSame(2, $summary['total']);
    }

    // ── Audit Triggers ───────────────────────────────────────────────────

    public function testTermInsertAuditLog(): void
    {
        createSchedulingTerm($this->db, [
            'name' => 'Audit Test',
            'start_date' => '2027-01-01',
            'end_date' => '2027-04-30',
        ], 'TEST002');

        $audit = $this->db->query(
            "SELECT * FROM audit_log WHERE entity_type = 'scheduling_terms' ORDER BY id DESC LIMIT 1"
        )->fetch();
        $this->assertSame('insert', $audit['action']);
        $this->assertStringContainsString('Audit Test', $audit['context_json']);
    }

    public function testAssignmentUpdateAuditLog(): void
    {
        respondToAssignment($this->db, 1, 'confirmed', '', 'TEST001');

        $audit = $this->db->query(
            "SELECT * FROM audit_log WHERE entity_type = 'scheduling_assignments'"
            . " AND action = 'update' ORDER BY id DESC LIMIT 1"
        )->fetch();
        $this->assertNotNull($audit);
    }
}
