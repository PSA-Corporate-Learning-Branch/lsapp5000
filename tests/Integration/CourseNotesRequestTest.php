<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

/**
 * Course notes through course.php: normal POST (PRG), htmx fragment, and the
 * full page (#509). CSRF rejection is covered by SessionRecoveryTest.
 */
class CourseNotesRequestTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        // TEST001 (id 1) plain user, TEST002 (id 2) super, TEST003 (id 3) plain user.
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

    /**
     * @param array<string, string> $post
     * @return array<string, mixed>
     */
    private function post(array $post, string $user = 'TEST001', bool $htmx = false, string $courseId = 'COURSE001'): array
    {
        $server = ['REMOTE_USER' => 'IDIR\\' . $user];
        if ($htmx) {
            $server['HTTP_HX_REQUEST'] = 'true';
        }
        return $this->requestPage(
            'course.php',
            ['id' => $courseId],
            $post + ['csrf_token' => 'valid-csrf'],
            $server,
            ['csrf_token' => 'valid-csrf']
        );
    }

    // ── Normal POST: redirect with flash ─────────────────────────────────

    public function testAddRedirectsWithFlash(): void
    {
        $response = $this->post(['action' => 'add_note', 'note' => 'Plain POST note']);

        $this->assertRedirectsTo($response, '/course.php?id=COURSE001');
        $this->assertFlashMessage($response, 'Note added.', 'success');
        $this->assertSame(['Plain POST note'], $this->db->query('SELECT note FROM courses_notes')->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testDeleteRedirectsWithWarningFlash(): void
    {
        $noteId = $this->insertNote('COURSE001', 1);

        $response = $this->post(['action' => 'delete_note', 'note_id' => (string)$noteId]);

        $this->assertRedirectsTo($response, '/course.php?id=COURSE001');
        $this->assertFlashMessage($response, 'Note deleted.', 'warning');
        $this->assertFalse($this->noteText($noteId));
    }

    public function testForbiddenEditRedirectsWithErrorInsteadOfSilentlyRendering(): void
    {
        $noteId = $this->insertNote('COURSE001', 3);

        $response = $this->post(['action' => 'edit_note', 'note_id' => (string)$noteId, 'note' => 'Hijack']);

        $this->assertRedirectsTo($response, '/course.php?id=COURSE001');
        $this->assertFlashMessage($response, 'your own notes', 'danger');
        $this->assertSame('Original', $this->noteText($noteId));
    }

    public function testEmptyAddRedirectsWithValidationErrorAndWritesNothing(): void
    {
        $response = $this->post(['action' => 'add_note', 'note' => '   ']);

        $this->assertRedirectsTo($response, '/course.php?id=COURSE001');
        $this->assertFlashMessage($response, 'Write a note', 'danger');
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM courses_notes')->fetchColumn());
    }

    public function testAdminCannotDeleteAnotherCoursesNoteThroughThisCourse(): void
    {
        $noteId = $this->insertNote('COURSE002', 1);

        $response = $this->post(['action' => 'delete_note', 'note_id' => (string)$noteId], 'TEST002');

        $this->assertFlashMessage($response, 'no longer exists', 'warning');
        $this->assertSame('Original', $this->noteText($noteId));
    }

    // ── htmx: notes fragment only ────────────────────────────────────────

    public function testHtmxAddReturnsOnlyTheNotesSection(): void
    {
        // Request notes from the original submission render beside the notes
        // card on the full page; they must not ride along in the fragment, or
        // the outerHTML swap duplicates that card on every notes action.
        $this->db->exec("UPDATE courses SET course_notes = 'Submitted with the request' WHERE course_id = 'COURSE001'");

        $response = $this->post(['action' => 'add_note', 'note' => 'Fragment note'], 'TEST001', true);

        $this->assertPageRenders($response);
        $body = $response['body'];
        $this->assertHtmlContainsOnce($body, 'id="course-notes-section"');
        $this->assertStringContainsString('Fragment note', $body);
        $this->assertStringContainsString('Note added.', $body);
        $this->assertStringNotContainsString('Request Notes', $body);
        $this->assertStringNotContainsString('<html', $body);
        $this->assertStringStartsWith('<div class="card mb-3" id="course-notes-section">', trim($body));
        $this->assertArrayNotHasKey('_flash', $response['session'], 'htmx path renders the message inline, never flashes');
    }

    public function testHtmxForbiddenDeleteShowsMessageInFragment(): void
    {
        $noteId = $this->insertNote('COURSE001', 3);

        $response = $this->post(['action' => 'delete_note', 'note_id' => (string)$noteId], 'TEST001', true);

        $this->assertPageRenders($response);
        $this->assertStringContainsString('your own notes', $response['body']);
        $this->assertStringContainsString('alert-danger', $response['body']);
        $this->assertSame('Original', $this->noteText($noteId));
    }

    // ── Full page ────────────────────────────────────────────────────────

    public function testAuthorSeesManageControlsOnOwnNoteOnly(): void
    {
        $mine = $this->insertNote('COURSE001', 1, 'My note');
        $theirs = $this->insertNote('COURSE001', 3, 'Their note');

        $html = $this->renderPage('course.php', ['id' => 'COURSE001'], [], ['REMOTE_USER' => 'IDIR\\TEST001']);

        $this->assertStringContainsString('name="note_id" value="' . $mine . '"', $html);
        $this->assertStringNotContainsString('name="note_id" value="' . $theirs . '"', $html);
    }

    public function testFullPageStillShowsRequestNotesAndNotesSection(): void
    {
        $this->db->exec("UPDATE courses SET course_notes = 'Submitted with the request' WHERE course_id = 'COURSE001'");
        $this->insertNote('COURSE001', 1, 'Visible note');

        $html = $this->renderPage('course.php', ['id' => 'COURSE001'], [], ['REMOTE_USER' => 'IDIR\\TEST001']);

        $this->assertStringContainsString('Request Notes', $html);
        $this->assertStringContainsString('Submitted with the request', $html);
        $this->assertHtmlContainsOnce($html, 'id="course-notes-section"');
        $this->assertStringContainsString('Visible note', $html);
    }
}
