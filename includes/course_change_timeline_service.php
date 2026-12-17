<?php

/**
 * A change request's Timeline (course-changes/view.php): its
 * courses_changes_timeline rows, read like the activity feed and rendered
 * through the shared timeline entries (includes/activity_feed_render.php).
 *
 * The source stays courses_changes_timeline rather than the audit log: it
 * holds history from before the audit log began (2026-07-22) and events the
 * audit log never sees (notifications sent, GitHub issues created). Comment
 * rows are left out; comments have their own section on the page.
 *
 * Rows are grouped exactly as the feed groups audit rows (activityGroupRows):
 * one entry per person's session, headlined by its most significant change,
 * every change listed in the entry's disclosure.
 */

require_once __DIR__ . '/activity_feed_service.php';
require_once __DIR__ . '/activity_feed_render.php';

/** Display labels for fields whose column name reads badly. */
const CHANGE_TIMELINE_FIELD_LABELS = [
    'approval_status'      => 'Approval',
    'assign_to'            => 'Assigned to',
    'crm_ticket_reference' => 'CRM ticket',
];

/**
 * The verb one timeline row earns (ACTIVITY_VERB_PRIORITY vocabulary, plus
 * `notified` and `comment-deleted`, which rank below everything) and its
 * line in the entry's disclosure.
 *
 * @param array<string, mixed> $row A courses_changes_timeline row
 * @param array<string, string> $namesByIdir lowercase IDIR => display name, for assignments
 *                                           stored as IDIRs before #108 (names since)
 * @return array{verb: string, value: string|null, label: string}
 */
function changeTimelineDescribeRow(array $row, array $namesByIdir = []): array
{
    $field = (string)($row['field'] ?? '');
    $old = trim((string)($row['previous_value'] ?? ''));
    $new = trim((string)($row['new_value'] ?? ''));
    if ($field === 'assign_to') {
        $old = $namesByIdir[strtolower($old)] ?? $old;
        $new = $namesByIdir[strtolower($new)] ?? $new;
    }
    $short = static fn (string $v): string => $v === '' ? '—' : mb_strimwidth($v, 0, ACTIVITY_VALUE_MAX_LENGTH, '…');
    $link = static function (string $json): string {
        $data = json_decode($json, true);
        if (!is_array($data)) {
            return mb_strimwidth($json, 0, 80, '…');
        }
        $text = trim((string)($data['description'] ?? '')) ?: trim((string)($data['url'] ?? ''));
        return mb_strimwidth($text, 0, 80, '…');
    };

    switch ($field) {
        case 'creation':
            return ['verb' => 'created', 'value' => null, 'label' => 'Opened the request'];
        case 'progress':
            return $new === 'Closed'
                ? ['verb' => 'closed', 'value' => null, 'label' => 'Progress: ' . $short($old) . ' → Closed']
                : ['verb' => 'progress', 'value' => $new, 'label' => 'Progress: ' . $short($old) . ' → ' . $short($new)];
        case 'approval_status':
            return ['verb' => 'approval', 'value' => $new, 'label' => 'Approval: ' . $short($old) . ' → ' . $short($new)];
        case 'assign_to':
            if ($new === '') {
                return ['verb' => 'updated', 'value' => null, 'label' => 'Unassigned (was ' . $short($old) . ')'];
            }
            return ['verb' => 'assigned', 'value' => $new, 'label' => $old === '' ? 'Assigned to ' . $new : 'Assigned to: ' . $old . ' → ' . $new];
        case 'urgent':
            return ['verb' => 'updated', 'value' => null, 'label' => $new === 'true' ? 'Marked urgent' : 'No longer urgent'];
        case 'description':
            return ['verb' => 'updated', 'value' => null, 'label' => 'Edited the description'];
        case 'link_added':
            return ['verb' => 'link', 'value' => null, 'label' => 'Added a link: ' . $link($new)];
        case 'link_removed':
            return ['verb' => 'updated', 'value' => null, 'label' => 'Removed a link: ' . $link($new !== '' ? $new : $old)];
        case 'file_uploaded':
        case 'file_added':
            return ['verb' => 'file', 'value' => null, 'label' => 'Attached ' . $new];
        case 'file_removed':
            return ['verb' => 'updated', 'value' => null, 'label' => 'Removed ' . ($old !== '' ? $old : 'a file')];
        case 'notification_sent':
            return ['verb' => 'notified', 'value' => null, 'label' => $new !== '' ? $new : 'Sent a notification'];
        case 'github_issue':
            return ['verb' => 'updated', 'value' => null, 'label' => preg_match('/#(\d+)/', $new, $m) === 1 ? 'Created GitHub issue #' . $m[1] : $new];
        case 'comment_deleted':
            return ['verb' => 'comment-deleted', 'value' => null, 'label' => 'Deleted a comment'];
    }

    $label = CHANGE_TIMELINE_FIELD_LABELS[$field] ?? activityFieldLabel($field);
    $long = mb_strlen($old) > ACTIVITY_VALUE_MAX_LENGTH || mb_strlen($new) > ACTIVITY_VALUE_MAX_LENGTH
        || str_contains($old, "\n") || str_contains($new, "\n");
    return [
        'verb'  => 'updated',
        'value' => null,
        'label' => $long ? 'Edited ' . lcfirst($label) : $label . ': ' . $short($old) . ' → ' . $short($new),
    ];
}

