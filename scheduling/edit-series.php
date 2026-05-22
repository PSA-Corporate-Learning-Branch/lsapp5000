<?php

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/scheduling_service.php';

requireAuth(1);

$base = APP_BASE_PATH;
$seriesId = $_GET['series'] ?? $_POST['series'] ?? '';

if (!$seriesId) {
    header("Location: $base/scheduling/");
    exit;
}

$classes = getSeriesClasses($db, $seriesId);
if (empty($classes)) {
    header("Location: $base/scheduling/");
    exit;
}

$first = $classes[0];
$termId = (int)$first['term_id'];
$term = getSchedulingTerm($db, $termId);
$isReadOnly = $term && $term['status'] === 'submitted';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$isReadOnly) {
    requireCSRFToken();
    $action = $_POST['action'] ?? '';

    switch ($action) {
        case 'shift':
            $dayOffset = (int)($_POST['day_offset'] ?? 0);
            $result = shiftSeries($db, $seriesId, $dayOffset);
            redirectWithFlash(
                $base . '/scheduling/edit-series.php?series=' . urlencode($seriesId),
                $result['message'],
                $result['type']
            );
            // no break — redirectWithFlash() never returns

        case 'update_times':
            $startTime = $_POST['start_time'] ?? '';
            $endTime = $_POST['end_time'] ?? '';
            if ($startTime && $endTime) {
                $result = updateSeriesTimes($db, $seriesId, $startTime, $endTime);
                redirectWithFlash(
                    $base . '/scheduling/edit-series.php?series=' . urlencode($seriesId),
                    $result['message'],
                    $result['type']
                );
            }
            break;

        case 'add_facilitator':
            $idir = trim($_POST['facilitator_idir'] ?? '');
            $role = $_POST['facilitator_role'] ?? 'facilitator';
            $techType = $_POST['tech_type'] ?? null;
            $techHours = ($_POST['tech_hours'] ?? '') !== '' ? (float)$_POST['tech_hours'] : null;
            if ($idir) {
                $result = assignFacilitatorToSeries(
                    $db,
                    $seriesId,
                    $idir,
                    $role,
                    getAuthenticatedUser(),
                    $techType ?: null,
                    $techHours
                );
                redirectWithFlash(
                    $base . '/scheduling/edit-series.php?series=' . urlencode($seriesId),
                    $result['message'],
                    $result['type']
                );
            }
            break;

        case 'remove_facilitator':
            $idir = trim($_POST['facilitator_idir'] ?? '');
            $role = $_POST['facilitator_role'] ?? 'facilitator';
            if ($idir) {
                $result = removeFacilitatorFromSeries($db, $seriesId, $idir, $role);
                redirectWithFlash(
                    $base . '/scheduling/edit-series.php?series=' . urlencode($seriesId),
                    $result['message'],
                    $result['type']
                );
            }
            break;

        case 'delete':
            $result = deleteSeries($db, $seriesId);
            redirectWithFlash(
                $base . '/scheduling/term.php?id=' . $termId,
                $result['message'],
                $result['type']
            );
            // no break — redirectWithFlash() never returns

        default:
            break;
    }
}

// Reload after potential changes
$classes = getSeriesClasses($db, $seriesId);
$first = $classes[0] ?? null;

// Get facilitators across the series — who is assigned to how many classes
$seriesFacilitators = [];
if ($seriesId) {
    $facStmt = $db->prepare(
        "SELECT p.idir, sa.role, p.name AS person_name, p.preferred_name,"
        . " COUNT(*) AS class_count,"
        . " SUM(CASE WHEN sa.status = 'confirmed' THEN 1 ELSE 0 END) AS confirmed_count,"
        . " SUM(CASE WHEN sa.status = 'pending' THEN 1 ELSE 0 END) AS pending_count,"
        . " SUM(CASE WHEN sa.status = 'declined' THEN 1 ELSE 0 END) AS declined_count"
        . " FROM scheduling_assignments sa"
        . " JOIN _people p ON p.id = sa.person_id"
        . " JOIN scheduling_classes sc ON sa.scheduling_class_id = sc.id"
        . " WHERE sc.series_id = ?"
        . " GROUP BY sa.person_id, sa.role"
        . " ORDER BY sa.role, p.name"
    );
    $facStmt->execute([$seriesId]);
    $seriesFacilitators = $facStmt->fetchAll();
}

$people = $db->query(
    "SELECT idir, name FROM _people WHERE status = 'Active' ORDER BY name"
)->fetchAll();

$flash = getFlash();
$message = $flash['message'] ?? '';
$messageType = $flash['type'] ?? 'info';

$dayNames = ['', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];

