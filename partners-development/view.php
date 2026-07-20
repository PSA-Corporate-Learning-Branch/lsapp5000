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
    SELECT c.course_id, c.course_name, c.status, dm.name AS method, c.hub_published
    FROM courses c
    INNER JOIN courses_development_partners cdp ON c.course_id = cdp.course_id
    LEFT JOIN delivery_methods dm ON dm.id = c.delivery_method_id
    WHERE cdp.development_partner_id = ?
    ORDER BY c.course_name
");
$coursesStmt->execute([$id]);
$courses = $coursesStmt->fetchAll(PDO::FETCH_ASSOC);

$page_title = htmlspecialchars($partner['name']);
include __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid mt-4">
    <div class="d-flex justify-content-between align-items-start gap-2">
        <nav aria-label="breadcrumb">
            <ol class="breadcrumb">
                <li class="breadcrumb-item"><a href="<?= $base ?>/partners-development/">Development Partners</a></li>
                <li class="breadcrumb-item active"><?= htmlspecialchars($partner['name']) ?></li>
            </ol>
        </nav>
        <!-- Upper-right actions (no-sidebar page — #60) -->
        <?php if (isAdmin()) : ?>
        <a href="<?= $base ?>/partners-development/edit.php?id=<?= $partner['id'] ?>" class="btn btn-sm btn-outline-primary" data-pf-anchor="dev-partner-edit">
            <i class="bi bi-pencil"></i> Edit Partner
        </a>
        <?php endif; ?>
    </div>

    <h1 class="visually-hidden"><?= htmlspecialchars($partner['name']) ?></h1>

    <div class="row">
        <div class="col-md-4">
            <!-- Partner Details Card -->
            <div class="card mb-4">
                <div class="card-body">
                    <div class="text-center mb-3">
                        <i class="bi bi-building fs-1"></i>
                    </div>
                    <h2 class="card-title text-center"><?= htmlspecialchars($partner['name']) ?></h2>

                    <hr>

                    <dl class="row mb-0">
                        <dt class="col-sm-4">Status</dt>
                        <dd class="col-sm-8">
                            <span class="badge bg-<?= $partner['status'] === 'active' ? 'success' : 'secondary' ?>">
                                <?= htmlspecialchars(ucfirst($partner['status'])) ?>
                            </span>
                        </dd>

                        <dt class="col-sm-4">Type</dt>
                        <dd class="col-sm-8"><?= htmlspecialchars(ucfirst($partner['type'] ?? 'N/A')) ?></dd>

                        <?php if ($partner['description']) : ?>
                        <dt class="col-sm-4">Description</dt>
                        <dd class="col-sm-8"><?= htmlspecialchars($partner['description']) ?></dd>
                        <?php endif; ?>

                        <?php if ($partner['url']) : ?>
                        <dt class="col-sm-4">Website</dt>
                        <dd class="col-sm-8"><a href="<?= htmlspecialchars($partner['url']) ?>" target="_blank" rel="noopener"><?= htmlspecialchars($partner['url']) ?></a></dd>
                        <?php endif; ?>

                        <?php if ($partner['contact_name']) : ?>
                        <dt class="col-sm-4">Contact</dt>
                        <dd class="col-sm-8">
                            <?= htmlspecialchars($partner['contact_name']) ?>
                            <?php if ($partner['contact_email']) : ?>
                            <br><a href="mailto:<?= htmlspecialchars($partner['contact_email']) ?>"><?= htmlspecialchars($partner['contact_email']) ?></a>
                            <?php endif; ?>
                        </dd>
                        <?php endif; ?>
                    </dl>

                </div>
            </div>
        </div>

        <div class="col-md-8">
            <!-- Associated Courses -->
            <div class="card mb-4">
                <div class="card-header">
                    <h2 class="h5 mb-0"><i class="bi bi-book"></i> Associated Courses <span class="badge text-bg-secondary"><?= count($courses) ?></span></h2>
                </div>
                <?php if (empty($courses)) : ?>
                    <div class="card-body">
                        <p class="text-body-secondary mb-0">No courses linked to this partner.</p>
                    </div>
                <?php else : ?>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-hover mb-0">
                                <thead>
                                    <tr>
                                        <th scope="col">Course Name</th>
                                        <th scope="col">Status</th>
                                        <th scope="col">Method</th>
                                        <th scope="col">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($courses as $course) : ?>
                                    <tr>
                                        <td>
                                            <a href="<?= $base ?>/course.php?id=<?= urlencode($course['course_id']) ?>" class="text-decoration-none">
                                                <?= htmlspecialchars($course['course_name']) ?>
                                            </a>
                                            <?php if ((int)($course['hub_published'] ?? 0) === 1) : ?>
                                                <span class="badge text-bg-info ms-1">HUB</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <span class="badge bg-<?= $course['status'] === 'Active' ? 'success' : 'secondary' ?>">
                                                <?= htmlspecialchars($course['status']) ?>
                                            </span>
                                        </td>
                                        <td>
                                            <?php if ($course['method']) : ?>
                                                <?= htmlspecialchars($course['method']) ?>
                                            <?php else : ?>
                                                <span class="text-body-secondary">—</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <a href="<?= $base ?>/course.php?id=<?= urlencode($course['course_id']) ?>" class="btn btn-sm btn-outline-primary">View</a>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
