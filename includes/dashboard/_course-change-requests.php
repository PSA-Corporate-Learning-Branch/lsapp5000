<?php

/**
 * Dashboard widget: course-change-requests — "Course change requests" (#266).
 *
 * NOT the Service Requests chart. That one summarizes `classes_changes` — the
 * requests operations handle against a scheduled CLASS. This is
 * `courses_changes`: change requests raised against a COURSE. Different table,
 * different workflow, similar names. Do not merge them.
 *
 * `courses_changes` has no `status` column. It has two independent axes:
 *   progress        Not Started | In Progress | In Review | Ready to Publish | Closed
 *   approval_status Pending | Approved | On Hold | Not Required | Denied | ''
 *
 * The widget reports the workflow axis, because that is what the team acts on,
 * and pulls out the one governance number that is actionable: requests still
 * open AND still awaiting approval.
 *
 * THE TRAP, and the reason the approval count is qualified: most Pending rows
 * are Closed. On dev, 36 rows are approval_status='Pending' but 32 of them have
 * progress='Closed' — historical residue, not a queue. A widget reporting raw
 * Pending would announce a backlog of 36 when the real number is 4.
 */

/**
 * The workflow axis, in the order the CHECK constraint declares it — which is
 * also the order work moves through. 'Closed' is deliberately absent: this
 * widget is about what is outstanding.
 */
const DASHBOARD_CHANGE_REQUEST_PROGRESS = ['Not Started', 'In Progress', 'In Review', 'Ready to Publish'];

/**
 * @param array{base: string, user: array<string, mixed>, weekOffset: int, tax: string} $ctx
 * @return array{buckets: array<string, int>, open: int, awaitingApproval: int}
 */
function dashboardLoadCourseChangeRequests(PDO $db, array $ctx): array
{
    // One query for both numbers: the per-progress counts and, folded in, how
    // many of those open rows are also awaiting approval.
    $rows = $db->query("
        SELECT progress,
               COUNT(*) AS n,
               SUM(CASE WHEN approval_status = 'Pending' THEN 1 ELSE 0 END) AS pending
        FROM courses_changes
        WHERE progress != 'Closed'
        GROUP BY progress
    ")->fetchAll(PDO::FETCH_ASSOC);

    // Zero-fill: an empty bucket is information ("nothing in review"), and the
    // pipeline reads wrong with stages missing.
    $buckets = array_fill_keys(DASHBOARD_CHANGE_REQUEST_PROGRESS, 0);
    $open = 0;
    $awaitingApproval = 0;

    foreach ($rows as $row) {
        $progress = (string)$row['progress'];
        $n = (int)$row['n'];
        $open += $n;
        $awaitingApproval += (int)$row['pending'];
        if (array_key_exists($progress, $buckets)) {
            $buckets[$progress] = $n;
        }
        // A progress value outside the CHECK vocabulary still counts toward the
        // total — it is open work — it just has no bucket to sit in.
    }

    return [
        'buckets'          => $buckets,
        'open'             => $open,
        'awaitingApproval' => $awaitingApproval,
    ];
}

/**
 * @param array{buckets?: array<string, int>, open?: int, awaitingApproval?: int} $data
 * @param array{base: string, user: array<string, mixed>, weekOffset: int, tax: string} $ctx
 */
function dashboardRenderCourseChangeRequests(array $data, array $ctx): void
{
    $base = $ctx['base'];
    $buckets = $data['buckets'] ?? [];
    $open = (int)($data['open'] ?? 0);
    $awaiting = (int)($data['awaitingApproval'] ?? 0);
    ?>
    <div class="card h-100">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h2 class="h6 mb-0">
                <i class="bi bi-pencil-square me-1" aria-hidden="true"></i> Course change requests<?= docInfoIcon('docs/guides/change-requests.md', 'About course change requests') ?>
            </h2>
            <span class="badge bg-primary-subtle text-primary-emphasis"><?= $open ?> open</span>
        </div>
        <div class="card-body">
            <?php if ($open === 0) : ?>
                <?php // Deliberately not silent. Most widgets vanish when empty, but "nothing
                      // outstanding" is the answer this widget exists to give — and a status
                      // panel that disappears on good news reads as broken. ?>
                <p class="text-body-secondary mb-0">
                    <i class="bi bi-check-circle me-1 text-success" aria-hidden="true"></i> No open change requests.
                </p>
            <?php else : ?>
                <div class="row g-2 text-center">
                    <?php foreach ($buckets as $progress => $count) : ?>
                    <div class="col-6 col-xl-3">
                        <a href="<?= $base ?>/course-changes/?progress%5B%5D=<?= urlencode($progress) ?>"
                           class="card text-decoration-none h-100 border-0 bg-body-tertiary">
                            <div class="card-body py-2 px-1">
                                <div class="fs-4 fw-bold <?= $count > 0 ? 'text-body' : 'text-body-secondary' ?>"><?= $count ?></div>
                                <div class="text-body-secondary" style="font-size: 0.7rem;"><?= htmlspecialchars($progress) ?></div>
                            </div>
                        </a>
                    </div>
                    <?php endforeach; ?>
                </div>

                <?php if ($awaiting > 0) : ?>
                <div class="alert alert-warning-subtle border border-warning-subtle text-body-emphasis small mt-3 mb-0 py-2" role="status">
                    <i class="bi bi-hourglass-split me-1" aria-hidden="true"></i>
                    <a href="<?= $base ?>/course-changes/" class="text-decoration-none text-reset fw-semibold"><?= $awaiting ?></a>
                    awaiting approval
                </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>
        <div class="card-footer">
            <a href="<?= $base ?>/course-changes/" class="small text-decoration-none">View all change requests <i class="bi bi-arrow-right" aria-hidden="true"></i></a>
        </div>
    </div>
    <?php
}
