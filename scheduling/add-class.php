<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/scheduling_service.php';

requireAuth(1);

$base = APP_BASE_PATH;
$termId = (int)($_GET['term_id'] ?? $_POST['term_id'] ?? 0);
$term = $termId ? getSchedulingTerm($db, $termId) : null;

if (!$term || $term['status'] === 'submitted') {
    header("Location: $base/scheduling/");
    exit;
}

$prefillDate = $_GET['date'] ?? $_POST['start_date'] ?? '';
$prefillSlot = (int)($_GET['slot'] ?? $_POST['time_slot'] ?? 1);

// Load active courses for the selector
$courses = $db->query(
    "SELECT c.CourseID, c.CourseName, c.CourseShort, c.Method, c.Platform,"
    . " c.StartTime, c.EndTime, c.MinEnroll, c.MaxEnroll, c.ClassDays,"
    . " c.delivery_method_id, c.WeShip,"
    . " dm.name AS delivery_method_name, p.name AS platform_name"
    . " FROM courses c"
    . " LEFT JOIN delivery_methods dm ON c.delivery_method_id = dm.id"
    . " LEFT JOIN platforms p ON c.Platform = p.id"
    . " WHERE c.Status = 'Active'"
    . " AND dm.name IN ('Webinar', 'Classroom', 'Blended')"
    . " ORDER BY c.CourseName"
)->fetchAll();

// Build lookup map for selected course defaults
$courseMap = [];
foreach ($courses as $c) {
    $courseMap[$c['CourseID']] = $c;
}

// Determine selected course (from POST or GET)
$selectedCourseId = $_POST['CourseID'] ?? $_GET['course'] ?? '';
$selectedCourse = $courseMap[$selectedCourseId] ?? null;

// Load people for facilitator picker
$people = $db->query(
    "SELECT IDIR, Name FROM people WHERE Status = 'Active' ORDER BY Name"
)->fetchAll();

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();

    $action = $_POST['action'] ?? 'save';

    // "Load course defaults" — re-render the form with course pre-filled
    if ($action === 'load_course') {
        // Fall through to render — $selectedCourse is already set above
    } elseif ($action === 'save') {
        $data = [
            'CourseID' => $selectedCourseId,
            'start_date' => $_POST['start_date'] ?? '',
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

        $result = addSchedulingClass($db, $termId, $data, getAuthenticatedUser());
        if ($result['type'] === 'success' && $result['id']) {
            // Assign facilitators
            $facilitators = trim($_POST['facilitators'] ?? '');
            if ($facilitators) {
                foreach (preg_split('/[\s,]+/', $facilitators) as $idir) {
                    $idir = trim($idir);
                    if ($idir) {
                        assignFacilitator(
                            $db,
                            $result['id'],
                            $idir,
                            'facilitator',
                            getAuthenticatedUser()
                        );
                    }
                }
            }

            $weekStart = date(
                'Y-m-d',
                strtotime('monday this week', strtotime($data['start_date']))
            );
            redirectWithFlash(
                $base . '/scheduling/term.php?id=' . $termId . '&week=' . $weekStart,
                $result['message'],
                'success'
            );
        }
        $errors[] = $result['message'];
    }
}

// Pre-fill form values from selected course (or POST fallback)
$formValues = [
    'start_date' => $_POST['start_date'] ?? $prefillDate,
    'start_time' => $_POST['start_time'] ?? ($selectedCourse['StartTime'] ?? '09:00'),
    'end_time' => $_POST['end_time'] ?? ($selectedCourse['EndTime'] ?? '12:00'),
    'time_slot' => (int)($_POST['time_slot'] ?? $prefillSlot),
    'delivery_method' => $_POST['delivery_method']
        ?? ($selectedCourse['delivery_method_name'] ?? $selectedCourse['Method'] ?? ''),
    'platform' => $_POST['platform'] ?? ($selectedCourse['platform_name'] ?? ''),
    'dedicated' => $_POST['dedicated'] ?? 'ELM',
    'venue_city' => $_POST['venue_city'] ?? '',
    'webinar_link' => $_POST['webinar_link'] ?? '',
    'min_enroll' => $_POST['min_enroll'] ?? ($selectedCourse['MinEnroll'] ?? ''),
    'max_enroll' => $_POST['max_enroll'] ?? ($selectedCourse['MaxEnroll'] ?? ''),
    'notes' => $_POST['notes'] ?? '',
    'facilitators' => $_POST['facilitators'] ?? '',
];

// Load delivery methods from taxonomy
$deliveryMethods = $db->query(
    "SELECT id, name FROM delivery_methods ORDER BY display_order"
)->fetchAll();

