<?php

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/surveys_db.php';

requireAuth();

$base = APP_BASE_PATH;
$sDb = getSurveysDb();

// Get all surveys with response counts
$surveys = $sDb->query("
    SELECT s.*,
           (SELECT COUNT(*) FROM responses r WHERE r.survey_id = s.id) as response_count
    FROM surveys s
    ORDER BY
        CASE s.status WHEN 'active' THEN 0 WHEN 'pending' THEN 1 ELSE 2 END,
        s.name
")->fetchAll();

// Get course names from main DB
$courseNames = [];
$courseIds = array_filter(array_column($surveys, 'course_id'));
if (!empty($courseIds)) {
    $ph = implode(',', array_fill(0, count($courseIds), '?'));
    $stmt = $db->prepare("SELECT CourseID, CourseName FROM courses WHERE CourseID IN ($ph)");
    $stmt->execute(array_values($courseIds));
    foreach ($stmt->fetchAll() as $c) {
        $courseNames[$c['CourseID']] = $c['CourseName'];
    }
}

$page_title = 'Surveys';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid p-4">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h1 class="h3 mb-1">Course Surveys</h1>
            <p class="text-body-secondary mb-0">CHEFS evaluation surveys linked to courses.</p>
        </div>
        <div>
            <span class="badge bg-success-subtle text-success-emphasis"><?= count(array_filter($surveys, fn($s) => $s['status'] === 'active')) ?> active</span>
            <span class="badge bg-secondary-subtle text-secondary-emphasis ms-1"><?= count($surveys) ?> total</span>
        </div>
    </div>

    <div class="row g-3">
        <?php foreach ($surveys as $survey) :
            $statusColor = match ($survey['status']) {
                'active' => 'success',
                'pending' => 'warning',
                default => 'secondary',
            };
            $courseName = $courseNames[$survey['course_id']] ?? null;
    ?>
        <div class="col-lg-4 col-md-6">
            <div class="card h-100">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-start mb-2">
                        <h2 class="h6 mb-0"><?= htmlspecialchars($survey['name'] ?: 'Unnamed Survey') ?></h2>
                        <span class="badge bg-<?= $statusColor ?>-subtle text-<?= $statusColor ?>-emphasis"><?= htmlspecialchars($survey['status']) ?></span>
                    </div>
                    <?php if ($courseName) : ?>
                    <p class="small text-body-secondary mb-2">
                        <a href="<?= $base ?>/course.php?id=<?= urlencode($survey['course_id']) ?>" class="text-decoration-none"><?= htmlspecialchars($courseName) ?></a>
                    </p>
                    <?php endif; ?>
                    <?php if ($survey['description']) : ?>
                    <p class="small text-body-secondary mb-2"><?= htmlspecialchars(mb_substr($survey['description'], 0, 120)) ?></p>
                    <?php endif; ?>
                    <div class="d-flex justify-content-between align-items-center mt-3">
                        <span class="small text-body-secondary">
                            <i class="bi bi-chat-dots me-1" aria-hidden="true"></i><?= number_format($survey['response_count']) ?> responses
                        </span>
                        <div class="btn-group btn-group-sm">
                            <?php if ($survey['response_count'] > 0) : ?>
                            <a href="<?= $base ?>/surveys/report.php?id=<?= $survey['id'] ?>" class="btn btn-outline-primary">Report</a>
                            <?php endif; ?>
                            <?php if (isAdmin()) : ?>
                            <a href="<?= $base ?>/surveys/edit.php?id=<?= $survey['id'] ?>" class="btn btn-outline-secondary">Edit</a>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <?php if ($survey['last_responses_synced_at']) : ?>
                <div class="card-footer small text-body-tertiary">
                    Last synced <?= date('M j, Y g:ia', strtotime($survey['last_responses_synced_at'])) ?>
                </div>
                <?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>
    </div>

    <?php if (empty($surveys)) : ?>
    <div class="card">
        <div class="card-body text-center py-5 text-body-secondary">
            <i class="bi bi-clipboard2-data fs-1 d-block mb-3" aria-hidden="true"></i>
            <p>No surveys configured. Run the migration script to import from the legacy app:</p>
            <code>php tools/import_surveys_legacy.php</code>
        </div>
    </div>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
