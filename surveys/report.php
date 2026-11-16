<?php

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/surveys_db.php';
require_once __DIR__ . '/../includes/survey_sync.php';

requireAuth();

$base = APP_BASE_PATH;
$sDb = getSurveysDb();

$id = (int)($_GET['id'] ?? 0);
if (!$id) {
    header("Location: $base/surveys/");
    exit;
}

$survey = $sDb->prepare("SELECT * FROM surveys WHERE id = ?");
$survey->execute([$id]);
$survey = $survey->fetch();

if (!$survey) {
    header("Location: $base/surveys/");
    exit;
}

$questions = json_decode($survey['questions_json'] ?? '[]', true) ?: [];

// Filters
$classCode = trim($_GET['class'] ?? '');
$startDate = trim($_GET['start'] ?? '');
$endDate = trim($_GET['end'] ?? '');

// Build response query with filters
$where = ['r.survey_id = ?'];
$params = [$id];

if ($classCode) {
    $where[] = 'r.class_code = ?';
    $params[] = $classCode;
}
if ($startDate) {
    $where[] = 'r.submitted_at >= ?';
    $params[] = $startDate;
}
if ($endDate) {
    $where[] = 'r.submitted_at <= ?';
    $params[] = $endDate . ' 23:59:59';
}

$sql = "SELECT r.response_json FROM responses r WHERE " . implode(' AND ', $where) . " ORDER BY r.submitted_at DESC";
$stmt = $sDb->prepare($sql);
$stmt->execute($params);
$responses = $stmt->fetchAll();

// Get available class codes for filter
$classCodes = $sDb->prepare("SELECT DISTINCT class_code FROM responses WHERE survey_id = ? AND class_code IS NOT NULL AND class_code != '' ORDER BY class_code");
$classCodes->execute([$id]);
$classCodes = $classCodes->fetchAll(PDO::FETCH_COLUMN);

// Compile responses by question.
$compiled = compileSurveyResponses($responses, $questions);

// Set array of colors for charts and progress bars
$chartColors = ['#0d6efd', '#6610f2', '#6f42c1', '#d63384', '#dc3545', '#fd7e14', '#ffc107', '#198754', '#20c997', '#0dcaf0'];

// Get course name
$courseName = '';
if ($survey['course_id']) {
    $cStmt = $db->prepare("SELECT course_name FROM courses WHERE course_id = ?");
    $cStmt->execute([$survey['course_id']]);
    $courseName = $cStmt->fetchColumn() ?: '';
}

