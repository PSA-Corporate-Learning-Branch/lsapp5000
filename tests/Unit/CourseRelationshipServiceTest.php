<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/course_relationship_service.php';

class CourseRelationshipServiceTest extends TestCase
{
    private int $prereqId;
    private int $seriesId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->prereqId = (int)$this->db->query("SELECT id FROM relationship_types WHERE slug = 'prerequisite'")->fetchColumn();
        $this->seriesId = (int)$this->db->query("SELECT id FROM relationship_types WHERE slug = 'series'")->fetchColumn();
    }

    private function admin(): \Actor
    {
        return new \Actor('TEST002', 2, 2);
    }

    private function user(): \Actor
    {
        return new \Actor('TEST001', 1, 0);
    }

    private function countEdges(): int
    {
        return (int)$this->db->query("SELECT COUNT(*) FROM courses_related_courses")->fetchColumn();
    }

    // ── listRelationshipTypes ───────────────────────────────────────────────

    public function testListRelationshipTypesReturnsSeededTypesInOrder(): void
    {
        $types = listRelationshipTypes($this->db);
        $this->assertSame(['Prerequisite', 'Series'], array_column($types, 'name'));
        $this->assertSame('directional', $types[0]['directionality']);
        $this->assertSame('symmetric', $types[1]['directionality']);
    }

    // ── addCourseRelationship ───────────────────────────────────────────────

    public function testAddCourseRelationshipLinksTwoCourses(): void
    {
        $result = addCourseRelationship($this->db, $this->admin(), 'COURSE001', 'COURSE002', $this->prereqId);
        $this->assertSame('success', $result['status']);
        $this->assertSame('Prerequisite relationship added.', $result['message']);

        $row = $this->db->query("SELECT * FROM courses_related_courses")->fetch();
        $this->assertSame('COURSE001', $row['course_id']);
        $this->assertSame('COURSE002', $row['related_course_id']);
        $this->assertSame($this->prereqId, (int)$row['relationship_type_id']);
    }

    public function testAddRejectsSelfRelationship(): void
    {
        $result = addCourseRelationship($this->db, $this->admin(), 'COURSE001', 'COURSE001', $this->prereqId);
        $this->assertSame('validation_failed', $result['status']);
        $this->assertSame(0, $this->countEdges());
    }

    public function testAddWithNothingChosenFailsValidationInsteadOfSilentNoop(): void
    {
        $result = addCourseRelationship($this->db, $this->admin(), 'COURSE001', '', $this->prereqId);
        $this->assertSame('validation_failed', $result['status']);
        $this->assertNotSame('', $result['message']);
        $this->assertSame(0, $this->countEdges());
    }

    public function testNonAdminCannotAddOrRemove(): void
    {
        $this->assertSame('forbidden', addCourseRelationship($this->db, $this->user(), 'COURSE001', 'COURSE002', $this->prereqId)['status']);
        $this->assertSame(0, $this->countEdges());

        addCourseRelationship($this->db, $this->admin(), 'COURSE001', 'COURSE002', $this->prereqId);
        $this->assertSame('forbidden', removeCourseRelationship($this->db, $this->user(), 'COURSE001', 'COURSE002', $this->prereqId)['status']);
        $this->assertSame(1, $this->countEdges());
    }

    public function testAdminActorAddsWithoutASession(): void
    {
        $_SESSION = [];
        $this->assertSame('success', addCourseRelationship($this->db, $this->admin(), 'COURSE001', 'COURSE002', $this->prereqId)['status']);
    }

    public function testAddRejectsUnknownRelatedCourse(): void
    {
        $result = addCourseRelationship($this->db, $this->admin(), 'COURSE001', 'NOPE999', $this->prereqId);
        $this->assertSame('not_found', $result['status']);
        $this->assertSame(0, $this->countEdges());
    }

    public function testAddRejectsUnknownType(): void
    {
        $result = addCourseRelationship($this->db, $this->admin(), 'COURSE001', 'COURSE002', 99999);
        $this->assertSame('validation_failed', $result['status']);
        $this->assertSame(0, $this->countEdges());
    }

    public function testAddIsIdempotent(): void
    {
        addCourseRelationship($this->db, $this->admin(), 'COURSE001', 'COURSE002', $this->prereqId);
        $again = addCourseRelationship($this->db, $this->admin(), 'COURSE001', 'COURSE002', $this->prereqId);
        $this->assertSame('unchanged', $again['status']);
        $this->assertSame(1, $this->countEdges());
    }

    // ── getRelatedCoursesForCourse ──────────────────────────────────────────

    public function testGetRelatedReturnsOutgoingAndIncoming(): void
    {
        addCourseRelationship($this->db, $this->admin(), 'COURSE001', 'COURSE002', $this->prereqId);

        $forA = getRelatedCoursesForCourse($this->db, 'COURSE001');
        $this->assertCount(1, $forA);
        $this->assertSame('outgoing', $forA[0]['direction']);
        $this->assertSame('COURSE002', $forA[0]['other_course_id']);
        $this->assertSame('Test Course 2', $forA[0]['other_course_title']);
        $this->assertSame('Prerequisite', $forA[0]['type_name']);

        $forB = getRelatedCoursesForCourse($this->db, 'COURSE002');
        $this->assertCount(1, $forB);
        $this->assertSame('incoming', $forB[0]['direction']);
        $this->assertSame('COURSE001', $forB[0]['other_course_id']);
        $this->assertSame('Prerequisite for', $forB[0]['inverse_name']);
    }

    public function testSymmetricSeriesAppearsOnBothCoursesAsSingleCanonicalRow(): void
    {
        // Added from the "higher" course id to prove canonicalization dedups.
        $result = addCourseRelationship($this->db, $this->admin(), 'COURSE002', 'COURSE001', $this->seriesId);
        $this->assertSame('success', $result['status']);
        $this->assertSame(1, $this->countEdges());

        $row = $this->db->query("SELECT course_id, related_course_id FROM courses_related_courses")->fetch();
        $this->assertSame('COURSE001', $row['course_id']);
        $this->assertSame('COURSE002', $row['related_course_id']);

        $forA = getRelatedCoursesForCourse($this->db, 'COURSE001');
        $forB = getRelatedCoursesForCourse($this->db, 'COURSE002');
        $this->assertSame('COURSE002', $forA[0]['other_course_id']);
        $this->assertSame('COURSE001', $forB[0]['other_course_id']);
        $this->assertSame('symmetric', $forA[0]['directionality']);
    }

    public function testSymmetricAddIsIdempotentRegardlessOfOrder(): void
    {
        addCourseRelationship($this->db, $this->admin(), 'COURSE001', 'COURSE002', $this->seriesId);
        addCourseRelationship($this->db, $this->admin(), 'COURSE002', 'COURSE001', $this->seriesId);
        $this->assertSame(1, $this->countEdges());
    }

    // ── removeCourseRelationship ────────────────────────────────────────────

    public function testRemoveDirectionalRemovesOwnedEdge(): void
    {
        addCourseRelationship($this->db, $this->admin(), 'COURSE001', 'COURSE002', $this->prereqId);
        $result = removeCourseRelationship($this->db, $this->admin(), 'COURSE001', 'COURSE002', $this->prereqId);
        $this->assertSame('success', $result['status']);
        $this->assertSame('Relationship removed.', $result['message']);
        $this->assertSame(0, $this->countEdges());
    }

    public function testRemoveDirectionalFromTargetSideIsNotFound(): void
    {
        // A->B prerequisite is owned by A; B (the target) cannot remove it.
        addCourseRelationship($this->db, $this->admin(), 'COURSE001', 'COURSE002', $this->prereqId);
        $result = removeCourseRelationship($this->db, $this->admin(), 'COURSE002', 'COURSE001', $this->prereqId);
        $this->assertSame('not_found', $result['status']);
        $this->assertNotSame('', $result['message']);
        $this->assertSame(1, $this->countEdges());
    }

    public function testRemoveSymmetricFromEitherSide(): void
    {
        addCourseRelationship($this->db, $this->admin(), 'COURSE001', 'COURSE002', $this->seriesId);
        // Remove from the "high" side; canonicalization still finds the row.
        $result = removeCourseRelationship($this->db, $this->admin(), 'COURSE002', 'COURSE001', $this->seriesId);
        $this->assertSame('success', $result['status']);
        $this->assertSame(0, $this->countEdges());
    }

    // ── audit ───────────────────────────────────────────────────────────────

    public function testInsertWritesAuditRowAgainstTheCourse(): void
    {
        addCourseRelationship($this->db, $this->admin(), 'COURSE001', 'COURSE002', $this->prereqId);
        $row = $this->db->query(
            "SELECT entity_type, entity_id FROM audit_log WHERE event_type = 'courses_related_courses.inserted'"
        )->fetch();
        $this->assertNotFalse($row);
        $this->assertSame('courses', $row['entity_type']);
        $this->assertSame('COURSE001', $row['entity_id']);
    }
}
