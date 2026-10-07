<?php

/**
 * Course page Feedback views (#509): the Survey report and the Reviews table.
 *
 * The survey report used to load, filter and compile its responses inline in
 * course.php's markup. courseSurveyView() parses the filters, courseSurveyLoad()
 * queries the surveys database, courseSurveyCompile() is the pure tally, and
 * courseSurveyRender() presents it. The pie charts still come from an inline
 * Chart.js script; course.php loads Chart.js for any course with a survey.
 */

require_once __DIR__ . '/../helpers.php'; // docInfoIcon()
require_once __DIR__ . '/../survey_sync.php';

/**
 * @param array<string, mixed> $get
 * @return array{class: string, start: string, end: string}
 */
function courseSurveyView(array $get): array
{
    $field = static fn (string $key): string => is_string($get[$key] ?? null) ? trim($get[$key]) : '';
    return ['class' => $field('sv_class'), 'start' => $field('sv_start'), 'end' => $field('sv_end')];
}

/**
 * Tally responses per question: choice questions count each value, text
 * questions collect the answers. Blank answers and unreadable rows are skipped.
 *
 * @param array<string, array<string, mixed>> $questions
 * @param list<string> $responseJson
 * @return array<string, array{total: int, values: array<int|string, mixed>}>
 */
function courseSurveyCompile(array $questions, array $responseJson): array
{
    $compiled = [];
    foreach ($responseJson as $json) {
        $data = json_decode($json, true);
        if (!$data) {
            continue;
        }
        foreach ($questions as $key => $q) {
            $value = $data[$key] ?? null;
            if ($value === null || $value === '') {
                continue;
            }
            $compiled[$key] ??= ['total' => 0, 'values' => []];
            $compiled[$key]['total']++;
            if ($q['inputType'] === 'text') {
                $compiled[$key]['values'][] = $value;
            } else {
                $compiled[$key]['values'][$value] = ($compiled[$key]['values'][$value] ?? 0) + 1;
            }
        }
    }
    return $compiled;
}

/**
 * @param array{class: string, start: string, end: string} $view
 * @return array{surveyId: int, name: string, questions: array<string, array<string, mixed>>, responseCount: int, compiled: array<string, array{total: int, values: array<int|string, mixed>}>, classCodes: list<string>, view: array{class: string, start: string, end: string}}|null
 */
function courseSurveyLoad(PDO $svDb, int $surveyId, array $view): ?array
{
    $stmt = $svDb->prepare("SELECT * FROM surveys WHERE id = ?");
    $stmt->execute([$surveyId]);
    $survey = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$survey) {
        return null;
    }
    $questions = json_decode($survey['questions_json'] ?? '[]', true) ?: [];

    $where = ['survey_id = ?'];
    $params = [$surveyId];
    if ($view['class'] !== '') {
        $where[] = 'class_code = ?';
        $params[] = $view['class'];
    }
    if ($view['start'] !== '') {
        $where[] = 'submitted_at >= ?';
        $params[] = $view['start'];
    }
    if ($view['end'] !== '') {
        $where[] = 'submitted_at <= ?';
        $params[] = $view['end'] . ' 23:59:59';
    }
    $responses = $svDb->prepare(
        "SELECT response_json FROM responses WHERE " . implode(' AND ', $where) . " ORDER BY submitted_at DESC"
    );
    $responses->execute($params);
    $responseJson = $responses->fetchAll();

    $codes = $svDb->prepare(
        "SELECT DISTINCT class_code FROM responses WHERE survey_id = ? AND class_code IS NOT NULL AND class_code != '' ORDER BY class_code"
    );
    $codes->execute([$surveyId]);

    return [
        'surveyId' => $surveyId,
        'name' => (string)($survey['name'] ?? ''),
        'questions' => $questions,
        'responseCount' => count($responseJson),
        'compiled' => compileSurveyResponses($responseJson, $questions),
        // 'compiled' => courseSurveyCompile($questions, array_map('strval', $responseJson)),
        'classCodes' => array_map('strval', $codes->fetchAll(PDO::FETCH_COLUMN)),
        'view' => $view,
    ];
}

/**
 * @param array{surveyId: int, name: string, questions: array<string, array<string, mixed>>, responseCount: int, compiled: array<string, array{total: int, values: array<int|string, mixed>}>, classCodes: list<string>, view: array{class: string, start: string, end: string}} $data
 * @param array{base: string, courseId: string, csrfToken: string, canManage: bool} $ctx
 */
