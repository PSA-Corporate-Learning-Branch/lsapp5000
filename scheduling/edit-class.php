<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/scheduling_service.php';

requireAuth(1);

$base = APP_BASE_PATH;
$classId = (int)($_GET['id'] ?? $_POST['id'] ?? 0);

if (!$classId) {
    header("Location: $base/scheduling/");
    exit;
}

$stmt = $db->prepare(
    "SELECT sc.*, c.course_name, c.course_short,"
    . " dm.name AS course_delivery_method, p.name AS course_platform,"
    . " t.name AS term_name, t.id AS term_id, t.status AS term_status"
    . " FROM scheduling_classes sc"
    . " JOIN courses c ON sc.course_id = c.course_id"
    . " LEFT JOIN delivery_methods dm ON c.delivery_method_id = dm.id"
    . " LEFT JOIN platforms p ON c.platform = p.id"
    . " JOIN scheduling_terms t ON sc.term_id = t.id"
    . " WHERE sc.id = ?"
);
$stmt->execute([$classId]);
$cls = $stmt->fetch();

if (!$cls) {
    header("Location: $base/scheduling/");
    exit;
}

$termId = (int)$cls['term_id'];
$isReadOnly = $cls['term_status'] === 'submitted';
$maxSlots = 5;

// Load existing classes for this day to show slot context
$dayClasses = [];
$dayStmt = $db->prepare(
    "SELECT sc.id, sc.time_slot, sc.start_time, sc.end_time, c.course_short, c.course_name"
    . " FROM scheduling_classes sc"
    . " JOIN courses c ON sc.course_id = c.course_id"
    . " WHERE sc.term_id = ? AND sc.start_date = ?"
    . " ORDER BY sc.time_slot"
);
$dayStmt->execute([$termId, $cls['start_date']]);
foreach ($dayStmt->fetchAll() as $dc) {
    $dayClasses[(int)$dc['time_slot']] = $dc;
}

// Load assignments
$assignments = getClassAssignments($db, $classId);

// Load people for facilitator picker
$people = $db->query(
    "SELECT idir, name FROM people WHERE status = 'Active' ORDER BY name"
)->fetchAll();

// Load courses for selector (webinar/classroom/blended only)
$courses = $db->query(
    "SELECT c.course_id, c.course_name, c.course_short"
    . " FROM courses c"
    . " LEFT JOIN delivery_methods dm ON c.delivery_method_id = dm.id"
    . " WHERE c.status = 'Active'"
    . " AND dm.name IN ('Webinar', 'Classroom', 'Blended')"
    . " AND c.learninghub_partner_id = (SELECT id FROM partners WHERE name = 'PSA Corporate Learning Branch')"
    . " ORDER BY c.course_name"
)->fetchAll();

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$isReadOnly) {
    requireCSRFToken();
    $action = $_POST['action'] ?? 'update';

    if ($action === 'delete') {
        deleteSchedulingClass($db, $classId);
        $weekStart = date('Y-m-d', strtotime('monday this week', strtotime($cls['start_date'])));
        redirectWithFlash(
            $base . '/scheduling/term.php?id=' . $termId . '&week=' . $weekStart,
            'Class removed from schedule.',
            'success'
        );
    }

    if ($action === 'add_facilitator') {
        $idir = trim($_POST['facilitator_idir'] ?? '');
        $role = $_POST['facilitator_role'] ?? 'facilitator';
        $techType = $_POST['tech_type'] ?? null;
        $techHours = ($_POST['tech_hours'] ?? '') !== '' ? (float)$_POST['tech_hours'] : null;
        if ($idir) {
            assignFacilitator($db, $classId, $idir, $role, getAuthenticatedUser(), $techType ?: null, $techHours);
        }
        header("Location: $base/scheduling/edit-class.php?id=$classId");
        exit;
    }

    if ($action === 'remove_facilitator') {
        $idir = trim($_POST['facilitator_idir'] ?? '');
        $role = $_POST['facilitator_role'] ?? 'facilitator';
        removeFacilitator($db, $classId, $idir, $role);
        header("Location: $base/scheduling/edit-class.php?id=$classId");
        exit;
    }

    if ($action === 'update') {
        $data = [
            'course_id' => $_POST['course_id'] ?? $cls['course_id'],
            'start_date' => $_POST['start_date'] ?? $cls['start_date'],
            'start_time' => $_POST['start_time'] ?? '09:00',
            'end_time' => $_POST['end_time'] ?? '12:00',
            'time_slot' => (int)($_POST['time_slot'] ?? 1),
            'delivery_method' => $_POST['delivery_method'] ?? '',
            'dedicated' => $_POST['dedicated'] ?? 'ELM',
            'venue_city' => $_POST['venue_city'] ?? '',
            'webinar_link' => trim($_POST['webinar_link'] ?? ''),
            'platform' => $_POST['platform'] ?? '',
            'min_enroll' => $_POST['min_enroll'] ?? null,
            'max_enroll' => $_POST['max_enroll'] ?? null,
            'notes' => $_POST['notes'] ?? '',
        ];

        $result = updateSchedulingClass($db, $classId, $data);
        if ($result['type'] === 'success') {
            redirectWithFlash(
                $base . '/scheduling/edit-class.php?id=' . $classId,
                $result['message'],
                'success'
            );
        }
        $errors[] = $result['message'];
    }
}

