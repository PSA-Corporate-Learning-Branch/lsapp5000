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
    "SELECT sc.*, c.CourseName, c.CourseShort,"
    . " dm.name AS course_delivery_method, p.name AS course_platform,"
    . " t.name AS term_name, t.id AS term_id, t.status AS term_status"
    . " FROM scheduling_classes sc"
    . " JOIN courses c ON sc.CourseID = c.CourseID"
    . " LEFT JOIN delivery_methods dm ON c.delivery_method_id = dm.id"
    . " LEFT JOIN platforms p ON c.Platform = p.id"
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

// Load assignments
$assignments = getClassAssignments($db, $classId);

// Load people for facilitator picker
$people = $db->query(
    "SELECT IDIR, Name FROM people WHERE Status = 'Active' ORDER BY Name"
)->fetchAll();

// Load courses for selector (webinar/classroom/blended only)
$courses = $db->query(
    "SELECT c.CourseID, c.CourseName, c.CourseShort"
    . " FROM courses c"
    . " LEFT JOIN delivery_methods dm ON c.delivery_method_id = dm.id"
    . " WHERE c.Status = 'Active'"
    . " AND dm.name IN ('Webinar', 'Classroom', 'Blended')"
    . " ORDER BY c.CourseName"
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
        if ($idir) {
            assignFacilitator($db, $classId, $idir, $role, getAuthenticatedUser());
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
            'CourseID' => $_POST['CourseID'] ?? $cls['CourseID'],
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

$page_title = 'Edit Class — ' . $cls['CourseName'];
include __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid">
    <div class="row">
        <div class="col-md-3 bg-body-tertiary border-end p-4" style="min-height: 100vh;">
            <h2 class="h5 mb-4">Scheduling</h2>
            <ul class="nav flex-column">
                <li class="nav-item">
                    <a class="nav-link" href="<?= $base ?>/scheduling/">All Terms</a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="<?= $base ?>/scheduling/term.php?id=<?= $termId ?>">
                        <?= htmlspecialchars($cls['term_name']) ?>
                    </a>
                </li>
            </ul>
        </div>

        <div class="col-md-9 p-4">
            <div class="bg-body-secondary-subtle p-4 mb-4 rounded">
                <h1 class="mb-2"><?= htmlspecialchars($cls['CourseName']) ?></h1>
                <p class="text-body-secondary mb-0">
                    <?= htmlspecialchars($cls['start_date']) ?> &middot;
                    <?= htmlspecialchars($cls['start_time']) ?>&ndash;<?= htmlspecialchars($cls['end_time']) ?>
                    <?php if ($cls['platform']) : ?>
                        &middot; <?= htmlspecialchars($cls['platform']) ?>
                    <?php endif; ?>
                </p>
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
                    <h5 class="mb-0">Facilitator Assignments</h5>
                </div>
                <div class="card-body">
                    <?php if ($assignments) : ?>
                    <table class="table table-sm mb-3">
                        <thead><tr><th>Person</th><th>Role</th><th>Status</th><th></th></tr></thead>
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
                            <td><?= htmlspecialchars($a['role']) ?></td>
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
                                    <input type="hidden" name="facilitator_idir" value="<?= htmlspecialchars($a['IDIR']) ?>">
                                    <input type="hidden" name="facilitator_role" value="<?= htmlspecialchars($a['role']) ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-danger" title="Remove">
                                        <i class="bi bi-x"></i>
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
                                   name="facilitator_idir" placeholder="Type IDIR or name...">
                            <datalist id="people-list">
                                <?php foreach ($people as $p) : ?>
                                <option value="<?= htmlspecialchars($p['IDIR']) ?>">
                                    <?= htmlspecialchars($p['Name']) ?>
                                </option>
                                <?php endforeach; ?>
                            </datalist>
                        </div>
                        <select name="facilitator_role" class="form-select form-select-sm" style="width: auto;">
                            <option value="facilitator">Facilitator</option>
                            <option value="tech">Tech</option>
                            <option value="onboard">Onboard</option>
                        </select>
                        <button type="submit" class="btn btn-sm btn-secondary">Add</button>
                    </form>
                    <?php endif; ?>
                </div>
            </div>

            <?php if (!$isReadOnly) : ?>
            <!-- Edit Class Details -->
            <div class="card bg-body-tertiary-subtle mb-4">
                <div class="card-header bg-transparent">
                    <h5 class="mb-0">Class Details</h5>
                </div>
                <div class="card-body">
                    <form method="post">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="update">
                        <input type="hidden" name="id" value="<?= $classId ?>">

                        <div class="row mb-3">
                            <div class="col-md-8">
                                <label for="CourseID" class="form-label">Course</label>
                                <select class="form-select" id="CourseID" name="CourseID" required>
                                    <?php foreach ($courses as $c) : ?>
                                    <option value="<?= htmlspecialchars($c['CourseID']) ?>"
                                            <?= $cls['CourseID'] === $c['CourseID'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($c['CourseName']) ?>
                                        <?php if ($c['CourseShort']) : ?>
                                            (<?= htmlspecialchars($c['CourseShort']) ?>)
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
                                       value="<?= (int)$cls['time_slot'] ?>" min="1" max="9">
                            </div>
                            <div class="col-md-4">
                                <label for="dedicated" class="form-label">Type</label>
                                <select class="form-select" id="dedicated" name="dedicated">
                                    <option value="ELM" <?= ($cls['dedicated'] ?? '') === 'ELM' ? 'selected' : '' ?>>ELM (Open)</option>
                                    <option value="Dedicated" <?= ($cls['dedicated'] ?? '') === 'Dedicated' ? 'selected' : '' ?>>Dedicated</option>
                                </select>
                            </div>
                        </div>

                        <div class="row mb-3">
                            <div class="col-md-4">
                                <label class="form-label">Delivery Method</label>
                                <input type="text" class="form-control" readonly
                                       value="<?= htmlspecialchars($cls['course_delivery_method'] ?? $cls['delivery_method'] ?? 'Not set') ?>">
                                <input type="hidden" name="delivery_method"
                                       value="<?= htmlspecialchars($cls['delivery_method'] ?? $cls['course_delivery_method'] ?? '') ?>">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label">Platform</label>
                                <input type="text" class="form-control" readonly
                                       value="<?= htmlspecialchars($cls['course_platform'] ?? $cls['platform'] ?? 'Not set') ?>">
                                <input type="hidden" name="platform"
                                       value="<?= htmlspecialchars($cls['platform'] ?? $cls['course_platform'] ?? '') ?>">
                            </div>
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
                            <a href="<?= $base ?>/scheduling/term.php?id=<?= $termId ?>"
                               class="btn btn-outline-secondary">Back to Schedule</a>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Delete -->
            <div class="card border-danger-subtle">
                <div class="card-body">
                    <h5 class="card-title text-danger">Remove Class</h5>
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
