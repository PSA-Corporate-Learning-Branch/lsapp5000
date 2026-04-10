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

$prefillDate = $_GET['start_date'] ?? $_GET['date'] ?? $_POST['start_date'] ?? '';
$prefillSlot = (int)($_GET['time_slot'] ?? $_GET['slot'] ?? $_POST['time_slot'] ?? 1);
$maxSlots = 5;

// Load existing classes for this day so we can show slot context
$dayClasses = [];
if ($prefillDate) {
    $dayStmt = $db->prepare(
        "SELECT sc.id, sc.time_slot, sc.start_time, sc.end_time, c.CourseShort, c.CourseName"
        . " FROM scheduling_classes sc"
        . " JOIN courses c ON sc.CourseID = c.CourseID"
        . " WHERE sc.term_id = ? AND sc.start_date = ?"
        . " ORDER BY sc.time_slot"
    );
    $dayStmt->execute([$termId, $prefillDate]);
    foreach ($dayStmt->fetchAll() as $dc) {
        $dayClasses[(int)$dc['time_slot']] = $dc;
    }
}

// Load active courses for the selector (webinar/classroom/blended only)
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

$courseMap = [];
foreach ($courses as $c) {
    $courseMap[$c['CourseID']] = $c;
}

// Selected course — from htmx fragment request, GET, or POST
$selectedCourseId = $_GET['course'] ?? $_POST['course'] ?? '';
$selectedCourse = $courseMap[$selectedCourseId] ?? null;

// Load people for facilitator picker
$people = $db->query(
    "SELECT IDIR, Name FROM people WHERE Status = 'Active' ORDER BY Name"
)->fetchAll();

$errors = [];