$flash = getFlash();
$message = $flash['message'] ?? '';
$messageType = $flash['type'] ?? 'info';

$page_title = 'Edit Class — ' . $cls['course_name'];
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
                <li class="nav-item">
                    <a class="nav-link text-body-secondary" href="<?= $base ?>/scheduling/term.php?id=<?= htmlspecialchars((string)(int)$termId) ?>">
                        <?= htmlspecialchars($cls['term_name']) ?>
                    </a>
                </li>
            </ul>
        </div>

        <div class="col-md-9 p-4">
            <div class="bg-body-secondary-subtle p-4 mb-4 rounded">
                <h1 class="mb-2"><?= htmlspecialchars($cls['course_name']) ?></h1>
                <p class="text-body-secondary mb-0">
                    <?= htmlspecialchars(date('l, M j, Y', strtotime($cls['start_date']))) ?> &middot;
                    <?= htmlspecialchars($cls['start_time']) ?>&ndash;<?= htmlspecialchars($cls['end_time']) ?>
                    <?php if ($cls['course_delivery_method']) : ?>
                        &middot; <?= htmlspecialchars($cls['course_delivery_method']) ?>
                    <?php endif; ?>
                </p>
                <?php if (!empty($cls['series_id'])) :
                    $seriesCount = $db->prepare("SELECT COUNT(*) FROM scheduling_classes WHERE series_id = ?");
                    $seriesCount->execute([$cls['series_id']]);
                    $seriesTotal = (int)$seriesCount->fetchColumn();
                    ?>
                <div class="mt-2">
                    <a href="<?= $base ?>/scheduling/edit-series.php?series=<?= urlencode($cls['series_id']) ?>"
                       class="badge bg-info-subtle text-info-emphasis text-decoration-none">
                        Part of a series (<?= $seriesTotal ?> classes) &mdash; Edit Series
                    </a>
                </div>
                <?php endif; ?>
            </div>

            <!-- Day slot context -->
            <div class="card bg-body-tertiary-subtle mb-3">
                <div class="card-body py-3">
                    <div class="d-flex gap-2">
                        <?php for ($s = 1; $s <= $maxSlots; $s++) :
                            $occupied = $dayClasses[$s] ?? null;
                            $isCurrent = ($s === (int)$cls['time_slot']);
                            ?>
                        <div class="border rounded p-2 text-center flex-fill <?php
                        if ($isCurrent) {
                            echo 'bg-primary-subtle border-primary text-primary-emphasis fw-semibold';
                        } elseif ($occupied) {
                            echo 'bg-body-secondary-subtle text-body-secondary';
                        } else {
                            echo 'bg-body text-body-secondary';
                        }
                        ?>" style="min-width: 0; font-size: 0.8rem;">
                            <div class="fw-semibold">Slot <?= $s ?></div>
                            <?php if ($occupied) : ?>
                                <div class="text-truncate">
                                    <?= htmlspecialchars($occupied['course_short'] ?: mb_strimwidth($occupied['course_name'], 0, 15, '...')) ?>
                                </div>
                                <div style="font-size: 0.7rem;">
                                    <?= htmlspecialchars($occupied['start_time']) ?>&ndash;<?= htmlspecialchars($occupied['end_time']) ?>
                                </div>
                            <?php else : ?>
                                <div class="fst-italic">empty</div>
                            <?php endif; ?>
                        </div>
                        <?php endfor; ?>
                    </div>
                </div>
            </div>

            <?php if ($message) : ?>
                <div class="alert alert-<?= htmlspecialchars($messageType) ?>"><?= htmlspecialchars($message) ?></div>
            <?php endif; ?>
            <?php if ($errors) : ?>
                <div class="alert alert-danger"><?= htmlspecialchars(implode(' ', $errors)) ?></div>
            <?php endif; ?>

            <!-- Facilitator Assignments -->
            <div class="card bg-body-tertiary-subtle mb-4">
                <div class="card-header bg-transparent">
                    <h2 class="h5 mb-0">Facilitator Assignments</h2>
                </div>
                <div class="card-body">
                    <?php if ($assignments) : ?>
                    <table class="table table-sm mb-3">
                        <thead><tr><th scope="col">Person</th><th scope="col">Role</th><th scope="col">Status</th><th scope="col"><span class="visually-hidden">Actions</span></th></tr></thead>
                        <tbody>
                        <?php foreach ($assignments as $a) :
                            $aBadge = match ($a['status']) {
                                'confirmed' => 'success',
                                'declined' => 'danger',
                                default => 'warning',
                            };
    ?>
                        <tr>
                            <td><?= htmlspecialchars($a['person_name']) ?></td>
                            <td>
                                <?= htmlspecialchars(ucfirst($a['role'])) ?>
                                <?php if ($a['role'] === 'tech' && !empty($a['tech_type'])) : ?>
                                    <small class="text-body-secondary">(<?= htmlspecialchars($a['tech_type']) ?>)</small>
                                <?php endif; ?>
                                <?php if ($a['role'] === 'tech' && $a['tech_hours']) : ?>
                                    <small class="text-body-secondary"><?= number_format((float)$a['tech_hours'], 1) ?>h</small>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="badge bg-<?= $aBadge ?>-subtle text-<?= $aBadge ?>-emphasis">
                                    <?= htmlspecialchars(ucfirst($a['status'])) ?>
                                </span>
                                <?php if ($a['response_note']) : ?>
                                    <small class="text-body-secondary ms-1"><?= htmlspecialchars($a['response_note']) ?></small>
                                <?php endif; ?>
                            </td>
                            <td class="text-end">
                                <?php if (!$isReadOnly) : ?>
                                <form method="post" class="d-inline">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="remove_facilitator">
                                    <input type="hidden" name="id" value="<?= $classId ?>">
                                    <input type="hidden" name="facilitator_idir" value="<?= htmlspecialchars($a['idir']) ?>">
                                    <input type="hidden" name="facilitator_role" value="<?= htmlspecialchars($a['role']) ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-danger" title="Remove">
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
                        <p class="text-body-secondary small mb-3">No facilitators assigned yet.</p>
                    <?php endif; ?>

                    <?php if (!$isReadOnly) : ?>
                    <form method="post" class="d-flex gap-2 align-items-end">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="add_facilitator">
                        <input type="hidden" name="id" value="<?= $classId ?>">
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
                        <button type="submit" class="btn btn-sm btn-secondary">Add</button>
                    </form>
                    <?php endif; ?>
                </div>
            </div>

            <?php if (!$isReadOnly) : ?>
            <!-- Edit Class Details -->
            <div class="card bg-body-tertiary-subtle mb-4">
                <div class="card-header bg-transparent">
                    <h2 class="h5 mb-0">Class Details</h2>
                </div>
                <div class="card-body">
                    <form method="post">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="update">
                        <input type="hidden" name="id" value="<?= $classId ?>">

                        <div class="row mb-3">
                            <div class="col-md-8">
                                <label for="course_id" class="form-label">Course</label>
                                <select class="form-select" id="course_id" name="course_id" required>
                                    <?php foreach ($courses as $c) : ?>
                                    <option value="<?= htmlspecialchars($c['course_id']) ?>"
                                            <?= $cls['course_id'] === $c['course_id'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($c['course_name']) ?>
                                        <?php if ($c['course_short']) : ?>
                                            (<?= htmlspecialchars($c['course_short']) ?>)
                                        <?php endif; ?>
                                    </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label for="start_date" class="form-label">Date</label>
                                <input type="date" class="form-control" id="start_date" name="start_date"
                                       value="<?= htmlspecialchars($cls['start_date']) ?>" required>
                            </div>
                        </div>

                        <div class="row mb-3">
                            <div class="col-md-3">
                                <label for="start_time" class="form-label">Start</label>
                                <input type="time" class="form-control" id="start_time" name="start_time"
                                       value="<?= htmlspecialchars($cls['start_time']) ?>" step="900">
                            </div>
                            <div class="col-md-3">
                                <label for="end_time" class="form-label">End</label>
                                <input type="time" class="form-control" id="end_time" name="end_time"
                                       value="<?= htmlspecialchars($cls['end_time']) ?>" step="900">
                            </div>
                            <div class="col-md-2">
                                <label for="time_slot" class="form-label">Slot</label>
                                <input type="number" class="form-control" id="time_slot" name="time_slot"
                                       value="<?= htmlspecialchars((string)(int)$cls['time_slot']) ?>" min="1" max="9">
                            </div>
                            <div class="col-md-4 d-flex align-items-end pb-2">
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" id="dedicated" name="dedicated"
                                           value="Dedicated" <?= ($cls['dedicated'] ?? '') === 'Dedicated' ? 'checked' : '' ?>>
                                    <label class="form-check-label" for="dedicated">Dedicated</label>
                                </div>
                            </div>
                        </div>

                        <input type="hidden" name="delivery_method"
                               value="<?= htmlspecialchars($cls['delivery_method'] ?? $cls['course_delivery_method'] ?? '') ?>">
                        <input type="hidden" name="platform"
                               value="<?= htmlspecialchars($cls['platform'] ?? $cls['course_platform'] ?? '') ?>">

                        <div class="row mb-3">
                            <div class="col-md-4">
                                <label for="venue_city" class="form-label">Venue City</label>
                                <select class="form-select" id="venue_city" name="venue_city">
                                    <option value="">N/A (Online)</option>
                                    <?php foreach (['Victoria', 'Vancouver', 'Kamloops', 'Kelowna', 'Prince George', 'Nanaimo', 'Surrey'] as $city) : ?>
                                    <option value="<?= $city ?>" <?= ($cls['venue_city'] ?? '') === $city ? 'selected' : '' ?>><?= $city ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="mb-3">
                            <label for="notes" class="form-label">Notes</label>
                            <textarea class="form-control" id="notes" name="notes" rows="2"><?= htmlspecialchars($cls['notes'] ?? '') ?></textarea>
                        </div>

                        <div class="d-flex gap-2">
                            <button type="submit" class="btn btn-primary">Save Changes</button>
                            <a href="<?= $base ?>/scheduling/term.php?id=<?= htmlspecialchars((string)(int)$termId) ?>"
                               class="btn btn-outline-secondary">Back to Schedule</a>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Delete -->
            <div class="card border-danger-subtle">
                <div class="card-body">
                    <h2 class="card-title h5 text-danger-emphasis">Remove Class</h2>
                    <p class="text-body-secondary small mb-3">
                        Remove this tentative class from the schedule. This also removes all facilitator assignments.
                    </p>
                    <form method="post">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="id" value="<?= $classId ?>">
                        <button type="submit" class="btn btn-sm btn-outline-danger"
                                onclick="return confirm('Remove this class from the schedule?')">Remove Class</button>
                    </form>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
