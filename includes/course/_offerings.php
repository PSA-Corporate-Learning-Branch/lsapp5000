<?php

/**
 * Current offering for a self-paced course (#441).
 *
 * eLearning and Curated Pathway courses on the PSA Learning System have no Classes section — there are no
 * upcoming sessions — but each still runs as one ELM class whose code staff
 * need (ITEM-2740-1). courseOfferingsLoad() picks the current (active)
 * offering, the earlier ones, and the next code; courseOfferingsSummary() is
 * the pure part. courseOfferingsRender() draws the block, self-contained so it
 * can sit wherever the page wants it (today: inside the Registration card).
 */

require_once __DIR__ . '/../actor.php';
require_once __DIR__ . '/../course_offering_service.php';

/**
 * @param array<string, mixed> $course Needs course_id, status, platform, item_code, delivery_method_slug.
 * @return ?array<string, mixed> Null when the course's delivery method has no offerings.
 */
function courseOfferingsLoad(PDO $db, array $course, Actor $actor): ?array
{
    if (!courseHasOfferings($course)) {
        return null;
    }
    $stmt = $db->prepare(
        "SELECT class_id, item_code, status, start_date FROM classes
         WHERE course_id = ? AND COALESCE(status, '') <> 'Deleted'"
    );
    $stmt->execute([(string)$course['course_id']]);

    return courseOfferingsSummary($course, $stmt->fetchAll(PDO::FETCH_ASSOC), $actor->isAdmin(), date('Y-m-d'));
}

/**
 * @param array<string, mixed> $course
 * @param list<array<string, mixed>> $rows Non-deleted classes of the course.
 * @return array{
 *     current: ?array{class_id: string, item_code: string, status: string, start_date: string},
 *     earlier: list<array{class_id: string, item_code: string, status: string, start_date: string}>,
 *     activeCount: int, nextCode: string, warnMultiple: bool, warnMissing: bool,
 *     canManage: bool, today: string
 * }
 */
function courseOfferingsSummary(array $course, array $rows, bool $canManage, string $today): array
{
    $offerings = array_map(static fn (array $r): array => [
        'class_id' => (string)$r['class_id'],
        'item_code' => (string)($r['item_code'] ?? ''),
        'status' => (string)($r['status'] ?? ''),
        'start_date' => (string)($r['start_date'] ?? ''),
    ], $rows);
    // Newest first; class_id (a creation timestamp) breaks same-day ties.
    usort($offerings, static fn (array $a, array $b): int => [$b['start_date'], $b['class_id']] <=> [$a['start_date'], $a['class_id']]);

    $active = array_values(array_filter($offerings, static fn (array $o): bool => $o['status'] === 'Active'));
    $current = $active[0] ?? null;
    $earlier = array_values(array_filter($offerings, static fn (array $o): bool => $current === null || $o['class_id'] !== $current['class_id']));

    return [
        'current' => $current,
        'earlier' => $earlier,
        'activeCount' => count($active),
        'nextCode' => courseNextOfferingCode((string)($course['item_code'] ?? ''), array_column($offerings, 'item_code')),
        'warnMultiple' => count($active) > 1,
        // Learners can't enrol in an active course without one (offerings are
        // PSA Learning System only — see courseHasOfferings()).
        'warnMissing' => $current === null && ($course['status'] ?? '') === 'Active',
        'canManage' => $canManage,
        'today' => $today,
    ];
}

/**
 * @param array<string, mixed> $data courseOfferingsSummary()
 * @param array{base: string, courseId: string, csrfToken: string} $ctx
 */
function courseOfferingsRender(array $data, array $ctx): void
{
    $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES);
    $date = static fn (string $ymd): string => ($ts = strtotime($ymd)) !== false ? date('M j, Y', $ts) : $ymd;
    $base = $ctx['base'];
    $current = $data['current'];
    $formId = 'offering-' . preg_replace('/[^A-Za-z0-9_-]/', '', $ctx['courseId']);
    ?>