// Handle save POST
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save') {
    requireCSRFToken();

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

    $recurrence = $_POST['recurrence'] ?? 'none';
    $result = addRecurringSchedulingClasses(
        $db,
        $termId,
        $data,
        $recurrence,
        $term['end_date'],
        getAuthenticatedUser()
    );

    if ($result['type'] === 'success' && !empty($result['ids'])) {
        $facilitators = trim($_POST['facilitators'] ?? '');
        if ($facilitators) {
            $facIdirs = preg_split('/[\s,]+/', $facilitators);
            foreach ($result['ids'] as $newClassId) {
                foreach ($facIdirs as $idir) {
                    $idir = trim($idir);
                    if ($idir) {
                        assignFacilitator(
                            $db,
                            $newClassId,
                            $idir,
                            'facilitator',
                            getAuthenticatedUser()
                        );
                    }
                }
            }
        }

        // Assign tech if provided
        $techIdir = trim($_POST['tech_idir'] ?? '');
        if ($techIdir) {
            $techType = $_POST['tech_type'] ?? null;
            $techHours = ($_POST['tech_hours'] ?? '') !== '' ? (float)$_POST['tech_hours'] : null;
            foreach ($result['ids'] as $newClassId) {
                assignFacilitator(
                    $db,
                    $newClassId,
                    $techIdir,
                    'tech',
                    getAuthenticatedUser(),
                    $techType ?: null,
                    $techHours
                );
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

// Build form values — course defaults when a course is selected, POST values on save error
$isSaveError = !empty($errors);
$formValues = [
    'start_date' => $isSaveError ? ($_POST['start_date'] ?? '') : $prefillDate,
    'start_time' => $isSaveError ? ($_POST['start_time'] ?? '09:00') : ($selectedCourse['StartTime'] ?? '09:00'),
    'end_time' => $isSaveError ? ($_POST['end_time'] ?? '12:00') : ($selectedCourse['EndTime'] ?? '12:00'),
    'time_slot' => $isSaveError ? (int)($_POST['time_slot'] ?? $prefillSlot) : $prefillSlot,
    'delivery_method' => $selectedCourse['delivery_method_name'] ?? $selectedCourse['Method'] ?? '',
    'platform' => $selectedCourse['platform_name'] ?? '',
    'dedicated' => $isSaveError ? ($_POST['dedicated'] ?? 'ELM') : 'ELM',
    'venue_city' => $isSaveError ? ($_POST['venue_city'] ?? '') : '',
    'webinar_link' => $isSaveError ? ($_POST['webinar_link'] ?? '') : '',
    'min_enroll' => $isSaveError ? ($_POST['min_enroll'] ?? '') : ($selectedCourse['MinEnroll'] ?? ''),
    'max_enroll' => $isSaveError ? ($_POST['max_enroll'] ?? '') : ($selectedCourse['MaxEnroll'] ?? ''),
    'notes' => $isSaveError ? ($_POST['notes'] ?? '') : '',
    'facilitators' => $isSaveError ? ($_POST['facilitators'] ?? '') : '',
    'recurrence' => $_POST['recurrence'] ?? $_GET['recurrence'] ?? 'none',
    'tech_idir' => $isSaveError ? ($_POST['tech_idir'] ?? '') : '',
    'tech_type' => $isSaveError ? ($_POST['tech_type'] ?? '') : '',
    'tech_hours' => $isSaveError ? ($_POST['tech_hours'] ?? '') : '',
];

// Auto-populate facilitators from the course team when a course is first selected
if ($selectedCourse && !$isSaveError && $formValues['facilitators'] === '') {
    $facStmt = $db->prepare(
        "SELECT DISTINCT IDIR FROM courses_people WHERE CourseID = ? AND Role = 'Facilitator'"
    );
    $facStmt->execute([$selectedCourseId]);
    $courseFacs = array_column($facStmt->fetchAll(), 'IDIR');
    if ($courseFacs) {
        $formValues['facilitators'] = implode(' ', $courseFacs);
    }
}

$isClassroom = in_array($formValues['delivery_method'], ['Classroom', 'Blended'], true);

// Htmx fragment: return just the fields section when course changes
$isHtmxFragment = !empty($_SERVER['HTTP_HX_REQUEST']) && isset($_GET['course']);
if ($isHtmxFragment) {
    // Render only the #class-fields div and exit
    renderClassFields($base, $termId, $term, $formValues, $selectedCourse, $isClassroom, $people);
    exit;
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

            <!-- Date and slot context -->
            <div class="card bg-body-tertiary-subtle mb-3">
                <div class="card-body py-3">
                    <h5 class="mb-2">
                        <?= $prefillDate ? date('l, M j, Y', strtotime($prefillDate)) : 'No date selected' ?>
                    </h5>
                    <div class="d-flex gap-2">
                        <?php for ($s = 1; $s <= $maxSlots; $s++) :
                            $occupied = $dayClasses[$s] ?? null;
                            $isCurrent = ($s === $prefillSlot);
                            ?>
                        <a href="<?= $base ?>/scheduling/add-class.php?term_id=<?= $termId ?>&date=<?= htmlspecialchars($prefillDate) ?>&slot=<?= $s ?>"
                           class="border rounded p-2 text-center text-decoration-none flex-fill <?php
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
                                    <?= htmlspecialchars($occupied['CourseShort'] ?: mb_strimwidth($occupied['CourseName'], 0, 15, '...')) ?>
                                </div>
                                <div style="font-size: 0.7rem;">
                                    <?= htmlspecialchars($occupied['start_time']) ?>&ndash;<?= htmlspecialchars($occupied['end_time']) ?>
                                </div>
                            <?php else : ?>
                                <div class="fst-italic">empty</div>
                            <?php endif; ?>
                        </a>
                        <?php endfor; ?>
                    </div>
                </div>
            </div>

            <div class="card bg-body-tertiary-subtle">
                <div class="card-body">
                    <form method="post">
                        <?= csrfField() ?>
                        <input type="hidden" name="term_id" value="<?= $termId ?>">
                        <input type="hidden" name="start_date" value="<?= htmlspecialchars($prefillDate) ?>">
                        <input type="hidden" name="time_slot" value="<?= $prefillSlot ?>">

                        <!-- Course selector: htmx swaps #class-fields on change -->
                        <div class="mb-3">
                            <label for="CourseID" class="form-label">Course</label>
                            <select class="form-select" id="CourseID" name="course" required
                                    hx-get="<?= $base ?>/scheduling/add-class.php?term_id=<?= $termId ?>"
                                    hx-target="#class-fields"
                                    hx-swap="outerHTML"
                                    hx-include="this,[name='facilitators'],[name='recurrence']"
                                    hx-trigger="change">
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
                            <!-- No-JS fallback: submit to reload with course selected -->
                            <noscript>
                                <button type="submit" name="action" value="load_course"
                                        class="btn btn-sm btn-outline-secondary mt-1">Load Defaults</button>
                            </noscript>
                        </div>

                        <?php renderClassFields($base, $termId, $term, $formValues, $selectedCourse, $isClassroom, $people); ?>

                        <!-- These hidden fields live outside #class-fields so htmx swaps don't reset them -->
                        <input type="hidden" id="facilitators-submit" name="facilitators"
                               value="<?= htmlspecialchars($formValues['facilitators']) ?>">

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
// Facilitator badge picker — runs on load and re-initializes after htmx swap
function initFacilitatorPicker() {
    var input = document.getElementById('add-facilitator');
    if (!input) return;
    var btn = document.getElementById('add-fac-btn');
    var hidden = document.getElementById('facilitators-hidden');
    var submit = document.getElementById('facilitators-submit');
    var badges = document.getElementById('facilitator-badges');
    // Read from the swap-safe hidden field first, fall back to the in-fragment one
    var source = (submit && submit.value) ? submit.value : (hidden ? hidden.value : '');
    var selected = source.trim() ? source.trim().split(/\s+/) : [];

    function sync() {
        var val = selected.join(' ');
        if (hidden) hidden.value = val;
        if (submit) submit.value = val;
    }

    function render() {
        badges.innerHTML = '';
        selected.forEach(function(v) {
            var badge = document.createElement('span');
            badge.className = 'badge bg-secondary-subtle text-secondary-emphasis';
            badge.textContent = v + ' ';
            var x = document.createElement('a');
            x.href = '#';
            x.textContent = '\u00d7';
            x.className = 'text-decoration-none ms-1';
            x.onclick = function(e) {
                e.preventDefault();
                selected.splice(selected.indexOf(v), 1);
                sync();
                render();
            };
            badge.appendChild(x);
            badges.appendChild(badge);
        });
        sync();
    }

    function addFac(val) {
        val = val.trim();
        if (!val || selected.includes(val)) return;
        selected.push(val);
        sync();
        render();
        input.value = '';
        input.focus();
    }

    btn.onclick = function() { addFac(input.value); };
    input.onkeydown = function(e) {
        if (e.key === 'Enter') { e.preventDefault(); addFac(input.value); }
    };

    render();
}
initFacilitatorPicker();
document.body.addEventListener('htmx:afterSwap', function(e) {
    if (e.detail.target.id === 'class-fields') { initFacilitatorPicker(); }
});
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>

<?php
/**
 * Render the #class-fields div. Used both for full page and htmx fragment.
 */
function renderClassFields(
    string $base,
    int $termId,
    array $term,
    array $f,
    ?array $selectedCourse,
    bool $isClassroom,
    array $people
): void {
    ?>
<div id="class-fields">
    <?php if ($selectedCourse) : ?>
    <div class="alert alert-info-subtle small mb-3 py-2">
        <strong><?= htmlspecialchars($selectedCourse['CourseName']) ?></strong>
        <?php if ($f['delivery_method']) : ?>
            &middot; <?= htmlspecialchars($f['delivery_method']) ?>
        <?php endif; ?>
        <?php if ($f['platform']) : ?>
            &middot; <?= htmlspecialchars($f['platform']) ?>
        <?php endif; ?>
        <?php if ($selectedCourse['ClassDays']) : ?>
            &middot; <?= htmlspecialchars($selectedCourse['ClassDays']) ?> day(s)
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <input type="hidden" name="CourseID" value="<?= htmlspecialchars($selectedCourse['CourseID'] ?? '') ?>">
    <input type="hidden" name="delivery_method" value="<?= htmlspecialchars($f['delivery_method']) ?>">
    <input type="hidden" name="platform" value="<?= htmlspecialchars($f['platform']) ?>">

    <div class="row mb-3">
        <div class="col-md-3">
            <label for="start_time" class="form-label">Start</label>
            <input type="time" class="form-control" id="start_time" name="start_time"
                   value="<?= htmlspecialchars($f['start_time']) ?>" step="900">
        </div>
        <div class="col-md-3">
            <label for="end_time" class="form-label">End</label>
            <input type="time" class="form-control" id="end_time" name="end_time"
                   value="<?= htmlspecialchars($f['end_time']) ?>" step="900">
        </div>
        <div class="col-md-3 d-flex align-items-end pb-2">
            <div class="form-check">
                <input class="form-check-input" type="checkbox" id="dedicated" name="dedicated"
                       value="Dedicated" <?= $f['dedicated'] === 'Dedicated' ? 'checked' : '' ?>>
                <label class="form-check-label" for="dedicated">Dedicated</label>
            </div>
        </div>
    </div>

    <?php
    $recurrence = $f['recurrence'] ?? 'none';
    $previewDates = [];
    if ($recurrence !== 'none' && !empty($f['start_date'])) {
        $previewDates = generateRecurrenceDates($f['start_date'], $recurrence, $term['end_date']);
    }
    ?>
    <div class="row mb-3">
        <div class="col-md-3">
            <label for="recurrence" class="form-label">Repeat</label>
            <select class="form-select" id="recurrence" name="recurrence">
                <option value="none" <?= $recurrence === 'none' ? 'selected' : '' ?>>Once (no repeat)</option>
                <option value="weekly" <?= $recurrence === 'weekly' ? 'selected' : '' ?>>Weekly</option>
                <option value="biweekly" <?= $recurrence === 'biweekly' ? 'selected' : '' ?>>Bi-weekly</option>
                <option value="monthly" <?= $recurrence === 'monthly' ? 'selected' : '' ?>>Monthly</option>
                <option value="daily" <?= $recurrence === 'daily' ? 'selected' : '' ?>>Daily (weekdays)</option>
            </select>
        </div>
        <?php if (count($previewDates) > 1) : ?>
        <div class="col-md-9 d-flex align-items-end pb-2">
            <span class="small text-body-secondary">
                <strong><?= count($previewDates) ?></strong> classes:
                <?= date('M j', strtotime($previewDates[0])) ?> through
                <?= date('M j, Y', strtotime(end($previewDates))) ?>
                <span class="text-body-tertiary ms-1">
                    (<?= implode(', ', array_map(fn ($d) => date('M j', strtotime($d)), array_slice($previewDates, 0, 6))) ?>
                    <?= count($previewDates) > 6 ? ', ...' : '' ?>)
                </span>
            </span>
        </div>
        <?php endif; ?>
    </div>

    <div class="row mb-3">
        <div class="col-md-3">
            <label for="min_enroll" class="form-label">Min Enrollment</label>
            <input type="number" class="form-control" id="min_enroll" name="min_enroll"
                   value="<?= htmlspecialchars($f['min_enroll']) ?>" min="0">
        </div>
        <div class="col-md-3">
            <label for="max_enroll" class="form-label">Max Enrollment</label>
            <input type="number" class="form-control" id="max_enroll" name="max_enroll"
                   value="<?= htmlspecialchars($f['max_enroll']) ?>" min="0">
        </div>
        <?php if ($isClassroom) : ?>
        <div class="col-md-3">
            <label for="venue_city" class="form-label">Venue City</label>
            <select class="form-select" id="venue_city" name="venue_city">
                <option value="">Select...</option>
                <?php foreach (['Victoria', 'Vancouver', 'Kamloops', 'Kelowna', 'Prince George', 'Nanaimo', 'Surrey'] as $city) : ?>
                <option value="<?= $city ?>" <?= $f['venue_city'] === $city ? 'selected' : '' ?>><?= $city ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php else : ?>
        <div class="col-md-3">
            <label for="webinar_link" class="form-label">Webinar Link</label>
            <input type="url" class="form-control" id="webinar_link" name="webinar_link"
                   value="<?= htmlspecialchars($f['webinar_link']) ?>"
                   placeholder="Teams/Zoom link">
        </div>
        <?php endif; ?>
    </div>

    <!-- Facilitators -->
    <div class="mb-3">
        <label class="form-label">Facilitators</label>
        <div class="input-group mb-1">
            <input class="form-control" list="people-list" id="add-facilitator"
                   placeholder="Type IDIR or name...">
            <button id="add-fac-btn" type="button" class="btn btn-secondary">Add Facilitator</button>
        </div>
        <datalist id="people-list">
            <?php foreach ($people as $p) : ?>
            <option value="<?= htmlspecialchars($p['IDIR']) ?>">
                <?= htmlspecialchars($p['Name']) ?>
            </option>
            <?php endforeach; ?>
        </datalist>
        <input type="hidden" id="facilitators-hidden"
               value="<?= htmlspecialchars($f['facilitators']) ?>">
        <div id="facilitator-badges" class="d-flex flex-wrap gap-1 mt-1"></div>
    </div>

    <!-- Tech support (separate from facilitators) -->
    <div class="mb-3">
        <label class="form-label">Tech Support</label>
        <div class="d-flex gap-2 flex-wrap">
            <div style="min-width: 200px;" class="flex-grow-1">
                <input class="form-control form-control-sm" list="people-list"
                       name="tech_idir" value="<?= htmlspecialchars($f['tech_idir'] ?? '') ?>"
                       placeholder="Tech person IDIR or name">
            </div>
            <select name="tech_type" class="form-select form-select-sm" style="width: auto;" aria-label="Tech type">
                <option value="">Full or start?</option>
                <option value="full" <?= ($f['tech_type'] ?? '') === 'full' ? 'selected' : '' ?>>Full session</option>
                <option value="start" <?= ($f['tech_type'] ?? '') === 'start' ? 'selected' : '' ?>>Start/end only</option>
            </select>
            <input type="number" name="tech_hours" class="form-control form-control-sm"
                   style="width: 5rem;" placeholder="Hours" step="0.25" min="0"
                   value="<?= htmlspecialchars($f['tech_hours'] ?? '') ?>" aria-label="Tech hours">
        </div>
        <small class="text-body-secondary">Optional. Leave blank if no tech support needed.</small>
    </div>

    <div class="mb-3">
        <label for="notes" class="form-label">Notes</label>
        <textarea class="form-control" id="notes" name="notes" rows="2"><?= htmlspecialchars($f['notes']) ?></textarea>
    </div>
</div>
    <?php
}
