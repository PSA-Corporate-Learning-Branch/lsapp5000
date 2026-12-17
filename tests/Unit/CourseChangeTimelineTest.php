<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

require_once __DIR__ . '/../../includes/course_change_timeline_service.php';

/**
 * A change request's Timeline: courses_changes_timeline rows read like the
 * activity feed and rendered through the shared timeline entries.
 */
class CourseChangeTimelineTest extends TestCase
{
    /**
     * A courses_changes_timeline row with its author's people columns.
     *
     * @return array<string, mixed>
     */
    private function row(int $id, string $field, ?string $old, ?string $new, ?int $by = 1, string $at = '2026-11-20 10:00:00'): array
    {
        $people = [1 => ['TEST001', 'Test User 1'], 2 => ['TEST002', 'Test User 2']];
        return [
            'id' => $id,
            'changeid' => 'CH1',
            'field' => $field,
            'previous_value' => $old,
            'new_value' => $new,
            'changed_by_id' => $by,
            'changed_at' => (int)strtotime($at),
            'idir' => $by !== null ? $people[$by][0] : null,
            'name' => $by !== null ? $people[$by][1] : null,
            'preferred_name' => null,
            'last_name' => null,
            'profile_image' => null,
        ];
    }

    /** @param array<string, mixed> $entry */
    private function headline(array $entry): string
    {
        return implode(' ', array_column($entry['headline'], 'text'));
    }

    /** @param array<string, mixed> $entry @return list<string> */
    private function lines(array $entry): array
    {
        return array_column($entry['details']['groups'][0]['lines'], 'label');
    }

    public function testRowsReadAsSentences(): void
    {
        $cases = [
            [['creation', null, 'Change request created'], 'created', null, 'Opened the request'],
            [['progress', 'Not Started', 'In Review'], 'progress', 'In Review', 'Progress: Not Started → In Review'],
            [['progress', 'In Review', 'Closed'], 'closed', null, 'Progress: In Review → Closed'],
            [['approval_status', 'Pending', 'Approved'], 'approval', 'Approved', 'Approval: Pending → Approved'],
            [['assign_to', 'Meg S', 'Kris N'], 'assigned', 'Kris N', 'Assigned to: Meg S → Kris N'],
            [['assign_to', '', 'Kris N'], 'assigned', 'Kris N', 'Assigned to Kris N'],
            [['assign_to', 'Meg S', ''], 'updated', null, 'Unassigned (was Meg S)'],
            [['urgent', 'false', 'true'], 'updated', null, 'Marked urgent'],
            [['urgent', 'true', 'false'], 'updated', null, 'No longer urgent'],
            [['description', 'old text', 'new text'], 'updated', null, 'Edited the description'],
            [['category', 'Content Update', 'Course Info Change'], 'updated', null, 'Category: Content Update → Course Info Change'],
            [['crm_ticket_reference', null, 'CRM-12'], 'updated', null, 'CRM ticket: — → CRM-12'],
            [['link_added', null, '{"url":"https:\/\/x.test\/a","description":"Survey form"}'], 'link', null, 'Added a link: Survey form'],
            [['link_added', null, '{"url":"https:\/\/x.test\/a","description":""}'], 'link', null, 'Added a link: https://x.test/a'],
            [['link_removed', null, '{"url":"https:\/\/x.test\/a","description":"Old"}'], 'updated', null, 'Removed a link: Old'],
            [['file_uploaded', null, 'guide.docx'], 'file', null, 'Attached guide.docx'],
            [['file_added', null, 'image.png'], 'file', null, 'Attached image.png'],
            [['file_removed', 'old.xlsx', null], 'updated', null, 'Removed old.xlsx'],
            [['notification_sent', null, 'Email notification sent to: a@x.test'], 'notified', null, 'Email notification sent to: a@x.test'],
            [['github_issue', null, 'Issue #159 created'], 'updated', null, 'Created GitHub issue #159'],
            [['comment_deleted', null, 'Comment by x made at 2026-06-15 08:27:45 was deleted.'], 'comment-deleted', null, 'Deleted a comment'],
            [['some_new_field', 'a', 'b'], 'updated', null, 'Some new field: a → b'],
        ];
        foreach ($cases as [[$field, $old, $new], $verb, $value, $label]) {
            $this->assertSame(
                ['verb' => $verb, 'value' => $value, 'label' => $label],
                changeTimelineDescribeRow($this->row(1, $field, $old, $new)),
                $field . ' ' . $new
            );
        }
    }

