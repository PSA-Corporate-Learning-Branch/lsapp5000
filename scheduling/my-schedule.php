<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/scheduling_service.php';
require_once __DIR__ . '/../includes/scheduling_gate.php';

requireAuth();
requireSchedulingEnabled();

$base = APP_BASE_PATH;
$currentUser = getAuthenticatedUser();
$assignments = getMyAssignments($db, $currentUser);

$flash = getFlash();
$message = $flash['message'] ?? '';
$messageType = $flash['type'] ?? 'info';

// Group by term, then within each term identify series
$byTerm = [];
foreach ($assignments as $a) {
    $byTerm[$a['term_name']][] = $a;
}

$statusBadge = [
    'pending' => 'warning',
    'confirmed' => 'success',
    'declined' => 'danger',
];

$page_title = 'My Schedule Assignments';
include __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid">
    <div class="row">
        <div class="col-md-3 bg-body-tertiary border-end p-4" style="min-height: 100vh;">
            <h2 class="h5 mb-4">Scheduling</h2>
            <ul class="nav flex-column">
                <?php if (isAdmin()) : ?>
                <li class="nav-item">
                    <a class="nav-link text-body-secondary" href="<?= $base ?>/scheduling/">All Terms</a>
                </li>
                <?php endif; ?>
                <li class="nav-item">
                    <a class="nav-link active text-body-emphasis" href="<?= $base ?>/scheduling/my-schedule.php">My Assignments</a>
                </li>
            </ul>
        </div>

        <div class="col-md-9 p-4">
            <div class="bg-body-secondary-subtle p-4 mb-4 rounded">
                <h1 class="mb-2">My Schedule Assignments</h1>
                <p class="text-body-secondary mb-0">
                    Review and confirm your tentative class assignments.
                </p>
            </div>

            <?php if ($message) : ?>
                <div class="alert alert-<?= htmlspecialchars($messageType) ?>"><?= htmlspecialchars($message) ?></div>
            <?php endif; ?>

            <?php if (empty($assignments)) : ?>
                <div class="card bg-body-tertiary-subtle">
                    <div class="card-body text-center py-5">
                        <p class="h5 text-body-secondary mb-3">No assignments</p>
                        <p class="text-body-secondary mb-0">
                            You have no tentative class assignments in any open scheduling terms.
                        </p>
                    </div>
                </div>
            <?php else : ?>
                <?php foreach ($byTerm as $termName => $termAssignments) :
                    // Group into series and standalone
                    $series = [];
                    $standalone = [];
                    foreach ($termAssignments as $a) {
                        if (!empty($a['series_id'])) {
                            $series[$a['series_id']][] = $a;
                        } else {
                            $standalone[] = $a;
                        }
                    }
                    ?>
                <h2 class="h4 mb-3"><?= htmlspecialchars($termName) ?></h2>

                    <?php foreach ($series as $seriesId => $seriesAssignments) :
                        $first = $seriesAssignments[0];
                        $pendingCount = count(array_filter($seriesAssignments, fn ($a) => $a['status'] === 'pending'));
                        $confirmedCount = count(array_filter($seriesAssignments, fn ($a) => $a['status'] === 'confirmed'));
                        $total = count($seriesAssignments);
                        ?>
                <div class="card bg-body-tertiary-subtle mb-3">
                    <div class="card-header bg-transparent d-flex justify-content-between align-items-center">
                        <div>
                            <strong><?= htmlspecialchars($first['course_short'] ?: $first['course_name']) ?></strong>
                            <span class="text-body-secondary small ms-2">
                                Series &middot; <?= $total ?> classes &middot;
                                <?= htmlspecialchars($first['start_time']) ?>&ndash;<?= htmlspecialchars($first['end_time']) ?>
                            </span>
                        </div>
                        <div class="d-flex gap-1">
                            <?php if ($pendingCount > 0 || $confirmedCount < $total) : ?>
                            <form method="post" action="<?= $base ?>/scheduling/respond.php" class="d-inline">
                                <?= csrfField() ?>
                                <input type="hidden" name="series_id" value="<?= htmlspecialchars($seriesId) ?>">
                                <input type="hidden" name="status" value="confirmed">
                                <button type="submit" class="btn btn-sm btn-outline-success">
                                    Confirm All <?= $total ?>
                                </button>
                            </form>
                            <?php endif; ?>
                            <?php if ($confirmedCount > 0 || $pendingCount > 0) : ?>
                            <form method="post" action="<?= $base ?>/scheduling/respond.php" class="d-inline">
                                <?= csrfField() ?>
                                <input type="hidden" name="series_id" value="<?= htmlspecialchars($seriesId) ?>">
                                <input type="hidden" name="status" value="declined">
                                <button type="submit" class="btn btn-sm btn-outline-danger">Decline All</button>
                            </form>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-hover table-sm mb-0 align-middle">
                                <tbody>
                                    <?php foreach ($seriesAssignments as $a) :
                                        $badge = $statusBadge[$a['status']] ?? 'secondary';
                                        ?>
                                    <tr>
                                        <td class="ps-3"><?= date('D M j', strtotime($a['start_date'])) ?></td>
                                        <td>
                                            <span class="badge bg-<?= $badge ?>-subtle text-<?= $badge ?>-emphasis">
                                                <?= htmlspecialchars(ucfirst($a['status'])) ?>
                                            </span>
                                        </td>
                                        <td class="text-end pe-3">
                                            <?php if ($a['status'] === 'pending') : ?>
                                            <form method="post" action="<?= $base ?>/scheduling/respond.php" class="d-inline">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="assignment_id" value="<?= (int)$a['id'] ?>">
                                                <input type="hidden" name="status" value="confirmed">
                                                <button type="submit" class="btn btn-sm btn-outline-success py-0 px-1">Confirm</button>
                                            </form>
                                            <form method="post" action="<?= $base ?>/scheduling/respond.php" class="d-inline">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="assignment_id" value="<?= (int)$a['id'] ?>">
                                                <input type="hidden" name="status" value="declined">
                                                <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-1">Decline</button>
                                            </form>
                                            <?php elseif ($a['status'] === 'confirmed') : ?>
                                            <form method="post" action="<?= $base ?>/scheduling/respond.php" class="d-inline">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="assignment_id" value="<?= (int)$a['id'] ?>">
                                                <input type="hidden" name="status" value="declined">
                                                <button type="submit" class="btn btn-sm btn-outline-secondary py-0 px-1">Withdraw</button>
                                            </form>
                                            <?php elseif ($a['status'] === 'declined') : ?>
                                            <form method="post" action="<?= $base ?>/scheduling/respond.php" class="d-inline">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="assignment_id" value="<?= (int)$a['id'] ?>">
                                                <input type="hidden" name="status" value="confirmed">
                                                <button type="submit" class="btn btn-sm btn-outline-secondary py-0 px-1">Re-confirm</button>
                                            </form>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
                    <?php endforeach; ?>

                    <?php if ($standalone) : ?>
                <div class="card bg-body-tertiary-subtle mb-4">
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-hover mb-0 align-middle">
                                <thead>
                                    <tr>
                                        <th scope="col">Date</th>
                                        <th scope="col">Course</th>
                                        <th scope="col">Time</th>
                                        <th scope="col">Role</th>
                                        <th scope="col">Status</th>
                                        <th scope="col" class="text-end">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($standalone as $a) :
                                        $badge = $statusBadge[$a['status']] ?? 'secondary';
                                        ?>
                                    <tr>
                                        <td><?= date('D M j', strtotime($a['start_date'])) ?></td>
                                        <td>
                                            <strong><?= htmlspecialchars($a['course_short'] ?: $a['course_name']) ?></strong>
                                            <?php if ($a['platform']) : ?>
                                                <br><small class="text-body-secondary"><?= htmlspecialchars($a['platform']) ?></small>
                                            <?php endif; ?>
                                        </td>
                                        <td><?= htmlspecialchars($a['start_time']) ?>&ndash;<?= htmlspecialchars($a['end_time']) ?></td>
                                        <td><?= htmlspecialchars(ucfirst($a['role'])) ?></td>
                                        <td>
                                            <span class="badge bg-<?= $badge ?>-subtle text-<?= $badge ?>-emphasis">
                                                <?= htmlspecialchars(ucfirst($a['status'])) ?>
                                            </span>
                                        </td>
                                        <td class="text-end">
                                            <?php if ($a['status'] === 'pending') : ?>
                                                <form method="post" action="<?= $base ?>/scheduling/respond.php" class="d-inline">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="assignment_id" value="<?= (int)$a['id'] ?>">
                                                    <input type="hidden" name="status" value="confirmed">
                                                    <button type="submit" class="btn btn-sm btn-outline-success">Confirm</button>
                                                </form>
                                                <form method="post" action="<?= $base ?>/scheduling/respond.php" class="d-inline">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="assignment_id" value="<?= (int)$a['id'] ?>">
                                                    <input type="hidden" name="status" value="declined">
                                                    <button type="submit" class="btn btn-sm btn-outline-danger">Decline</button>
                                                </form>
                                            <?php elseif ($a['status'] === 'confirmed') : ?>
                                                <form method="post" action="<?= $base ?>/scheduling/respond.php" class="d-inline">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="assignment_id" value="<?= (int)$a['id'] ?>">
                                                    <input type="hidden" name="status" value="declined">
                                                    <button type="submit" class="btn btn-sm btn-outline-secondary">Withdraw</button>
                                                </form>
                                            <?php elseif ($a['status'] === 'declined') : ?>
                                                <form method="post" action="<?= $base ?>/scheduling/respond.php" class="d-inline">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="assignment_id" value="<?= (int)$a['id'] ?>">
                                                    <input type="hidden" name="status" value="confirmed">
                                                    <button type="submit" class="btn btn-sm btn-outline-secondary">Re-confirm</button>
                                                </form>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
                    <?php endif; ?>

                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