<div class="mt-2 pt-2 border-top small" data-pf-anchor="course-offering">
    <?php if ($current !== null) : ?>
        <div class="d-flex flex-wrap align-items-baseline gap-1">
            <span class="text-body-secondary">Current offering</span>
            <?php if ($current['item_code'] !== '') : ?>
                <a href="<?= $e($base . '/class.php?id=' . urlencode($current['class_id'])) ?>" class="text-decoration-none"><code class="text-body-emphasis"><?= $e($current['item_code']) ?></code></a>
                <copy-text copy-value="<?= $e($current['item_code']) ?>" aria-label="Copy offering code"></copy-text>
            <?php else : ?>
                <a href="<?= $e($base . '/class.php?id=' . urlencode($current['class_id'])) ?>" class="text-warning-emphasis">no code recorded</a>
            <?php endif; ?>
            <?php if ($current['start_date'] !== '') : ?>
                <span class="text-body-secondary">&middot; Active since <?= $e($date($current['start_date'])) ?></span>
            <?php endif; ?>
        </div>
    <?php else : ?>
        <div class="<?= $data['warnMissing'] ? 'text-warning-emphasis' : 'text-body-secondary' ?>">
            <?php if ($data['warnMissing']) : ?>
                <i class="bi bi-exclamation-triangle-fill me-1" aria-hidden="true"></i>
            <?php endif; ?>
            No active class offering recorded<?= $data['warnMissing'] ? '' : '.' ?>
        </div>
    <?php endif; ?>
    <?php if ($data['warnMultiple']) : ?>
        <div class="text-warning-emphasis mt-1">
            <i class="bi bi-exclamation-triangle-fill me-1" aria-hidden="true"></i><?= (int)$data['activeCount'] ?> active offerings &mdash; only one should be active. The newest is shown.
        </div>
    <?php endif; ?>

    <?php if ($data['earlier'] !== []) : ?>
        <details class="mt-1">
            <summary class="text-body-secondary">Other offerings (<?= count($data['earlier']) ?>)</summary>
            <ul class="list-unstyled mb-0 mt-1">
                <?php foreach ($data['earlier'] as $o) : ?>
                    <li>
                        <a href="<?= $e($base . '/class.php?id=' . urlencode($o['class_id'])) ?>" class="text-decoration-none"><code><?= $e($o['item_code'] !== '' ? $o['item_code'] : '(no code)') ?></code></a>
                        <span class="text-body-secondary">&middot; <?= $e($o['status'] !== '' ? $o['status'] : 'No status') ?><?= $o['start_date'] !== '' ? ' &middot; ' . $e($date($o['start_date'])) : '' ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
        </details>
    <?php endif; ?>

    <?php if ($data['canManage']) : ?>
        <?php // Invoker commands open the native modal in plain HTML — no script (#441). ?>
        <button type="button" commandfor="<?= $formId ?>-dialog" command="show-modal" class="btn btn-sm btn-link p-0 mt-1 text-body-secondary">
            New offering&hellip;
        </button>
        <dialog id="<?= $formId ?>-dialog" class="app-dialog" aria-labelledby="<?= $formId ?>-title" closedby="any">
            <form method="post" action="<?= $e($base . '/course.php?id=' . urlencode($ctx['courseId'])) ?>">
                <div class="d-flex align-items-start justify-content-between gap-3 mb-3">
                    <h2 id="<?= $formId ?>-title" class="h5 mb-0">New offering</h2>
                    <button type="button" commandfor="<?= $formId ?>-dialog" command="close" class="btn-close" aria-label="Close"></button>
                </div>
                <input type="hidden" name="csrf_token" value="<?= $e($ctx['csrfToken']) ?>">
                <input type="hidden" name="action" value="add_offering">
                <div class="mb-3">
                    <label for="<?= $formId ?>-code" class="form-label">ELM class code</label>
                    <input type="text" id="<?= $formId ?>-code" name="offering_code" class="form-control font-monospace"
                           value="<?= $e($data['nextCode']) ?>" required autofocus aria-describedby="<?= $formId ?>-code-help">
                    <div id="<?= $formId ?>-code-help" class="form-text">The class code from ELM<?= $data['nextCode'] !== '' ? '; suggested from the highest code used so far' : '' ?>.</div>
                </div>
                <div class="mb-3">
                    <label for="<?= $formId ?>-date" class="form-label">Available from</label>
                    <input type="date" id="<?= $formId ?>-date" name="offering_start_date" class="form-control"
                           value="<?= $e($data['today']) ?>" required>
                </div>
                <?php if ($current !== null) : ?>
                    <div class="form-check mb-3">
                        <input type="checkbox" id="<?= $formId ?>-close" name="close_current" value="1" checked class="form-check-input" aria-describedby="<?= $formId ?>-close-help">
                        <label for="<?= $formId ?>-close" class="form-check-label">
                            Close <?= $data['activeCount'] > 1 ? 'all active offerings' : $e($current['item_code'] !== '' ? $current['item_code'] : 'the current offering') ?>
                        </label>
                        <div id="<?= $formId ?>-close-help" class="form-text mt-0">Leave unticked to add the new offering as Pending instead.</div>
                    </div>
                <?php endif; ?>
                <div class="d-flex justify-content-end gap-2">
                    <button type="button" commandfor="<?= $formId ?>-dialog" command="close" class="btn btn-outline-secondary">Cancel</button>
                    <button type="submit" class="btn btn-primary">Record offering</button>
                </div>
            </form>
        </dialog>
    <?php endif; ?>
</div>
    <?php
}
