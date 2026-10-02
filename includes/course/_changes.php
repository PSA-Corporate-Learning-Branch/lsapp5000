<?php

/**
 * Course page Course Changes tab (#509): active and completed change
 * requests, the ELM sync history, and the course activity timeline, under an
 * Active / Completed / Timeline sub-row whose views htmx swaps in place.
 *
 * courseChangesLoad() owns the queries (they ran at the top of course.php)
 * and shapes each timeline row with courseTimelineEvent(), a pure function;
 * the renderers present it. course.php also reads the counts for the nav.
 *
 * Deliberate change: class notes in the timeline are dated by their `date`
 * and credited to their author. The query used the note's id — a text slug —
 * as its timestamp, so class notes carried no date and, sorting as text
 * above every real date, crowded the top of the 50-item timeline.
 */

require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../Parsedown.php';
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

/**
 * @return array{
 *     active: list<array<string, mixed>>,
 *     completed: list<array<string, mixed>>,
 *     sync: list<array<string, mixed>>,
 *     timeline: list<array{kind: string, icon: string, label: string, actor: string, ts: int, detail: string}>
 * }
 */
function courseChangesLoad(PDO $db, string $courseId): array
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

    // Activity timeline: change-request comments, class notes, course audit
    // entries and team changes, newest first.
    $timeline = $db->prepare("
        SELECT 'comment' AS type, cmt.created_at AS timestamp, ctp.name AS actor,
               cmt.comment AS detail, cc.changeid AS ref_id, cc.category AS ref_label
        FROM courses_changes_comments cmt
        JOIN courses_changes cc ON cmt.changeid = cc.changeid
        LEFT JOIN people ctp ON ctp.id = cmt.created_by_id
        WHERE cc.courseid = :cid1
        UNION ALL
        SELECT 'class_note' AS type, cn.date AS timestamp, COALESCE(np.name, '') AS actor,
               cn.note AS detail, cn.class_id AS ref_id, 'Class Note' AS ref_label
        FROM classes_notes cn
        JOIN classes cl ON cn.class_id = cl.class_id
        LEFT JOIN people np ON np.id = cn.noted_by_person_id
        WHERE cl.course_id = :cid2
        UNION ALL
        SELECT 'audit' AS type, al.created_at AS timestamp, al.actor AS actor,
               COALESCE(al.changes_json, al.context_json) AS detail,
               al.entity_id AS ref_id, al.action AS ref_label
        FROM audit_log al
        WHERE al.entity_type = 'courses' AND al.entity_id = :cid3
        UNION ALL
        SELECT 'team_change' AS type, al.created_at AS timestamp, al.actor AS actor,
               al.context_json AS detail, al.entity_id AS ref_id, al.action AS ref_label
        FROM audit_log al
        WHERE al.entity_type = 'courses_people' AND al.context_json LIKE :cid4
        ORDER BY timestamp DESC
        LIMIT 50
    ");
    $timeline->execute([':cid1' => $courseId, ':cid2' => $courseId, ':cid3' => $courseId, ':cid4' => '%' . $courseId . '%']);

    return [
        'active' => $activeRows,
        'completed' => $completed->fetchAll(PDO::FETCH_ASSOC),
        'sync' => $sync->fetchAll(PDO::FETCH_ASSOC),
        'timeline' => array_map('courseTimelineEvent', $timeline->fetchAll(PDO::FETCH_ASSOC)),
    ];
}

/**
 * One timeline row as display data. The label is raw text; the template
 * escapes it once.
 *
 * @param array<string, mixed> $row
 * @return array{kind: string, icon: string, label: string, actor: string, ts: int, detail: string}
 */
function courseTimelineEvent(array $row): array
{
    $type = (string)$row['type'];
    $ref = (string)($row['ref_label'] ?? '');
    $detail = (string)($row['detail'] ?? '');

    if ($type === 'audit' && $detail !== '' && $detail[0] === '{') {
        $changes = json_decode($detail, true);
        if ($changes) {
            $fields = array_keys($changes);
            $detail = 'Changed: ' . implode(', ', array_slice($fields, 0, 5));
            if (count($fields) > 5) {
                $detail .= ' +' . (count($fields) - 5) . ' more';
            }
        }
    }
    if ($type === 'team_change' && $detail !== '' && $detail[0] === '{') {
        $ctx = json_decode($detail, true);
        if ($ctx) {
            // New rows: snake_case ('role'); historical rows: PascalCase ('Role').
            $detail = ($ctx['role'] ?? $ctx['Role'] ?? 'Role') . ': ' . ($ctx['IDIR'] ?? '');
        }
    }

    $timestamp = $row['timestamp'] ?? '';
    return [
        'kind' => $type,
        'icon' => match ($type) {
            'comment' => 'bi-chat-text',
            'class_note' => 'bi-journal-text',
            'audit' => 'bi-shield-check',
            'team_change' => 'bi-people',
            default => 'bi-circle',
        },
        'label' => match ($type) {
            'comment' => 'Comment on ' . $ref,
            'class_note' => 'Class note',
            'audit' => ucfirst($ref !== '' ? $ref : 'change'),
            'team_change' => 'Team member ' . ($ref === 'insert' ? 'added' : ($ref === 'delete' ? 'removed' : 'updated')),
            default => $type,
        },
        'actor' => (string)($row['actor'] ?? ''),
        'ts' => is_numeric($timestamp) ? (int)$timestamp : (int)strtotime((string)$timestamp),
        'detail' => $detail,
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
 * @param array{active: list<array<string, mixed>>, completed: list<array<string, mixed>>, sync: list<array<string, mixed>>, timeline: list<array{kind: string, icon: string, label: string, actor: string, ts: int, detail: string}>} $data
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
        <div class="card-body p-0">
            <div class="list-group list-group-flush">
                <?php foreach ($data['timeline'] as $event) : ?>
                <div class="list-group-item px-3 py-2">
                    <div class="d-flex justify-content-between align-items-start">
                        <div>
                            <i class="bi <?= $event['icon'] ?> text-body-secondary me-1" aria-hidden="true"></i>
                            <strong class="small"><?= $e($event['label']) ?></strong>
                            <?php if ($event['actor'] !== '') : ?>
                                <span class="text-body-secondary small">by <?= $e($event['actor']) ?></span>
                            <?php endif; ?>
                        </div>
                        <small class="text-body-secondary text-nowrap"><?= $event['ts'] ? date('M j, Y g:ia', $event['ts']) : '' ?></small>
                    </div>
                    <?php if ($event['detail'] !== '') : ?>
                        <div class="small text-body-secondary mt-1"><?= $e(mb_strimwidth($event['detail'], 0, 200, '...')) ?></div>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
        <?php else : ?>
        <p class="text-body-secondary">No activity recorded yet.</p>
        <?php endif; ?>
    <?php endif; ?>

</div><!-- /#course-changes-tabs -->
    <?php
}