function courseSurveyRender(array $data, array $ctx): void
{
    $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES);
    $base = $ctx['base'];
    $courseParam = urlencode($ctx['courseId']);
    $csrf = '<input type="hidden" name="csrf_token" value="' . $e($ctx['csrfToken']) . '">';
    $view = $data['view'];
    $filtered = $view['class'] !== '' || $view['start'] !== '' || $view['end'] !== '';
    $hasResponses = $data['responseCount'] > 0;
    $colors = ['#0d6efd', '#6610f2', '#6f42c1', '#d63384', '#dc3545', '#fd7e14', '#ffc107', '#198754', '#20c997', '#0dcaf0'];
    $skipKeys = ['courseCode', 'classCode'];
    ?>
    <div class="row">
        <!-- Report content -->
        <div class="col-md-9">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h2 class="h5 mb-0"><?= $e($data['name'] ?: 'Survey Report') ?></h2>
                <span class="badge bg-primary-subtle text-primary-emphasis fs-6"><?= $data['responseCount'] ?> responses</span>
            </div>

            <?php if (!$hasResponses) : ?>
                <div class="card">
                    <div class="card-body text-center py-5 text-body-secondary">
                        <i class="bi bi-clipboard-data fs-1 d-block mb-3" aria-hidden="true"></i>
                        <p>No responses found<?= $filtered ? ' for the selected filters' : '' ?>.</p>
                    </div>
                </div>
            <?php else : ?>
                <?php foreach ($data['questions'] as $key => $q) :
                    if (!isset($data['compiled'][$key]) || in_array($key, $skipKeys, true)) {
                        continue;
                    }
                    $tally = $data['compiled'][$key]; ?>
                    <?php if ($q['inputType'] === 'text') : ?>
                    <div class="card mb-3">
                        <div class="card-header">
                            <h3 class="h6 mb-0"><?= $e((string)$q['label']) ?></h3>
                            <span class="small text-body-secondary"><?= $tally['total'] ?> responses</span>
                        </div>
                        <div class="card-body">
                            <details>
                                <summary class="small fw-semibold mb-2" style="cursor: pointer;">Show all responses</summary>
                                <ul class="list-group list-group-flush small">
                                    <?php foreach ($tally['values'] as $text) : ?>
                                    <li class="list-group-item"><?= $e((string)$text) ?></li>
                                    <?php endforeach; ?>
                                </ul>
                            </details>
                        </div>
                    </div>
                    <?php else : ?>
                    <div class="card mb-3">
                        <div class="card-header">
                            <h3 class="h6 mb-0"><?= $e((string)$q['label']) ?></h3>
                            <span class="small text-body-secondary"><?= $tally['total'] ?> responses</span>
                        </div>
                        <div class="card-body">
                            <div class="row">
                                <div class="col-md-5">
                                    <canvas
                                        id="sv-chart-<?= $e((string)$key) ?>"
                                        style="max-height: 200px;"
                                        aria-hidden="true"
                                    ></canvas>
                                </div>
                                <div class="col-md-7">
                                    <?php
                                    $colorIndex = 0;
                                    foreach (($q['values'] ?? []) as $optKey => $optLabel) :
                                        $count = $tally['values'][$optKey] ?? 0;
                                        $pct = $tally['total'] > 0 ? round(($count / $tally['total']) * 100) : 0;
                                        ?>
                                        <div class="mb-2">
                                            <div class="d-flex justify-content-between small">
                                                <span><?= $e((string)$optLabel) ?></span>
                                                <span class="text-body-secondary"><?= $count ?> (<?= $pct ?>%)</span>
                                            </div>
                                            <div class="progress" style="height: 6px;">
                                                <div class="progress-bar" style="width: <?= $pct ?>%; --bs-progress-bar-bg:<?= $colors[$colorIndex] ?>"></div>
                                            </div>
                                        </div>

                                        <?php
                                        // Loop back to the first colour once the palette runs out.
                                        $colorIndex = $colorIndex + 1 < count($colors) ? $colorIndex + 1 : 0;
                                    endforeach; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>

        <!-- Filters sidebar (right) -->
        <div class="col-md-3">
            <div class="card mb-3">
                <div class="card-header">
                    <h3 class="h6 mb-0">Filters</h3>
                </div>
                <div class="card-body">
                    <form method="get">
                        <input type="hidden" name="id" value="<?= $courseParam ?>">
                        <input type="hidden" name="tab" value="survey">

                        <?php if ($data['classCodes']) : ?>
                        <div class="mb-3">
                            <label class="form-label small fw-semibold">Class</label>
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="sv_class" value="" id="sv-class-all" <?= $view['class'] === '' ? 'checked' : '' ?>>
                                <label class="form-check-label small" for="sv-class-all">All classes</label>
                            </div>
                            <?php foreach ($data['classCodes'] as $code) : ?>
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="sv_class" value="<?= $e($code) ?>" id="sv-class-<?= md5($code) ?>" <?= $view['class'] === $code ? 'checked' : '' ?>>
                                <label class="form-check-label small" for="sv-class-<?= md5($code) ?>"><?= $e($code) ?></label>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>

                        <div class="mb-3">
                            <label for="sv_start" class="form-label small fw-semibold">From</label>
                            <input type="date" name="sv_start" id="sv_start" class="form-control form-control-sm" value="<?= $e($view['start']) ?>">
                        </div>
                        <div class="mb-3">
                            <label for="sv_end" class="form-label small fw-semibold">To</label>
                            <input type="date" name="sv_end" id="sv_end" class="form-control form-control-sm" value="<?= $e($view['end']) ?>">
                        </div>

                        <button type="submit" class="btn btn-primary btn-sm w-100 mb-2">Apply</button>
                        <a href="?id=<?= $courseParam ?>&tab=survey" class="btn btn-outline-secondary btn-sm w-100">Clear</a>
                    </form>
                </div>
            </div>

            <?php if ($hasResponses) : ?>
                <form method="post" action="<?= $base ?>/surveys/export-csv.php">
                    <?= $csrf ?>
                    <input type="hidden" name="id" value="<?= $data['surveyId'] ?>">
                    <input type="hidden" name="class" value="<?= $e($view['class']) ?>">
                    <input type="hidden" name="start" value="<?= $e($view['start']) ?>">
                    <input type="hidden" name="end" value="<?= $e($view['end']) ?>">
                    <button type="submit" class="btn btn-outline-secondary btn-sm w-100">
                        <i class="bi bi-download me-1" aria-hidden="true"></i> Export CSV
                    </button>
                </form>
            <?php endif; ?>

            <?php if ($ctx['canManage']) : ?>
                <a href="<?= $base ?>/surveys/edit.php?id=<?= $data['surveyId'] ?>" class="btn btn-outline-secondary btn-sm w-100 mt-2">
                    <i class="bi bi-gear me-1" aria-hidden="true"></i> Manage Survey
                </a>
            <?php endif; ?>

            <form method="post" action="<?= $base ?>/surveys/sync.php">
                <?= $csrf ?>
                <input type="hidden" name="id" value="<?= $data['surveyId'] ?>">
                <input type="hidden" name="return_url" value="<?= $base ?>/course.php?id=<?= $courseParam ?>&tab=survey">
                <button type="submit" class="btn btn-outline-primary btn-sm w-100 mt-2">
                    <i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i> Sync Responses
                </button>
            </form>
        </div>
    </div>

    <?php if ($hasResponses) : ?>
        <script>
            <?php
            foreach ($data['questions'] as $key => $q) :
                if ($q['inputType'] === 'text' || !isset($data['compiled'][$key])) {
                    continue;
                }
                $options = $q['values'] ?? [];
                $labels = [];
                $values = [];
                foreach ($options as $optKey => $optLabel) {
                    $labels[] = $optLabel;
                    $values[] = $data['compiled'][$key]['values'][$optKey] ?? 0;
                }
                ?>
                <?php if ($q['inputType'] === 'checkbox') : ?>
                    new Chart(document.getElementById(<?= json_encode('sv-chart-' . $key) ?>), {
                        type: 'bar',
                        data: {
                            labels: <?= json_encode($labels) ?>,
                            datasets: [{
                                data: <?= json_encode($values) ?>,
                                backgroundColor: <?= json_encode(array_slice($colors, 0, count($labels))) ?>
                            }]
                        },
                        options: { responsive: true, scales: { x: { ticks: { display: false } } }, plugins: { legend: { display: false } } }
                    });
                <?php else : ?>
                    new Chart(document.getElementById(<?= json_encode('sv-chart-' . $key) ?>), {
                        type: 'pie',
                        data: {
                            labels: <?= json_encode($labels) ?>,
                            datasets: [{
                                data: <?= json_encode($values) ?>,
                                backgroundColor: <?= json_encode(array_slice($colors, 0, count($labels))) ?>
                            }]
                        },
                        options: { responsive: true, plugins: { legend: { display: false } } }
                    });
                <?php endif; ?>
            <?php endforeach; ?>
        </script>
    <?php endif;
}