/**
 * Timeline rows (with their author's people columns) as entries, newest first.
 *
 * @param list<array<string, mixed>> $rows courses_changes_timeline rows plus idir, name,
 *                                         preferred_name, last_name, profile_image of the author
 * @param array<string, string> $namesByIdir see changeTimelineDescribeRow()
 * @return list<array<string, mixed>>
 */
function changeTimelineEntries(array $rows, string $base, array $namesByIdir = []): array
{
    $people = [];
    $prepared = [];
    foreach ($rows as $row) {
        $idir = trim((string)($row['idir'] ?? ''));
        $actorKey = $idir !== '' ? activityActorKey($idir) : 'system';
        if ($idir !== '') {
            $people[$actorKey] = $row;
        }
        $ts = (int)$row['changed_at'];
        $prepared[] = $row + [
            'actor'      => $idir !== '' ? $idir : 'system',
            'actor_key'  => $actorKey,
            'human'      => $idir !== '',
            'kind'       => 'change',
            'root_id'    => (string)$row['changeid'],
            'ts'         => $ts,
            'created_at' => date('Y-m-d H:i:s', $ts),
        ];
    }

    $entries = [];
    foreach (activityGroupRows($prepared) as $post) {
        $rows = $post['subjects'][0]['rows'];
        $actor = activityActor($people[$post['actor_key']] ?? null, (string)$post['actor_key'], $base);

        // The most significant change heads the entry; a repeated verb keeps
        // its latest value (moved twice → the last move).
        $best = null;
        $lines = [];
        foreach ($rows as $row) {
            $described = changeTimelineDescribeRow($row, $namesByIdir);
            if ($best === null || activityVerbRank($described['verb']) <= activityVerbRank($best['verb'])) {
                $best = $described;
            }
            $lines[$described['label']] = ($lines[$described['label']] ?? 0) + 1;
        }
        $value = $best['value'];
        if ($best['verb'] === 'assigned' && $actor['human'] && $value === $actor['label']) {
            $value = 'themselves';
        }
        $phrase = activityVerbPhrase($best['verb'], 'change', $value, 1);

        $headline = [];
        foreach ([$phrase['before'], 'this request', $phrase['after']] as $text) {
            if ($text !== '') {
                $headline[] = ['text' => $text];
            }
        }
        $groupLines = [];
        foreach ($lines as $label => $count) {
            $groupLines[] = ['label' => (string)$label, 'count' => $count];
        }

        $entries[] = [
            'id'       => (string)$post['id'],
            'actor'    => $actor,
            'headline' => $headline,
            'also'     => null,
            'quote'    => null,
            'icon'     => activitySubjectKinds()['change']['icon'],
            'first_ts' => (int)$post['first_ts'],
            'last_ts'  => (int)$post['last_ts'],
            'links'    => [],
            'details'  => [
                'summary' => count($rows) . ' change' . (count($rows) === 1 ? '' : 's'),
                'groups'  => [['title' => null, 'url' => null, 'lines' => $groupLines, 'more' => 0]],
                'more'    => null,
            ],
        ];
    }

    return $entries;
}

/**
 * A change request's Timeline entries, newest first.
 *
 * @return list<array<string, mixed>>
 */
function changeTimelineLoad(PDO $db, string $changeId): array
{
    $stmt = $db->prepare("
        SELECT t.id, t.changeid, t.field, t.previous_value, t.new_value, t.changed_by_id, t.changed_at,
               p.idir, p.name, p.preferred_name, p.last_name, p.profile_image
        FROM courses_changes_timeline t
        LEFT JOIN people p ON p.id = t.changed_by_id
        WHERE t.changeid = ? AND t.field != 'comment'
        ORDER BY t.id
    ");
    $stmt->execute([$changeId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Assignments recorded as IDIRs (before #108) read as the person's name.
    $values = [];
    foreach ($rows as $row) {
        if ($row['field'] === 'assign_to') {
            foreach ([$row['previous_value'], $row['new_value']] as $value) {
                $value = strtolower(trim((string)$value));
                if ($value !== '' && !str_contains($value, ' ')) {
                    $values[] = $value;
                }
            }
        }
    }
    $names = [];
    if ($values !== []) {
        $people = activityQueryIn($db, 'SELECT idir, name, preferred_name, last_name FROM people WHERE lower(idir) IN (?)', $values);
        foreach ($people as $person) {
            $names[strtolower((string)$person['idir'])] = activityPersonName($person);
        }
    }

    return changeTimelineEntries($rows, defined('APP_BASE_PATH') ? (string)APP_BASE_PATH : '', $names);
}
