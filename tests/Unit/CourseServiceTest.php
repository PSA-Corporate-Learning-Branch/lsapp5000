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
    //
    // Actors: TEST001 (id 1) is a plain user, TEST002 (id 2) is super, TEST003
    // (id 3) is a plain user. The actor is passed explicitly — no test here
    // populates $_SESSION, which is the point: the actions must not read it (#509).

    private function user(): \Actor
    {
        return new \Actor('TEST001', 1, 0);
    }

    private function otherUser(): \Actor
    {
        return new \Actor('TEST003', 3, 0);
    }

    private function admin(): \Actor
    {
        return new \Actor('TEST002', 2, 2);
    }

    private function insertNote(string $courseId, int $authorId, string $text = 'Original'): int
    {
        $stmt = $this->db->prepare('INSERT INTO courses_notes (course_id, note, created_by_id) VALUES (?, ?, ?)');
        $stmt->execute([$courseId, $text, $authorId]);
        return (int)$this->db->lastInsertId();
    }

    private function noteText(int $noteId): string|false
    {
        $stmt = $this->db->prepare('SELECT note FROM courses_notes WHERE id = ?');
        $stmt->execute([$noteId]);
        return $stmt->fetchColumn();
    }

    public function testAddCourseNote(): void
    {
        $result = addCourseNote($this->db, $this->user(), 'COURSE001', 'A test note');
        $this->assertSame('success', $result['status']);
        $this->assertSame('Note added.', $result['message']);

        $note = $this->db->query("SELECT note, created_by_id FROM courses_notes WHERE course_id = 'COURSE001'")->fetch();
        $this->assertSame('A test note', $note['note']);
        $this->assertSame(1, (int)$note['created_by_id']);
    }

    public function testAddCourseNoteEmptyTextFailsValidationWithoutWriting(): void
    {
        $result = addCourseNote($this->db, $this->user(), 'COURSE001', "  \u{00A0} ");
        $this->assertSame('validation_failed', $result['status']);
        $this->assertNotSame('', $result['message']);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM courses_notes')->fetchColumn());
    }

    public function testAddCourseNoteToUnknownCourseIsNotFound(): void
    {
        $result = addCourseNote($this->db, $this->user(), 'NO_SUCH_COURSE', 'Orphan');
        $this->assertSame('not_found', $result['status']);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM courses_notes')->fetchColumn());
    }

    public function testEditCourseNoteByOwner(): void
    {
        $noteId = $this->insertNote('COURSE001', 1);

        $result = editCourseNote($this->db, $this->user(), 'COURSE001', $noteId, 'Updated text');
        $this->assertSame('success', $result['status']);
        $this->assertSame('Note updated.', $result['message']);
        $this->assertSame('Updated text', $this->noteText($noteId));
    }

    public function testEditCourseNoteByNonOwnerIsForbidden(): void
    {
        $noteId = $this->insertNote('COURSE001', 2);

        $result = editCourseNote($this->db, $this->user(), 'COURSE001', $noteId, 'Hacked');
        $this->assertSame('forbidden', $result['status']);
        $this->assertNotSame('', $result['message']);
        $this->assertSame('Original', $this->noteText($noteId));
    }

    public function testAdminActorCanEditAnotherUsersNoteWithoutASession(): void
    {
        // Proves the admin override comes from the Actor, not a hidden isAdmin()
        // reading $_SESSION — the session is empty here.
        $_SESSION = [];
        $noteId = $this->insertNote('COURSE001', 1);

        $result = editCourseNote($this->db, $this->admin(), 'COURSE001', $noteId, 'Admin edit');
        $this->assertSame('success', $result['status']);
        $this->assertSame('Admin edit', $this->noteText($noteId));
    }

    public function testEditCourseNoteOnAnotherCourseIsNotFoundEvenForAdmin(): void
    {
        $noteId = $this->insertNote('COURSE002', 2);

        $result = editCourseNote($this->db, $this->admin(), 'COURSE001', $noteId, 'Cross-course');
        $this->assertSame('not_found', $result['status']);
        $this->assertSame('Original', $this->noteText($noteId));
    }

    public function testEditCourseNoteEmptyTextFailsValidation(): void
    {
        $noteId = $this->insertNote('COURSE001', 1);

        $result = editCourseNote($this->db, $this->user(), 'COURSE001', $noteId, '   ');
        $this->assertSame('validation_failed', $result['status']);
        $this->assertSame('Original', $this->noteText($noteId));
    }

    public function testEditMissingCourseNoteIsNotFound(): void
    {
        $result = editCourseNote($this->db, $this->admin(), 'COURSE001', 999, 'Ghost');
        $this->assertSame('not_found', $result['status']);
    }

    public function testDeleteCourseNoteByOwner(): void
    {
        $noteId = $this->insertNote('COURSE001', 1, 'To delete');

        $result = deleteCourseNote($this->db, $this->user(), 'COURSE001', $noteId);
        $this->assertSame('success', $result['status']);
        $this->assertSame('Note deleted.', $result['message']);
        $this->assertFalse($this->noteText($noteId));
    }

    public function testDeleteCourseNoteByNonOwnerIsForbidden(): void
    {
        $noteId = $this->insertNote('COURSE001', 1);

        $result = deleteCourseNote($this->db, $this->otherUser(), 'COURSE001', $noteId);
        $this->assertSame('forbidden', $result['status']);
        $this->assertSame('Original', $this->noteText($noteId));
    }

    public function testDeleteCourseNoteOnAnotherCourseIsNotFoundEvenForAdmin(): void
    {
        $noteId = $this->insertNote('COURSE002', 1);

        $result = deleteCourseNote($this->db, $this->admin(), 'COURSE001', $noteId);
        $this->assertSame('not_found', $result['status']);
        $this->assertSame('Original', $this->noteText($noteId));
    }

    // ── Links ────────────────────────────────────────────────────────────
    //
    // Link types: 1 = ELM Direct Link (url), 4 = Production Path (path).

    private function insertLink(string $courseId, ?int $authorId, string $url = 'https://original.example'): int
    {
        $stmt = $this->db->prepare('INSERT INTO courses_links (course_id, url, link_type_id, created_by_id) VALUES (?, ?, 1, ?)');
        $stmt->execute([$courseId, $url, $authorId]);
        return (int)$this->db->lastInsertId();
    }

    private function linkUrl(int $linkId): string|false
    {
        $stmt = $this->db->prepare('SELECT url FROM courses_links WHERE id = ?');
        $stmt->execute([$linkId]);
        return $stmt->fetchColumn();
    }

    private function linkCount(): int
    {
        return (int)$this->db->query('SELECT COUNT(*) FROM courses_links')->fetchColumn();
    }

    public function testAddCourseLink(): void
    {
        $result = addCourseLink($this->db, $this->user(), 'COURSE001', ' https://example.com ', 1, 'A link');
        $this->assertSame('success', $result['status']);
        $this->assertSame('Link added.', $result['message']);

        $link = $this->db->query("SELECT url, link_type_id, description, created_by_id FROM courses_links WHERE course_id = 'COURSE001'")->fetch();
        $this->assertSame('https://example.com', $link['url']);
        $this->assertSame(1, (int)$link['link_type_id']);
        $this->assertSame('A link', $link['description']);
        $this->assertSame(1, (int)$link['created_by_id']);
    }

    public function testAddCourseLinkNormalizesPath(): void
    {
        $result = addCourseLink($this->db, $this->user(), 'COURSE001', 'X:/courses/abc', 4, '');
        $this->assertSame('success', $result['status']);
        $this->assertSame('X:\\courses\\abc', $this->db->query('SELECT url FROM courses_links')->fetchColumn());
    }

    public function testAddCourseLinkMissingFieldsFailsValidation(): void
    {
        foreach ([['', 1], ['https://example.com', 0]] as [$url, $type]) {
            $result = addCourseLink($this->db, $this->user(), 'COURSE001', $url, $type, '');
            $this->assertSame('validation_failed', $result['status']);
            $this->assertNotSame('', $result['message']);
        }
        $this->assertSame(0, $this->linkCount());
    }

    public function testAddCourseLinkRejectsValueThatDoesNotFitTheType(): void
    {
        $this->assertSame('validation_failed', addCourseLink($this->db, $this->user(), 'COURSE001', 'not a url', 1, '')['status']);
        $this->assertSame('validation_failed', addCourseLink($this->db, $this->user(), 'COURSE001', 'https://example.com', 4, '')['status']);
        $this->assertSame(0, $this->linkCount());
    }

    public function testAddCourseLinkWithUnknownTypeFailsValidationInsteadOfErroring(): void
    {
        $result = addCourseLink($this->db, $this->user(), 'COURSE001', 'https://example.com', 999, '');
        $this->assertSame('validation_failed', $result['status']);
        $this->assertSame(0, $this->linkCount());
    }

    public function testAddCourseLinkToUnknownCourseIsNotFound(): void
    {
        $result = addCourseLink($this->db, $this->user(), 'NO_SUCH_COURSE', 'https://example.com', 1, '');
        $this->assertSame('not_found', $result['status']);
        $this->assertSame(0, $this->linkCount());
    }

    public function testEditCourseLinkByOwner(): void
    {
        $linkId = $this->insertLink('COURSE001', 1);

        $result = editCourseLink($this->db, $this->user(), 'COURSE001', $linkId, 'https://new.example', 1, 'Fresh');
        $this->assertSame('success', $result['status']);
        $this->assertSame('Link updated.', $result['message']);
        $this->assertSame('https://new.example', $this->linkUrl($linkId));
    }

    public function testEditCourseLinkByNonOwnerIsForbidden(): void
    {
        $linkId = $this->insertLink('COURSE001', 3);

        $result = editCourseLink($this->db, $this->user(), 'COURSE001', $linkId, 'https://hijack.example', 1, '');
        $this->assertSame('forbidden', $result['status']);
        $this->assertSame('https://original.example', $this->linkUrl($linkId));
    }

    public function testImportedLinkWithNoAuthorIsAdminOnly(): void
    {
        $linkId = $this->insertLink('COURSE001', null);

        $this->assertSame('forbidden', editCourseLink($this->db, $this->user(), 'COURSE001', $linkId, 'https://x.example', 1, '')['status']);
        $this->assertSame('forbidden', deleteCourseLink($this->db, $this->user(), 'COURSE001', $linkId)['status']);
        $this->assertSame('success', editCourseLink($this->db, $this->admin(), 'COURSE001', $linkId, 'https://x.example', 1, '')['status']);
    }

    public function testAdminActorCanEditAnotherUsersLinkWithoutASession(): void
    {
        $_SESSION = [];
        $linkId = $this->insertLink('COURSE001', 1);

        $result = editCourseLink($this->db, $this->admin(), 'COURSE001', $linkId, 'https://admin.example', 1, '');
        $this->assertSame('success', $result['status']);
        $this->assertSame('https://admin.example', $this->linkUrl($linkId));
    }

    public function testEditCourseLinkOnAnotherCourseIsNotFoundEvenForAdmin(): void
    {
        $linkId = $this->insertLink('COURSE002', 2);

        $result = editCourseLink($this->db, $this->admin(), 'COURSE001', $linkId, 'https://cross.example', 1, '');
        $this->assertSame('not_found', $result['status']);
        $this->assertSame('https://original.example', $this->linkUrl($linkId));
    }

    public function testEditCourseLinkWithInvalidValueFailsValidationWithoutWriting(): void
    {
        $linkId = $this->insertLink('COURSE001', 1);

        $result = editCourseLink($this->db, $this->user(), 'COURSE001', $linkId, 'ftp://nope', 1, '');
        $this->assertSame('validation_failed', $result['status']);
        $this->assertSame('https://original.example', $this->linkUrl($linkId));
    }

    public function testDeleteCourseLinkByOwner(): void
    {
        $linkId = $this->insertLink('COURSE001', 1);

        $result = deleteCourseLink($this->db, $this->user(), 'COURSE001', $linkId);
        $this->assertSame('success', $result['status']);
        $this->assertSame('Link deleted.', $result['message']);
        $this->assertFalse($this->linkUrl($linkId));
    }

    public function testDeleteCourseLinkByNonOwnerIsForbidden(): void
    {
        $linkId = $this->insertLink('COURSE001', 1);

        $this->assertSame('forbidden', deleteCourseLink($this->db, $this->otherUser(), 'COURSE001', $linkId)['status']);
        $this->assertSame('https://original.example', $this->linkUrl($linkId));
    }

    public function testDeleteCourseLinkOnAnotherCourseIsNotFoundEvenForAdmin(): void
    {
        $linkId = $this->insertLink('COURSE002', 1);

        $this->assertSame('not_found', deleteCourseLink($this->db, $this->admin(), 'COURSE001', $linkId)['status']);
        $this->assertSame('https://original.example', $this->linkUrl($linkId));
    }

    // ── Team Members ─────────────────────────────────────────────────────
    //
    // Adding is open to any signed-in user (the picker is shown to everyone);
    // retire, reinstate and delete are admin-only — enforced in the action.

    private function teamRow(int $personId, string $role, string $date): array|false
    {
        $stmt = $this->db->prepare(
            "SELECT * FROM courses_people WHERE course_id = 'COURSE001' AND person_id = ? AND role = ? AND date = ?"
        );
        $stmt->execute([$personId, $role, $date]);
        return $stmt->fetch(\PDO::FETCH_ASSOC);
    }

    private function seatCount(int $personId, string $role): int
    {
        $stmt = $this->db->prepare(
            "SELECT COUNT(*) FROM courses_people WHERE course_id = 'COURSE001' AND person_id = ? AND role = ?"
        );
        $stmt->execute([$personId, $role]);
        return (int)$stmt->fetchColumn();
    }

    public function testAddCourseTeamMember(): void
    {
        $result = addCourseTeamMember($this->db, $this->user(), 'COURSE001', 'TEST003', 'Reviewer');
        $this->assertSame('success', $result['status']);
        $this->assertSame('Reviewer added.', $result['message']);
        $this->assertSame(1, $this->seatCount(3, 'Reviewer'));
    }

    public function testAddCourseTeamMemberAcceptsPersonId(): void
    {
        // #108: the picker submits a people.id rather than an idir.
        $result = addCourseTeamMember($this->db, $this->user(), 'COURSE001', '3', 'Reviewer');
        $this->assertSame('success', $result['status']);
        $this->assertSame(1, $this->seatCount(3, 'Reviewer'));
    }

    public function testAddCourseTeamMemberUnknownPersonIsNotFound(): void
    {
        $result = addCourseTeamMember($this->db, $this->user(), 'COURSE001', 'NONEXISTENT', 'Reviewer');
        $this->assertSame('not_found', $result['status']);
        $this->assertSame('Person not found.', $result['message']);
    }

    public function testAddCourseTeamMemberWithNoPersonFailsValidationInsteadOfSilentNoop(): void
    {
        $result = addCourseTeamMember($this->db, $this->user(), 'COURSE001', '', 'Reviewer');
        $this->assertSame('validation_failed', $result['status']);
        $this->assertNotSame('', $result['message']);
    }

    public function testAddCourseTeamMemberValidPersonEmptyRoleFailsValidation(): void
    {
        $result = addCourseTeamMember($this->db, $this->user(), 'COURSE001', '3', '');
        $this->assertSame('validation_failed', $result['status']);
        $this->assertStringContainsString('role', strtolower($result['message']));
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM courses_people WHERE course_id = 'COURSE001' AND person_id = 3")->fetchColumn());
    }

    public function testAddingSomeoneAlreadyInTheRoleSaysSoInsteadOfAdded(): void
    {
        // An earlier, still-active stint: idx_courses_people_one_active makes the
        // INSERT OR IGNORE a no-op, which used to report "Reviewer added."
        $this->db->exec("INSERT INTO courses_people (course_id, person_id, role, date) VALUES ('COURSE001', 3, 'Reviewer', '2024-01-01')");

        $result = addCourseTeamMember($this->db, $this->user(), 'COURSE001', '3', 'Reviewer');
        $this->assertSame('unchanged', $result['status']);
        $this->assertStringContainsString('already', $result['message']);
        $this->assertSame(1, $this->seatCount(3, 'Reviewer'));
    }

    public function testAddToUnknownCourseIsNotFound(): void
    {
        $result = addCourseTeamMember($this->db, $this->user(), 'NO_SUCH_COURSE', '3', 'Reviewer');
        $this->assertSame('not_found', $result['status']);
    }

    public function testRetireSetsEndedAtAndKeepsTheRecord(): void
    {
        $this->db->exec("INSERT INTO courses_people (course_id, person_id, role, date) VALUES ('COURSE001', 1, 'Course Steward', '2025-06-01')");

        $result = retireCourseTeamMember($this->db, $this->admin(), 'COURSE001', 'TEST001', 'Course Steward', '2025-06-01');
        $this->assertSame('success', $result['status']);
        $this->assertSame('Team member retired.', $result['message']);
        $this->assertNotNull($this->teamRow(1, 'Course Steward', '2025-06-01')['ended_at']);
    }

    public function testRetireAcceptsPersonId(): void
    {
        $this->db->exec("INSERT INTO courses_people (course_id, person_id, role, date) VALUES ('COURSE001', 1, 'Course Steward', '2025-06-01')");

        $result = retireCourseTeamMember($this->db, $this->admin(), 'COURSE001', '1', 'Course Steward', '2025-06-01');
        $this->assertSame('success', $result['status']);
    }

    public function testNonAdminCannotRetire(): void
    {
        // The Retire button was admin-only, but the action never checked — a
        // crafted POST from any user retired the assignment.
        $this->db->exec("INSERT INTO courses_people (course_id, person_id, role, date) VALUES ('COURSE001', 1, 'Course Steward', '2025-06-01')");

        $result = retireCourseTeamMember($this->db, $this->user(), 'COURSE001', 'TEST001', 'Course Steward', '2025-06-01');
        $this->assertSame('forbidden', $result['status']);
        $this->assertNull($this->teamRow(1, 'Course Steward', '2025-06-01')['ended_at']);
    }

    public function testRetireAlreadyRetiredRowIsNotFoundInsteadOfSilentNoop(): void
    {
        $this->db->exec("INSERT INTO courses_people (course_id, person_id, role, date, ended_at) VALUES ('COURSE001', 1, 'Developer', '2024-01-01', '2024-12-31')");

        $result = retireCourseTeamMember($this->db, $this->admin(), 'COURSE001', 'TEST001', 'Developer', '2024-01-01');
        $this->assertSame('not_found', $result['status']);
        $this->assertNotSame('', $result['message']);
        $this->assertSame('2024-12-31', $this->teamRow(1, 'Developer', '2024-01-01')['ended_at']);
    }

    public function testReinstateClearsEndedAt(): void
    {
        $this->db->exec("INSERT INTO courses_people (course_id, person_id, role, date, ended_at) VALUES ('COURSE001', 1, 'Developer', '2024-01-01', '2024-12-31')");

        $result = reinstateCourseTeamMember($this->db, $this->admin(), 'COURSE001', 'TEST001', 'Developer', '2024-01-01');
        $this->assertSame('success', $result['status']);
        $this->assertSame('Team member reinstated.', $result['message']);
        $this->assertNull($this->teamRow(1, 'Developer', '2024-01-01')['ended_at']);
    }

    public function testReinstateWhileAnotherStintIsActiveIsRefused(): void
    {
        $this->db->exec("INSERT INTO courses_people (course_id, person_id, role, date, ended_at) VALUES ('COURSE001', 1, 'Developer', '2024-01-01', '2024-12-31')");
        $this->db->exec("INSERT INTO courses_people (course_id, person_id, role, date) VALUES ('COURSE001', 1, 'Developer', '2025-03-01')");

        $result = reinstateCourseTeamMember($this->db, $this->admin(), 'COURSE001', 'TEST001', 'Developer', '2024-01-01');
        $this->assertSame('validation_failed', $result['status']);
        $this->assertStringContainsString('already holds this role', $result['message']);
        $this->assertSame('2024-12-31', $this->teamRow(1, 'Developer', '2024-01-01')['ended_at']);
    }

    public function testNonAdminCannotReinstateOrDelete(): void
    {
        $this->db->exec("INSERT INTO courses_people (course_id, person_id, role, date, ended_at) VALUES ('COURSE001', 1, 'Developer', '2024-01-01', '2024-12-31')");

        $this->assertSame('forbidden', reinstateCourseTeamMember($this->db, $this->user(), 'COURSE001', 'TEST001', 'Developer', '2024-01-01')['status']);
        $this->assertSame('forbidden', deleteCourseTeamHistory($this->db, $this->user(), 'COURSE001', 'TEST001', 'Developer', '2024-01-01')['status']);
        $this->assertSame('2024-12-31', $this->teamRow(1, 'Developer', '2024-01-01')['ended_at']);
    }

    public function testDeleteCourseTeamHistory(): void
    {
        $this->db->exec("INSERT INTO courses_people (course_id, person_id, role, date, ended_at) VALUES ('COURSE001', 1, 'Developer', '2024-01-01', '2024-12-31')");

        $result = deleteCourseTeamHistory($this->db, $this->admin(), 'COURSE001', 'TEST001', 'Developer', '2024-01-01');
        $this->assertSame('success', $result['status']);
        $this->assertSame('Team entry permanently deleted.', $result['message']);
        $this->assertFalse($this->teamRow(1, 'Developer', '2024-01-01'));
    }

    public function testDeleteOfAMissingEntryIsNotFoundInsteadOfClaimingSuccess(): void
    {
        $result = deleteCourseTeamHistory($this->db, $this->admin(), 'COURSE001', 'TEST001', 'Developer', '1999-01-01');
        $this->assertSame('not_found', $result['status']);
    }

    public function testTeamActionsAreScopedToTheCourse(): void
    {
        $this->db->exec("INSERT INTO courses_people (course_id, person_id, role, date) VALUES ('COURSE002', 1, 'Developer', '2025-01-01')");

        $result = retireCourseTeamMember($this->db, $this->admin(), 'COURSE001', 'TEST001', 'Developer', '2025-01-01');
        $this->assertSame('not_found', $result['status']);
        $stmt = $this->db->query("SELECT ended_at FROM courses_people WHERE course_id = 'COURSE002' AND person_id = 1");
        $this->assertNull($stmt->fetchColumn());
    }
}