/**
 * @return list<array<string, mixed>>
 */
function courseReviewsLoad(PDO $db, string $courseId): array
{
    $stmt = $db->prepare("
        SELECT review_id, status, resource_name, resource_type, created_by, created_at,
               principle_overall_percent, recommended_updates
        FROM resource_reviews
        WHERE course_id = ?
        ORDER BY created_at DESC
    ");
    $stmt->execute([$courseId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * @param list<array<string, mixed>> $reviews
 * @param array{base: string, courseId: string, reviewBase: string} $ctx  reviewBase = RESOURCE_REVIEW_BASE_PATH
 */
function courseReviewsRender(array $reviews, array $ctx): void
{
    $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES);
    $base = $ctx['base'];
    $reviewBase = $ctx['reviewBase'];
    ?>
<div class="d-flex justify-content-between align-items-center mb-3">
    <h2 class="h5 mb-0">Resource Reviews<?= docInfoIcon('docs/guides/resource-reviews.md', 'About Resource Reviews') ?></h2>
    <a href="<?= $reviewBase ?>/create.php?courseid=<?= urlencode($ctx['courseId']) ?>" class="btn btn-success btn-sm">
        <i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New Review
    </a>
</div>
    <?php if ($reviews) : ?>
<div class="table-responsive">
    <table class="table table-sm align-middle">
        <thead>
            <tr>
                <th>Resource</th>
                <th>Type</th>
                <th>Status</th>
                <th>Alignment</th>
                <th>Updates</th>
                <th>Reviewed By</th>
                <th>Date</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($reviews as $rv) : ?>
            <tr>
                <td>
                    <a href="<?= $reviewBase ?>/view.php?id=<?= urlencode((string)$rv['review_id']) ?>" class="text-decoration-none fw-medium">
                        <?= $e((string)$rv['resource_name']) ?>
                    </a>
                </td>
                <td class="small text-body-secondary"><?= $e((string)($rv['resource_type'] ?? '')) ?></td>
                <td>
                    <?php if ($rv['status'] === 'Completed') : ?>
                        <span class="badge bg-success-subtle text-success-emphasis">Completed</span>
                    <?php else : ?>
                        <span class="badge bg-warning-subtle text-warning-emphasis">Draft</span>
                    <?php endif; ?>
                </td>
                <td>
                    <?php if ($rv['principle_overall_percent']) : ?>
                        <span class="fw-semibold"><?= (int)$rv['principle_overall_percent'] ?>%</span>
                    <?php else : ?>
                        <span class="text-body-secondary">&mdash;</span>
                    <?php endif; ?>
                </td>
                <td>
                    <?php if ($rv['recommended_updates'] === 'Critical Updates') : ?>
                        <span class="badge bg-danger-subtle text-danger-emphasis">Critical</span>
                    <?php elseif ($rv['recommended_updates'] === 'If Time Allows') : ?>
                        <span class="badge bg-info-subtle text-info-emphasis">If Time Allows</span>
                    <?php else : ?>
                        <span class="text-body-secondary">&mdash;</span>
                    <?php endif; ?>
                </td>
                <td class="small">
                    <a href="<?= $base ?>/person.php?id=<?= urlencode((string)$rv['created_by']) ?>" class="text-decoration-none">
                        <?= $e((string)$rv['created_by']) ?>
                    </a>
                </td>
                <td class="small text-body-secondary text-nowrap"><?= date('M j, Y', (int)strtotime((string)$rv['created_at'])) ?></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>
    <?php else : ?>
<p class="text-body-secondary">No resource reviews yet for this course.</p>
    <?php endif; ?>
    <?php
}
