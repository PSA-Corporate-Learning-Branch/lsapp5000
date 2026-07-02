<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/scheduling_service.php';
require_once __DIR__ . '/../includes/scheduling_config_service.php';
require_once __DIR__ . '/../includes/scheduling_gate.php';

requireAuth(1);
requireSchedulingEnabled();

$base = APP_BASE_PATH;
$termId = (int)($_GET['term_id'] ?? $_POST['term_id'] ?? 0);
$term = $termId ? getSchedulingTerm($db, $termId) : null;

if (!$term || $term['status'] === 'submitted') {
    header("Location: $base/scheduling/");
    exit;
}

// Entry mode: 'slot' = arrived from a slot-click on the term calendar
// (date + slot known); 'standalone' = arrived from course.php scheduling
// tab (no date yet — show a visible date picker).
$entryMode = $_POST['entry_mode']
    ?? ((isset($_GET['date']) || isset($_GET['start_date'])) ? 'slot' : 'standalone');

$prefillDate = $_GET['start_date'] ?? $_GET['date'] ?? $_POST['start_date'] ?? '';
if ($entryMode === 'standalone' && $prefillDate === '') {
    $prefillDate = $term['start_date'];
}
$prefillSlot = (int)($_GET['time_slot'] ?? $_GET['slot'] ?? $_POST['time_slot'] ?? 1);
$maxSlots = 5;

// Load existing classes for this day so we can show slot context
$dayClasses = [];
if ($prefillDate) {
    $dayStmt = $db->prepare(
        "SELECT sc.id, sc.time_slot, sc.start_time, sc.end_time, c.course_short, c.course_name"
        . " FROM scheduling_classes sc"
        . " JOIN courses c ON sc.course_id = c.course_id"
        . " WHERE sc.term_id = ? AND sc.start_date = ?"
        . " ORDER BY sc.time_slot"
    );
    $dayStmt->execute([$termId, $prefillDate]);
    foreach ($dayStmt->fetchAll() as $dc) {
        $dayClasses[(int)$dc['time_slot']] = $dc;
    }
}

// Load active courses (webinar/classroom/blended only)
$courses = $db->query(
    "SELECT c.course_id, c.course_name, c.course_short, c.platform,"
    . " c.start_time, c.end_time, c.min_enroll, c.max_enroll, c.class_days,"
    . " c.delivery_method_id,"
    . " dm.name AS delivery_method_name, p.name AS platform_name"
    . " FROM courses c"
    . " LEFT JOIN delivery_methods dm ON c.delivery_method_id = dm.id"
    . " LEFT JOIN platforms p ON c.platform = p.id"
    . " WHERE c.status = 'Active'"
    . " AND dm.name IN ('Webinar', 'Classroom', 'Blended')"
    . " AND c.learninghub_partner_id = (SELECT id FROM partners WHERE name = 'PSA Corporate Learning Branch')"
    . " ORDER BY c.course_name"
)->fetchAll();

$courseMap = [];
foreach ($courses as $c) {
    $courseMap[$c['course_id']] = $c;
}

$selectedCourseId = $_GET['course'] ?? $_POST['course'] ?? '';
$selectedCourse = $courseMap[$selectedCourseId] ?? null;

$errors = [];

// Handle save POST
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save') {
    requireCSRFToken();

    $data = [
        'course_id' => $selectedCourseId,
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
        // Assign facilitators. The multi-picker submits facilitators[] = people.ids;
        // assignFacilitator() resolves each (and tolerates a legacy idir). (#108)
        foreach ((array)($_POST['facilitators'] ?? []) as $token) {
            $token = trim((string)$token);
            if ($token !== '') {
                foreach ($result['ids'] as $newClassId) {
                    assignFacilitator($db, $newClassId, $token, 'facilitator', getAuthenticatedUser());
                }
            }
        }

        // Assign tech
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

        $weekStart = date('Y-m-d', strtotime('monday this week', strtotime($data['start_date'])));
        redirectWithFlash(
            $base . '/scheduling/term.php?id=' . $termId . '&week=' . $weekStart,
            $result['message'],
            'success'
        );
    }
    $errors[] = $result['message'];
}

// Course defaults — only these get swapped by htmx
$courseDefaults = [
    'start_time' => $selectedCourse['start_time'] ?? '09:00',
    'end_time' => $selectedCourse['end_time'] ?? '12:00',
    'delivery_method' => $selectedCourse['delivery_method_name'] ?? '',
    'platform' => $selectedCourse['platform_name'] ?? '',
    'min_enroll' => $selectedCourse['min_enroll'] ?? '',
    'max_enroll' => $selectedCourse['max_enroll'] ?? '',
];
$isClassroom = in_array($courseDefaults['delivery_method'], ['Classroom', 'Blended'], true);

