<?php

require_once __DIR__ . '/../includes/auth.php';

$hubBase = LEARNINGHUB_BASE_PATH;
$partnerId = filter_var($_GET['partnerid'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$courseId = is_string($_GET['courseid'] ?? null) ? trim($_GET['courseid']) : '';
$error = null;
$course = false;

if (!$partnerId || $courseId === '') {
    http_response_code(404);
    $error = 'Course not found.';
} elseif (!hubCanManagePartner($partnerId)) {
    http_response_code(403);
    $error = 'You do not have permission to view stats for this learning partner.';
} else {
    // Scope the course lookup to the authorized partner before reading analytics.
    require_once hubIncludesDir() . '/db_connection.php';
    $stmt = $db->prepare('SELECT c.course_id, c.course_name, p.name AS partner_name
        FROM courses c JOIN partners p ON p.id = c.learninghub_partner_id
        WHERE c.course_id = :course_id AND c.learninghub_partner_id = :partner_id');
    $stmt->execute([':course_id' => $courseId, ':partner_id' => $partnerId]);
    $course = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$course) {
        http_response_code(404);
        $error = 'Course not found.';
    }
}

if ($error !== null) {
    $page_title = 'Course stats unavailable';
    include __DIR__ . '/../includes/header.php';
    ?>
    <div class="container-lg py-4">
        <h1 class="h3">Course stats unavailable</h1>
        <div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
        <a href="<?= $hubBase ?>/">Return to LearningHUB</a>
    </div>
    <?php
    include __DIR__ . '/../includes/footer.php';
    exit;
}

require_once hubIncludesDir() . '/analytics_course_report.php';
$range = analyticsRange(
    is_string($_GET['range'] ?? null) ? $_GET['range'] : '30d',
    analyticsDateParam($_GET['from'] ?? null),
    analyticsDateParam($_GET['to'] ?? null)
);
$aDb = getAnalyticsDb();
$page_title = $course['course_name'] . ' — Course stats';
include __DIR__ . '/../includes/header.php';
?>
<div class="container-lg py-4">
    <nav aria-label="Breadcrumb" class="mb-3">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= $hubBase ?>/partners/dashboard.php?partnerid=<?= $partnerId ?>"><?= htmlspecialchars($course['partner_name']) ?></a></li>
            <li class="breadcrumb-item active" aria-current="page">Course stats</li>
        </ol>
    </nav>
    <h1 class="h3"><?= htmlspecialchars($course['course_name']) ?></h1>
    <p class="text-body-secondary">Traffic to content linked to this course. Visits and downloads do not measure enrolments or completions.</p>

    <form method="get" action="<?= $hubBase ?>/partners/course-stats.php" class="card card-body mb-3">
        <input type="hidden" name="partnerid" value="<?= $partnerId ?>">
        <input type="hidden" name="courseid" value="<?= htmlspecialchars($courseId) ?>">
        <div class="d-flex flex-wrap align-items-end gap-2">
            <div>
                <label for="stats-range" class="form-label small">Date range</label>
                <select id="stats-range" name="range" class="form-select form-select-sm">
                    <?php foreach (['30d' => 'Last 30 days', '90d' => 'Last 90 days', '365d' => 'Last 12 months', 'all' => 'All time', 'custom' => 'Custom'] as $key => $label) : ?>
                    <option value="<?= $key ?>" <?= $range['preset'] === $key ? 'selected' : '' ?>><?= $label ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label for="stats-from" class="form-label small">From (custom range)</label>
                <input type="date" id="stats-from" name="from" value="<?= htmlspecialchars($range['from']) ?>" class="form-control form-control-sm">
            </div>
            <div>
                <label for="stats-to" class="form-label small">To (custom range)</label>
                <input type="date" id="stats-to" name="to" value="<?= htmlspecialchars($range['to']) ?>" class="form-control form-control-sm">
            </div>
            <button type="submit" class="btn btn-sm btn-primary">Apply</button>
        </div>
    </form>

    <?php analyticsRenderCourseReport($aDb, $courseId, $range); ?>

    <a href="<?= $hubBase ?>/partners/dashboard.php?partnerid=<?= $partnerId ?>" class="btn btn-outline-secondary mt-4">Back to partner dashboard</a>
</div>
<script src="<?= APP_BASE_PATH ?>/assets/js/table-sort.js" defer></script>
<?php include __DIR__ . '/../includes/footer.php'; ?>
