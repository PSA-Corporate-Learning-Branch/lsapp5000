<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

require_once __DIR__ . '/../../includes/course/_notes.php';
require_once __DIR__ . '/../../includes/course/_response.php';

/**
 * Course notes section: loader and template, each exercised without course.php
 * or a session (#509). The request-level behaviour lives in
 * Integration/CourseNotesRequestTest.
 */
class CourseNotesSectionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->db->exec("UPDATE people SET preferred_name = 'Tess', last_name = 'Two' WHERE id = 2");
    }

    private function insertNote(string $courseId, int $authorId, string $text, string $createdAt): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO courses_notes (course_id, note, created_by_id, created_at) VALUES (?, ?, ?, ?)'
        );
        $stmt->execute([$courseId, $text, $authorId, $createdAt]);
        return (int)$this->db->lastInsertId();
    }

    /**
     * @return array{base: string, courseId: string, csrfToken: string, message: string, messageType: string}
     */
    private function ctx(string $message = '', string $messageType = ''): array
    {
        return [
            'base' => '/lsapp',
            'courseId' => 'COURSE001',
            'csrfToken' => 'tok-123',
            'message' => $message,
            'messageType' => $messageType,
        ];
    }

    /**
     * @param array{notes: list<array<string, mixed>>} $data
     */
    private function render(array $data, string $message = '', string $messageType = ''): string
    {
        ob_start();
        courseNotesRender($data, $this->ctx($message, $messageType));
        return (string)ob_get_clean();
    }

    // ── Loader ───────────────────────────────────────────────────────────

    public function testLoaderReturnsOnlyThisCoursesNotesNewestFirst(): void
    {
        $this->insertNote('COURSE001', 1, 'Older', '2026-01-01 09:00:00');
        $this->insertNote('COURSE001', 2, 'Newer', '2026-02-01 09:00:00');
        $this->insertNote('COURSE002', 1, 'Other course', '2026-03-01 09:00:00');

        $data = courseNotesLoad($this->db, 'COURSE001', new \Actor('TEST003', 3, 0));

        $this->assertSame(['Newer', 'Older'], array_column($data['notes'], 'note'));
    }

    public function testLoaderResolvesAuthorDisplayName(): void
    {
        $this->insertNote('COURSE001', 2, 'Preferred', '2026-02-01 09:00:00');
        $this->insertNote('COURSE001', 1, 'Plain', '2026-01-01 09:00:00');

        $data = courseNotesLoad($this->db, 'COURSE001', new \Actor('TEST003', 3, 0));

        $this->assertSame(['Tess Two', 'Test User 1'], array_column($data['notes'], 'author'));
    }

    public function testLoaderGrantsManageToOwnerOnly(): void
    {
        $this->insertNote('COURSE001', 1, 'Mine', '2026-02-01 09:00:00');
        $this->insertNote('COURSE001', 3, 'Theirs', '2026-01-01 09:00:00');

        $data = courseNotesLoad($this->db, 'COURSE001', new \Actor('TEST001', 1, 0));

        $this->assertSame([true, false], array_column($data['notes'], 'can_manage'));
    }

    public function testLoaderGrantsManageOnEveryNoteToAdmin(): void
    {
        $this->insertNote('COURSE001', 1, 'One', '2026-02-01 09:00:00');
        $this->insertNote('COURSE001', 3, 'Three', '2026-01-01 09:00:00');

        $data = courseNotesLoad($this->db, 'COURSE001', new \Actor('TEST002', 2, 2));

        $this->assertSame([true, true], array_column($data['notes'], 'can_manage'));
    }

    public function testLoaderFlagsEditedNotes(): void
    {
        $id = $this->insertNote('COURSE001', 1, 'Edited', '2026-02-01 09:00:00');
        $this->db->exec("UPDATE courses_notes SET updated_at = '2026-02-02 09:00:00' WHERE id = $id");
        $this->insertNote('COURSE001', 1, 'Pristine', '2026-01-01 09:00:00');

        $data = courseNotesLoad($this->db, 'COURSE001', new \Actor('TEST001', 1, 0));

        $this->assertSame([true, false], array_column($data['notes'], 'edited'));
    }

    // ── Template ─────────────────────────────────────────────────────────

    /**
     * @return array{id: int, note: string, author: string, created_at: string, edited: bool, can_manage: bool}
     */
    private function note(int $id, bool $canManage, string $text = 'Hello **world**'): array
    {
        return [
            'id' => $id,
            'note' => $text,
            'author' => 'Test User 1',
            'created_at' => '2026-02-01 09:30:00',
            'edited' => false,
            'can_manage' => $canManage,
        ];
    }

    public function testTemplateRendersFromSuppliedDataWithoutADatabase(): void
    {
        $saved = $GLOBALS['db'] ?? null;
        $GLOBALS['db'] = null;
        try {
            $html = $this->render(['notes' => [$this->note(7, false)]]);
        } finally {
            $GLOBALS['db'] = $saved;
        }

        $this->assertHtmlContainsOnce($html, 'id="course-notes-section"');
        $this->assertStringContainsString('<strong>world</strong>', $html);
        $this->assertStringContainsString('Test User 1', $html);
        $this->assertStringContainsString('Feb 1, 2026 9:30am', $html);
        $this->assertStringContainsString('value="tok-123"', $html, 'CSRF token comes from the supplied context');
        $this->assertStringNotContainsString('<html', $html);
    }

    public function testTemplateKeepsHtmxContract(): void
    {
        $html = $this->render(['notes' => [$this->note(7, true)]]);

        $this->assertStringContainsString('hx-post="/lsapp/course.php?id=COURSE001"', $html);
        $this->assertStringContainsString('hx-target="#course-notes-section"', $html);
        $this->assertStringContainsString('hx-swap="outerHTML"', $html);
        $this->assertStringContainsString('name="action" value="add_note"', $html);
        $this->assertStringContainsString('name="action" value="edit_note"', $html);
        $this->assertStringContainsString('name="action" value="delete_note"', $html);
        $this->assertStringContainsString('name="note_id" value="7"', $html);
    }

    public function testTemplateShowsManageControlsOnlyWhenAllowed(): void
    {
        $html = $this->render(['notes' => [$this->note(7, false)]]);

        $this->assertStringNotContainsString('value="edit_note"', $html);
        $this->assertStringNotContainsString('value="delete_note"', $html);
    }

    public function testTemplateEditFormWorksWithoutJavaScript(): void
    {
        $html = $this->render(['notes' => [$this->note(7, true)]]);

        $this->assertStringNotContainsString('onclick=', $html, 'edit must not depend on an inline script toggle');
        $this->assertMatchesRegularExpression(
            '#<details[^>]*>\s*<summary[^>]*>.*?</summary>.*?value="edit_note"#s',
            $html,
            'the edit form sits inside a native <details> disclosure'
        );
    }

    public function testTemplateEscapesRawMarkdownInEditTextarea(): void
    {
        $html = $this->render(['notes' => [$this->note(7, true, '<script>x</script>')]]);

        $this->assertStringNotContainsString('<script>x</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;x&lt;/script&gt;', $html);
    }

    public function testTemplateShowsEmptyStateAndCount(): void
    {
        $this->assertStringContainsString('No notes yet.', $this->render(['notes' => []]));

        $html = $this->render(['notes' => [$this->note(1, false), $this->note(2, false)]]);
        $this->assertMatchesRegularExpression('#<span class="badge[^"]*">2</span>#', $html);
    }

    public function testTemplateShowsResultMessage(): void
    {
        $html = $this->render(['notes' => []], 'You can only change your own notes.', 'danger');

        $this->assertStringContainsString('alert-danger', $html);
        $this->assertStringContainsString('role="alert"', $html);
        $this->assertStringContainsString('You can only change your own notes.', $html);
    }

    // ── Result → alert mapping (request boundary) ────────────────────────

    public function testAlertTypeMapping(): void
    {
        $this->assertSame('success', courseActionAlertType('add_note', 'success'));
        $this->assertSame('success', courseActionAlertType('edit_note', 'success'));
        $this->assertSame('warning', courseActionAlertType('delete_note', 'success'));
        $this->assertSame('danger', courseActionAlertType('edit_note', 'forbidden'));
        $this->assertSame('warning', courseActionAlertType('delete_note', 'not_found'));
        $this->assertSame('danger', courseActionAlertType('add_note', 'validation_failed'));
        $this->assertSame('warning', courseActionAlertType('delete_link', 'success'));
        $this->assertSame('success', courseActionAlertType('edit_link', 'success'));
        $this->assertSame('info', courseActionAlertType('add_outcome', 'unchanged'));
        $this->assertSame('warning', courseActionAlertType('remove_related', 'success'));
        $this->assertSame('warning', courseActionAlertType('create_scheduling_series', 'incomplete'));
    }
}