// Pre-fill recurrence from the course's scheduling config frequency, if set.
$coursePrefillRecurrence = null;
if ($selectedCourseId) {
    $scConfig = getCourseSchedulingConfig($db, $selectedCourseId);
    if ($scConfig && !empty($scConfig['recurrence_pattern'])) {
        $coursePrefillRecurrence = $scConfig['recurrence_pattern'];
    }
}

// Auto-populate facilitators from course team (people.ids for the picker). (#108)
$autoFacilitatorIds = [];
if ($selectedCourse) {
    $facStmt = $db->prepare(
        "SELECT DISTINCT p.id FROM courses_people cp"
        . " JOIN people p ON p.id = cp.person_id"
        . " WHERE cp.course_id = ? AND cp.role = 'Facilitator' AND cp.ended_at IS NULL"
    );
    $facStmt->execute([$selectedCourseId]);
    $autoFacilitatorIds = array_map('intval', array_column($facStmt->fetchAll(), 'id'));
}

// On save error keep the user's picks; otherwise default to the course team.
$isSaveError = !empty($errors);
$facilitatorIds = $isSaveError
    ? array_values(array_filter(array_map('intval', (array)($_POST['facilitators'] ?? []))))
    : $autoFacilitatorIds;

// Htmx fragment: return just #course-defaults when course changes (a fresh course
// pick, so use that course's team for the facilitators).
if (!empty($_SERVER['HTTP_HX_REQUEST']) && isset($_GET['course'])) {
    renderCourseDefaults($db, $courseDefaults, $selectedCourse, $isClassroom, $autoFacilitatorIds);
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
                    <a class="nav-link text-body-secondary" href="<?= $base ?>/scheduling/">All Terms</a>
                </li>
                <li class="nav-item">
                    <a class="nav-link text-body-secondary" href="<?= $base ?>/scheduling/term.php?id=<?= htmlspecialchars((string)(int)$termId) ?>">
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

            <?php if ($entryMode === 'slot') : ?>
            <!-- Day slot context (came in via a slot click on the term calendar) -->
            <div class="card bg-body-tertiary-subtle mb-3">
                <div class="card-body py-3">
                    <h2 class="h5 mb-2">
                        <?= $prefillDate ? htmlspecialchars(date('l, M j, Y', strtotime($prefillDate))) : 'No date selected' ?>
                    </h2>
                    <div class="d-flex gap-2">
                        <?php for ($s = 1; $s <= $maxSlots; $s++) :
                            $occupied = $dayClasses[$s] ?? null;
                            $isCurrent = ($s === $prefillSlot);
                            ?>
                        <a href="<?= $base ?>/scheduling/add-class.php?term_id=<?= htmlspecialchars((string)(int)$termId) ?>&amp;date=<?= htmlspecialchars($prefillDate) ?>&amp;slot=<?= (int)$s ?>"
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
                                    <?= htmlspecialchars($occupied['course_short'] ?: mb_strimwidth($occupied['course_name'], 0, 15, '...')) ?>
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
            <?php endif; ?>

            <div class="card bg-body-tertiary-subtle">
                <div class="card-body">
                    <form method="post">
                        <?= csrfField() ?>
                        <input type="hidden" name="term_id" value="<?= htmlspecialchars((string)(int)$termId) ?>">
                        <input type="hidden" name="entry_mode" value="<?= htmlspecialchars($entryMode) ?>">

                        <?php if ($entryMode === 'slot') : ?>
                            <input type="hidden" name="start_date" value="<?= htmlspecialchars($prefillDate) ?>">
                            <input type="hidden" name="time_slot" value="<?= htmlspecialchars((string)(int)$prefillSlot) ?>">
                        <?php else : ?>
                            <div class="row mb-3">
                                <div class="col-md-4">
                                    <label for="start_date" class="form-label">Start date</label>
                                    <input type="date" id="start_date" name="start_date" class="form-control"
                                           value="<?= htmlspecialchars($prefillDate) ?>"
                                           min="<?= htmlspecialchars($term['start_date']) ?>"
                                           max="<?= htmlspecialchars($term['end_date']) ?>" required>
                                    <div class="form-text small">
                                        First class date (within <?= htmlspecialchars($term['start_date']) ?> &ndash; <?= htmlspecialchars($term['end_date']) ?>).
                                    </div>
                                </div>
                                <div class="col-md-3">
                                    <label for="time_slot" class="form-label">Slot</label>
                                    <select id="time_slot" name="time_slot" class="form-select">
                                        <?php for ($s = 1; $s <= $maxSlots; $s++) : ?>
                                            <option value="<?= $s ?>" <?= $s === $prefillSlot ? 'selected' : '' ?>>Slot <?= $s ?></option>
                                        <?php endfor; ?>
                                    </select>
                                </div>
                            </div>
                        <?php endif; ?>

                        <!-- Course selector -->
                        <div class="mb-3">
                            <label for="course_id" class="form-label">Course</label>
                            <select class="form-select" id="course_id" name="course" required
                                    hx-get="<?= $base ?>/scheduling/add-class.php?term_id=<?= htmlspecialchars((string)(int)$termId) ?>"
                                    hx-target="#course-defaults"
                                    hx-swap="outerHTML"
                                    hx-trigger="change">
                                <option value="">Select a course...</option>
                                <?php foreach ($courses as $c) : ?>
                                <option value="<?= htmlspecialchars($c['course_id']) ?>"
                                        <?= $selectedCourseId === $c['course_id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($c['course_name']) ?>
                                    <?php if ($c['course_short']) : ?>
                                        (<?= htmlspecialchars($c['course_short']) ?>)
                                    <?php endif; ?>
                                </option>
                                <?php endforeach; ?>
                            </select>
                            <noscript>
                                <button type="submit" name="action" value="load_course"
                                        class="btn btn-sm btn-outline-secondary mt-1">Load Defaults</button>
                            </noscript>
                        </div>

                        <!-- === HTMX SWAP TARGET: course-derived defaults + facilitators === -->
                        <?php renderCourseDefaults($db, $courseDefaults, $selectedCourse, $isClassroom, $facilitatorIds); ?>

                        <!-- === STATIC: user-editable fields that htmx never touches === -->

                        <div class="row mb-3">
                            <div class="col-md-3 d-flex align-items-end pb-2">
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" id="dedicated" name="dedicated"
                                           value="Dedicated" <?= ($isSaveError && ($_POST['dedicated'] ?? '') === 'Dedicated') ? 'checked' : '' ?>>
                                    <label class="form-check-label" for="dedicated">Dedicated</label>
                                </div>
                            </div>
                            <div class="col-md-3">
                                <label for="recurrence" class="form-label">Repeat</label>
                                <select class="form-select" id="recurrence" name="recurrence">
                                    <?php $rec = $_POST['recurrence'] ?? $coursePrefillRecurrence ?? 'none'; ?>
                                    <option value="none" <?= $rec === 'none' ? 'selected' : '' ?>>Once (no repeat)</option>
                                    <option value="weekly" <?= $rec === 'weekly' ? 'selected' : '' ?>>Weekly</option>
                                    <option value="biweekly" <?= $rec === 'biweekly' ? 'selected' : '' ?>>Bi-weekly</option>
                                    <option value="monthly" <?= $rec === 'monthly' ? 'selected' : '' ?>>Monthly</option>
                                    <option value="daily" <?= $rec === 'daily' ? 'selected' : '' ?>>Daily (weekdays)</option>
                                </select>
                                <?php if ($coursePrefillRecurrence && !isset($_POST['recurrence'])) : ?>
                                    <div class="form-text small">Pre-filled from the course's scheduling config.</div>
                                <?php endif; ?>
                            </div>
                        </div>

                        <!-- Tech support -->
                        <div class="mb-3">
                            <label class="form-label">Tech Support</label>
                            <div class="d-flex gap-2 flex-wrap">
                                <div style="min-width: 200px;" class="flex-grow-1">
                                    <?= peoplePickerField($db, [
                                        'name' => 'tech_idir',
                                        'scope' => 'active',
                                        'label' => 'Tech person',
                                        'label_sr_only' => true,
                                        'placeholder' => 'Tech person name…',
                                        'selected' => $isSaveError ? (resolvePersonId($db, (string)($_POST['tech_idir'] ?? '')) ?? '') : '',
                                        'auto_submit' => false,
                                        'show_submit' => false,
                                    ]) ?>
                                </div>
                                <select name="tech_type" class="form-select form-select-sm" style="width: auto;" aria-label="Tech type">
                                    <option value="">Full or start?</option>
                                    <option value="full" <?= ($isSaveError && ($_POST['tech_type'] ?? '') === 'full') ? 'selected' : '' ?>>Full session</option>
                                    <option value="start" <?= ($isSaveError && ($_POST['tech_type'] ?? '') === 'start') ? 'selected' : '' ?>>Start/end only</option>
                                </select>
                                <input type="number" name="tech_hours" class="form-control form-control-sm"
                                       style="width: 5rem;" placeholder="Hours" step="0.25" min="0"
                                       value="<?= htmlspecialchars($isSaveError ? ($_POST['tech_hours'] ?? '') : '') ?>" aria-label="Tech hours">
                            </div>
                            <small class="text-body-secondary">Optional. Leave blank if no tech support needed.</small>
                        </div>

                        <div class="mb-3">
                            <label for="notes" class="form-label">Notes</label>
                            <textarea class="form-control" id="notes" name="notes" rows="2"><?= htmlspecialchars($isSaveError ? ($_POST['notes'] ?? '') : '') ?></textarea>
                        </div>

                        <div class="d-flex gap-2">
                            <button type="submit" name="action" value="save" class="btn btn-primary">
                                Add Class
                            </button>
                            <a href="<?= $base ?>/scheduling/term.php?id=<?= htmlspecialchars((string)(int)$termId) ?>"
                               class="btn btn-outline-secondary">Cancel</a>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>

<?php
/**
 * Render #course-defaults — the htmx swap target. Holds the course-derived
 * defaults plus the facilitators multi-picker (pre-filled from the course team),
 * so changing the course re-renders the suggested facilitators server-side. (#108)
 *
 * @param list<int> $autoFacilitatorIds
 */
function renderCourseDefaults(
    PDO $db,
    array $d,
    ?array $selectedCourse,
    bool $isClassroom,
    array $autoFacilitatorIds
): void {
    ?>
<div id="course-defaults">
    <?php if ($selectedCourse) : ?>
    <div class="alert alert-info-subtle small mb-3 py-2">
        <strong><?= htmlspecialchars($selectedCourse['course_name']) ?></strong>
        <?php if ($d['delivery_method']) : ?>
            &middot; <?= htmlspecialchars($d['delivery_method']) ?>
        <?php endif; ?>
        <?php if ($d['platform']) : ?>
            &middot; <?= htmlspecialchars($d['platform']) ?>
        <?php endif; ?>
        <?php if ($selectedCourse['class_days']) : ?>
            &middot; <?= htmlspecialchars($selectedCourse['class_days']) ?> day(s)
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <input type="hidden" name="course_id" value="<?= htmlspecialchars($selectedCourse['course_id'] ?? '') ?>">
    <input type="hidden" name="delivery_method" value="<?= htmlspecialchars($d['delivery_method']) ?>">
    <input type="hidden" name="platform" value="<?= htmlspecialchars($d['platform']) ?>">
    <!-- Facilitators — defaulted from the course team; re-rendered on course change. -->
    <div class="mb-3">
        <?= peopleMultiPickerField($db, [
            'name' => 'facilitators',
            'scope' => 'active',
            'label' => 'Facilitators',
            'row_label' => 'Facilitator',
            'add_label' => 'Add facilitator',
            'selected_ids' => $autoFacilitatorIds,
            'blank_rows' => 1,
        ]) ?>
    </div>

    <div class="row mb-3">
        <div class="col-md-3">
            <label for="start_time" class="form-label">Start</label>
            <input type="time" class="form-control" id="start_time" name="start_time"
                   value="<?= htmlspecialchars($d['start_time']) ?>" step="900">
        </div>
        <div class="col-md-3">
            <label for="end_time" class="form-label">End</label>
            <input type="time" class="form-control" id="end_time" name="end_time"
                   value="<?= htmlspecialchars($d['end_time']) ?>" step="900">
        </div>
        <div class="col-md-3">
            <label for="min_enroll" class="form-label">Min Enrollment</label>
            <input type="number" class="form-control" id="min_enroll" name="min_enroll"
                   value="<?= htmlspecialchars($d['min_enroll']) ?>" min="0">
        </div>
        <div class="col-md-3">
            <label for="max_enroll" class="form-label">Max Enrollment</label>
            <input type="number" class="form-control" id="max_enroll" name="max_enroll"
                   value="<?= htmlspecialchars($d['max_enroll']) ?>" min="0">
        </div>
    </div>

    <?php if ($isClassroom) : ?>
    <div class="row mb-3">
        <div class="col-md-4">
            <label for="venue_city" class="form-label">Venue City</label>
            <select class="form-select" id="venue_city" name="venue_city">
                <option value="">Select...</option>
                <?php foreach (['Victoria', 'Vancouver', 'Kamloops', 'Kelowna', 'Prince George', 'Nanaimo', 'Surrey'] as $city) : ?>
                <option value="<?= $city ?>"><?= $city ?></option>
                <?php endforeach; ?>
            </select>
        </div>
    </div>
    <?php endif; ?>
</div>
    <?php
}
