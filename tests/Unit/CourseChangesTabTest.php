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

    public function testClassNotesSortByTheirDateAndShowTheirAuthor(): void
    {
        // Class-note ids are text slugs; the timeline used the id as the
        // timestamp, so every class note sorted above everything else with no
        // date, and its author was never shown.
        $this->db->exec("INSERT INTO classes_notes (id, class_id, date, noted_by_person_id, note) VALUES
            ('zz-old', 'CLASS001', '2020-01-05 09:00:00', 2, 'Old class note'),
            ('aa-new', 'CLASS001', '2026-09-01 10:00:00', 1, 'New class note')");
        $this->db->exec("INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, created_at, changes_json)
            VALUES ('courses.updated', 'courses', 'COURSE001', 'update', 'TEST002', '2025-06-01 12:00:00', '{\"status\":{\"old\":\"Draft\",\"new\":\"Active\"}}')");

        $events = courseChangesLoad($this->db, 'COURSE001')['timeline'];
        $notes = array_values(array_filter($events, fn ($e) => $e['kind'] === 'class_note'));
        $audit = array_values(array_filter($events, fn ($e) => $e['kind'] === 'audit' && $e['detail'] === 'Changed: status'));

        $this->assertSame(['New class note', 'Old class note'], array_column($notes, 'detail'));
        $this->assertSame('Test User 1', $notes[0]['actor']);
        $this->assertSame((int)strtotime('2026-09-01 10:00:00'), $notes[0]['ts']);

        $order = array_map(fn ($e) => $e['detail'], $events);
        $this->assertLessThan(array_search('Old class note', $order), array_search($audit[0]['detail'], $order), 'a 2025 audit entry sorts above a 2020 class note');
    }

    public function testTimelineEventShaping(): void
    {
        $this->assertSame(
            ['kind' => 'audit', 'icon' => 'bi-shield-check', 'label' => 'Update', 'actor' => 'TEST002', 'ts' => (int)strtotime('2026-01-01 10:00:00'), 'detail' => 'Changed: a, b, c, d, e +1 more'],
            courseTimelineEvent(['type' => 'audit', 'timestamp' => '2026-01-01 10:00:00', 'actor' => 'TEST002', 'detail' => '{"a":1,"b":1,"c":1,"d":1,"e":1,"f":1}', 'ref_label' => 'update'])
        );
        $team = courseTimelineEvent(['type' => 'team_change', 'timestamp' => '2026-01-01', 'actor' => '', 'detail' => '{"Role":"Developer","IDIR":"TEST001"}', 'ref_label' => 'insert']);
        $this->assertSame('Team member added', $team['label']);
        $this->assertSame('Developer: TEST001', $team['detail']);
        $this->assertSame('Comment on <b>', courseTimelineEvent(['type' => 'comment', 'timestamp' => '', 'actor' => '', 'detail' => '', 'ref_label' => '<b>'])['label'], 'raw — the template escapes once');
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

    public function testTimelineViewEscapesLabelsOnce(): void
    {
        $data = ['active' => [], 'completed' => [], 'sync' => [], 'timeline' => [
            ['kind' => 'comment', 'icon' => 'bi-chat-text', 'label' => 'Comment on A&B', 'actor' => 'X', 'ts' => 0, 'detail' => '<i>hi</i>'],
        ]];
        ob_start();
        courseChangesTabsRender($data, ['base' => '/lsapp', 'courseId' => 'C1', 'view' => 'timeline']);
        $html = (string)ob_get_clean();

        $this->assertStringContainsString('<strong class="small">Comment on A&amp;B</strong>', $html);
        $this->assertStringContainsString('&lt;i&gt;hi&lt;/i&gt;', $html);
    }
}
