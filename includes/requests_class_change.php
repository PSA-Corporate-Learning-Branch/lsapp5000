<?php

require_once __DIR__ . '/class_service_request_form.php';

/**
 * Render the full picker on ordinary requests and the same fragment for htmx.
 * @param list<array<string, mixed>> $courses
 * @param list<array<string, mixed>> $classes
 * @param array<string, mixed>|null $selectedClass
 */
function renderClassChangePicker(array $courses, string $courseId, array $classes, ?array $selectedClass): void
{
    $base = APP_BASE_PATH;
    ?>
    <div id="class-change-flow">
        <form method="get" action="<?= $base ?>/requests.php#class-requests" class="mb-3"
              hx-get="<?= $base ?>/requests.php" hx-trigger="change, submit"
              hx-target="#class-change-flow" hx-swap="outerHTML" hx-push-url="true"
              hx-sync="closest #class-change-flow:replace">
            <label for="change-class-course" class="form-label fw-semibold">Which course?</label>
            <select name="change_course" id="change-class-course" class="form-select" required>
                <option value="">Choose a course&hellip;</option>
                <?php foreach ($courses as $course) : ?>
                    <option value="<?= htmlspecialchars($course['course_id']) ?>" <?= $courseId === $course['course_id'] ? 'selected' : '' ?>>
                        <?= htmlspecialchars($course['course_name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="btn btn-outline-primary btn-sm mt-2">Show Class Offerings</button>
        </form>

        <?php if ($courseId !== '') : ?>
            <?php if (!$classes) : ?>
                <p class="text-body-secondary" role="status">No class offerings are available for service requests for this course.</p>
            <?php else : ?>
                <form method="get" action="<?= $base ?>/requests.php#class-request-form" class="mb-3" data-class-selection
                      hx-get="<?= $base ?>/requests.php" hx-trigger="submit"
                      hx-target="#class-change-flow" hx-swap="outerHTML show:none" hx-push-url="true"
                      hx-sync="closest #class-change-flow:replace">
                    <input type="hidden" name="change_course" value="<?= htmlspecialchars($courseId) ?>">
                    <h4 id="class-offerings-heading" class="h6">Which class offering?</h4>
                    <class-offerings-list class="class-offerings-panel<?= count($classes) > 10 ? ' has-more-below' : '' ?>">
                    <div class="class-offerings-viewport">
                    <div class="table-responsive class-offerings-scroll" role="region" aria-labelledby="class-offerings-heading" aria-describedby="class-offerings-summary" tabindex="0">
                        <table class="table table-sm align-middle mb-0" aria-labelledby="class-offerings-heading">
                            <thead>
                                <tr>
                                    <th scope="col">Item code</th>
                                    <th scope="col">Date</th>
                                    <th scope="col">Location</th>
                                    <th scope="col"><span class="visually-hidden">Choose a class</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($classes as $offering) : ?>
                                    <?php
                                    $isSelected = ($selectedClass['class_id'] ?? '') === $offering['class_id'];
                                    $dates = $offering['start_date'] ?: 'Date not set';
                                    if ($offering['end_date'] && $offering['end_date'] !== $offering['start_date']) {
                                        $dates .= ' – ' . $offering['end_date'];
                                    }
                                    ?>
                                    <tr<?= $isSelected ? ' class="table-active"' : '' ?>>
                                        <th scope="row" class="fw-normal">
                                            <?php if ($offering['status'] === 'Requested') : ?>
                                                <span class="badge bg-warning-subtle text-warning-emphasis">Requested</span>
                                            <?php else : ?>
                                                <?= htmlspecialchars($offering['item_code'] ?: '—') ?>
                                            <?php endif; ?>
                                        </th>
                                        <td>
                                            <span class="d-block"><?= htmlspecialchars($dates) ?></span>
                                        </td>
                                        <td class="small"><?= htmlspecialchars(classLocation($offering)) ?></td>
                                        <td class="text-end">
                                            <button type="submit" name="classid" value="<?= htmlspecialchars($offering['class_id']) ?>"
                                                    class="btn btn-sm <?= $isSelected ? 'btn-primary' : 'btn-outline-primary' ?>"<?= $isSelected ? ' aria-current="true"' : '' ?>>
                                                <?= $isSelected ? 'Selected' : 'Choose' ?><span class="visually-hidden"> class <?= htmlspecialchars($offering['class_id']) ?></span>
                                            </button>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    </div>
                    <div id="class-offerings-summary" class="d-flex flex-wrap justify-content-between gap-2 border-top px-2 py-2 small bg-body-secondary">
                        <span><?= count($classes) ?> class offering<?= count($classes) === 1 ? '' : 's' ?></span>
                        <span class="class-offerings-hint text-primary-emphasis"<?= count($classes) <= 10 ? ' hidden' : '' ?>>
                            Scroll for more dates <span aria-hidden="true">↓</span>
                        </span>
                    </div>
                    </class-offerings-list>
                </form>
            <?php endif; ?>
        <?php endif; ?>

        <?php if ($selectedClass) : ?>
            <div id="class-request-form" class="border-top pt-3">
                <p class="small text-body-secondary">
                    Request for <a href="<?= $base ?>/class.php?id=<?= urlencode($selectedClass['class_id']) ?>"><?= htmlspecialchars($selectedClass['course_name']) ?></a>
                    — <?= htmlspecialchars($selectedClass['start_date'] ?: 'Date not set') ?>.
                    After submitting, you will return to this class.
                </p>
                <?php renderClassServiceRequestForm($selectedClass); ?>
            </div>
        <?php endif; ?>
    </div>
    <?php
}
