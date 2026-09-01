<?php

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/surveys_db.php';

requireAuth();

$base = APP_BASE_PATH;
$sDb = getSurveysDb();

// Sort
$sortOrder = $_GET['sort'] ?? 'name';
$sortDir = $_GET['dir'] ?? 'asc';
if (!in_array($sortDir, ['asc', 'desc'])) {
    $sortDir = 'asc';
}
$validSorts = ['name', 'status', 'responses', 'synced'];
if (!in_array($sortOrder, $validSorts)) {
    $sortOrder = 'name';
}

$orderBy = match ($sortOrder) {
    'status' => "CASE s.status WHEN 'active' THEN 0 WHEN 'pending' THEN 1 ELSE 2 END",
    'responses' => 'response_count',
    'synced' => 's.last_responses_synced_at',
    default => 's.name',
};
$sqlDir = strtoupper($sortDir);

// Get all surveys with response counts
$surveys = $sDb->query("
    SELECT s.*,
           (SELECT COUNT(*) FROM responses r WHERE r.survey_id = s.id) as response_count
    FROM surveys s
    ORDER BY $orderBy $sqlDir
")->fetchAll();

// Get course names from main DB
$courseNames = [];
$courseIds = array_filter(array_column($surveys, 'course_id'));
if (!empty($courseIds)) {
    $ph = implode(',', array_fill(0, count($courseIds), '?'));
    $stmt = $db->prepare("SELECT course_id, course_name FROM courses WHERE course_id IN ($ph)");
    $stmt->execute(array_values($courseIds));
    foreach ($stmt->fetchAll() as $c) {
        $courseNames[$c['course_id']] = $c['course_name'];
    }
}

// If sorting by name, we need to sort by course name (which comes from the main DB)
if ($sortOrder === 'name') {
    usort($surveys, function ($a, $b) use ($courseNames, $sortDir) {
        $nameA = $courseNames[$a['course_id']] ?? $a['name'] ?? '';
        $nameB = $courseNames[$b['course_id']] ?? $b['name'] ?? '';
        $cmp = strcasecmp($nameA, $nameB);
        return $sortDir === 'desc' ? -$cmp : $cmp;
    });
}

// Stats
$totalSurveys = count($surveys);
$activeSurveys = count(array_filter($surveys, fn($s) => $s['status'] === 'active'));
$totalResponses = array_sum(array_column($surveys, 'response_count'));

$page_title = 'Course Surveys';
// sync.php sends non-admins back here (#476), and it has messages worth
// reading — a rate limit, a missing form secret. Nothing rendered them before.
$flash = getFlash();

require_once __DIR__ . '/../includes/header.php';

function surveysSortLink(string $col, string $label, string $currentSort, string $currentDir): string
{
    $params = $_GET;
    $params['sort'] = $col;
    $params['dir'] = ($currentSort === $col && $currentDir === 'asc') ? 'desc' : 'asc';
    $url = 'index.php?' . http_build_query($params);
    $icon = '';
    if ($currentSort === $col) {
        $icon = $currentDir === 'asc'
            ? ' <i class="bi bi-chevron-up small" aria-hidden="true"></i>'
            : ' <i class="bi bi-chevron-down small" aria-hidden="true"></i>';
    }
    return '<a href="' . htmlspecialchars($url) . '" class="text-decoration-none text-reset">' . $label . $icon . '</a>';
}
?>

<div class="container-fluid">
    <div class="row">
        <!-- Sidebar -->
        <div class="col-md-3 bg-body-tertiary border-end p-4" style="min-height: 100vh;">
            <h2 class="h6 mb-3">Summary</h2>
            <table class="table table-sm table-borderless small mb-0">
                <tbody>
                    <tr>
                        <th class="text-body-secondary">Surveys</th>
                        <td class="text-end"><?= $totalSurveys ?></td>
                    </tr>
                    <tr>
                        <th class="text-body-secondary">Active</th>
                        <td class="text-end"><span class="badge bg-success-subtle text-success-emphasis"><?= $activeSurveys ?></span></td>
                    </tr>
                    <tr>
                        <th class="text-body-secondary">Total Responses</th>
                        <td class="text-end"><?= number_format($totalResponses) ?></td>
                    </tr>
                    <?php if ($totalSurveys > 0) : ?>
                    <tr>
                        <th class="text-body-secondary">Avg per Survey</th>
                        <td class="text-end"><?= number_format($totalResponses / $totalSurveys, 1) ?></td>
                    </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <!-- Main Content -->
        <div class="col p-4">
            <?php if ($flash) : ?>
                <div class="alert alert-<?= htmlspecialchars($flash['type']) ?> alert-dismissible" role="alert">
                    <?= htmlspecialchars($flash['message']) ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
            <?php endif; ?>

            <div class="bg-body-secondary-subtle p-4 rounded-top mb-0">
                <h1 class="h3 mb-1">Course Surveys<?= docInfoIcon('docs/guides/surveys.md', 'About surveys') ?></h1>
                <p class="text-body-secondary mb-0">CHEFS evaluation surveys linked to courses.</p>
            </div>

            <?php if (!empty($surveys)) : ?>
            <div class="card border-top-0 rounded-top-0">
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover table-striped align-middle mb-0">
                            <thead>
                                <tr>
                                    <th style="width: 66%;"><?= surveysSortLink('name', 'Course', $sortOrder, $sortDir) ?></th>
                                    <th><?= surveysSortLink('status', 'Status', $sortOrder, $sortDir) ?></th>
                                    <th class="text-end"><?= surveysSortLink('responses', 'Responses', $sortOrder, $sortDir) ?></th>
                                    <th class="text-end"><?= surveysSortLink('synced', 'Last Synced', $sortOrder, $sortDir) ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($surveys as $survey) :
                                    $statusColor = match ($survey['status']) {
                                        'active' => 'success',
                                        'pending' => 'warning',
                                        default => 'secondary',
                                    };
                                    $courseName = $courseNames[$survey['course_id']] ?? null;
                                    $surveyName = $survey['name'] ?: 'Unnamed Survey';
                                    $displayName = $courseName ?: $surveyName;
    ?>
                                <tr>
                                    <td>
                                        <a href="<?= $base ?>/course.php?id=<?= urlencode($survey['course_id']) ?>&tab=survey" class="text-decoration-none"><?= htmlspecialchars($displayName) ?></a>
                                    </td>
                                    <td><span class="badge bg-<?= $statusColor ?>-subtle text-<?= $statusColor ?>-emphasis"><?= htmlspecialchars($survey['status']) ?></span></td>
                                    <td class="text-end"><?= number_format($survey['response_count']) ?></td>
                                    <td class="text-end small text-body-secondary"><?= $survey['last_responses_synced_at'] ? date('M j, Y', strtotime($survey['last_responses_synced_at'])) : '' ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <?php else : ?>
            <div class="card">
                <div class="card-body text-center py-5 text-body-secondary">
                    <i class="bi bi-clipboard2-data fs-1 d-block mb-3" aria-hidden="true"></i>
                    <p>No surveys configured. Run the migration script to import from the legacy app:</p>
                    <code>php tools/import_surveys_legacy.php</code>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
