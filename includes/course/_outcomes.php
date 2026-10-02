<?php

/**
 * Course Learning Outcomes panel on Course Info (#509).
 *
 * Same split as notes and links: a loader that owns the queries and a renderer
 * that only presents supplied data, shared by the full page and the htmx
 * outcomes fragment. The actions live in includes/course_outcome_service.php.
 * The <outcome-picker> markup is unchanged: its native <select> and the "New
 * outcome" disclosure are the no-JS control; the custom element upgrades them.
 */

require_once __DIR__ . '/../actor.php';
require_once __DIR__ . '/../course_outcome_service.php';

/**
 * @return array{outcomes: list<array{id: int, name: string}>, allOutcomes: list<array{id: int, name: string}>, canManage: bool}
 */
function courseOutcomesLoad(PDO $db, string $courseId, Actor $actor): array
{
    $outcomes = array_map(
        static fn (array $o): array => ['id' => $o['id'], 'name' => $o['name']],
        getCourseOutcomes($db, $courseId)
    );
    $canManage = $actor->isAdmin();

    return [
        'outcomes' => $outcomes,
        // The picker's options are only needed by someone who can add.
        'allOutcomes' => $canManage ? getAllLearningOutcomes($db) : [],
        'canManage' => $canManage,
    ];
}

/**
 * @param array{outcomes: list<array{id: int, name: string}>, allOutcomes: list<array{id: int, name: string}>, canManage: bool} $data
 * @param array{base: string, courseId: string, csrfToken: string, message: string, messageType: string} $ctx
 */
function courseOutcomesRender(array $data, array $ctx): void
{
    $outcomes = $data['outcomes'];
    $postUrl = $ctx['base'] . '/course.php?id=' . urlencode($ctx['courseId']);
    $csrf = '<input type="hidden" name="csrf_token" value="' . htmlspecialchars($ctx['csrfToken']) . '">';
    ?>
<div id="course-outcomes-section" data-pf-anchor="course-outcomes">
    <?php if ($outcomes || $data['canManage']) : ?>
    <div class="card mb-3">
        <div class="card-header"><h2 class="h6 mb-0">Learning Outcomes
            <?php if (count($outcomes) > 0) : ?>
                <span class="badge bg-secondary-subtle text-secondary-emphasis"><?= count($outcomes) ?></span>
            <?php endif; ?>
        </h2></div>
        <div class="card-body">
            <?php if ($ctx['message'] !== '') : ?>
                <div class="alert alert-<?= htmlspecialchars($ctx['messageType'] ?: 'info') ?> py-1 px-2 small mb-2" role="alert"><?= htmlspecialchars($ctx['message']) ?></div>
            <?php endif; ?>
            <?php if ($outcomes) : ?>
            <ul class="mb-0 ps-3">
                <?php foreach ($outcomes as $outcome) : ?>
                <li class="mb-1">
                    <?= htmlspecialchars($outcome['name']) ?>
                    <?php if ($data['canManage']) : ?>
                    <form method="post" action="<?= htmlspecialchars($postUrl) ?>" class="d-inline"
                          hx-post="<?= htmlspecialchars($postUrl) ?>" hx-target="#course-outcomes-section" hx-swap="outerHTML">
                        <?= $csrf ?>
                        <input type="hidden" name="action" value="remove_outcome">
                        <input type="hidden" name="outcome_id" value="<?= $outcome['id'] ?>">
                        <button type="submit" class="btn btn-sm py-0 px-1 border-0 text-danger" aria-label="Remove outcome: <?= htmlspecialchars($outcome['name'], ENT_QUOTES) ?>"><i class="bi bi-trash" aria-hidden="true"></i></button>
                    </form>
                    <?php endif; ?>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php else : ?>
            <p class="text-body-secondary small mb-0">No learning outcomes recorded yet.</p>
            <?php endif; ?>

            <?php if ($data['canManage']) : ?>
            <form method="post" action="<?= htmlspecialchars($postUrl) ?>" class="mt-3"
                  hx-post="<?= htmlspecialchars($postUrl) ?>" hx-target="#course-outcomes-section" hx-swap="outerHTML">
                <?= $csrf ?>
                <input type="hidden" name="action" value="add_outcome">
                <outcome-picker class="d-block" data-placeholder="Type to search or create an outcome…">
                    <label class="form-label small mb-1" for="outcome-picker-select">Add an outcome</label>
                    <div class="input-group input-group-sm">
                        <select name="outcome_id" id="outcome-picker-select" class="form-select">
                            <option value="">Choose an existing outcome…</option>
                            <?php foreach ($data['allOutcomes'] as $option) : ?>
                                <option value="<?= $option['id'] ?>"><?= htmlspecialchars($option['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <button type="submit" class="btn btn-outline-success" data-op-add>Add</button>
                    </div>
                    <details class="mt-2" data-op-new>
                        <summary class="small text-body-secondary">New outcome (becomes available to all courses)</summary>
                        <div class="input-group input-group-sm mt-1">
                            <input type="text" class="form-control" name="outcome_new" maxlength="<?= LEARNING_OUTCOME_MAX_LENGTH ?>" autocomplete="off"
                                   aria-label="New outcome text" placeholder="e.g. Recognize key risk areas where fraud can occur">
                            <button type="submit" class="btn btn-outline-success">Create &amp; add</button>
                        </div>
                    </details>
                </outcome-picker>
            </form>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>
</div><!-- /#course-outcomes-section -->
    <?php
}
