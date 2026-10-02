<?php

/**
 * Course page Scheduling tab (#509): configuration, scheduling notes, and the
 * terms the course is scheduled in — three independently swapped htmx
 * sections. courseSchedulingLoad() owns the queries (the terms query and the
 * name/permission logic used to sit in course.php and its markup); each
 * section has its own renderer, shared by the full tab and its fragment.
 * The actions live in includes/scheduling_config_service.php.
 *
 * Deliberate changes from the inline tab:
 *   - Scheduling-note authors see edit/delete on their own notes. The tab
 *     compared a dropped `created_by` column, so only admins ever did (the
 *     same bug course notes had).
 *   - Note editing opens in a native <details>, not an inline onclick toggle.
 */

require_once __DIR__ . '/../actor.php';
require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../Parsedown.php';
require_once __DIR__ . '/../scheduling_config_service.php';

/**
 * @return array{
 *     config: ?array<string, mixed>,
 *     frequencies: list<array{id: int, label: string}>,
 *     schedulers: list<array{idir: string, name: string, title: string, hasPhoto: bool}>,
 *     notes: list<array{id: int, note: string, author: string, created_at: string, edited: bool, can_manage: bool}>,
 *     terms: list<array{id: int, name: string, status: string, classCount: int, editable: bool}>,
 *     canManage: bool
 * }
 */
function courseSchedulingLoad(PDO $db, string $courseId, Actor $actor): array
{
    $schedulers = [];
    foreach (getCourseSchedulers($db, $courseId) as $sc) {
        $name = trim(($sc['preferred_name'] ?? '') . ' ' . ($sc['last_name'] ?? ''));
        $schedulers[] = [
            'idir' => (string)$sc['idir'],
            'name' => $name !== '' ? $name : (string)($sc['name'] ?? $sc['idir']),
            'title' => (string)($sc['title'] ?? ''),
            'hasPhoto' => !empty($sc['profile_image']),
        ];
    }

    $notes = [];
    foreach (listCourseSchedulingNotes($db, $courseId) as $n) {
        if (!empty($n['author_preferred_name']) && !empty($n['author_last_name'])) {
            $author = $n['author_preferred_name'] . ' ' . $n['author_last_name'];
        } else {
            $author = !empty($n['author_name']) ? (string)$n['author_name'] : 'Unknown';
        }
        $notes[] = [
            'id' => (int)$n['id'],
            'note' => (string)$n['note'],
            'author' => $author,
            'created_at' => (string)$n['created_at'],
            'edited' => !empty($n['updated_at']),
            // Display only — editCourseSchedulingNote()/deleteCourseSchedulingNote() enforce it.
            'can_manage' => (int)$n['created_by_id'] === $actor->personId || $actor->isAdmin(),
        ];
    }

    // Terms to list: any draft or open term (so admins can add tentative
    // classes), plus any term of any status that already has this course.
    $stmt = $db->prepare(
        "SELECT t.id, t.name, t.status,"
        . " (SELECT COUNT(*) FROM scheduling_classes WHERE term_id = t.id AND course_id = ?) AS class_count"
        . " FROM scheduling_terms t"
        . " WHERE t.status IN ('draft', 'open')"
        . "    OR EXISTS (SELECT 1 FROM scheduling_classes sc WHERE sc.term_id = t.id AND sc.course_id = ?)"
        . " ORDER BY t.start_date DESC"
    );
    $stmt->execute([$courseId, $courseId]);
    $terms = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $t) {
        $terms[] = [
            'id' => (int)$t['id'],
            'name' => (string)$t['name'],
            'status' => (string)$t['status'],
            'classCount' => (int)$t['class_count'],
            'editable' => in_array($t['status'], ['draft', 'open'], true),
        ];
    }

    return [
        'config' => getCourseSchedulingConfig($db, $courseId),
        'frequencies' => array_map(
            static fn (array $f): array => ['id' => (int)$f['id'], 'label' => (string)$f['label']],
            listSchedulingFrequencies($db, true)
        ),
        'schedulers' => $schedulers,
        'notes' => $notes,
        'terms' => $terms,
        'canManage' => $actor->isAdmin(),
    ];
}

