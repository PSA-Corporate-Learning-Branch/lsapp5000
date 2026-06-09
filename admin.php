<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';

requireAuth(1);

$base = APP_BASE_PATH;
$authUser = getCurrentUser();
$userIdir = $authUser['idir'] ?? '';

// Handle claim action
if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCSRFToken($_POST['csrf_token'] ?? '')) {
    $action = $_POST['action'] ?? '';

    if ($action === 'claim' && $userIdir) {
        $classId = $_POST['ClassID'] ?? '';
        if ($classId) {
            $stmt = $db->prepare("
                UPDATE classes
                   SET assigned_person_id = (SELECT id FROM people WHERE idir = ? COLLATE NOCASE)
                 WHERE class_id = ?
            ");
            $stmt->execute([$userIdir, $classId]);
        }
    }

    header('Location: ' . $base . '/admin.php');
    exit;
}

// New Class Service Requests — classes with status = 'Requested'
$requestedClasses = $db->query("
    SELECT cl.class_id, cl.course_name, cl.course_id, cl.start_date, cl.venue_city,
           ap.idir AS assigned_idir, ap.name AS assigned_name
    FROM classes cl
    LEFT JOIN people ap ON ap.id = cl.assigned_person_id
    WHERE cl.status = 'Requested'
    ORDER BY cl.start_date ASC
")->fetchAll();

// Pending Class Changes — service requests with status = 'Pending'
$upcomingDays = 7;
$allPending = $db->query("
    SELECT cc.id, cc.class_id, cc.course_name, cc.start_date, cc.city,
           cc.date_requested, rb.idir AS requested_by_idir, cc.request, cc.request_type, cc.scheduled
    FROM classes_changes cc
    LEFT JOIN people rb ON rb.id = cc.requested_by_person_id
    WHERE cc.status = 'Pending'
    ORDER BY cc.scheduled ASC, cc.date_requested ASC
")->fetchAll();

$pendingChanges = [];
$upcomingChanges = [];

foreach ($allPending as $change) {
    if (!empty($change['scheduled'])) {
        $daysAway = (int)((strtotime($change['scheduled']) - time()) / 86400);
        if ($daysAway > $upcomingDays) {
            $upcomingChanges[] = $change;
            continue;
        }
    }
    $pendingChanges[] = $change;
}

$page_title = 'LST Dashboard';
require_once 'includes/header.php';
?>

<div class="container-fluid">
    <div class="row">
        <!-- Sidebar -->
        <div class="col-md-3 bg-body-tertiary border-end p-4" style="min-height: 100vh;">
            <h2 class="h5 mb-3">LST Dashboard</h2>
            <p class="text-body-secondary small mb-3">Manage incoming class service requests and pending class changes.</p>

            <div class="mb-4">
                <p class="text-body-secondary text-uppercase small fw-semibold mb-2">Summary</p>
                <ul class="list-unstyled small">
                    <li class="d-flex justify-content-between mb-1">
                        <span>New Class Requests</span>
                        <span class="badge bg-secondary-subtle text-secondary-emphasis rounded-pill"><?= count($requestedClasses) ?></span>
                    </li>
                    <li class="d-flex justify-content-between mb-1">
                        <span>Pending Changes</span>
                        <span class="badge bg-secondary-subtle text-secondary-emphasis rounded-pill"><?= count($pendingChanges) ?></span>
                    </li>
                    <li class="d-flex justify-content-between mb-1">
                        <span>Upcoming Changes</span>
                        <span class="badge bg-secondary-subtle text-secondary-emphasis rounded-pill"><?= count($upcomingChanges) ?></span>
                    </li>
                </ul>
            </div>

            <?php
            $admins = $db->query("
                SELECT idir, name, preferred_name, last_name, title, role_level, profile_image, contractor_org
                FROM people WHERE role_level >= 1 AND status = 'Active'
                ORDER BY CASE WHEN contractor_org IS NOT NULL AND contractor_org != '' THEN 0 ELSE 1 END, role_level DESC, name
            ")->fetchAll(PDO::FETCH_ASSOC);
            ?>
            <?php if (!empty($admins)) : ?>
            <details class="bg-light-subtle text-light-emphasis rounded border border-dark-subtle my-1 p-2">
                <summary>
                    <h3 class="h6 d-inline mb-2">Admin Team <span class="badge bg-secondary-subtle text-secondary-emphasis rounded-pill"><?= count($admins) ?></span></h3>
                </summary>
                <div class="list-group list-group-flush small">
                    <?php foreach ($admins as $a) : ?>
                    <a href="<?= $base ?>/person.php?id=<?= urlencode($a['idir']) ?>" class="list-group-item list-group-item-action rounded px-2 py-2 d-flex align-items-center gap-2">
                        <?php if (!empty($a['profile_image'])) : ?>
                            <img src="<?= $base ?>/profile-image.php?id=<?= urlencode($a['idir']) ?>" alt="" class="rounded-circle" width="28" height="28" style="object-fit: cover;">
                        <?php else : ?>
                            <?= profilePlaceholder(displayName($a), 28) ?>
                        <?php endif; ?>
                        <div class="flex-grow-1 min-width-0" style="min-width: 0;">
                            <div class="fw-semibold"><?= htmlspecialchars(displayName($a)) ?></div>
                            <?php if ($a['title']) : ?>
                                <div class="text-body-secondary small text-truncate"><?= htmlspecialchars($a['title']) ?></div>
                            <?php endif; ?>
                        </div>
                        <div class="d-flex flex-column align-items-end gap-1">
                            <?php if ((int)$a['role_level'] >= 2) : ?>
                                <span class="badge bg-danger-subtle text-danger-emphasis">Super</span>
                            <?php else : ?>
                                <span class="badge bg-warning-subtle text-warning-emphasis">Admin</span>
                            <?php endif; ?>
                            <?php if (!empty($a['contractor_org'])) : ?>
                                <span class="badge bg-info-subtle text-info-emphasis"><?= htmlspecialchars($a['contractor_org']) ?></span>
                            <?php endif; ?>
                        </div>
                    </a>
                    <?php endforeach; ?>
                </div>
            </details>
            <?php endif; ?>

        </div>

        <!-- Main Content -->
        <div class="col p-4">
            <h1 class="h3 mb-4">LST Dashboard<?= docInfoIcon('docs/guides/admin/dashboard.md', 'About the admin dashboard') ?></h1>

            <div class="row g-4">
                <!-- New Class Service Requests -->
                <div class="col-md-6">
                    <div class="card h-100">
                        <div class="card-header">
                            <h2 class="h6 mb-0">
                                New Class Service Requests
                                <span class="badge bg-secondary-subtle text-secondary-emphasis rounded-pill"><?= count($requestedClasses) ?></span>
                            </h2>
                        </div>
                        <?php if (empty($requestedClasses)) : ?>
                            <div class="card-body">
                                <p class="text-body-secondary mb-0">No new class service requests.</p>
                            </div>
                        <?php else : ?>
                            <div class="table-responsive">
                                <table class="table table-sm align-middle mb-0">
                                    <thead>
                                        <tr>
                                            <th>Claimed</th>
                                            <th>Date</th>
                                            <th>Course</th>
                                            <th>City</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($requestedClasses as $cls) : ?>
                                            <tr>
                                                <td>
                                                    <?php if (empty($cls['assigned_idir'])) : ?>
                                                        <form method="post" action="<?= $base ?>/admin.php">
                                                            <?= csrfField() ?>
                                                            <input type="hidden" name="action" value="claim">
                                                            <input type="hidden" name="ClassID" value="<?= htmlspecialchars($cls['class_id']) ?>">
                                                            <button type="submit" class="btn btn-sm btn-outline-secondary">Claim</button>
                                                        </form>
                                                    <?php else : ?>
                                                        <a href="<?= $base ?>/person.php?id=<?= urlencode($cls['assigned_idir']) ?>"><?= htmlspecialchars($cls['assigned_name'] ?: $cls['assigned_idir']) ?></a>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="text-nowrap">
                                                    <a href="<?= $base ?>/class.php?id=<?= urlencode($cls['class_id']) ?>">
                                                        <?= !empty($cls['start_date']) ? date('M j, Y', strtotime($cls['start_date'])) : 'TBD' ?>
                                                    </a>
                                                </td>
                                                <td>
                                                    <a href="<?= $base ?>/course.php?id=<?= urlencode($cls['course_id']) ?>">
                                                        <?= htmlspecialchars($cls['course_name'] ?: 'Unknown') ?>
                                                    </a>
                                                </td>
                                                <td><?= htmlspecialchars($cls['venue_city'] ?: '') ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Pending Class Changes -->
                <div class="col-md-6">
                    <div class="card h-100">
                        <div class="card-header">
                            <h2 class="h6 mb-0">
                                Pending Class Changes
                                <span class="badge bg-secondary-subtle text-secondary-emphasis rounded-pill"><?= count($pendingChanges) ?></span>
                            </h2>
                        </div>
                        <?php if (empty($pendingChanges)) : ?>
                            <div class="card-body">
                                <p class="text-body-secondary mb-0">No pending class changes.</p>
                            </div>
                        <?php else : ?>
                            <div class="list-group list-group-flush">
                                <?php foreach ($pendingChanges as $change) :
                                    $urgency = 'secondary';
                                    $actionLabel = '';
                                    if (!empty($change['scheduled'])) {
                                        $daysAway = (int)((strtotime($change['scheduled']) - time()) / 86400);
                                        $actionLabel = date('M j', strtotime($change['scheduled']));
                                        if ($daysAway <= 0) {
                                            $urgency = 'danger';
                                        } elseif ($daysAway <= $upcomingDays) {
                                            $urgency = 'warning';
                                        }
                                    }
                                    if ($change['request_type'] === 'Cancel') {
                                        $urgency = 'danger';
                                    }
                                    ?>
                                    <div class="list-group-item">
                                        <div class="d-flex justify-content-between align-items-start mb-1">
                                            <a href="<?= $base ?>/class.php?id=<?= urlencode($change['class_id']) ?>">
                                                <?= !empty($change['start_date']) ? date('M j', strtotime($change['start_date'])) : '' ?>
                                                <?= htmlspecialchars($change['course_name'] ?: '') ?>
                                                <?= !empty($change['city']) ? 'in ' . htmlspecialchars($change['city']) : '' ?>
                                            </a>
                                            <?php if ($actionLabel) : ?>
                                                <small class="text-<?= $urgency ?>-emphasis fw-semibold text-nowrap ms-2">Action: <?= $actionLabel ?></small>
                                            <?php endif; ?>
                                        </div>
                                        <div class="alert alert-<?= $urgency ?>-subtle mb-1 p-2">
                                            <?php if ($change['request_type']) : ?>
                                                <strong><?= htmlspecialchars($change['request_type']) ?></strong>
                                            <?php endif; ?>
                                            <?= htmlspecialchars($change['request'] ?: '') ?>
                                        </div>
                                        <small class="text-body-secondary">
                                            Requested <?= !empty($change['date_requested']) ? date('M j', strtotime($change['date_requested'])) : '' ?>
                                            by <a href="<?= $base ?>/person.php?id=<?= urlencode($change['requested_by_idir'] ?? '') ?>"><?= htmlspecialchars($change['requested_by_idir'] ?: 'Unknown') ?></a>
                                        </small>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>

                    <?php if (!empty($upcomingChanges)) : ?>
                    <details class="mt-3">
                        <summary class="h6 mb-2">
                            Upcoming Class Changes
                            <span class="badge bg-secondary-subtle text-secondary-emphasis rounded-pill"><?= count($upcomingChanges) ?></span>
                        </summary>
                        <div class="card mt-2">
                            <div class="list-group list-group-flush">
                                <?php foreach ($upcomingChanges as $change) :
                                    $alertClass = 'secondary';
                                    if ($change['request_type'] === 'Cancel') {
                                        $alertClass = 'danger';
                                    }
                                    ?>
                                    <div class="list-group-item">
                                        <div class="d-flex justify-content-between align-items-start mb-1">
                                            <a href="<?= $base ?>/class.php?id=<?= urlencode($change['class_id']) ?>">
                                                <?= !empty($change['start_date']) ? date('M j', strtotime($change['start_date'])) : '' ?>
                                                <?= htmlspecialchars($change['course_name'] ?: '') ?>
                                                <?= !empty($change['city']) ? 'in ' . htmlspecialchars($change['city']) : '' ?>
                                            </a>
                                            <small class="text-body-secondary text-nowrap ms-2">
                                                Action: <?= date('M j', strtotime($change['scheduled'])) ?>
                                            </small>
                                        </div>
                                        <div class="alert alert-<?= $alertClass ?>-subtle mb-1 p-2">
                                            <?php if ($change['request_type']) : ?>
                                                <strong><?= htmlspecialchars($change['request_type']) ?></strong>
                                            <?php endif; ?>
                                            <?= htmlspecialchars($change['request'] ?: '') ?>
                                        </div>
                                        <small class="text-body-secondary">
                                            Requested <?= !empty($change['date_requested']) ? date('M j', strtotime($change['date_requested'])) : '' ?>
                                            by <a href="<?= $base ?>/person.php?id=<?= urlencode($change['requested_by_idir'] ?? '') ?>"><?= htmlspecialchars($change['requested_by_idir'] ?: 'Unknown') ?></a>
                                        </small>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </details>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<?php require_once 'includes/footer.php'; ?>
