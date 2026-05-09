<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/course_service.php';

class CourseServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    // ── Notes ────────────────────────────────────────────────────────────

    public function testAddCourseNote(): void
    {
        $result = addCourseNote($this->db, 'COURSE001', 'A test note', 'TEST001');
        $this->assertSame('Note added.', $result['message']);
        $this->assertSame('success', $result['type']);

        $note = $this->db->query("SELECT Note, created_by FROM courses_notes WHERE CourseID = 'COURSE001'")->fetch();
        $this->assertSame('A test note', $note['Note']);
        $this->assertSame('TEST001', $note['created_by']);
    }

    public function testAddCourseNoteEmptyTextReturnsEmpty(): void
    {
        $result = addCourseNote($this->db, 'COURSE001', '', 'TEST001');
        $this->assertSame('', $result['message']);
    }

    public function testEditCourseNoteByOwner(): void
    {
        $this->db->exec("INSERT INTO courses_notes (CourseID, Note, created_by, created_by_id) VALUES ('COURSE001', 'Original', 'TEST001', 1)");
        $noteId = (int)$this->db->lastInsertId();

        $result = editCourseNote($this->db, $noteId, 'Updated text', 'TEST001');
        $this->assertSame('Note updated.', $result['message']);

        $note = $this->db->prepare("SELECT Note FROM courses_notes WHERE id = ?");
        $note->execute([$noteId]);
        $this->assertSame('Updated text', $note->fetchColumn());
    }

    public function testEditCourseNoteByNonOwnerReturnsEmpty(): void
    {
        $this->db->exec("INSERT INTO courses_notes (CourseID, Note, created_by, created_by_id) VALUES ('COURSE001', 'Original', 'TEST002', 2)");
        $noteId = (int)$this->db->lastInsertId();

        // TEST001 is not admin (role_level 0) and not the owner
        $result = editCourseNote($this->db, $noteId, 'Hacked', 'TEST001');
        $this->assertSame('', $result['message']);

        $note = $this->db->prepare("SELECT Note FROM courses_notes WHERE id = ?");
        $note->execute([$noteId]);
        $this->assertSame('Original', $note->fetchColumn());
    }

    public function testDeleteCourseNoteByOwner(): void
    {
        $this->db->exec("INSERT INTO courses_notes (CourseID, Note, created_by, created_by_id) VALUES ('COURSE001', 'To delete', 'TEST001', 1)");
        $noteId = (int)$this->db->lastInsertId();

        $result = deleteCourseNote($this->db, $noteId, 'TEST001');
        $this->assertSame('Note deleted.', $result['message']);
        $this->assertSame('warning', $result['type']);

        $count = $this->db->prepare("SELECT COUNT(*) FROM courses_notes WHERE id = ?");
        $count->execute([$noteId]);
        $this->assertSame(0, (int)$count->fetchColumn());
    }

    // ── Links ────────────────────────────────────────────────────────────

    public function testAddCourseLink(): void
    {
        $result = addCourseLink($this->db, 'COURSE001', 'https://example.com', 'Example', 'A link', 'TEST001');
        $this->assertSame('Link added.', $result['message']);

        $link = $this->db->query("SELECT url, title FROM courses_links WHERE CourseID = 'COURSE001'")->fetch();
        $this->assertSame('https://example.com', $link['url']);
        $this->assertSame('Example', $link['title']);
    }

    public function testAddCourseLinkMissingFieldsReturnsEmpty(): void
    {
        $result = addCourseLink($this->db, 'COURSE001', '', 'No URL', '', 'TEST001');
        $this->assertSame('', $result['message']);

        $result = addCourseLink($this->db, 'COURSE001', 'https://example.com', '', '', 'TEST001');
        $this->assertSame('', $result['message']);
    }

    public function testDeleteCourseLinkByOwner(): void
    {
        $this->db->exec("INSERT INTO courses_links (CourseID, url, title, created_by) VALUES ('COURSE001', 'https://x.com', 'X', 'TEST001')");
        $linkId = (int)$this->db->lastInsertId();

        $result = deleteCourseLink($this->db, $linkId, 'TEST001');
        $this->assertSame('Link deleted.', $result['message']);
    }

    // ── Team Members ─────────────────────────────────────────────────────

    public function testAddCourseTeamMember(): void
    {
        $result = addCourseTeamMember($this->db, 'COURSE001', 'TEST003', 'Reviewer');
        $this->assertSame('Reviewer added.', $result['message']);
        $this->assertSame('success', $result['type']);
    }

    public function testAddCourseTeamMemberNotFound(): void
    {
        $result = addCourseTeamMember($this->db, 'COURSE001', 'NONEXISTENT', 'Reviewer');
        $this->assertSame('Person not found.', $result['message']);
        $this->assertSame('danger', $result['type']);
    }

    public function testDeleteCourseTeamHistory(): void
    {
        $result = deleteCourseTeamHistory($this->db, 'COURSE001', 'TEST001', 'Instructor', '2025-01-01');
        $this->assertSame('Team entry permanently deleted.', $result['message']);

        $count = $this->db->prepare("SELECT COUNT(*) FROM courses_people WHERE CourseID = 'COURSE001' AND IDIR = 'TEST001' AND Role = 'Instructor'");
        $count->execute();
        $this->assertSame(0, (int)$count->fetchColumn());
    }

    public function testRetireCourseTeamMemberSetsEndedAt(): void
    {
        $this->db->exec("INSERT INTO courses_people (CourseID, IDIR, person_id, Role, Date) VALUES ('COURSE001', 'TEST001', 1, 'Course Steward', '2025-06-01')");

        $result = retireCourseTeamMember($this->db, 'COURSE001', 'TEST001', 'Course Steward', '2025-06-01');
        $this->assertSame('Team member retired.', $result['message']);

        $stmt = $this->db->prepare("SELECT ended_at FROM courses_people WHERE CourseID = 'COURSE001' AND IDIR = 'TEST001' AND Role = 'Course Steward' AND Date = '2025-06-01'");
        $stmt->execute();
        $this->assertNotNull($stmt->fetchColumn(), 'ended_at should be set after retiring');
    }

    public function testRetireCourseTeamMemberIsNoOpOnAlreadyRetiredRow(): void
    {
        $this->db->exec("INSERT INTO courses_people (CourseID, IDIR, person_id, Role, Date, ended_at) VALUES ('COURSE001', 'TEST001', 1, 'Developer', '2024-01-01', '2024-12-31')");

        $result = retireCourseTeamMember($this->db, 'COURSE001', 'TEST001', 'Developer', '2024-01-01');
        $this->assertSame('', $result['message']);
    }

    public function testReinstateCourseTeamMemberClearsEndedAt(): void
    {
        $this->db->exec("INSERT INTO courses_people (CourseID, IDIR, person_id, Role, Date, ended_at) VALUES ('COURSE001', 'TEST001', 1, 'Developer', '2024-01-01', '2024-12-31')");

        $result = reinstateCourseTeamMember($this->db, 'COURSE001', 'TEST001', 'Developer', '2024-01-01');
        $this->assertSame('Team member reinstated.', $result['message']);

        $stmt = $this->db->prepare("SELECT ended_at FROM courses_people WHERE CourseID = 'COURSE001' AND IDIR = 'TEST001' AND Role = 'Developer' AND Date = '2024-01-01'");
        $stmt->execute();
        $this->assertNull($stmt->fetchColumn(), 'ended_at should be NULL after reinstating');
    }
}