/**
 * @param array{base: string, courseId: string, csrfToken: string, message: string, messageType: string} $ctx
 * @return array{e: \Closure(string): string, postUrl: string, csrf: string, alert: string}
 */
function courseSchedulingCommon(array $ctx): array
{
    $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES);
    $alert = $ctx['message'] !== ''
        ? '<div class="alert alert-' . $e($ctx['messageType']) . ' py-2 small" role="alert">' . $e($ctx['message']) . '</div>'
        : '';
    return [
        'e' => $e,
        'postUrl' => $e($ctx['base'] . '/course.php?id=' . urlencode($ctx['courseId']) . '&tab=scheduling'),
        'csrf' => '<input type="hidden" name="csrf_token" value="' . $e($ctx['csrfToken']) . '">',
        'alert' => $alert,
    ];
}

/**
 * @param array<string, mixed> $data courseSchedulingLoad() output
 * @param array{base: string, courseId: string, csrfToken: string, message: string, messageType: string} $ctx
 */
function courseSchedulingConfigRender(array $data, array $ctx): void
{
    ['e' => $e, 'postUrl' => $postUrl, 'csrf' => $csrf, 'alert' => $alert] = courseSchedulingCommon($ctx);
    $base = $ctx['base'];
    $config = $data['config'];
    $schedulers = $data['schedulers'];
    ?>
<div id="scheduling-config-section" class="mb-4">
    <h2 class="h5 mb-3">Scheduling Configuration</h2>
    <?= $alert ?>

    <?php if ($schedulers) : ?>
        <div class="card border-info-subtle bg-info-subtle mb-3">
            <div class="card-body py-2 px-3">
                <label class="form-label small fw-semibold mb-1 d-block">
                    <i class="bi bi-person-check me-1" aria-hidden="true"></i>Scheduler<?= count($schedulers) > 1 ? 's' : '' ?>
                </label>
                <div class="d-flex flex-wrap gap-2">
                    <?php foreach ($schedulers as $sc) : ?>
                        <a href="<?= $base ?>/person.php?id=<?= urlencode($sc['idir']) ?>"
                           class="d-inline-flex align-items-center gap-1 text-decoration-none">
                            <?php if ($sc['hasPhoto']) : ?>
                                <img src="<?= $base ?>/profile-image.php?id=<?= urlencode($sc['idir']) ?>"
                                     alt="" class="rounded-circle" width="24" height="24"
                                     style="object-fit: cover;">
                            <?php else : ?>
                                <?= profilePlaceholder($sc['name'], 24) ?>
                            <?php endif; ?>
                            <span class="fw-semibold small"><?= $e($sc['name']) ?></span>
                            <?php if ($sc['title'] !== '') : ?>
                                <span class="small text-body-secondary">· <?= $e($sc['title']) ?></span>
                            <?php endif; ?>
                        </a>
                    <?php endforeach; ?>
                </div>
                <div class="form-text small mt-1">
                    Assign or change via the Scheduler role in the Course Team sidebar.
                </div>
            </div>
        </div>
    <?php else : ?>
        <div class="card border-warning-subtle bg-warning-subtle mb-3">
            <div class="card-body py-2 px-3 small">
                <i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>
                <strong>No scheduler assigned.</strong>
                This course will default to the team's designated class scheduler.
                Assign one via the Scheduler role in the Course Team sidebar.
            </div>
        </div>
    <?php endif; ?>

    <?php if ($data['canManage']) :
        $selectedFrequency = (int)($config['frequency_id'] ?? 0);
        $platform = (string)($config['webinar_platform'] ?? ''); ?>
        <form method="post" action="<?= $postUrl ?>"
              hx-post="<?= $postUrl ?>"
              hx-target="#scheduling-config-section" hx-swap="outerHTML"
              class="card bg-body-tertiary-subtle">
            <div class="card-body">
                <?= $csrf ?>
                <input type="hidden" name="action" value="save_scheduling_config">

                <div class="mb-3">
                    <label for="frequency_id" class="form-label small mb-1">Frequency</label>
                    <div class="d-flex gap-2 align-items-start">
                        <select id="frequency_id" name="frequency_id" class="form-select form-select-sm">
                            <option value="">— not set —</option>
                            <?php foreach ($data['frequencies'] as $f) : ?>
                                <option value="<?= $f['id'] ?>"
                                    <?= $selectedFrequency === $f['id'] ? 'selected' : '' ?>>
                                    <?= $e($f['label']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <a href="<?= $base ?>/scheduling/frequencies.php"
                           class="btn btn-sm btn-outline-secondary text-nowrap"
                           title="Manage frequencies">
                            <i class="bi bi-gear" aria-hidden="true"></i>
                        </a>
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label small mb-1 d-block">Webinar Platform</label>
                    <?php foreach ([['teams', 'Teams', 'Teams', ''], ['zoom', 'Zoom', 'Zoom', ''], ['none', '', '— not set —', ' text-body-secondary']] as [$slug, $value, $label, $labelClass]) : ?>
                    <div class="form-check form-check-inline">
                        <input class="form-check-input" type="radio" name="webinar_platform"
                               id="webinar_platform_<?= $slug ?>" value="<?= $value ?>"
                               <?= $platform === $value ? 'checked' : '' ?>>
                        <label class="form-check-label<?= $labelClass ?>" for="webinar_platform_<?= $slug ?>"><?= $label ?></label>
                    </div>
                    <?php endforeach; ?>
                </div>

                <div class="mb-3">
                    <label for="tech_support" class="form-label small mb-1">Tech Support</label>
                    <input type="text" id="tech_support" name="tech_support"
                           class="form-control form-control-sm"
                           value="<?= $e((string)($config['tech_support'] ?? '')) ?>"
                           placeholder="When tech support is needed">
                </div>

                <div class="mb-3">
                    <label for="facilitator_signup" class="form-label small mb-1">Facilitator Signup</label>
                    <input type="text" id="facilitator_signup" name="facilitator_signup"
                           class="form-control form-control-sm"
                           value="<?= $e((string)($config['facilitator_signup'] ?? '')) ?>"
                           placeholder="How facilitators are assigned">
                </div>

                <button type="submit" class="btn btn-sm btn-primary">Save</button>
            </div>
        </form>
    <?php elseif ($config) : ?>
        <div class="card bg-body-tertiary-subtle">
            <div class="card-body">
                <dl class="row mb-0">
                    <?php foreach (['frequency_label' => 'Frequency', 'webinar_platform' => 'Webinar Platform', 'tech_support' => 'Tech Support', 'facilitator_signup' => 'Facilitator Signup'] as $field => $label) : ?>
                        <?php if (!empty($config[$field])) : ?>
                            <dt class="col-sm-4"><?= $label ?></dt>
                            <dd class="col-sm-8"><?= $e((string)$config[$field]) ?></dd>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </dl>
            </div>
        </div>
    <?php else : ?>
        <div class="card bg-body-tertiary-subtle">
            <div class="card-body text-center py-4">
                <p class="text-body-secondary mb-0">No scheduling configuration for this course.</p>
            </div>
        </div>
    <?php endif; ?>
</div><!-- /#scheduling-config-section -->
    <?php
}

/**
 * @param array<string, mixed> $data courseSchedulingLoad() output
 * @param array{base: string, courseId: string, csrfToken: string, message: string, messageType: string} $ctx
 */
function courseSchedulingNotesRender(array $data, array $ctx): void
{
    ['e' => $e, 'postUrl' => $postUrl, 'csrf' => $csrf, 'alert' => $alert] = courseSchedulingCommon($ctx);
    $notes = $data['notes'];
    $parsedown = new Parsedown();
    $parsedown->setSafeMode(true);
    ?>
<div id="scheduling-notes-section" class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h2 class="h6 mb-0">Scheduling Notes
            <?php if (count($notes) > 0) : ?>
                <span class="badge bg-secondary-subtle text-secondary-emphasis"><?= count($notes) ?></span>
            <?php endif; ?>
        </h2>
    </div>
    <div class="card-body">
        <?= $alert ?>

        <details class="mb-3">
            <summary class="btn btn-sm btn-outline-success">Add a scheduling note</summary>
            <div class="p-2 mt-2 border rounded">
                <form method="post" action="<?= $postUrl ?>"
                      hx-post="<?= $postUrl ?>"
                      hx-target="#scheduling-notes-section" hx-swap="outerHTML">
                    <?= $csrf ?>
                    <input type="hidden" name="action" value="add_scheduling_note">
                    <div class="mb-2">
                        <textarea name="note" class="form-control form-control-sm" rows="3" placeholder="Historical note about scheduling..." aria-label="Scheduling note" data-easymde data-easymde-min-height="100px"></textarea>
                    </div>
                    <button type="submit" class="btn btn-sm btn-success">Add Note</button>
                </form>
            </div>
        </details>

        <?php foreach ($notes as $note) : ?>
            <div class="mb-2 p-2 bg-body-secondary rounded small">
                <div class="d-flex justify-content-between align-items-center mb-1">
                    <strong><?= $e($note['author']) ?></strong>
                    <div class="d-flex gap-1">
                        <span class="text-body-secondary" style="font-size: 0.75rem;">
                            <?= date('M j, Y g:ia', (int)strtotime($note['created_at'])) ?>
                            <?= $note['edited'] ? ' (edited)' : '' ?>
                        </span>
                        <?php if ($note['can_manage']) : ?>
                            <form method="post" action="<?= $postUrl ?>" class="d-inline"
                                  hx-post="<?= $postUrl ?>"
                                  hx-target="#scheduling-notes-section" hx-swap="outerHTML">
                                <?= $csrf ?>
                                <input type="hidden" name="action" value="delete_scheduling_note">
                                <input type="hidden" name="note_id" value="<?= $note['id'] ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-1 border-0"
                                        aria-label="Delete note"><i class="bi bi-trash"></i></button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="text-body-secondary"><?= $parsedown->text($note['note']) ?></div>

                <?php if ($note['can_manage']) : ?>
                    <details class="mt-1">
                        <summary class="text-body-secondary"><i class="bi bi-pencil" aria-hidden="true"></i> Edit note</summary>
                        <form method="post" action="<?= $postUrl ?>" class="mt-2"
                              hx-post="<?= $postUrl ?>"
                              hx-target="#scheduling-notes-section" hx-swap="outerHTML">
                            <?= $csrf ?>
                            <input type="hidden" name="action" value="edit_scheduling_note">
                            <input type="hidden" name="note_id" value="<?= $note['id'] ?>">
                            <textarea name="note" class="form-control form-control-sm mb-1" rows="2" aria-label="Edit scheduling note" data-easymde data-easymde-min-height="100px"><?= $e($note['note']) ?></textarea>
                            <button type="submit" class="btn btn-sm btn-primary">Save</button>
                        </form>
                    </details>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>

        <?php if (empty($notes)) : ?>
            <p class="text-body-secondary small mb-0">No scheduling notes yet.</p>
        <?php endif; ?>
    </div>
</div><!-- /#scheduling-notes-section -->
    <?php
}

/**
 * @param array<string, mixed> $data courseSchedulingLoad() output
 * @param array{base: string, courseId: string, csrfToken: string, message: string, messageType: string} $ctx
 */
function courseSchedulingTermsRender(array $data, array $ctx): void
{
    ['e' => $e, 'postUrl' => $postUrl, 'csrf' => $csrf, 'alert' => $alert] = courseSchedulingCommon($ctx);
    $base = $ctx['base'];
    $courseParam = urlencode($ctx['courseId']);
    $canManage = $data['canManage'];
    // A frequency set on the course drives the one-click series vs. the manual add.
    $hasFrequency = !empty($data['config']['frequency_id']);
    $frequencyLabel = (string)($data['config']['frequency_label'] ?? '');
    $termBadge = ['draft' => 'secondary', 'open' => 'info', 'finalized' => 'warning', 'submitted' => 'success'];
    ?>
<div id="scheduling-terms-section">
<div class="d-flex justify-content-between align-items-center mb-3">
    <h2 class="h5 mb-0">Scheduled Terms</h2>
    <?php if ($canManage) : ?>
    <a href="<?= $base ?>/scheduling/" class="btn btn-sm btn-outline-primary">
        <i class="bi bi-calendar3 me-1" aria-hidden="true"></i>Scheduling Dashboard
    </a>
    <?php endif; ?>
</div>
    <?= $alert ?>
    <?php if ($data['terms']) : ?>
        <?php foreach ($data['terms'] as $term) :
            $tone = $termBadge[$term['status']] ?? 'secondary';
            $count = $term['classCount']; ?>
    <div class="card bg-body-tertiary-subtle mb-2">
        <div class="card-body py-2">
            <div class="d-flex justify-content-between align-items-center">
                <div>
                    <?php if ($canManage) : ?>
                    <a href="<?= $base ?>/scheduling/term.php?id=<?= $term['id'] ?>"
                       class="text-decoration-none text-body-emphasis fw-semibold">
                        <?= $e($term['name']) ?>
                    </a>
                    <?php else : ?>
                    <span class="fw-semibold"><?= $e($term['name']) ?></span>
                    <?php endif; ?>
                    <span class="small text-body-secondary ms-2">
                        <?= $count ?> class<?= $count !== 1 ? 'es' : '' ?>
                    </span>
                </div>
                <span class="badge bg-<?= $tone ?>-subtle text-<?= $tone ?>-emphasis">
                    <?= $e(ucfirst($term['status'])) ?>
                </span>
            </div>
            <?php if ($canManage && $term['editable'] && $count === 0) : ?>
                <div class="mt-2">
                    <?php if ($hasFrequency) : ?>
                        <form method="post" action="<?= $postUrl ?>"
                              hx-post="<?= $postUrl ?>"
                              hx-target="#scheduling-terms-section" hx-swap="outerHTML">
                            <?= $csrf ?>
                            <input type="hidden" name="action" value="create_scheduling_series">
                            <input type="hidden" name="term_id" value="<?= $term['id'] ?>">
                            <div class="mb-2">
                                <label for="preferred_weekday_<?= $term['id'] ?>" class="form-label small mb-1">Start on</label>
                                <select id="preferred_weekday_<?= $term['id'] ?>" name="preferred_weekday" class="form-select form-select-sm">
                                    <option value="">Auto (first weekday of term)</option>
                                    <?php foreach ([1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday'] as $dow => $dayName) : ?>
                                    <option value="<?= $dow ?>">1st <?= $dayName ?> of term</option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="d-flex gap-2 flex-wrap">
                                <button type="submit" class="btn btn-sm btn-primary">
                                    <i class="bi bi-magic me-1" aria-hidden="true"></i>
                                    Create <?= $e(strtolower($frequencyLabel)) ?> series
                                </button>
                                <a href="<?= $base ?>/scheduling/add-class.php?term_id=<?= $term['id'] ?>&course=<?= $courseParam ?>"
                                   class="btn btn-sm btn-outline-secondary">Customize&hellip;</a>
                            </div>
                        </form>
                    <?php else : ?>
                        <a href="<?= $base ?>/scheduling/add-class.php?term_id=<?= $term['id'] ?>&course=<?= $courseParam ?>"
                           class="btn btn-sm btn-outline-primary">
                            <i class="bi bi-plus-circle me-1" aria-hidden="true"></i>Add tentative class series
                        </a>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
        <?php endforeach; ?>
    <?php else : ?>
<div class="card bg-body-tertiary-subtle">
    <div class="card-body text-center py-4">
        <p class="text-body-secondary mb-0">This course hasn't been added to any scheduling terms yet.</p>
    </div>
</div>
    <?php endif; ?>
</div><!-- /#scheduling-terms-section -->
    <?php
}