$page_title = 'Edit Series — ' . ($first['CourseName'] ?? 'Unknown');
include __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid">
    <div class="row">
        <div class="col-md-3 bg-body-tertiary border-end p-4" style="min-height: 100vh;">
            <h2 class="h5 mb-4">Scheduling</h2>
            <ul class="nav flex-column">
                <li class="nav-item">
                    <a class="nav-link text-body-secondary" href="<?= $base ?>/scheduling/">All Terms</a>
                </li>
                <?php if ($term) : ?>
                <li class="nav-item">
                    <a class="nav-link text-body-secondary" href="<?= $base ?>/scheduling/term.php?id=<?= htmlspecialchars((string)(int)$termId) ?>">
                        <?= htmlspecialchars($term['name']) ?>
                    </a>
                </li>
                <?php endif; ?>
            </ul>
        </div>

        <div class="col-md-9 p-4">
            <div class="bg-body-secondary-subtle p-4 mb-4 rounded">
                <h1 class="mb-2">Edit Series: <?= htmlspecialchars($first['CourseName'] ?? '') ?></h1>
                <p class="text-body-secondary mb-0">
                    <?= (int)count($classes) /* nosemgrep: echoed-request */ ?> classes &middot;
                    <?= htmlspecialchars($first['start_time']) ?>&ndash;<?= htmlspecialchars($first['end_time']) ?> &middot;
                    Slot <?= htmlspecialchars((string)(int)$first['time_slot']) ?>
                </p>
            </div>

            <?php if ($message) : ?>
                <div class="alert alert-<?= htmlspecialchars($messageType) ?>"><?= htmlspecialchars($message) ?></div>
            <?php endif; ?>

            <!-- Series dates overview -->
            <div class="card bg-body-tertiary-subtle mb-4">
                <div class="card-header bg-transparent"><h2 class="h5 mb-0">Dates in this series</h2></div>
                <div class="card-body">
                    <div class="d-flex flex-wrap gap-2">
                        <?php foreach ($classes as $cls) :
                            $dow = (int)date('N', strtotime($cls['start_date']));
                            ?>
                        <a href="<?= $base ?>/scheduling/edit-class.php?id=<?= htmlspecialchars((string)(int)$cls['id']) ?>"
                           class="badge bg-body-secondary-subtle text-body-emphasis text-decoration-none border p-2">
                            <?= htmlspecialchars($dayNames[$dow]) ?> <?= htmlspecialchars(date('M j', strtotime($cls['start_date']))) ?>
                        </a>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

            <!-- Facilitators across series -->
            <div class="card bg-body-tertiary-subtle mb-4">
                <div class="card-header bg-transparent"><h2 class="h5 mb-0">Facilitators</h2></div>
                <div class="card-body">
                    <?php if ($seriesFacilitators) : ?>
                    <table class="table table-sm mb-3">
                        <thead><tr><th scope="col">Person</th><th scope="col">Role</th><th scope="col">Coverage</th><th scope="col">Status</th><th scope="col"><span class="visually-hidden">Actions</span></th></tr></thead>
                        <tbody>
                        <?php foreach ($seriesFacilitators as $sf) :
                            $total = count($classes);
                            ?>
                        <tr>
                            <td><?= htmlspecialchars($sf['person_name']) ?></td>
                            <td><?= htmlspecialchars(ucfirst($sf['role'])) ?></td>
                            <td>
                                <span class="small"><?= htmlspecialchars((string)(int)$sf['class_count']) ?>/<?= (int)$total /* nosemgrep: echoed-request */ ?> classes</span>
                            </td>
                            <td>
                                <?php if ((int)$sf['confirmed_count'] > 0) : ?>
                                    <span class="badge bg-success-subtle text-success-emphasis"><?= htmlspecialchars((string)(int)$sf['confirmed_count']) ?> confirmed</span>
                                <?php endif; ?>
                                <?php if ((int)$sf['pending_count'] > 0) : ?>
                                    <span class="badge bg-warning-subtle text-warning-emphasis"><?= htmlspecialchars((string)(int)$sf['pending_count']) ?> pending</span>
                                <?php endif; ?>
                                <?php if ((int)$sf['declined_count'] > 0) : ?>
                                    <span class="badge bg-danger-subtle text-danger-emphasis"><?= htmlspecialchars((string)(int)$sf['declined_count']) ?> declined</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-end">
                                <?php if (!$isReadOnly) : ?>
                                <form method="post" class="d-inline">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="series" value="<?= htmlspecialchars($seriesId) ?>">
                                    <input type="hidden" name="action" value="remove_facilitator">
                                    <input type="hidden" name="facilitator_idir" value="<?= htmlspecialchars($sf['IDIR']) ?>">
                                    <input type="hidden" name="facilitator_role" value="<?= htmlspecialchars($sf['role']) ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-danger" title="Remove from all classes">
                                        <i class="bi bi-x" aria-hidden="true"></i><span class="visually-hidden">Remove</span>
                                    </button>
                                </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    <?php else : ?>
                        <p class="text-body-secondary small mb-3">No facilitators assigned to this series.</p>
                    <?php endif; ?>

                    <?php if (!$isReadOnly) : ?>
                    <form method="post" class="d-flex gap-2 align-items-end">
                        <?= csrfField() ?>
                        <input type="hidden" name="series" value="<?= htmlspecialchars($seriesId) ?>">
                        <input type="hidden" name="action" value="add_facilitator">
                        <div class="flex-grow-1">
                            <input class="form-control form-control-sm" list="people-list"
                                   name="facilitator_idir" placeholder="Type IDIR or name..."
                                   aria-label="Person to assign">
                            <datalist id="people-list">
                                <?php foreach ($people as $p) : ?>
                                <option value="<?= htmlspecialchars($p['idir']) ?>">
                                    <?= htmlspecialchars($p['name']) ?>
                                </option>
                                <?php endforeach; ?>
                            </datalist>
                        </div>
                        <select name="facilitator_role" class="form-select form-select-sm" style="width: auto;" aria-label="Role">
                            <option value="facilitator">Facilitator</option>
                            <option value="tech">Tech</option>
                            <option value="onboard">Onboard</option>
                        </select>
                        <select name="tech_type" class="form-select form-select-sm" style="width: auto;" aria-label="Tech type">
                            <option value="">Tech type</option>
                            <option value="full">Full</option>
                            <option value="start">Start only</option>
                        </select>
                        <input type="number" name="tech_hours" class="form-control form-control-sm"
                               style="width: 5rem;" placeholder="Hours" step="0.25" min="0" aria-label="Tech hours">
                        <button type="submit" class="btn btn-sm btn-secondary">Add to All</button>
                    </form>
                    <?php endif; ?>
                </div>
            </div>

            <?php if (!$isReadOnly) : ?>
            <!-- Shift days -->
            <div class="card bg-body-tertiary-subtle mb-4">
                <div class="card-header bg-transparent"><h2 class="h5 mb-0">Shift all dates</h2></div>
                <div class="card-body">
                    <p class="small text-body-secondary mb-3">
                        Move the entire series forward or back. Weekend dates auto-adjust to the next Monday.
                    </p>
                    <form method="post" class="d-flex gap-2 flex-wrap align-items-end">
                        <?= csrfField() ?>
                        <input type="hidden" name="series" value="<?= htmlspecialchars($seriesId) ?>">
                        <input type="hidden" name="action" value="shift">
                        <div class="btn-group">
                            <button type="submit" name="day_offset" value="-7" class="btn btn-outline-secondary">
                                &laquo; 1 week
                            </button>
                            <button type="submit" name="day_offset" value="-1" class="btn btn-outline-secondary">
                                &lsaquo; 1 day
                            </button>
                            <button type="submit" name="day_offset" value="1" class="btn btn-outline-secondary">
                                1 day &rsaquo;
                            </button>
                            <button type="submit" name="day_offset" value="7" class="btn btn-outline-secondary">
                                1 week &raquo;
                            </button>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Update times -->
            <div class="card bg-body-tertiary-subtle mb-4">
                <div class="card-header bg-transparent"><h2 class="h5 mb-0">Change times for all</h2></div>
                <div class="card-body">
                    <form method="post" class="d-flex gap-2 align-items-end">
                        <?= csrfField() ?>
                        <input type="hidden" name="series" value="<?= htmlspecialchars($seriesId) ?>">
                        <input type="hidden" name="action" value="update_times">
                        <div>
                            <label for="start_time" class="form-label small mb-1">Start</label>
                            <input type="time" class="form-control" id="start_time" name="start_time"
                                   value="<?= htmlspecialchars($first['start_time']) ?>" step="900">
                        </div>
                        <div>
                            <label for="end_time" class="form-label small mb-1">End</label>
                            <input type="time" class="form-control" id="end_time" name="end_time"
                                   value="<?= htmlspecialchars($first['end_time']) ?>" step="900">
                        </div>
                        <button type="submit" class="btn btn-primary">Update All</button>
                    </form>
                </div>
            </div>

            <!-- Delete series -->
            <div class="card border-danger-subtle">
                <div class="card-body">
                    <h2 class="card-title h5 text-danger-emphasis">Delete entire series</h2>
                    <p class="text-body-secondary small mb-3">
                        Removes all <?= (int)count($classes) /* nosemgrep: echoed-request */ ?> classes and their facilitator assignments.
                    </p>
                    <form method="post">
                        <?= csrfField() ?>
                        <input type="hidden" name="series" value="<?= htmlspecialchars($seriesId) ?>">
                        <input type="hidden" name="action" value="delete">
                        <button type="submit" class="btn btn-sm btn-outline-danger"
                                onclick="return confirm('Delete all <?= (int)count($classes) /* nosemgrep: echoed-request */ ?> classes in this series?')">
                            Delete Series
                        </button>
                    </form>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
