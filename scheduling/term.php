<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/scheduling_service.php';

requireAuth(1);

$base = APP_BASE_PATH;
$termId = (int)($_GET['id'] ?? 0);
$term = $termId ? getSchedulingTerm($db, $termId) : null;

if (!$term) {
    header("Location: $base/scheduling/");
    exit;
}

// Handle status transition POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();
    $action = $_POST['action'] ?? '';
    $result = ['message' => '', 'type' => ''];

    switch ($action) {
        case 'open':
            $result = openTerm($db, $termId);
            break;
        case 'finalize':
            $result = finalizeTerm($db, $termId);
            break;
        case 'submit':
            $result = submitTerm($db, $termId, getAuthenticatedUser());
            break;
        case 'delete_term':
            $result = deleteSchedulingTerm($db, $termId, getAuthenticatedUser());
            if ($result['type'] === 'success') {
                redirectWithFlash($base . '/scheduling/', $result['message'], $result['type']);
            }
            break;
    }
    if ($result['message']) {
        redirectWithFlash($base . '/scheduling/term.php?id=' . $termId, $result['message'], $result['type']);
    }
}

$flash = getFlash();
$message = $flash['message'] ?? '';
$messageType = $flash['type'] ?? 'info';

// Determine which week to show
$weekParam = $_GET['week'] ?? '';
if ($weekParam && strtotime($weekParam)) {
    $weekStart = date('Y-m-d', strtotime('monday this week', strtotime($weekParam)));
} else {
    // Default: first Monday within the term range, or this Monday if term hasn't started
    $today = date('Y-m-d');
    if ($today >= $term['start_date'] && $today <= $term['end_date']) {
        $weekStart = date('Y-m-d', strtotime('monday this week'));
    } else {
        $weekStart = date('Y-m-d', strtotime('monday this week', strtotime($term['start_date'])));
    }
}

$weekEnd = date('Y-m-d', strtotime($weekStart . ' +4 days'));
$prevWeek = date('Y-m-d', strtotime($weekStart . ' -7 days'));
$nextWeek = date('Y-m-d', strtotime($weekStart . ' +7 days'));

// Load classes for this week
$weekClasses = getSchedulingClassesForWeek($db, $termId, $weekStart);

// Load assignments for all classes shown this week
$classIds = [];
foreach ($weekClasses as $dateSlots) {
    foreach ($dateSlots as $slotClasses) {
        foreach ($slotClasses as $cls) {
            $classIds[] = $cls['id'];
        }
    }
}
$assignmentsByClass = [];
if ($classIds) {
    $placeholders = implode(',', array_fill(0, count($classIds), '?'));
    $astmt = $db->prepare(
        "SELECT sa.*, p.Name AS person_name, p.preferred_name"
        . " FROM scheduling_assignments sa"
        . " JOIN people p ON sa.IDIR = p.IDIR"
        . " WHERE sa.scheduling_class_id IN ($placeholders)" // nosemgrep
        . " ORDER BY sa.role, p.Name"
    );
    $astmt->execute($classIds);
    foreach ($astmt->fetchAll() as $a) {
        $assignmentsByClass[$a['scheduling_class_id']][] = $a;
    }
}

$summary = getTermAssignmentSummary($db, $termId);
$techSummary = getTermTechSummary($db, $termId);

$statusBadge = [
    'draft' => 'secondary',
    'open' => 'info',
    'finalized' => 'warning',
    'submitted' => 'success',
];
$badge = $statusBadge[$term['status']] ?? 'secondary';

// Max time slots to render
$maxSlots = 5;

// Htmx support for week navigation
$isHtmxRequest = !empty($_SERVER['HTTP_HX_REQUEST']);
if ($isHtmxRequest) {
    ob_start();
} else {
    $page_title = $term['name'] . ' — Scheduling';
    include __DIR__ . '/../includes/header.php';
}

