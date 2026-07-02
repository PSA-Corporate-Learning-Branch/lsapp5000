<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/scheduling_service.php';
require_once __DIR__ . '/../includes/scheduling_gate.php';

requireAuth(1);
requireSchedulingEnabled();

$base = APP_BASE_PATH;
$terms = listSchedulingTerms($db);

$flash = getFlash();
$message = $flash['message'] ?? '';
$messageType = $flash['type'] ?? 'info';

$statusBadge = [
    'draft' => 'secondary',
    'open' => 'info',
    'finalized' => 'warning',
    'submitted' => 'success',
];

$page_title = 'Class Scheduling';
include __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid">
    <div class="row">
        <div class="col-md-3 bg-body-tertiary border-end p-4" style="min-height: 100vh;">
            <h2 class="h5 mb-4">Scheduling</h2>
            <ul class="nav flex-column">
                <li class="nav-item">
                    <a class="nav-link active text-body-emphasis" href="<?= $base ?>/scheduling/">All Terms</a>
                </li>
                <li class="nav-item">
                    <a class="nav-link text-body-secondary" href="<?= $base ?>/scheduling/my-schedule.php">My Assignments</a>
                </li>
                <?php if (isAdmin()) : ?>
                <li class="nav-item">
                    <a class="nav-link text-body-secondary" href="<?= $base ?>/scheduling/frequencies.php">Frequencies</a>
                </li>
                <?php endif; ?>
            </ul>
            <hr>
            <a href="<?= $base ?>/scheduling/create-term.php" class="btn btn-primary w-100">
                <i class="bi bi-plus-circle me-1"></i> New Term
            </a>
        </div>

        <div class="col-md-9 p-4">
            <div class="bg-body-secondary-subtle p-4 mb-4 rounded">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <h1 class="mb-2">Class Scheduling<?= docInfoIcon('docs/guides/class-scheduling.md', 'About Class Scheduling') ?></h1>
                        <p class="text-body-secondary mb-0">
                            Coordinate tentative class schedules with facilitators before submitting to operations. <a href="../documentation/github-doc.php?path=docs%2Fguides%2Fclass-scheduling.md">Read the guide</a>.
                        </p>
                    </div>
                    <a href="<?= $base ?>/scheduling/create-term.php" class="btn btn-primary">
                        <i class="bi bi-plus-circle me-1"></i> New Term
                    </a>
                </div>
            </div>

            <?php if ($message) : ?>
                <div class="alert alert-<?= htmlspecialchars($messageType) ?>"><?= htmlspecialchars($message) ?></div>
            <?php endif; ?>

            <?php if (empty($terms)) : ?>
                <div class="card bg-body-tertiary-subtle">
                    <div class="card-body text-center py-5">
                        <p class="h5 text-body-secondary mb-3">No scheduling terms yet</p>
                        <p class="text-body-secondary mb-0">Create a term to start building a tentative class schedule.</p>
                    </div>
                </div>
            <?php else : ?>
                <div class="row g-3">
                    <?php foreach ($terms as $term) :
                        $badge = $statusBadge[$term['status']] ?? 'secondary';
                        $progress = $term['assignment_count'] > 0
                            ? round($term['confirmed_count'] / $term['assignment_count'] * 100)
                            : 0;
                        ?>
                    <div class="col-md-6">
                        <div class="card bg-body-tertiary-subtle h-100">
                            <div class="card-body">
                                <div class="d-flex justify-content-between align-items-start mb-2">
                                    <h2 class="card-title h5 mb-0">
                                        <a href="<?= $base ?>/scheduling/term.php?id=<?= (int)$term['id'] ?>"
                                           class="text-decoration-none text-body-emphasis">
                                            <?= htmlspecialchars($term['name']) ?>
                                        </a>
                                    </h2>
                                    <span class="badge bg-<?= $badge ?>-subtle text-<?= $badge ?>-emphasis">
                                        <?= htmlspecialchars(ucfirst($term['status'])) ?>
                                    </span>
                                </div>
                                <p class="text-body-secondary small mb-2">
                                    <?= htmlspecialchars($term['start_date']) ?> to <?= htmlspecialchars($term['end_date']) ?>
                                </p>
                                <div class="d-flex gap-3 small text-body-secondary">
                                    <span><strong><?= (int)$term['class_count'] ?></strong> classes</span>
                                    <?php if ($term['assignment_count'] > 0) : ?>
                                        <span>
                                            <strong><?= (int)$term['confirmed_count'] ?></strong>/<?= (int)$term['assignment_count'] ?> confirmed
                                        </span>
                                    <?php endif; ?>
                                </div>
                                <?php if ($term['assignment_count'] > 0) : ?>
                                    <div class="progress mt-2" style="height: 4px;" role="progressbar"
                                         aria-label="Facilitator confirmation progress"
                                         aria-valuenow="<?= $progress ?>" aria-valuemin="0" aria-valuemax="100">
                                        <div class="progress-bar bg-success" style="width: <?= $progress ?>%"></div>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <div class="card-footer bg-transparent border-top-0 pt-0">
                                <a href="<?= $base ?>/scheduling/term.php?id=<?= (int)$term['id'] ?>"
                                   class="btn btn-sm btn-outline-primary">View Schedule</a>
                                <?php if ($term['status'] === 'draft') : ?>
                                    <a href="<?= $base ?>/scheduling/edit-term.php?id=<?= (int)$term['id'] ?>"
                                       class="btn btn-sm btn-outline-secondary">Edit</a>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
