<?php

/**
 * Course page Course Changes tab (#509): active and completed change
 * requests, the ELM sync history, and the course activity timeline, under an
 * Active / Completed / Timeline sub-row whose views htmx swaps in place.
 *
 * courseChangesLoad() owns the queries (they ran at the top of course.php);
 * the renderers present it. course.php also reads the counts for the nav.
 *
 * The Timeline reads like the activity feed and renders through the same
 * entries (includes/activity_feed_render.php): the course's own history comes
 * from the feed's engine scoped to this course (edits described field by
 * field, one person's burst of edits as one entry, re-saves dropped), and
 * change-request comments and class notes come from their own tables, which
 * hold history from before the audit log began (2026-07-22). The three are
 * merged and sorted in PHP: comment times are unix integers and audit times
 * are text, and sorted together in SQL every comment fell below every edit.
 */

require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../Parsedown.php';
require_once __DIR__ . '/../activity_feed_service.php';
require_once __DIR__ . '/../activity_feed_render.php';
require_once __DIR__ . '/_nav.php'; // courseSubNavRender()

/** @param array<string, mixed> $get */
function courseChangesView(array $get): string
{
    $tab = $get['ch_tab'] ?? 'active';
    return is_string($tab) && in_array($tab, ['active', 'completed', 'timeline'], true) ? $tab : 'active';
}

/** What a screen reader hears after htmx swaps in a Course Changes view. */
function courseChangesAnnouncement(string $view): string
{
    return match ($view) {
        'completed' => 'Showing completed change requests.',
        'timeline' => 'Showing the change request timeline.',
        default => 'Showing active change requests.',
    };
}

/** Entries shown on the course Timeline, newest first. */
const COURSE_TIMELINE_LIMIT = 50;

/**
 * @param bool $isAdmin Timeline entries from the audit log link to their raw rows
 * @return array{
 *     active: list<array<string, mixed>>,
 *     completed: list<array<string, mixed>>,
 *     sync: list<array<string, mixed>>,
 *     timeline: list<array<string, mixed>>
 * }
 */