if (!$isHtmxRequest) : ?>
<div class="container-fluid">
    <div class="row">
        <div class="col-md-3 bg-body-tertiary border-end p-4" style="min-height: 100vh;">
            <h2 class="h5 mb-3">Scheduling</h2>
            <ul class="nav flex-column mb-3">
                <li class="nav-item">
                    <a class="nav-link" href="<?= $base ?>/scheduling/">All Terms</a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="<?= $base ?>/scheduling/my-schedule.php">My Assignments</a>
                </li>
            </ul>

            <div class="card bg-body-secondary-subtle mb-3">
                <div class="card-body py-2">
                    <h6 class="mb-1"><?= htmlspecialchars($term['name']) ?></h6>
                    <span class="badge bg-<?= $badge ?>-subtle text-<?= $badge ?>-emphasis">
                        <?= htmlspecialchars(ucfirst($term['status'])) ?>
                    </span>
                    <p class="small text-body-secondary mb-0 mt-1">
                        <?= htmlspecialchars($term['start_date']) ?> to <?= htmlspecialchars($term['end_date']) ?>
                    </p>
                </div>
            </div>

            <?php if ($summary['total'] > 0) : ?>
            <div class="card bg-body-secondary-subtle mb-3">
                <div class="card-body py-2">
                    <h6 class="mb-2">Assignments</h6>
                    <div class="d-flex gap-2 flex-wrap small">
                        <span class="badge bg-success-subtle text-success-emphasis"><?= $summary['confirmed'] ?> confirmed</span>
                        <span class="badge bg-warning-subtle text-warning-emphasis"><?= $summary['pending'] ?> pending</span>
                        <?php if ($summary['declined'] > 0) : ?>
                        <span class="badge bg-danger-subtle text-danger-emphasis"><?= $summary['declined'] ?> declined</span>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <?php if ($techSummary) : ?>
            <div class="card bg-body-secondary-subtle mb-3">
                <div class="card-body py-2">
                    <h6 class="mb-2">Tech Workload</h6>
                    <table class="table table-sm table-borderless mb-0 small">
                        <tbody>
                        <?php
                        $totalTechHours = 0;
                        foreach ($techSummary as $ts) :
                            $totalTechHours += (float)$ts['total_hours'];
                            ?>
                        <tr>
                            <td><?= htmlspecialchars($ts['person_name']) ?></td>
                            <td class="text-end"><?= number_format((float)$ts['total_hours'], 1) ?>h</td>
                            <td class="text-end text-body-secondary"><?= (int)$ts['class_count'] ?> cls</td>
                        </tr>
                        <?php endforeach; ?>
                        </tbody>
                        <tfoot>
                            <tr class="border-top">
                                <td class="fw-semibold">Total</td>
                                <td class="text-end fw-semibold"><?= number_format($totalTechHours, 1) ?>h</td>
                                <td></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
            <?php endif; ?>

            <?php if ($term['status'] === 'draft') : ?>
                <form method="post" class="mb-2">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="open">
                    <button type="submit" class="btn btn-info btn-sm w-100">Open for Responses</button>
                </form>
                <a href="<?= $base ?>/scheduling/edit-term.php?id=<?= $termId ?>"
                   class="btn btn-outline-secondary btn-sm w-100 mb-2">Edit Term</a>
            <?php elseif ($term['status'] === 'open') : ?>
                <form method="post" class="mb-2">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="finalize">
                    <button type="submit" class="btn btn-warning btn-sm w-100">Finalize Schedule</button>
                </form>
            <?php elseif ($term['status'] === 'finalized') : ?>
                <form method="post" class="mb-2">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="submit">
                    <button type="submit" class="btn btn-success btn-sm w-100"
                            onclick="return confirm('Submit all classes as Requested? This cannot be undone.')">
                        Submit as Requested
                    </button>
                </form>
            <?php endif; ?>

            <?php
            $canDelete = !in_array($term['status'], ['finalized', 'submitted'], true)
                && ($term['created_by'] === getAuthenticatedUser() || isSuperUser());
            if ($canDelete) : ?>
            <hr>
            <form method="post">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="delete_term">
                <button type="submit" class="btn btn-outline-danger btn-sm w-100"
                        onclick="return confirm('Delete this entire term and all its classes and assignments? This cannot be undone.')">
                    Delete Entire Term
                </button>
            </form>
            <?php endif; ?>

            <?php if ($term['status'] !== 'submitted') : ?>
            <hr>
            <a href="<?= $base ?>/scheduling/add-class.php?term_id=<?= $termId ?>"
               class="btn btn-outline-primary btn-sm w-100">
                <i class="bi bi-plus-circle me-1"></i> Add Class
            </a>
            <?php endif; ?>
        </div>

        <div class="col-md-9 p-4">
            <?php if ($message) : ?>
                <div class="alert alert-<?= htmlspecialchars($messageType) ?>"><?= htmlspecialchars($message) ?></div>
            <?php endif; ?>
<?php endif; // end non-htmx wrapper ?>

<?php if ($isHtmxRequest) {
    ob_end_clean();
} ?>