$page_title = 'Report: ' . ($survey['name'] ?: 'Survey');
require_once __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid p-4">
    <nav aria-label="breadcrumb" class="mb-3">
        <ol class="breadcrumb mb-0">
            <li class="breadcrumb-item"><a href="<?= $base ?>/surveys/" class="text-decoration-none">Surveys</a></li>
            <li class="breadcrumb-item active" aria-current="page"><?= htmlspecialchars($survey['name'] ?: 'Report') ?></li>
        </ol>
    </nav>

    <div class="row">
        <!-- Sidebar filters -->
        <div class="col-md-3 col-lg-2">
            <div class="card mb-3">
                <div class="card-header">
                    <h2 class="h6 mb-0">Filters</h2>
                </div>
                <div class="card-body">
                    <form method="get">
                        <input type="hidden" name="id" value="<?= htmlspecialchars((string)(int)$id) ?>">

                        <?php if (!empty($classCodes)) : ?>
                        <div class="mb-3">
                            <label class="form-label small fw-semibold">Class</label>
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="class" value="" id="class-all" <?= !$classCode ? 'checked' : '' ?>>
                                <label class="form-check-label small" for="class-all">All classes</label>
                            </div>
                            <?php foreach ($classCodes as $cc) : ?>
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="class" value="<?= htmlspecialchars($cc) ?>" id="class-<?= md5($cc) ?>" <?= $classCode === $cc ? 'checked' : '' ?>>
                                <label class="form-check-label small" for="class-<?= md5($cc) ?>"><?= htmlspecialchars($cc) ?></label>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>

                        <div class="mb-3">
                            <label for="start" class="form-label small fw-semibold">From</label>
                            <input type="date" name="start" id="start" class="form-control form-control-sm" value="<?= htmlspecialchars($startDate) ?>">
                        </div>
                        <div class="mb-3">
                            <label for="end" class="form-label small fw-semibold">To</label>
                            <input type="date" name="end" id="end" class="form-control form-control-sm" value="<?= htmlspecialchars($endDate) ?>">
                        </div>

                        <button type="submit" class="btn btn-primary btn-sm w-100 mb-2">Apply</button>
                        <a href="<?= $base ?>/surveys/report.php?id=<?= htmlspecialchars((string)(int)$id) ?>" class="btn btn-outline-secondary btn-sm w-100">Clear</a>
                    </form>
                </div>
            </div>

            <?php if (!empty($responses)) : ?>
            <form method="post" action="<?= $base ?>/surveys/export-csv.php">
                <?= csrfField() ?>
                <input type="hidden" name="id" value="<?= htmlspecialchars((string)(int)$id) ?>">
                <input type="hidden" name="class" value="<?= htmlspecialchars($classCode) ?>">
                <input type="hidden" name="start" value="<?= htmlspecialchars($startDate) ?>">
                <input type="hidden" name="end" value="<?= htmlspecialchars($endDate) ?>">
                <button type="submit" class="btn btn-outline-secondary btn-sm w-100">
                    <i class="bi bi-download me-1" aria-hidden="true"></i> Export CSV
                </button>
            </form>
            <?php endif; ?>
        </div>

        <!-- Report content -->
        <div class="col-md-9 col-lg-10">
            <div class="d-flex justify-content-between align-items-start mb-2">
                <div>
                    <h1 class="h4 mb-1"><?= htmlspecialchars($survey['name'] ?: 'Survey Report') ?></h1>
                    <?php if ($courseName) : ?>
                        <p class="text-body-secondary mb-0"><?= htmlspecialchars($courseName) ?></p>
                    <?php endif; ?>
                    <?php if ($survey['last_responses_synced_at']) : ?>
                        <?php $lastWeek = new DateTime('-7 days'); ?>
                        <?php $lastSyncDate = new DateTime($survey['last_responses_synced_at']); ?>
                        <p class="text-secondary small my-1">Last sync date: <?= $lastSyncDate->format('Y-m-d H:i:s') ?>
                            <?= $lastSyncDate < $lastWeek ? ' <span class="badge bg-warning-subtle text-warning-emphasis ms-2"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> Sync needed</span>' : ''; ?>
                        </p>
                    <?php endif; ?>
                </div>
                <span class="badge bg-primary-subtle text-primary-emphasis fs-6"><?= count($responses) ?> responses</span>
            </div>

            <?php if (empty($responses)) : ?>
            <div class="card">
                <div class="card-body text-center py-5 text-body-secondary">
                    <i class="bi bi-clipboard-data fs-1 d-block mb-3" aria-hidden="true"></i>
                    <p>No responses found<?= $classCode || $startDate || $endDate ? ' for the selected filters' : '' ?>.</p>
                </div>
            </div>
            <?php else : ?>
                <?php
                $svSkipKeys = ['courseCode', 'classCode'];
                foreach ($questions as $key => $q) :
                    if (!isset($compiled[$key]) || in_array($key, $svSkipKeys)) {
                        continue;
                    }
                    $data = $compiled[$key];
                    ?>

                    <?php if ($q['inputType'] === 'text') : ?>
                <!-- Text question -->
                <div class="card mb-3">
                    <div class="card-header">
                        <h2 class="h6 mb-0"><?= htmlspecialchars($q['label']) ?></h2>
                        <span class="small text-body-secondary"><?= $data['total'] ?> responses</span>
                    </div>
                    <div class="card-body">
                        <details>
                            <summary class="small fw-semibold mb-2" style="cursor: pointer;">Show all responses</summary>
                            <ul class="list-group list-group-flush small">
                                <?php foreach ($data['values'] as $text) : ?>
                                <li class="list-group-item"><?= htmlspecialchars($text) ?></li>
                                <?php endforeach; ?>
                            </ul>
                        </details>
                    </div>
                </div>

                    <?php else : ?>
                <!-- Radio/Select/Checkbox question -->
                <div class="card mb-3">
                    <div class="card-header">
                        <h2 class="h6 mb-0"><?= htmlspecialchars($q['label']) ?></h2>
                        <span class="small text-body-secondary"><?= $data['total'] ?> responses</span>
                    </div>
                    <div class="card-body">
                        <div class="row">
                            <div class="col-md-5">
                                <canvas
                                    id="chart-<?= htmlspecialchars($key) ?>"
                                    style="max-height: 220px;"
                                    aria-hidden="true"
                                ></canvas>
                            </div>
                            <div class="col-md-7">
                                <?php
                                $chartColorIndex = 0;
                                $options = $q['values'] ?? [];
                                foreach ($options as $optKey => $optLabel) :
                                    $count = $data['values'][$optKey] ?? 0;
                                    $pct = $data['total'] > 0 ? round(($count / $data['total']) * 100) : 0;
                                    ?>
                                    <div class="mb-2">
                                        <div class="d-flex justify-content-between small">
                                            <span><?= htmlspecialchars($optLabel) ?></span>
                                            <span class="text-body-secondary"><?= $count ?> (<?= $pct ?>%)</span>
                                        </div>
                                        <div class="progress" style="height: 6px;">
                                            <div class="progress-bar" style="width: <?= $pct ?>%; --bs-progress-bar-bg:<?= $chartColors[$chartColorIndex] ?>"></div>
                                        </div>
                                    </div>
                                    <?php
                                        // Increment color index, and loop back to the start once we reach the end
                                        $chartColorIndex + 1 < count($chartColors) ? $chartColorIndex++ : $chartColorIndex = 0;
                                    ?>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                </div>
                    <?php endif; ?>

                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