$page_title = 'Add Class — ' . $term['name'];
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
                        <?= htmlspecialchars($term['name']) ?>
                    </a>
                </li>
            </ul>
        </div>

        <div class="col-md-9 p-4">
            <div class="bg-body-secondary-subtle p-4 mb-4 rounded">
                <h1 class="mb-2">Add Tentative Class</h1>
                <p class="text-body-secondary mb-0">
                    Add a class to <?= htmlspecialchars($term['name']) ?>.
                    Select a course to auto-fill its defaults.
                </p>
            </div>

            <?php if ($errors) : ?>
                <div class="alert alert-danger"><?= htmlspecialchars(implode(' ', $errors)) ?></div>
            <?php endif; ?>

            <div class="card bg-body-tertiary-subtle">
                <div class="card-body">
                    <form method="post">
                        <?= csrfField() ?>
                        <input type="hidden" name="term_id" value="<?= $termId ?>">

                        <!-- Course selector -->
                        <div class="row mb-3">
                            <div class="col-md-8">
                                <label for="CourseID" class="form-label">Course</label>
                                <select class="form-select" id="CourseID" name="CourseID" required>
                                    <option value="">Select a course...</option>
                                    <?php foreach ($courses as $c) : ?>
                                    <option value="<?= htmlspecialchars($c['CourseID']) ?>"
                                            <?= $selectedCourseId === $c['CourseID'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($c['CourseName']) ?>
                                        <?php if ($c['CourseShort']) : ?>
                                            (<?= htmlspecialchars($c['CourseShort']) ?>)
                                        <?php endif; ?>
                                    </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-4 d-flex align-items-end">
                                <button type="submit" name="action" value="load_course"
                                        class="btn btn-outline-secondary w-100">
                                    Load Defaults
                                </button>
                            </div>
                        </div>

                        <?php if ($selectedCourse) : ?>
                        <div class="alert alert-info-subtle small mb-3 py-2">
                            <strong><?= htmlspecialchars($selectedCourse['CourseName']) ?></strong>
                            <?php if ($formValues['delivery_method']) : ?>
                                &middot; <?= htmlspecialchars($formValues['delivery_method']) ?>
                            <?php endif; ?>
                            <?php if ($formValues['platform']) : ?>
                                &middot; <?= htmlspecialchars($formValues['platform']) ?>
                            <?php endif; ?>
                            <?php if ($selectedCourse['ClassDays']) : ?>
                                &middot; <?= htmlspecialchars($selectedCourse['ClassDays']) ?> day(s)
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>

                        <!-- Date and times -->
                        <div class="row mb-3">
                            <div class="col-md-3">
                                <label for="start_date" class="form-label">Date</label>
                                <input type="date" class="form-control" id="start_date" name="start_date"
                                       value="<?= htmlspecialchars($formValues['start_date']) ?>"
                                       min="<?= htmlspecialchars($term['start_date']) ?>"
                                       max="<?= htmlspecialchars($term['end_date']) ?>" required>
                            </div>
                            <div class="col-md-2">
                                <label for="start_time" class="form-label">Start</label>
                                <input type="time" class="form-control" id="start_time" name="start_time"
                                       value="<?= htmlspecialchars($formValues['start_time']) ?>" step="900">
                            </div>
                            <div class="col-md-2">
                                <label for="end_time" class="form-label">End</label>
                                <input type="time" class="form-control" id="end_time" name="end_time"
                                       value="<?= htmlspecialchars($formValues['end_time']) ?>" step="900">
                            </div>
                            <div class="col-md-2">
                                <label for="time_slot" class="form-label">Slot</label>
                                <input type="number" class="form-control" id="time_slot" name="time_slot"
                                       value="<?= $formValues['time_slot'] ?>" min="1" max="9">
                            </div>
                            <div class="col-md-3">
                                <label for="dedicated" class="form-label">Type</label>
                                <select class="form-select" id="dedicated" name="dedicated">
                                    <option value="ELM" <?= $formValues['dedicated'] === 'ELM' ? 'selected' : '' ?>>ELM (Open)</option>
                                    <option value="Dedicated" <?= $formValues['dedicated'] === 'Dedicated' ? 'selected' : '' ?>>Dedicated</option>
                                </select>
                            </div>
                        </div>

                        <!-- Delivery + platform (read-only from course, stored as hidden) -->
                        <div class="row mb-3">
                            <div class="col-md-4">
                                <label class="form-label">Delivery Method</label>
                                <input type="text" class="form-control" readonly
                                       value="<?= htmlspecialchars($formValues['delivery_method'] ?: 'Not set') ?>">
                                <input type="hidden" name="delivery_method"
                                       value="<?= htmlspecialchars($formValues['delivery_method']) ?>">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label">Platform</label>
                                <input type="text" class="form-control" readonly
                                       value="<?= htmlspecialchars($formValues['platform'] ?: 'Not set') ?>">
                                <input type="hidden" name="platform"
                                       value="<?= htmlspecialchars($formValues['platform']) ?>">
                            </div>
                            <div class="col-md-4">
                                <label for="venue_city" class="form-label">Venue City</label>
                                <select class="form-select" id="venue_city" name="venue_city">
                                    <option value="">N/A (Online)</option>
                                    <?php foreach (['Victoria', 'Vancouver', 'Kamloops', 'Kelowna', 'Prince George', 'Nanaimo', 'Surrey'] as $city) : ?>
                                    <option value="<?= $city ?>" <?= $formValues['venue_city'] === $city ? 'selected' : '' ?>><?= $city ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <!-- Enrollment + webinar link -->
                        <div class="row mb-3">
                            <div class="col-md-3">
                                <label for="min_enroll" class="form-label">Min Enrollment</label>
                                <input type="number" class="form-control" id="min_enroll" name="min_enroll"
                                       value="<?= htmlspecialchars($formValues['min_enroll']) ?>" min="0">
                            </div>
                            <div class="col-md-3">
                                <label for="max_enroll" class="form-label">Max Enrollment</label>
                                <input type="number" class="form-control" id="max_enroll" name="max_enroll"
                                       value="<?= htmlspecialchars($formValues['max_enroll']) ?>" min="0">
                            </div>
                            <div class="col-md-6">
                                <label for="webinar_link" class="form-label">Webinar Link</label>
                                <input type="url" class="form-control" id="webinar_link" name="webinar_link"
                                       value="<?= htmlspecialchars($formValues['webinar_link']) ?>"
                                       placeholder="Teams/Zoom link (optional)">
                            </div>
                        </div>

                        <!-- Facilitators -->
                        <div class="mb-3">
                            <label for="add-facilitator" class="form-label">Facilitators</label>
                            <div class="input-group mb-1">
                                <input class="form-control" list="people-list" id="add-facilitator"
                                       placeholder="Type IDIR or name...">
                                <button id="add-fac-btn" type="button" class="btn btn-secondary">Add</button>
                            </div>
                            <datalist id="people-list">
                                <?php foreach ($people as $p) : ?>
                                <option value="<?= htmlspecialchars($p['IDIR']) ?>">
                                    <?= htmlspecialchars($p['Name']) ?>
                                </option>
                                <?php endforeach; ?>
                            </datalist>
                            <input type="hidden" id="facilitators-hidden" name="facilitators"
                                   value="<?= htmlspecialchars($formValues['facilitators']) ?>">
                            <div id="facilitator-badges" class="d-flex flex-wrap gap-1 mt-1"></div>
                        </div>

                        <div class="mb-3">
                            <label for="notes" class="form-label">Notes</label>
                            <textarea class="form-control" id="notes" name="notes" rows="2"><?= htmlspecialchars($formValues['notes']) ?></textarea>
                        </div>

                        <div class="d-flex gap-2">
                            <button type="submit" name="action" value="save" class="btn btn-primary">
                                Add Class
                            </button>
                            <a href="<?= $base ?>/scheduling/term.php?id=<?= $termId ?>"
                               class="btn btn-outline-secondary">Cancel</a>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
// Facilitator badge picker (reuses pattern from class-bulk-insert.php)
(function() {
    const input = document.getElementById('add-facilitator');
    const btn = document.getElementById('add-fac-btn');
    const hidden = document.getElementById('facilitators-hidden');
    const badges = document.getElementById('facilitator-badges');
    const selected = hidden.value ? hidden.value.trim().split(/\s+/) : [];

    function render() {
        badges.innerHTML = '';
        selected.forEach(function(val) {
            const badge = document.createElement('span');
            badge.className = 'badge bg-secondary-subtle text-secondary-emphasis';
            badge.textContent = val + ' ';
            const x = document.createElement('a');
            x.href = '#';
            x.textContent = '\u00d7';
            x.className = 'text-decoration-none ms-1';
            x.onclick = function(e) {
                e.preventDefault();
                selected.splice(selected.indexOf(val), 1);
                hidden.value = selected.join(' ');
                render();
            };
            badge.appendChild(x);
            badges.appendChild(badge);
        });
    }

    function addFac(val) {
        val = val.trim();
        if (!val || selected.includes(val)) return;
        selected.push(val);
        hidden.value = selected.join(' ');
        render();
        input.value = '';
        input.focus();
    }

    btn.addEventListener('click', function() { addFac(input.value); });
    input.addEventListener('keydown', function(e) {
        if (e.key === 'Enter') { e.preventDefault(); addFac(input.value); }
    });

    render();
})();
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