<div id="scheduling-week-grid">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <?php
        $prevUrl = $base . '/scheduling/term.php?id=' . $termId . '&week=' . $prevWeek;
        $nextUrl = $base . '/scheduling/term.php?id=' . $termId . '&week=' . $nextWeek;
        ?>
        <a href="<?= htmlspecialchars($prevUrl) ?>" class="btn btn-sm btn-outline-secondary"
           hx-get="<?= htmlspecialchars($prevUrl) ?>" hx-target="#scheduling-week-grid"
           hx-swap="outerHTML" hx-push-url="true">
            <i class="bi bi-chevron-left"></i> Prev
        </a>
        <h4 class="mb-0">
            <?= date('M j', strtotime($weekStart)) ?> &ndash; <?= date('M j, Y', strtotime($weekEnd)) ?>
        </h4>
        <a href="<?= htmlspecialchars($nextUrl) ?>" class="btn btn-sm btn-outline-secondary"
           hx-get="<?= htmlspecialchars($nextUrl) ?>" hx-target="#scheduling-week-grid"
           hx-swap="outerHTML" hx-push-url="true">
            Next <i class="bi bi-chevron-right"></i>
        </a>
    </div>

    <div class="table-responsive">
        <table class="table table-bordered mb-0" style="table-layout: fixed;">
            <thead>
                <tr>
                    <th scope="col" class="text-center small text-body-secondary p-2" style="width: 50px;">
                        <span class="visually-hidden">Slot</span>
                    </th>
                    <?php for ($d = 0; $d < 5; $d++) :
                        $dayDate = date('Y-m-d', strtotime($weekStart . " +$d days"));
                        $dayLabel = date('D M j', strtotime($dayDate));
                        $isToday = $dayDate === date('Y-m-d');
                        ?>
                    <th scope="col" class="text-center small p-2 <?= $isToday ? 'bg-primary-subtle' : 'text-body-secondary' ?>"
                        style="width: 19%;">
                        <?= $dayLabel ?>
                    </th>
                    <?php endfor; ?>
                </tr>
            </thead>
            <tbody>
                <?php for ($slot = 1; $slot <= $maxSlots; $slot++) : ?>
                <tr>
                    <th scope="row" class="text-center small text-body-secondary align-top p-1"><?= $slot ?></th>
                    <?php for ($d = 0; $d < 5; $d++) :
                        $dayDate = date('Y-m-d', strtotime($weekStart . " +$d days"));
                        $cellClasses = $weekClasses[$dayDate][$slot] ?? [];
                        ?>
                    <td class="p-1 align-top" style="min-height: 80px; vertical-align: top;">
                        <?php
                        $inTerm = $dayDate >= $term['start_date'] && $dayDate <= $term['end_date'];
                        if (empty($cellClasses)) : ?>
                            <?php if ($term['status'] !== 'submitted' && $inTerm) : ?>
                            <a href="<?= $base ?>/scheduling/add-class.php?term_id=<?= $termId ?>&date=<?= $dayDate ?>&slot=<?= $slot ?>"
                               class="d-block text-center text-body-secondary text-decoration-none small py-3"
                               title="Add class">
                                <i class="bi bi-plus" aria-hidden="true"></i><span class="visually-hidden">Add class</span>
                            </a>
                            <?php endif; ?>
                        <?php else : ?>
                            <?php foreach ($cellClasses as $cls) :
                                $assignments = $assignmentsByClass[$cls['id']] ?? [];
                                ?>
                            <div class="rounded p-1 mb-1 bg-body-secondary-subtle border small">
                                <div class="fw-semibold text-truncate">
                                    <a href="<?= $base ?>/scheduling/edit-class.php?id=<?= (int)$cls['id'] ?>"
                                       class="text-decoration-none text-body-emphasis"
                                       title="<?= htmlspecialchars($cls['CourseName']) ?>">
                                        <?= htmlspecialchars($cls['CourseShort'] ?: mb_strimwidth($cls['CourseName'], 0, 20, '...')) ?>
                                    </a>
                                </div>
                                <div class="text-body-secondary" style="font-size: 0.7rem;">
                                    <?= htmlspecialchars($cls['start_time']) ?>&ndash;<?= htmlspecialchars($cls['end_time']) ?>
                                    <?php if ($cls['platform']) : ?>
                                        &middot; <?= htmlspecialchars($cls['platform']) ?>
                                    <?php endif; ?>
                                </div>
                                <?php if ($assignments) : ?>
                                <div class="mt-1 d-flex flex-wrap gap-1">
                                    <?php foreach ($assignments as $a) :
                                        $asBadge = match ($a['status']) {
                                            'confirmed' => 'success',
                                            'declined' => 'danger',
                                            default => 'warning',
                                        };
                                        $displayName = $a['preferred_name'] ?: explode(' ', $a['person_name'])[0];
    ?>
                                    <span class="badge bg-<?= $asBadge ?>-subtle text-<?= $asBadge ?>-emphasis"
                                          title="<?= htmlspecialchars($a['person_name']) ?> (<?= htmlspecialchars($a['role']) ?>) — <?= htmlspecialchars($a['status']) ?>">
                                        <?= htmlspecialchars($displayName) ?>
                                    </span>
                                    <?php endforeach; ?>
                                </div>
                                <?php endif; ?>
                            </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </td>
                    <?php endfor; ?>
                </tr>
                <?php endfor; ?>
            </tbody>
        </table>
    </div>
</div>

<?php if (!$isHtmxRequest) : ?>
        </div>
    </div>
</div>
    <?php include __DIR__ . '/../includes/footer.php'; ?>
<?php endif; ?>