function courseChangesLoad(PDO $db, string $courseId, bool $isAdmin = false): array
{
    $active = $db->prepare("
        SELECT changeid, category, description, scope, urgent, progress, date_created
        FROM courses_changes
        WHERE courseid = ? AND progress != 'Closed'
        ORDER BY urgent DESC, date_created DESC
    ");
    $active->execute([$courseId]);
    $parsedown = new Parsedown();
    $parsedown->setSafeMode(true);
    $activeRows = [];
    foreach ($active->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $summary = strip_tags($parsedown->text((string)($row['description'] ?? '')));
        $row['summary'] = strlen($summary) > 200 ? substr($summary, 0, 197) . '...' : $summary;
        $activeRows[] = $row;
    }

    $completed = $db->prepare("
        SELECT changeid, category, description, scope, urgent, progress, date_created, date_modified
        FROM courses_changes
        WHERE courseid = ? AND progress = 'Closed'
        ORDER BY date_modified DESC
        LIMIT 20
    ");
    $completed->execute([$courseId]);

    $sync = $db->prepare("
        SELECT cc.*, sr.started_at AS sync_date
        FROM course_changes cc
        JOIN sync_runs sr ON cc.sync_id = sr.sync_id
        WHERE cc.course_id = ?
        ORDER BY cc.created_at DESC
        LIMIT 10
    ");
    $sync->execute([$courseId]);

    return [
        'active' => $activeRows,
        'completed' => $completed->fetchAll(PDO::FETCH_ASSOC),
        'sync' => $sync->fetchAll(PDO::FETCH_ASSOC),
        'timeline' => courseTimelineLoad($db, $courseId, $isAdmin),
    ];
}

/**
 * The course Timeline as activity entries, newest first: the course's own
 * history (the feed's engine scoped to the course), plus comments on its
 * change requests and notes on its classes.
 *
 * @return list<array<string, mixed>>
 */
function courseTimelineLoad(PDO $db, string $courseId, bool $isAdmin = false): array
{
    $base = defined('APP_BASE_PATH') ? (string)APP_BASE_PATH : '';
    $person = 'p.idir AS idir, p.name AS name, p.preferred_name AS preferred_name, p.last_name AS last_name, p.profile_image AS profile_image';

    $entries = array_map(
        static fn (array $post): array => activityPostEntry($post, ['is_admin' => $isAdmin, 'this' => ['id' => $courseId, 'text' => 'this course']]),
        activityFeedLoad($db, ['subject' => ['kind' => 'course', 'id' => $courseId]])
    );

    $comments = $db->prepare("
        SELECT cmt.id, cmt.comment, cmt.created_at, cc.changeid, cc.category, $person
        FROM courses_changes_comments cmt
        JOIN courses_changes cc ON cmt.changeid = cc.changeid
        LEFT JOIN people p ON p.id = cmt.created_by_id
        WHERE cc.courseid = ?
        ORDER BY cmt.created_at DESC
        LIMIT " . COURSE_TIMELINE_LIMIT);
    $comments->execute([$courseId]);
    foreach ($comments->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $entries[] = courseTimelineCommentEntry($row, $base);
    }

    $notes = $db->prepare("
        SELECT cn.id, cn.note, cn.date, cn.class_id, cl.start_date, $person
        FROM classes_notes cn
        JOIN classes cl ON cn.class_id = cl.class_id
        LEFT JOIN people p ON p.id = cn.noted_by_person_id
        WHERE cl.course_id = ?
        ORDER BY cn.date DESC
        LIMIT " . COURSE_TIMELINE_LIMIT);
    $notes->execute([$courseId]);
    foreach ($notes->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $entries[] = courseTimelineClassNoteEntry($row, $base);
    }

    usort($entries, static fn (array $a, array $b): int => $b['last_ts'] <=> $a['last_ts']);
    return array_slice($entries, 0, COURSE_TIMELINE_LIMIT);
}

/**
 * A unix-integer or text timestamp as unix time (0 when unparseable).
 */
function courseTimelineTimestamp(mixed $value): int
{
    if (is_numeric($value)) {
        return (int)$value;
    }
    return (int)strtotime((string)$value);
}

/**
 * Actor for a comment or note row carrying the author's people columns.
 *
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function courseTimelineAuthor(array $row, string $base): array
{
    $person = trim((string)($row['idir'] ?? '')) !== '' ? $row : null;
    return activityActor($person, activityActorKey($person['idir'] ?? null), $base);
}

/**
 * A change-request comment as a timeline entry.
 *
 * @param array<string, mixed> $row id, comment, created_at, changeid, category, and the author's people columns
 * @return array<string, mixed>
 */
function courseTimelineCommentEntry(array $row, string $base): array
{
    $ts = courseTimelineTimestamp($row['created_at'] ?? null);
    $category = trim((string)($row['category'] ?? ''));

    return [
        'id'       => 'comment-' . $row['id'],
        'actor'    => courseTimelineAuthor($row, $base),
        'headline' => [
            ['text' => 'commented on change request'],
            ['text' => $category !== '' ? $category : (string)$row['changeid'], 'url' => $base . '/course-changes/view.php?id=' . rawurlencode((string)$row['changeid'])],
        ],
        'also'     => null,
        'quote'    => (string)($row['comment'] ?? ''),
        'icon'     => activitySubjectKinds()['change']['icon'],
        'first_ts' => $ts,
        'last_ts'  => $ts,
        'links'    => [],
        'details'  => null,
    ];
}

/**
 * A class note as a timeline entry. On the course's own page the class is
 * named by its start date.
 *
 * @param array<string, mixed> $row id, note, date, class_id, start_date, and the author's people columns
 * @return array<string, mixed>
 */
function courseTimelineClassNoteEntry(array $row, string $base): array
{
    $ts = courseTimelineTimestamp($row['date'] ?? null);
    $start = courseTimelineTimestamp($row['start_date'] ?? null);

    return [
        'id'       => 'class-note-' . $row['id'],
        'actor'    => courseTimelineAuthor($row, $base),
        'headline' => [
            ['text' => 'added a note to class'],
            ['text' => $start > 0 ? date('M j, Y', $start) : (string)$row['class_id'], 'url' => $base . '/class.php?id=' . rawurlencode((string)$row['class_id'])],
        ],
        'also'     => null,
        'quote'    => (string)($row['note'] ?? ''),
        'icon'     => activitySubjectKinds()['class']['icon'],
        'first_ts' => $ts,
        'last_ts'  => $ts,
        'links'    => [],
        'details'  => null,
    ];
}

/**
 * The tab heading (outside the swapped region).
 *
 * @param array{base: string, courseId: string} $ctx
 */
function courseChangesHeaderRender(array $ctx): void
{
    ?>
<div class="d-flex justify-content-between align-items-center mb-3">
    <h2 class="h5 mb-0">Course Changes<?= docInfoIcon('docs/guides/change-requests.md', 'About Change Requests') ?></h2>
    <a href="<?= $ctx['base'] ?>/course-changes/create.php?courseid=<?= urlencode($ctx['courseId']) ?>" class="btn btn-success btn-sm">New Change Request</a>
</div>
    <?php
}

/**
 * The sub-row and the selected view — the region htmx swaps.
 *
 * @param array{active: list<array<string, mixed>>, completed: list<array<string, mixed>>, sync: list<array<string, mixed>>, timeline: list<array<string, mixed>>} $data
 * @param array{base: string, courseId: string, view: string} $ctx
 */
function courseChangesTabsRender(array $data, array $ctx): void
{
    $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES);
    $base = $ctx['base'];
    $view = $ctx['view'];
    $tone = static fn (array $map, ?string $value): string => $map[(string)$value] ?? 'secondary';
    $scopeTone = ['Minor' => 'success', 'Moderate' => 'warning', 'Major' => 'danger'];
    $progressTone = ['In Progress' => 'warning', 'In Review' => 'info', 'Ready to Publish' => 'primary'];
    $syncTone = ['new' => 'success', 'updated' => 'primary', 'reactivated' => 'info', 'removed_from_hub' => 'warning'];
    $href = '?id=' . urlencode($ctx['courseId']) . '&tab=changes&ch_tab=';
    ?>
<div id="course-changes-tabs">
    <?php courseSubNavRender('Change request views', [
        ['id' => 'chg-tab-active', 'label' => 'Active', 'badge' => count($data['active']), 'badgeClass' => 'bg-warning-subtle text-warning-emphasis', 'href' => $href . 'active', 'active' => $view === 'active'],
        ['id' => 'chg-tab-completed', 'label' => 'Completed', 'badge' => count($data['completed']), 'href' => $href . 'completed', 'active' => $view === 'completed'],
        ['id' => 'chg-tab-timeline', 'label' => 'Timeline', 'badge' => count($data['timeline']), 'href' => $href . 'timeline', 'active' => $view === 'timeline'],
    ], 'course-changes-tabs'); ?>

    <?php if ($view === 'active') : ?>
        <?php if ($data['active']) : ?>
            <?php foreach ($data['active'] as $change) :
                $scope = $tone($scopeTone, $change['scope']);
                $progress = $tone($progressTone, $change['progress']); ?>
            <div class="border rounded p-3 mb-2 <?= $change['urgent'] ? 'border-danger' : '' ?>">
                <div class="d-flex justify-content-between align-items-start mb-1">
                    <div class="d-flex align-items-center gap-2">
                        <a href="<?= $base ?>/course-changes/view.php?id=<?= $e((string)$change['changeid']) ?>" class="text-decoration-none fw-semibold"><?= $e((string)$change['category']) ?></a>
                        <?php if ($change['urgent']) : ?>
                            <span class="badge bg-danger">Urgent</span>
                        <?php endif; ?>
                        <span class="badge bg-<?= $scope ?>-subtle text-<?= $scope ?>-emphasis"><?= $e((string)($change['scope'] ?? '')) ?></span>
                        <span class="badge bg-<?= $progress ?>-subtle text-<?= $progress ?>-emphasis"><?= $e((string)($change['progress'] ?: 'Not Started')) ?></span>
                    </div>
                    <small class="text-body-secondary"><?= date('M j, Y', (int)$change['date_created']) ?></small>
                </div>
                <p class="mb-0 text-body-secondary"><?= $e((string)$change['summary']) ?></p>
            </div>
            <?php endforeach; ?>
        <?php else : ?>
        <p class="text-body-secondary">No active change requests.</p>
        <?php endif; ?>
    <?php endif; ?>

    <?php if ($view === 'completed') : ?>
        <?php if ($data['completed']) : ?>
            <?php foreach ($data['completed'] as $change) : ?>
            <div class="border rounded p-2 mb-2 bg-success-subtle border-success-subtle">
                <div class="d-flex justify-content-between align-items-center">
                    <div class="d-flex align-items-center gap-2">
                        <a href="<?= $base ?>/course-changes/view.php?id=<?= $e((string)$change['changeid']) ?>" class="text-decoration-none fw-semibold"><?= $e((string)$change['category']) ?></a>
                        <span class="badge bg-success-subtle text-success-emphasis"><?= $e((string)($change['scope'] ?? '')) ?></span>
                    </div>
                    <small class="text-body-secondary">Closed <?= date('M j, Y', (int)$change['date_modified']) ?></small>
                </div>
            </div>
            <?php endforeach; ?>
        <?php else : ?>
        <p class="text-body-secondary">No completed change requests.</p>
        <?php endif; ?>

        <?php if ($data['sync']) : ?>
    <h3 class="h6 mt-4 mb-2">Sync History</h3>
    <div class="card">
        <div class="table-responsive">
            <table class="table table-sm mb-0">
                <thead>
                    <tr>
                        <th scope="col">Date</th>
                        <th scope="col">Change</th>
                        <th scope="col">Field</th>
                        <th scope="col">Old</th>
                        <th scope="col">New</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($data['sync'] as $sc) :
                        $kind = $tone($syncTone, $sc['change_type']); ?>
                    <tr>
                        <td class="text-nowrap"><?= date('M j, Y', (int)strtotime((string)$sc['created_at'])) ?></td>
                        <td>
                            <span class="badge bg-<?= $kind ?>-subtle text-<?= $kind ?>-emphasis">
                                <?= $e(ucfirst(str_replace('_', ' ', (string)$sc['change_type']))) ?>
                            </span>
                        </td>
                        <td class="small"><code><?= $e((string)($sc['field_name'] ?? '')) ?></code></td>
                        <td class="small text-body-secondary" title="<?= $e((string)($sc['old_value'] ?? '')) ?>"><?= $e(mb_strimwidth((string)($sc['old_value'] ?? ''), 0, 40, '...')) ?></td>
                        <td class="small" title="<?= $e((string)($sc['new_value'] ?? '')) ?>"><?= $e(mb_strimwidth((string)($sc['new_value'] ?? ''), 0, 40, '...')) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="card-footer text-end">
            <a href="<?= $base ?>/sync/history.php?course_id=<?= urlencode($ctx['courseId']) ?>" class="small">View full sync history</a>
        </div>
    </div>
        <?php endif; ?>
    <?php endif; ?>

    <?php if ($view === 'timeline') : ?>
        <?php if ($data['timeline']) : ?>
    <div class="card">
        <ul class="list-group list-group-flush">
            <?php renderActivityEntries($data['timeline'], ['now' => time()]); ?>
        </ul>
    </div>
            <?php if (count($data['timeline']) >= COURSE_TIMELINE_LIMIT) : ?>
    <p class="small text-body-secondary mt-2 mb-0">Showing the latest <?= COURSE_TIMELINE_LIMIT ?> entries.</p>
            <?php endif; ?>
        <?php else : ?>
        <p class="text-body-secondary">No activity recorded yet.</p>
        <?php endif; ?>
    <?php endif; ?>

</div><!-- /#course-changes-tabs -->
    <?php
}