    /**
     * Before #108, assignments were stored as the assignee's IDIR; since, as
     * their name. An IDIR that matches a person reads as their name.
     */
    public function testOldAssignmentsStoredAsIdirsShowThePersonsName(): void
    {
        $names = ['nvandal' => 'Nicole Vandal', 'test001' => 'Test User 1'];
        $this->assertSame(
            ['verb' => 'assigned', 'value' => 'Nicole Vandal', 'label' => 'Assigned to: Test User 1 → Nicole Vandal'],
            changeTimelineDescribeRow($this->row(1, 'assign_to', 'TEST001', 'nvandal'), $names)
        );
        $this->assertSame('Unassigned (was Nicole Vandal)', changeTimelineDescribeRow($this->row(1, 'assign_to', 'NVANDAL', ''), $names)['label']);
        $this->assertSame('Assigned to Kris N', changeTimelineDescribeRow($this->row(1, 'assign_to', '', 'Kris N'), $names)['label'], 'a name is left alone');

        $self = changeTimelineEntries([$this->row(1, 'assign_to', '', 'test001')], '', $names);
        $this->assertSame('assigned this request to themselves', $this->headline($self[0]));
    }

    public function testOneSaveIsOneEntryHeadlinedByItsMostSignificantChange(): void
    {
        $entries = changeTimelineEntries([
            $this->row(1, 'creation', null, 'Change request created', 1, '2026-11-20 10:00:00'),
            $this->row(2, 'assign_to', '', 'Test User 2', 1, '2026-11-20 10:00:00'),
            $this->row(3, 'notification_sent', null, 'Email notification sent to: a@x.test', 1, '2026-11-20 10:00:01'),
            $this->row(4, 'progress', 'Not Started', 'In Review', 2, '2026-11-21 09:00:00'),
        ], '/lsapp');

        $this->assertCount(2, $entries);
        $this->assertSame('Test User 2', $entries[0]['actor']['label'], 'newest first');
        $this->assertSame('moved this request to In Review', $this->headline($entries[0]));
        $this->assertSame('opened this request', $this->headline($entries[1]));
        $this->assertSame(['Opened the request', 'Assigned to Test User 2', 'Email notification sent to: a@x.test'], $this->lines($entries[1]));
        $this->assertSame('3 changes', $entries[1]['details']['summary']);
        $this->assertSame('/lsapp/person.php?id=TEST001', $entries[1]['actor']['url']);
    }

    public function testHeadlinesForLowKeyEvents(): void
    {
        $notified = changeTimelineEntries([$this->row(1, 'notification_sent', null, 'Email notification sent to: a@x.test')], '');
        $this->assertSame('sent a notification about this request', $this->headline($notified[0]));

        $assigned = changeTimelineEntries([$this->row(1, 'assign_to', 'A', 'Test User 1')], '');
        $this->assertSame('assigned this request to themselves', $this->headline($assigned[0]));

        $edited = changeTimelineEntries([$this->row(1, 'description', 'a', 'b'), $this->row(2, 'notification_sent', null, 'sent')], '');
        $this->assertSame('updated this request', $this->headline($edited[0]));

        $system = changeTimelineEntries([$this->row(1, 'progress', 'A', 'B', null)], '');
        $this->assertFalse($system[0]['actor']['human']);
        $this->assertSame('System', $system[0]['actor']['label']);
    }

    public function testLoadReadsThisRequestsRowsButNotComments(): void
    {
        $this->loadFixture('basic_data.sql');
        $this->db->exec("INSERT INTO courses_changes (changeid, courseid, category, description, progress, date_created, date_modified) VALUES
            ('CH1', 'COURSE001', 'Content', 'x', 'In Review', 1767225600, 1767225600),
            ('CH2', 'COURSE001', 'Content', 'y', 'In Review', 1767225600, 1767225600)");
        $this->db->exec("INSERT INTO courses_changes_timeline (changeid, field, previous_value, new_value, changed_by_id, changed_at) VALUES
            ('CH1', 'creation', NULL, 'Change request created', 1, 1767225600),
            ('CH1', 'comment', NULL, 'a comment', 1, 1767312000),
            ('CH1', 'progress', 'Not Started', 'In Review', 3, 1767398400),
            ('CH1', 'assign_to', '', 'test002', 3, 1767398401),
            ('CH2', 'progress', 'Not Started', 'Closed', 2, 1767398400)");

        $entries = changeTimelineLoad($this->db, 'CH1');

        $this->assertSame(['moved this request to In Review', 'opened this request'], array_map([$this, 'headline'], $entries));
        $this->assertSame('Test User 3', $entries[0]['actor']['label']);
        $this->assertContains('Assigned to Test User 2', $this->lines($entries[0]), 'an IDIR resolves to the name');
        $this->assertSame(['Opened the request'], $this->lines($entries[1]), 'comments live in the comments section');
    }
}
