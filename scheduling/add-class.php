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

$prefillDate = $_GET['date'] ?? '';
$prefillSlot = (int)($_GET['slot'] ?? 1);

// Load courses for datalist
$courses = $db->query(
    "SELECT CourseID, CourseName, CourseShort, Method, MinEnroll, MaxEnroll,"
    . " StartTime, EndTime FROM courses WHERE Status = 'Active' ORDER BY CourseName"
)->fetchAll();

// Load people for facilitator picker
$people = $db->query(
    "SELECT IDIR, Name FROM people WHERE Status = 'Active' ORDER BY Name"
)->fetchAll();

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();

    $data = [
        'CourseID' => $_POST['CourseID'] ?? '',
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
                    assignFacilitator($db, $result['id'], $idir, 'facilitator', getAuthenticatedUser());
                }
            }
        }

        $weekStart = date('Y-m-d', strtotime('monday this week', strtotime($data['start_date'])));
        redirectWithFlash(
            $base . '/scheduling/term.php?id=' . $termId . '&week=' . $weekStart,
            $result['message'],
            'success'
        );
    }
    $errors[] = $result['message'];
}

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

                        <div class="row mb-3">
                            <div class="col-md-8">
                                <label for="CourseID" class="form-label">Course</label>
                                <input type="text" class="form-control" id="CourseID" name="CourseID"
                                       list="course-list" value="<?= htmlspecialchars($_POST['CourseID'] ?? '') ?>"
                                       placeholder="Start typing course name or ID..." required>
                                <datalist id="course-list">
                                    <?php foreach ($courses as $c) : ?>
                                    <option value="<?= htmlspecialchars($c['CourseID']) ?>">
                                        <?= htmlspecialchars($c['CourseName']) ?>
                                    </option>
                                    <?php endforeach; ?>
                                </datalist>
                            </div>
                            <div class="col-md-4">
                                <label for="start_date" class="form-label">Date</label>
                                <input type="date" class="form-control" id="start_date" name="start_date"
                                       value="<?= htmlspecialchars($_POST['start_date'] ?? $prefillDate) ?>"
                                       min="<?= htmlspecialchars($term['start_date']) ?>"
                                       max="<?= htmlspecialchars($term['end_date']) ?>" required>
                            </div>
                        </div>

                        <div class="row mb-3">
                            <div class="col-md-3">
                                <label for="start_time" class="form-label">Start Time</label>
                                <input type="time" class="form-control" id="start_time" name="start_time"
                                       value="<?= htmlspecialchars($_POST['start_time'] ?? '09:00') ?>" step="900">
                            </div>
                            <div class="col-md-3">
                                <label for="end_time" class="form-label">End Time</label>
                                <input type="time" class="form-control" id="end_time" name="end_time"
                                       value="<?= htmlspecialchars($_POST['end_time'] ?? '12:00') ?>" step="900">
                            </div>
                            <div class="col-md-2">
                                <label for="time_slot" class="form-label">Slot</label>
                                <input type="number" class="form-control" id="time_slot" name="time_slot"
                                       value="<?= (int)($_POST['time_slot'] ?? $prefillSlot) ?>" min="1" max="9">
                            </div>
                            <div class="col-md-4">
                                <label for="platform" class="form-label">Platform</label>
                                <select class="form-select" id="platform" name="platform">
                                    <option value="">Select...</option>
                                    <option value="Teams" <?= ($_POST['platform'] ?? '') === 'Teams' ? 'selected' : '' ?>>Teams</option>
                                    <option value="Zoom" <?= ($_POST['platform'] ?? '') === 'Zoom' ? 'selected' : '' ?>>Zoom</option>
                                    <option value="Classroom" <?= ($_POST['platform'] ?? '') === 'Classroom' ? 'selected' : '' ?>>Classroom</option>
                                    <option value="Moodle" <?= ($_POST['platform'] ?? '') === 'Moodle' ? 'selected' : '' ?>>Moodle</option>
                                </select>
                            </div>
                        </div>

                        <div class="row mb-3">
                            <div class="col-md-4">
                                <label for="delivery_method" class="form-label">Delivery Method</label>
                                <select class="form-select" id="delivery_method" name="delivery_method">
                                    <option value="">Inherit from course</option>
                                    <option value="Webinar">Webinar</option>
                                    <option value="Classroom">Classroom</option>
                                    <option value="Blended">Blended</option>
                                    <option value="eLearning">eLearning</option>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label for="venue_city" class="form-label">Venue City</label>
                                <select class="form-select" id="venue_city" name="venue_city">
                                    <option value="">N/A</option>
                                    <option value="Victoria">Victoria</option>
                                    <option value="Vancouver">Vancouver</option>
                                    <option value="Kamloops">Kamloops</option>
                                    <option value="Kelowna">Kelowna</option>
                                    <option value="Prince George">Prince George</option>
                                    <option value="Nanaimo">Nanaimo</option>
                                    <option value="Surrey">Surrey</option>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label for="dedicated" class="form-label">Type</label>
                                <select class="form-select" id="dedicated" name="dedicated">
                                    <option value="ELM">ELM (Open)</option>
                                    <option value="Dedicated">Dedicated</option>
                                </select>
                            </div>
                        </div>

                        <div class="row mb-3">
                            <div class="col-md-3">
                                <label for="min_enroll" class="form-label">Min Enrollment</label>
                                <input type="number" class="form-control" id="min_enroll" name="min_enroll"
                                       value="<?= htmlspecialchars($_POST['min_enroll'] ?? '') ?>" min="0">
                            </div>
                            <div class="col-md-3">
                                <label for="max_enroll" class="form-label">Max Enrollment</label>
                                <input type="number" class="form-control" id="max_enroll" name="max_enroll"
                                       value="<?= htmlspecialchars($_POST['max_enroll'] ?? '') ?>" min="0">
                            </div>
                            <div class="col-md-6">
                                <label for="webinar_link" class="form-label">Webinar Link</label>
                                <input type="url" class="form-control" id="webinar_link" name="webinar_link"
                                       value="<?= htmlspecialchars($_POST['webinar_link'] ?? '') ?>">
                            </div>
                        </div>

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
                            <input type="hidden" id="facilitators-hidden" name="facilitators" value="">
                            <div id="facilitator-badges" class="d-flex flex-wrap gap-1 mt-1"></div>
                        </div>

                        <div class="mb-3">
                            <label for="notes" class="form-label">Notes</label>
                            <textarea class="form-control" id="notes" name="notes" rows="2"><?= htmlspecialchars($_POST['notes'] ?? '') ?></textarea>
                        </div>

                        <div class="d-flex gap-2">
                            <button type="submit" class="btn btn-primary">Add Class</button>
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
    const selected = [];

    function addFac(val) {
        val = val.trim();
        if (!val || selected.includes(val)) return;
        selected.push(val);
        hidden.value = selected.join(' ');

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
            badge.remove();
        };
        badge.appendChild(x);
        badges.appendChild(badge);
        input.value = '';
        input.focus();
    }

    btn.addEventListener('click', function() { addFac(input.value); });
    input.addEventListener('keydown', function(e) {
        if (e.key === 'Enter') { e.preventDefault(); addFac(input.value); }
    });
})();
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