</div>
<?php if (!empty($responses)) : ?>
<script src="<?= $base ?>/assets/vendor/chartjs/chart.umd.min.js"></script>
<script>
    <?php
    foreach ($questions as $key => $q) :
        if ($q['inputType'] === 'text' || !isset($compiled[$key])) {
            continue;
        }
        $options = $q['values'] ?? [];
        $labels = [];
        $values = [];
        foreach ($options as $optKey => $optLabel) {
            $labels[] = $optLabel;
            $values[] = $compiled[$key]['values'][$optKey] ?? 0;
        }
        ?>
        <?php if ($q['inputType'] === 'checkbox') : ?>
            new Chart(document.getElementById(<?= json_encode('chart-' . $key) ?>), {
                type: 'bar',
                data: {
                    labels: <?= json_encode($labels) ?>,
                    datasets: [{
                        data: <?= json_encode($values) ?>,
                        backgroundColor: <?= json_encode(array_slice($chartColors, 0, count($labels))) ?>
                    }]
                },
                options: { responsive: true, scales: { x: { ticks: { display: false } } }, plugins: { legend: { display: false } } }
            });
        <?php else : ?>
            new Chart(document.getElementById(<?= json_encode('chart-' . $key) ?>), {
                type: 'pie',
                data: {
                    labels: <?= json_encode($labels) ?>,
                    datasets: [{
                        data: <?= json_encode($values) ?>,
                        backgroundColor: <?= json_encode(array_slice($chartColors, 0, count($labels))) ?>
                    }]
                },
                options: { responsive: true, plugins: { legend: { display: false } } }
            });
        <?php endif; ?>
    <?php endforeach; ?>
</script>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
