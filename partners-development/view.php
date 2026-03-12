<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';

requireAuth();

$base = APP_BASE_PATH;
$id = (int)($_GET['id'] ?? 0);

if (!$id) {
    header("Location: $base/partners-development/");
    exit;
}

$stmt = $db->prepare("SELECT * FROM development_partners WHERE id = ?");
$stmt->execute([$id]);
$partner = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$partner) {
    header("Location: $base/partners-development/");
    exit;
}

// Get linked courses
$coursesStmt = $db->prepare("
    SELECT c.CourseID, c.CourseName, c.Status, c.Method, c.HUBInclude
    FROM courses c
    INNER JOIN courses_development_partners cdp ON c.CourseID = cdp.course_id
    WHERE cdp.development_partner_id = ?
    ORDER BY c.CourseName
");
$coursesStmt->execute([$id]);
$courses = $coursesStmt->fetchAll(PDO::FETCH_ASSOC);

$page_title = htmlspecialchars($partner['name']);
include __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid">
    <div class="row">
        <div class="col-lg-8 offset-lg-2 p-4">
            <p class="mb-3">
                <a href="<?= $base ?>/partners-development/" class="text-decoration-none"><i class="bi bi-arrow-left me-1"></i>Back to Development Partners</a>
            </p>

            <div class="d-flex justify-content-between align-items-start mb-4">
                <h1><?= htmlspecialchars($partner['name']) ?></h1>
                <?php if (isSuperUser()) : ?>
                    <a href="<?= $base ?>/partners-development/edit.php?id=<?= $partner['id'] ?>" class="btn btn-outline-primary">Edit</a>
                <?php endif; ?>
            </div>

            <div class="row g-4">
                <!-- Partner Details -->
                <div class="col-md-6">
                    <div class="card">
                        <div class="card-header"><h2 class="h5 mb-0">Partner Details</h2></div>
                        <div class="card-body">
                            <dl class="mb-0">
                                <dt>Status</dt>
                                <dd>
                                    <span class="badge bg-<?= $partner['status'] === 'active' ? 'success' : 'secondary' ?>">
                                        <?= htmlspecialchars(ucfirst($partner['status'])) ?>
                                    </span>
                                </dd>

                                <dt>Type</dt>
                                <dd><?= htmlspecialchars(ucfirst($partner['type'] ?? 'N/A')) ?></dd>

                                <?php if ($partner['description']) : ?>
                                    <dt>Description</dt>
                                    <dd><?= htmlspecialchars($partner['description']) ?></dd>
                                <?php endif; ?>

                                <?php if ($partner['url']) : ?>
                                    <dt>Website</dt>
                                    <dd><a href="<?= htmlspecialchars($partner['url']) ?>" target="_blank" rel="noopener"><?= htmlspecialchars($partner['url']) ?></a></dd>
                                <?php endif; ?>
                            </dl>
                        </div>
                    </div>

                    <?php if ($partner['contact_name'] || $partner['contact_email']) : ?>
                        <div class="card mt-3">
                            <div class="card-header"><h2 class="h5 mb-0">Contact</h2></div>
                            <div class="card-body">
                                <?php if ($partner['contact_name']) : ?>
                                    <p class="mb-1"><strong><?= htmlspecialchars($partner['contact_name']) ?></strong></p>
                                <?php endif; ?>
                                <?php if ($partner['contact_email']) : ?>
                                    <p class="mb-0"><a href="mailto:<?= htmlspecialchars($partner['contact_email']) ?>"><?= htmlspecialchars($partner['contact_email']) ?></a></p>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- Associated Courses -->
                <div class="col-md-6">
                    <div class="card">
                        <div class="card-header">
                            <h2 class="h5 mb-0">Associated Courses <span class="badge text-bg-secondary"><?= count($courses) ?></span></h2>
                        </div>
                        <?php if (empty($courses)) : ?>
                            <div class="card-body">
                                <p class="text-body-secondary mb-0">No courses linked to this partner.</p>
                            </div>
                        <?php else : ?>
                            <ul class="list-group list-group-flush">
                                <?php foreach ($courses as $course) : ?>
                                    <li class="list-group-item">
                                        <a href="<?= $base ?>/course_view.php?id=<?= urlencode($course['CourseID']) ?>" class="text-decoration-none">
                                            <?= htmlspecialchars($course['CourseName']) ?>
                                        </a>
                                        <span class="badge bg-<?= $course['Status'] === 'Active' ? 'success' : 'secondary' ?> ms-1"><?= htmlspecialchars($course['Status']) ?></span>
                                        <?php if ($course['Method']) : ?>
                                            <br><small class="text-body-secondary"><?= htmlspecialchars($course['Method']) ?></small>
                                        <?php endif; ?>
                                        <?php if ($course['HUBInclude'] === 'Yes') : ?>
                                            <span class="badge text-bg-info ms-1">HUB</span>
                                        <?php endif; ?>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
