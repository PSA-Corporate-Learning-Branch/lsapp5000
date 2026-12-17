<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

require_once __DIR__ . '/../../includes/course/_changes.php';

/**
 * Course page Course Changes tab (#509): active/completed change requests,
 * sync history, and the activity timeline.
 */
class CourseChangesTabTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    public function testViewDefaultsToActive(): void
    {
        $this->assertSame('active', courseChangesView([]));
        $this->assertSame('timeline', courseChangesView(['ch_tab' => 'timeline']));
        $this->assertSame('active', courseChangesView(['ch_tab' => 'bogus']));
        $this->assertSame('active', courseChangesView(['ch_tab' => ['completed']]));
    }

    /**
     * Headline text of a timeline entry, without the actor.
     *
     * @param array<string, mixed> $entry
     */
    private function headline(array $entry): string
    {
        return implode(' ', array_column($entry['headline'], 'text'));
    }

    public function testClassNotesSortByTheirDateAndShowTheirAuthor(): void
    {
        // Class-note ids are text slugs; the timeline once used the id as the
        // timestamp, so every class note sorted above everything else with no
        // date, and its author was never shown.
        $this->db->exec("INSERT INTO classes_notes (id, class_id, date, noted_by_person_id, note) VALUES
            ('zz-old', 'CLASS001', '2020-01-05 09:00:00', 2, 'Old class note'),
            ('aa-new', 'CLASS001', '2026-09-01 10:00:00', 1, 'New class note')");
        $this->db->exec("DELETE FROM audit_log");
        $this->db->exec("INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, created_at, changes_json)
            VALUES ('courses.updated', 'courses', 'COURSE001', 'update', 'TEST002', '2025-06-01 12:00:00', '{\"status\":{\"old\":\"Draft\",\"new\":\"Active\"}}')");

        $entries = courseChangesLoad($this->db, 'COURSE001')['timeline'];
        $notes = array_values(array_filter($entries, fn ($e) => $e['quote'] !== null));

        $this->assertSame(['New class note', 'Old class note'], array_column($notes, 'quote'));
        $this->assertSame('Test User 1', $notes[0]['actor']['label']);
        $this->assertSame('added a note to class Oct 1, 2025', $this->headline($notes[0]));
        $this->assertStringEndsWith('/class.php?id=CLASS001', (string)$notes[0]['headline'][1]['url']);
        $this->assertSame((int)strtotime('2026-09-01 10:00:00'), $notes[0]['last_ts']);

        $this->assertSame(
            ['New class note', 'changed the status of this course to Active', 'Old class note'],
            array_map(fn ($e) => $e['quote'] ?? $this->headline($e), $entries),
            'newest first, a 2025 edit between the 2026 and 2020 notes'
        );
    }

    /**
     * Comment times are unix integers and audit times are text. Sorted together
     * in SQL, every integer sorted below every string, so a comment from last
     * week showed under edits from months before.
     */
    public function testCommentsAndEditsSortTogetherByTime(): void
    {
        $this->db->exec("INSERT INTO courses_changes (changeid, courseid, category, description, progress, date_created, date_modified)
            VALUES ('CH1', 'COURSE001', 'Survey Request', 'x', 'In Progress', 1767225600, 1767225600)");
        $this->db->exec("INSERT INTO courses_changes_comments (changeid, comment, created_by_id, created_at)
            VALUES ('CH1', 'Recent comment', 3, " . strtotime('2026-11-23 13:34:00') . ")");
        $this->db->exec("DELETE FROM audit_log");
        $this->db->exec("INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, created_at, changes_json)
            VALUES ('courses.updated', 'courses', 'COURSE001', 'update', 'TEST002', '2026-08-19 15:30:00', '{\"course_name\":{\"old\":\"A\",\"new\":\"B\"}}')");

        $entries = courseChangesLoad($this->db, 'COURSE001')['timeline'];

        $this->assertSame('Recent comment', $entries[0]['quote']);
        $this->assertSame('Test User 3', $entries[0]['actor']['label']);
        $this->assertSame('commented on change request Survey Request', $this->headline($entries[0]));
        $this->assertStringEndsWith('/course-changes/view.php?id=CH1', (string)$entries[0]['headline'][1]['url']);
        $this->assertSame('updated this course', $this->headline($entries[1]));
        $this->assertSame('Test User 2', $entries[1]['actor']['label'], 'the IDIR resolves to the person');
    }

    public function testAuditLinksAreForAdminsOnly(): void
    {
        $this->db->exec("DELETE FROM audit_log");
        $this->db->exec("INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, created_at, changes_json)
            VALUES ('courses.updated', 'courses', 'COURSE001', 'update', 'TEST002', '2026-08-19 15:30:00', '{\"course_name\":{\"old\":\"A\",\"new\":\"B\"}}')");

        $this->assertSame([], courseChangesLoad($this->db, 'COURSE001')['timeline'][0]['links']);
        $this->assertSame('Audit rows', courseChangesLoad($this->db, 'COURSE001', true)['timeline'][0]['links'][0]['label']);
    }

    public function testActiveAndCompletedChangeRequests(): void
    {
        $this->db->exec("INSERT INTO courses_changes (changeid, courseid, category, description, scope, urgent, progress, date_created, date_modified) VALUES
            ('CH1', 'COURSE001', 'Content', '**Fix** the intro', 'Minor', 1, 'In Progress', 1767225600, 1767225600),
            ('CH2', 'COURSE001', 'Branding', 'Done', 'Major', 0, 'Closed', 1767225600, 1767312000)");

        $data = courseChangesLoad($this->db, 'COURSE001');
        $this->assertSame(['CH1'], array_column($data['active'], 'changeid'));
        $this->assertSame('Fix the intro', $data['active'][0]['summary']);
        $this->assertSame(['CH2'], array_column($data['completed'], 'changeid'));

        ob_start();
        courseChangesTabsRender($data, ['base' => '/lsapp', 'courseId' => 'COURSE001', 'view' => 'active']);
        $html = (string)ob_get_clean();
        $this->assertStringStartsWith('<div id="course-changes-tabs">', trim($html));
        $this->assertStringContainsString('<nav aria-label="Change request views">', $html);
        $this->assertStringContainsString('course-changes/view.php?id=CH1', $html);
        $this->assertStringContainsString('>Urgent<', $html);
        $this->assertStringContainsString('Fix the intro', $html);
        $this->assertStringNotContainsString('CH2', $html, 'completed requests are on their own view');
    }

    public function testTimelineViewRendersEntriesEscapedOnce(): void
    {
        $data = ['active' => [], 'completed' => [], 'sync' => [], 'timeline' => [[
            'id' => 'comment-1',
            'actor' => ['label' => 'A&B', 'url' => null, 'image' => null, 'initials' => 'AB', 'human' => true, 'key' => 'ab'],
            'headline' => [['text' => 'commented on change request'], ['text' => 'R&D', 'url' => '/x']],
            'also' => null,
            'quote' => '<i>hi</i>',
            'icon' => 'bi-pencil-square',
            'first_ts' => 0,
            'last_ts' => 0,
            'links' => [],
            'details' => null,
        ]]];
        ob_start();
        courseChangesTabsRender($data, ['base' => '/lsapp', 'courseId' => 'C1', 'view' => 'timeline']);
        $html = (string)ob_get_clean();

        $this->assertStringContainsString('A&amp;B', $html);
        $this->assertStringContainsString('<a href="/x">R&amp;D</a>', $html);
        $this->assertStringContainsString('&lt;i&gt;hi&lt;/i&gt;', $html);
        $this->assertStringContainsString('id="activity-comment-1"', $html);
    }
}
