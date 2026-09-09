<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';
require_once __DIR__ . '/includes/Parsedown.php';
require_once __DIR__ . '/includes/class_service.php';
require_once __DIR__ . '/includes/class_service_request_form.php';

// Require authentication to view class details
requireAuth();

$classId = $_GET['id'] ?? 0;

if (!$classId) {
    header('Location: classes.php');
    exit;
}

$authUser = getCurrentUser();
$userIdir = $authUser['idir'] ?? '';
$flashMessage = '';
$flashType = '';
$isHtmxPost = !empty($_SERVER['HTTP_HX_REQUEST']);
// People add/remove actions re-render only #class-people-section as an htmx
// fragment (no full reload). See the section boundary further down. (#108)
$isPeopleFragment = false;
$isAdminFragment = false;

// Handle POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // 403 (not a silent fall-through) on a bad/expired token, so an htmx request
    // never swaps a full error page into #class-people-section. (#108)
    requireCSRFToken();
    $action = $_POST['action'] ?? '';
    $result = ['message' => '', 'type' => ''];

    switch ($action) {
        case 'create_sr':
            $result = createServiceRequest($db, $classId, $_POST['RequestType'] ?? '', $_POST['Request'] ?? '', $userIdir, $_POST['Scheduled'] ?? '');
            break;
        case 'create_note':
            $result = createClassNote($db, $classId, $_POST['Note'] ?? '', $userIdir);
            break;
        case 'delete_sr':
            if (isSuperUser()) {
                $result = deleteServiceRequest($db, $classId, $_POST['reqID'] ?? '');
            }
            break;
        case 'complete_sr':
            if (isAdmin()) {
                $result = completeServiceRequest($db, $classId, $_POST['reqID'] ?? '', $_POST['Response'] ?? '', $userIdir);
            }
            break;
        // Facilitator add AND remove are open to any authenticated user by design
        // (#486). Assigning who teaches a class is scheduling work, not
        // administration, and gating it meant the people doing it had to find an
        // admin first. Removal is open for the same reason — an assignment you
        // can add but not take back is half a tool. Every write here is caught by
        // the classes_people audit triggers, so it is attributable. Assigned Admin
        // below is deliberately NOT open: that column is who owns the class
        // record. Please don't re-gate these without asking.
        case 'add_facilitator':
            // The people picker submits facilitator_person = a people.id (or a
            // legacy idir). Facilitators may be external — create a shell person
            // from the disclosure fields when nothing existing was picked. (#108)
            $token = (string)($_POST['facilitator_person'] ?? '');
            if (resolvePersonId($db, $token) === null
                && trim($_POST['facilitator_person_ext_email'] ?? '') !== '') {
                try {
                    $token = (string)findOrCreateExternalPerson(
                        $db,
                        $_POST['facilitator_person_ext_name'] ?? '',
                        $_POST['facilitator_person_ext_email'] ?? '',
                        $userIdir
                    );
                } catch (InvalidArgumentException $e) {
                    $token = '';
                    $result = ['message' => $e->getMessage(), 'type' => 'danger'];
                }
            }
            if (($result['type'] ?? '') !== 'danger') {
                $result = updateClassIdirList($db, $classId, 'Facilitating', $token, 'add');
            }
            break;
        case 'remove_facilitator':
            $result = updateClassIdirList($db, $classId, 'Facilitating', $_POST['facilitator_idir'] ?? '', 'remove');
            break;
        case 'add_assigned':
            if (isAdmin()) {
                $result = updateClassIdirList($db, $classId, 'Assigned', $_POST['assigned_person'] ?? '', 'add');
            }
            break;
        case 'remove_assigned':
            if (isAdmin()) {
                $result = updateClassIdirList($db, $classId, 'Assigned', $_POST['assigned_idir'] ?? '', 'remove');
            }
            break;
        case 'delete_note':
            if (isAdmin()) {
                $result = deleteClassNote($db, $classId, $_POST['noteID'] ?? '');
            }
            break;
    }

    $flashMessage = $result['message'];
    $flashType = $result['type'];

    $isPeopleFragment = $isHtmxPost && in_array(
        $action,
        ['add_facilitator', 'remove_facilitator'],
        true
    );
    $isAdminFragment = $isHtmxPost && in_array(
        $action,
        ['add_assigned', 'remove_assigned'],
        true
    );

    if ($isPeopleFragment || $isAdminFragment) {
        // Buffer the full-page render; the #class-people-section boundary below
        // discards it and emits just that section for the htmx swap.
        ob_start();
    } else {
        // PRG for the no-JS / non-people path.
        if ($flashMessage) {
            redirectWithFlash('class.php?id=' . urlencode($classId), $flashMessage, $flashType);
        }
        header('Location: class.php?id=' . urlencode($classId));
        exit;
    }
}

// Pick up flash message from redirect
$flash = getFlash();
if ($flash) {
    $flashMessage = $flash['message'];
    $flashType = $flash['type'];
}

// Get class details
$classStmt = $db->prepare("
    SELECT
        cl.*,
        c.course_name,
        c.course_short,
        c.course_description,
        c.prerequisites,
        c.pre_work,
        c.post_work,
        c.class_days,
        c.start_time AS course_start_time,
        c.end_time AS course_end_time,
        c.chefs_form_id,
        v.venue_name AS venue_name_live,
        v.contact_name,
        v.business_phone,
        v.address,
        v.city,
        v.state_province,
        v.zip_postal,
        v.email AS venue_email_live,
        (SELECT GROUP_CONCAT(p.idir, ',')
           FROM classes_people cp JOIN people p ON p.id = cp.person_id
           WHERE cp.class_id = cl.class_id AND cp.role = 'Facilitator' AND cp.ended_at IS NULL) AS facilitating
    FROM classes cl
    JOIN courses c ON cl.course_id = c.course_id
    LEFT JOIN venues v ON cl.venue_id = v.venue_id
    WHERE cl.class_id = :id
");
$classStmt->execute([':id' => $classId]);
$class = $classStmt->fetch();

if (!$class) {
    header('Location: classes.php');
    exit;
}

// Get facilitators — the facilitating field can contain space-separated IDIRs
$facilitatorPeople = [];
if (!empty($class['facilitating'])) {
    $facilIdirs = preg_split('/[\s,]+/', trim($class['facilitating']));
    $facilIdirs = array_filter($facilIdirs);
    if (!empty($facilIdirs)) {
        $fpPlaceholders = implode(',', array_fill(0, count($facilIdirs), '?'));
        $fpStmt = $db->prepare("SELECT idir, name, preferred_name, last_name, title, email, profile_image FROM people WHERE idir IN ($fpPlaceholders)");
        $fpStmt->execute($facilIdirs);
        $facilitatorPeople = $fpStmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
$assignedPeople = [];
if (!empty($class['assigned_person_id'])) {
    $apStmt = $db->prepare("SELECT idir, name, preferred_name, last_name, title, email, profile_image FROM people WHERE id = ?");
    $apStmt->execute([$class['assigned_person_id']]);
    $row = $apStmt->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        $assignedPeople = [$row];
    }
}

// Look up requested by and modified by via FK
$requestedByPerson = null;
if (!empty($class['requested_by_person_id'])) {
    $rbStmt = $db->prepare("SELECT idir, name, preferred_name, last_name, title, profile_image FROM people WHERE id = ?");
    $rbStmt->execute([$class['requested_by_person_id']]);
    $requestedByPerson = $rbStmt->fetch(PDO::FETCH_ASSOC);
}
$modifiedByPerson = null;
if (!empty($class['modified_by_person_id'])) {
    $mbStmt = $db->prepare("SELECT idir, name, preferred_name, last_name, title, profile_image FROM people WHERE id = ?");
    $mbStmt->execute([$class['modified_by_person_id']]);
    $modifiedByPerson = $mbStmt->fetch(PDO::FETCH_ASSOC);
}

// Other sessions with the same item code
$otherSessions = [];
if (!empty($class['item_code'])) {
    $otherStmt = $db->prepare("
        SELECT cl.class_id, cl.start_date, cl.end_date, cl.status, v.venue_name, v.city
        FROM classes cl
        LEFT JOIN venues v ON cl.venue_id = v.venue_id
        WHERE cl.item_code = :itemCode AND cl.class_id != :classId
        ORDER BY cl.start_date DESC
    ");
    $otherStmt->execute([':itemCode' => $class['item_code'], ':classId' => $classId]);
    $otherSessions = $otherStmt->fetchAll();
}

// Get class changes/notes (left-join people so requested_by/noted_by render as IDIR for back-compat)
$changesStmt = $db->prepare("
    SELECT cc.*, rb.idir AS requested_by_idir, cb.idir AS completed_by_idir
    FROM classes_changes cc
    LEFT JOIN people rb ON rb.id = cc.requested_by_person_id
    LEFT JOIN people cb ON cb.id = cc.completed_by_person_id
    WHERE cc.class_id = :classId
    ORDER BY cc.date_requested DESC
");
$changesStmt->execute([':classId' => $classId]);
$changes = $changesStmt->fetchAll();

$notesStmt = $db->prepare("
    SELECT cn.*, nb.idir AS noted_by_idir, nb.name AS noted_by_name, nb.preferred_name AS noted_by_preferred_name, nb.last_name AS noted_by_last_name
    FROM classes_notes cn
    LEFT JOIN people nb ON nb.id = cn.noted_by_person_id
    WHERE cn.class_id = :classId
    ORDER BY cn.date DESC
");
$notesStmt->execute([':classId' => $classId]);
$notes = $notesStmt->fetchAll();

// Separate pending and completed SRs
$pendingChanges = array_filter($changes, fn($c) => ($c['status'] ?? '') === 'Pending');
$completedChanges = array_filter($changes, fn($c) => ($c['status'] ?? '') !== 'Pending');

// Is this class in the past?
$isPast = !empty($class['end_date']) && strtotime($class['end_date']) < strtotime('today');
$isCancelled = $class['status'] === 'Inactive' || $class['status'] === 'Cancelled';
$classStatus = (string)($class['status'] ?? '');

// Status badge colour
$statusColour = 'secondary';
if ($classStatus === 'Active') {
    $statusColour = $isPast ? 'secondary' : 'success';
} elseif ($classStatus === 'Inactive' || $classStatus === 'Cancelled') {
    $statusColour = 'danger';
} elseif ($classStatus === 'Requested') {
    $statusColour = 'info';
}

$statusPanel = null;
if ($classStatus !== '' && $classStatus !== 'Active') {
    $statusPanel = match ($classStatus) {
        'Cancelled', 'Inactive' => [
            'card' => 'border-danger bg-danger-subtle text-danger-emphasis',
            'badge' => 'bg-danger text-white',
            'headline' => 'This class is not active.',
            'detail' => 'Treat this offering as cancelled/inactive. Do not assume it is still running or available for normal delivery actions.',
        ],
        'Requested' => [
            'card' => 'border-info bg-info-subtle text-info-emphasis',
            'badge' => 'bg-info text-dark',
            'headline' => 'This class is still in request status.',
            'detail' => 'It has not reached active delivery status yet. Timing, staffing, and operational details may still change.',
        ],
        default => [
            'card' => 'border-warning bg-warning-subtle text-warning-emphasis',
            'badge' => 'bg-warning text-dark',
            'headline' => 'This class is not in active status.',
            'detail' => 'Review the class state before taking action. This record should not be treated as a normal active offering.',
        ],
    };
}

// Build survey form URL if the course has a CHEFS form
$surveyFormUrl = null;
if (!empty($class['chefs_form_id'])) {
    $surveyFormUrl = 'https://submit.digital.gov.bc.ca/app/form/submit?f=' . urlencode($class['chefs_form_id'])
        . '&classCode=' . urlencode($class['item_code'] ?? $classId);
}

// Class-aware port of the legacy "Expanded Roster Query" footer link
// (templates/footer.php in lsapp-legacy). Deep-links into ELM's PeopleSoft
// public query PUBLIC.GBC_ROSTER_EXPANDED, with BIND1 pre-filling this class's
// ELM item code so the query runs for this class. The facilitator downloads the
// roster from ELM itself (ELM login gates access). Only meaningful once the
// class has been processed into ELM and has an item code.
$rosterElmUrl = null;
if (!empty($class['item_code'])) {
    $rosterElmUrl = 'https://learning.gov.bc.ca/psc/CHIPSPLM_17/EMPLOYEE/ELM/q/?ICAction=ICQryNameURL=PUBLIC.GBC_ROSTER_EXPANDED'
        . '&BIND1=' . urlencode($class['item_code']);
}

// Progress styling based on enrollment
$progressClass = 'bg-primary';
$enrollment = ($class['enrolled'] ?? 0) + ($class['reserved_seats'] ?? 0);
$progressClass = enrollmentProgressClass(
    $enrollment,
    ($class['min_enroll'] ?? 0),
    ($class['max_enroll'] ?? 0),
    !$isPast
);

// Enrollment percentage
$percentage = 0;
$percentageReserved = 0;
if ($class['max_enroll']) {
    if ($class['enrolled']) {
        $percentage = ($class['enrolled'] / $class['max_enroll']) * 100;
    }
    if ($class['reserved_seats']) {
        $percentageReserved = ($class['reserved_seats'] / $class['max_enroll']) * 100;
    }
    // Scale our values if we're totaling over 100%
    if ($percentage + $percentageReserved > 100) {
        $scaleFactor = ($percentage + $percentageReserved) / 100;
        if ($percentage > 0) {
            $percentage = $percentage / $scaleFactor;
        }
        if ($percentageReserved > 0) {
                $percentageReserved = $percentageReserved / $scaleFactor;
        }
    }
}

// Check for survey responses for this class
$classSurveyCount = 0;
$classSurveyId = null;
if (!empty($class['chefs_form_id'])) {
    try {
        require_once __DIR__ . '/includes/surveys_db.php';
        $svDb = getSurveysDb();
        $svStmt = $svDb->prepare("SELECT s.id, COUNT(r.id) as cnt FROM surveys s LEFT JOIN responses r ON r.survey_id = s.id AND r.class_code = ? WHERE s.form_id = ? GROUP BY s.id");
        $svStmt->execute([$class['item_code'] ?? $classId, $class['chefs_form_id']]);
        $svRow = $svStmt->fetch();
        if ($svRow) {
            $classSurveyId = $svRow['id'];
            $classSurveyCount = (int)$svRow['cnt'];
        }
    } catch (Exception $e) {
        // surveys DB may not exist
    }
}

$parsedown = new Parsedown();
$parsedown->setSafeMode(true);
$page_title = htmlspecialchars($class['course_name']) . ' — Class Details';
include 'includes/header.php';
?>
    <div class="container-fluid">
        <div class="row">
            <!-- Sidebar -->
            <div class="col-md-3 bg-body-tertiary border-end p-4" style="min-height: 100vh;">
                <!-- Actions (top-of-sidebar, matching course.php — #60) -->
                <?php if (isAdmin() || isSuperUser()) : ?>
                <div class="d-grid gap-2 mb-3" data-pf-anchor="class-actions">
                    <?php if (isAdmin()) : ?>
                        <a href="<?= APP_BASE_PATH ?>/class_edit.php?id=<?= urlencode($classId) ?>" class="btn btn-outline-primary">Edit Class</a>
                    <?php endif; ?>
                    <?php if (isSuperUser()) : ?>
                        <a href="<?= APP_BASE_PATH ?>/delete.php?type=class&amp;id=<?= urlencode($classId) ?>"
                           class="btn btn-outline-danger" title="Permanently delete this class (super only)">
                            <i class="bi bi-trash me-1" aria-hidden="true"></i>Delete Class&hellip;
                        </a>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
                <?php // Expanded Roster Query — visible to every authenticated user (facilitators
                      // are usually role_level 0), matching the legacy all-staff canAccess() gate.
                      // Shown only once the class is in ELM (has an item code). ?>
                <?php if ($rosterElmUrl !== null) : ?>
                <div class="d-grid gap-2 mb-3">
                    <a href="<?= htmlspecialchars($rosterElmUrl) ?>" target="_blank" rel="noopener"
                       class="btn btn-outline-secondary"
                       title="Opens the ELM Expanded Roster Query for this class">
                        <i class="bi bi-people me-1" aria-hidden="true"></i>Class roster in ELM<i class="bi bi-box-arrow-up-right ms-1 small" aria-hidden="true"></i>
                    </a>
                </div>
                <?php endif; ?>
                <?php if ($statusPanel !== null) : ?>
                <div class="p-3 rounded border border-2 <?= $statusPanel['card'] ?> mb-3 shadow-sm" data-pf-anchor="class-status">
                    <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                        <h2 class="h6 text-uppercase mb-0">Class Status<?= docInfoIcon('docs/guides/classes.md', 'About class status') ?></h2>
                        <span class="badge <?= $statusPanel['badge'] ?>"><?= htmlspecialchars($classStatus) ?></span>
                    </div>
                    <p class="fw-semibold mb-1"><?= htmlspecialchars($statusPanel['headline']) ?></p>
                    <p class="small mb-0"><?= htmlspecialchars($statusPanel['detail']) ?></p>
                </div>
                <?php endif; ?>

                <!-- Enrollment -->
                <div class="p-3 bg-body-secondary border border-dark-subtle rounded mb-3" data-pf-anchor="class-enrollment">
                    <div class="d-flex justify-content-center align-items-center flex-wrap mb-1">
                        <h2 class="h6 text-body-secondary text-uppercase mb-2">Enrollment</h2>
                        <span class="ms-auto"><?= $enrollment ?> / <?= $class['max_enroll'] ?? 'N/A' ?></span>
                    </div>

                    <?php if ($class['max_enroll'] && ($enrollment > 0)) : ?>
                        <div class="progress-stacked bg-body-tertiary" style="height: 12px;">
                            <div class="progress" role="progressbar"
                            aria-label="Enrollment" aria-valuenow="<?= $percentage ?>"
                            aria-valuemin="0" aria-valuemax="100" style="width: <?= $percentage ?>%">
                                <div class="progress-bar <?= $progressClass ?>"></div>
                            </div>
                            <div class="progress" role="progressbar" aria-label="Reserved" 
                                aria-valuenow="<?= $percentageReserved ?>" aria-valuemin="0" aria-valuemax="100" 
                                style="width: <?= $percentageReserved ?>%">
                                <div class="progress-bar bg-info"></div>
                            </div>
                        </div>
                    <?php endif; ?>
                    
                    <div class="pt-2">
                        <div class="row text-center justify-content-around px-2">
                            <div class="col-lg-12 col-xl-6 p-0">
                                <div class="d-flex justify-content-between bg-body-tertiary rounded m-1 p-1 px-2">
                                    <small class="text-body-secondary">Minimum</small>
                                    <span class="badge text-bg-dark"><?= $class['min_enroll'] ?? 'N/A' ?></span>
                                </div>
                            </div>
                            <div class="col-lg-12 col-xl-6 p-0">
                                <div class="d-flex justify-content-between bg-body-tertiary rounded m-1 p-1 px-2">
                                    <small class="text-body-secondary">Maximum</small>
                                    <span class="badge text-bg-dark"><?= $class['max_enroll'] ?? 'N/A' ?></span>
                                </div>
                            </div>
                            <div class="col-lg-12 col-xl-6 p-0">
                                <div class="d-flex justify-content-between bg-body-tertiary rounded m-1 p-1 px-2">
                                    <small class="text-body-secondary">Enrolled</small>
                                    <span class="badge text-bg-secondary"><?= $class['enrolled'] ?? 0 ?></span>
                                </div>
                            </div>
                            <div class="col-lg-12 col-xl-6 p-0">
                                <div class="d-flex justify-content-between bg-body-tertiary rounded m-1 p-1 px-2">
                                    <small class="text-body-secondary">Reserved</small>
                                    <span class="badge text-bg-<?= ($class['reserved_seats'] ?? 0) > 0 ? 'info' : 'secondary' ?>"><?= $class['reserved_seats'] ?? 0 ?></span>
                                </div>
                            </div>
                            <div class="col-lg-12 col-xl-6 p-0">
                                <div class="d-flex justify-content-between bg-body-tertiary rounded m-1 p-1 px-2">
                                    <small class="text-body-secondary">Pending</small>
                                    <span class="badge text-bg-secondary"><?= $class['pending_approval'] ?? 0 ?></span>
                                </div>
                            </div>
                            <div class="col-lg-12 col-xl-6 p-0">
                                <div class="d-flex justify-content-between bg-body-tertiary rounded m-1 p-1 px-2">
                                    <small class="text-body-secondary">Waitlisted</small>
                                    <span class="badge text-bg-<?= ($class['waitlisted'] ?? 0) > 0 ? 'warning' : 'secondary' ?>"><?= $class['waitlisted'] ?? 0 ?></span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Class Details -->
                <div class="small mb-3" data-pf-anchor="class-details">
                    <table class="table table-sm table-borderless align-middle mb-0">
                        <tbody>
                            <?php if ($class['status']) : ?>
                            <tr>
                                <td class="text-body-secondary ps-2">Status</td>
                                <td class="text-end pe-2"><span class="badge bg-<?= $statusColour ?>"><?= htmlspecialchars($class['status']) ?></span></td>
                            </tr>
                            <?php endif; ?>
                            <?php if ($class['item_code']) : ?>
                            <tr>
                                <td class="text-body-secondary ps-2">Item Code</td>
                                <td class="text-end pe-2">
                                    <code><?= htmlspecialchars($class['item_code']) ?></code>
                                    <copy-text copy-value="<?= htmlspecialchars($class['item_code']) ?>" aria-label="Copy item code"></copy-text>
                                </td>
                            </tr>
                            <?php endif; ?>
                            <tr>
                                <td class="text-body-secondary ps-2">Delivery</td>
                                <td class="text-end pe-2"><?= htmlspecialchars($class['delivery_method'] ?? 'N/A') ?></td>
                            </tr>
                            <tr>
                                <td class="text-body-secondary ps-2">Duration</td>
                                <td class="text-end pe-2"><?= htmlspecialchars($class['course_days'] ?? $class['class_days'] ?? 'N/A') ?> day(s)</td>
                            </tr>
                            <tr>
                                <td class="text-body-secondary ps-2">Time</td>
                                <td class="text-end pe-2"><?= htmlspecialchars($class['times'] ?? ($class['start_time'] . ' - ' . $class['end_time'])) ?></td>
                            </tr>
                            <?php if ($class['dedicated'] === 'Dedicated') : ?>
                            <tr>
                                <td class="text-body-secondary ps-2">Type</td>
                                <td class="text-end pe-2"><span class="badge bg-warning text-dark">Dedicated</span></td>
                            </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <!-- Service Requests -->
                <div data-pf-anchor="class-service-requests">
                    <h2 class="h6 text-body-secondary text-uppercase mb-2">Service Requests
                        <?php if (count($pendingChanges) > 0) : ?>
                            <span class="badge bg-warning text-dark"><?= count($pendingChanges) ?></span>
                        <?php endif; ?>
                        <?= docInfoIcon('docs/guides/class-service-requests.md', 'About changing a class') ?>
                    </h2>

                    <?php if ($class['status'] !== 'Inactive') : ?>
                    <details class="mb-2" id="sr-form-details">
                        <summary class="btn btn-sm btn-outline-success w-100">New service request</summary>
                        <div class="p-2 mt-2 border rounded">
                            <?php renderClassServiceRequestForm($class); ?>
                        </div>
                    </details>
                    <?php else : ?>
                    <p class="text-body-secondary small">Inactive — no new requests.</p>
                    <?php endif; ?>

                    <?php foreach ($pendingChanges as $change) : ?>
                    <div class="mb-2 p-2 bg-warning-subtle rounded small">
                        <div class="d-flex justify-content-between align-items-center mb-1">
                            <strong><?= htmlspecialchars($change['request_type'] ?? 'Change') ?></strong>
                            <small class="text-body-secondary">
                                <?= $change['date_requested'] ? date('M j', strtotime($change['date_requested'])) : '' ?>
                            </small>
                        </div>
                        <?php if (!empty($change['scheduled'])) : ?>
                        <div class="mb-1"><small><strong>Action on:</strong> <?= htmlspecialchars($change['scheduled']) ?></small></div>
                        <?php endif; ?>
                        <div class="mb-1 text-body-secondary"><?= nl2br(htmlspecialchars($change['request'] ?? '')) ?></div>
                        <div class="text-body-tertiary mb-1" style="font-size: 0.75rem;"><?= htmlspecialchars($change['requested_by_idir'] ?? '') ?></div>

                        <?php if (isAdmin()) : ?>
                        <div class="d-flex gap-1">
                            <details class="flex-fill">
                                <summary class="btn btn-sm btn-outline-success py-0 w-100">Complete</summary>
                                <form method="post" action="class.php?id=<?= urlencode($classId) ?>" class="mt-1">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCSRFToken()) ?>">
                                    <input type="hidden" name="action" value="complete_sr">
                                    <input type="hidden" name="reqID" value="<?= htmlspecialchars($change['id']) ?>">
                                    <label for="response-<?= htmlspecialchars($change['id']) ?>" class="visually-hidden">Response</label>
                                    <textarea name="Response" id="response-<?= htmlspecialchars($change['id']) ?>" class="form-control form-control-sm mb-1" rows="2" placeholder="Response (optional)"></textarea>
                                    <button type="submit" class="btn btn-sm btn-success w-100 py-0">Done</button>
                                </form>
                            </details>
                            <form method="post" action="class.php?id=<?= urlencode($classId) ?>">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCSRFToken()) ?>">
                                <input type="hidden" name="action" value="delete_sr">
                                <input type="hidden" name="reqID" value="<?= htmlspecialchars($change['id']) ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-1 border-0" aria-label="Delete request">
                                    <i class="bi bi-trash"></i>
                                </button>
                            </form>
                        </div>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>

                    <?php if (count($completedChanges) > 0) : ?>
                    <details class="mt-2">
                        <summary class="text-body-secondary small">Completed (<?= count($completedChanges) ?>)</summary>
                        <?php foreach ($completedChanges as $change) : ?>
                        <div class="mb-2 p-2 bg-body-secondary rounded small mt-2">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <strong><?= htmlspecialchars($change['request_type'] ?? 'Change') ?></strong>
                                <small class="text-body-secondary">
                                    <?= $change['date_requested'] ? date('M j', strtotime($change['date_requested'])) : '' ?>
                                </small>
                            </div>
                            <div class="text-body-secondary"><?= nl2br(htmlspecialchars($change['request'] ?? '')) ?></div>
                            <?php if ($change['response']) : ?>
                            <div class="mt-1 p-1 bg-info-subtle rounded">
                                <small><strong>Response:</strong> <?= htmlspecialchars($change['response']) ?></small>
                            </div>
                            <?php endif; ?>
                            <div class="text-body-tertiary mt-1" style="font-size: 0.75rem;">
                                Completed <?= $change['completed_date'] ? date('M j, Y', strtotime($change['completed_date'])) : '' ?>
                                <?= $change['completed_by_idir'] ? 'by ' . htmlspecialchars($change['completed_by_idir']) : '' ?>
                            </div>
                            <?php if (isSuperUser()) : ?>
                            <form method="post" action="class.php?id=<?= urlencode($classId) ?>" class="mt-1">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCSRFToken()) ?>">
                                <input type="hidden" name="action" value="delete_sr">
                                <input type="hidden" name="reqID" value="<?= htmlspecialchars($change['id']) ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-1 border-0" aria-label="Delete request">
                                    <i class="bi bi-trash"></i>
                                </button>
                            </form>
                            <?php endif; ?>
                        </div>
                        <?php endforeach; ?>
                    </details>
                    <?php endif; ?>

                    <?php if (count($changes) === 0 && $class['status'] === 'Inactive') : ?>
                    <p class="text-body-secondary small mb-0">No service requests.</p>
                    <?php endif; ?>
                </div><!-- /[data-pf-anchor="class-service-requests"] -->

                <h2 class="h6 text-body-secondary text-uppercase m-2">History</h2>

                <!-- Assigned Admin -->
                <?php if ($isAdminFragment) {
                    ob_end_clean();
                    // Announce the change to assistive tech (the swap doesn't move focus).
                    htmxAnnounce($flashMessage ?: 'Assigned admin updated.');
                } ?>
                <div id="assigned-admin-section">
                    <?php if ($isAdminFragment && $flashMessage) : ?>
                        <div class="alert alert-<?= htmlspecialchars($flashType) ?> py-1 px-2 small" role="alert"><?= htmlspecialchars($flashMessage) ?></div>
                    <?php endif; ?>
                    <div class="small text-body-secondary text-uppercase fw-semibold mb-2">Assigned Admin<?= count($assignedPeople) > 1 ? 's' : '' ?></div>
                    <?php foreach ($assignedPeople as $ap) : ?>
                        <div class="d-flex align-items-center gap-3 mb-2">
                            <?php if (!empty($ap['profile_image'])) : ?>
                                <img src="<?= APP_BASE_PATH ?>/profile-image.php?id=<?= urlencode($ap['idir']) ?>" alt="" class="rounded-circle" width="40" height="40" style="object-fit: cover;">
                            <?php else : ?>
                                <?= profilePlaceholder(displayName($ap), 40) ?>
                            <?php endif; ?>
                            <div class="flex-grow-1">
                                <a href="person.php?id=<?= urlencode($ap['idir']) ?>" class="text-decoration-none fw-semibold"><?= htmlspecialchars(displayName($ap)) ?></a>
                                <?php if ($ap['title']) : ?>
                                    <div class="text-body-secondary small"><?= htmlspecialchars($ap['title']) ?></div>
                                <?php endif; ?>
                            </div>
                            <?php if (isAdmin()) : ?>
                            <form method="post" class="d-inline"
                                    hx-post="<?= APP_BASE_PATH ?>/class.php?id=<?= urlencode($classId) ?>" hx-target="#assigned-admin-section" hx-swap="outerHTML">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCSRFToken()) ?>">
                                <input type="hidden" name="action" value="remove_assigned">
                                <input type="hidden" name="assigned_idir" value="<?= htmlspecialchars($ap['idir']) ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-1 border-0" aria-label="Remove"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
                            </form>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                    <?php $addChange = 'Change'; ?>
                    <?php if (empty($assignedPeople)) : ?>
                        <?php $addChange = 'Add'; ?>
                        <p class="text-body-secondary small mb-2">No admin assigned.</p>
                    <?php endif; ?>
                    <?php if (isAdmin()) : ?>
                    <form method="post" class="mt-2"
                            hx-post="<?= APP_BASE_PATH ?>/class.php?id=<?= urlencode($classId) ?>" hx-target="#assigned-admin-section" hx-swap="outerHTML">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCSRFToken()) ?>">
                        <input type="hidden" name="action" value="add_assigned">
                        <?= peoplePickerField($db, [
                            'name' => 'assigned_person',
                            'scope' => 'active',
                            'label' => "$addChange admin",
                            'placeholder' => 'Type a name or IDIR…',
                        ]) ?>
                    </form>
                    <?php endif; ?>
                </div>
                <?php if ($isAdminFragment) {
                    exit;
                } ?>
                    
                <?php if ($requestedByPerson || $modifiedByPerson) : ?>
                    <!-- Requested By -->
                    <?php if ($requestedByPerson) : ?>
                        <div class="small text-body-secondary text-uppercase fw-semibold my-2">Requested<?= !empty($class['requested']) ? ' ' . date('M j, Y', strtotime($class['requested'])) : '' ?></div>
                        <div class="d-flex align-items-center gap-3">
                            <?php if (!empty($requestedByPerson['profile_image'])) : ?>
                                <img src="<?= APP_BASE_PATH ?>/profile-image.php?id=<?= urlencode($requestedByPerson['idir']) ?>" alt="" class="rounded-circle" width="40" height="40" style="object-fit: cover;">
                            <?php else : ?>
                                <?= profilePlaceholder(displayName($requestedByPerson), 40) ?>
                            <?php endif; ?>
                            <div>
                                <a href="person.php?id=<?= urlencode($requestedByPerson['idir']) ?>" class="text-decoration-none fw-semibold"><?= htmlspecialchars(displayName($requestedByPerson)) ?></a>
                                <?php if ($requestedByPerson['title']) : ?>
                                    <div class="text-body-secondary small"><?= htmlspecialchars($requestedByPerson['title']) ?></div>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endif; ?>
                    <!-- Modified By -->
                    <?php if ($modifiedByPerson) : ?>
                        <div class="small text-body-secondary text-uppercase fw-semibold my-2">Modified<?= !empty($class['modified']) ? ' ' . date('M j, Y', strtotime($class['modified'])) : '' ?></div>
                        <div class="d-flex align-items-center gap-3">
                            <?php if (!empty($modifiedByPerson['profile_image'])) : ?>
                                <img src="<?= APP_BASE_PATH ?>/profile-image.php?id=<?= urlencode($modifiedByPerson['idir']) ?>" alt="" class="rounded-circle" width="40" height="40" style="object-fit: cover;">
                            <?php else : ?>
                                <?= profilePlaceholder(displayName($modifiedByPerson), 40) ?>
                            <?php endif; ?>
                            <div>
                                <a href="person.php?id=<?= urlencode($modifiedByPerson['idir']) ?>" class="text-decoration-none fw-semibold"><?= htmlspecialchars(displayName($modifiedByPerson)) ?></a>
                                <?php if ($modifiedByPerson['title']) : ?>
                                    <div class="text-body-secondary small"><?= htmlspecialchars($modifiedByPerson['title']) ?></div>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endif; ?>
                
                <?php endif; ?>
                

            </div>

            <!-- Main Content -->
            <div class="col p-4">
                <div class="row">
                <div class="col-md-8">
                <?php if ($flashMessage) : ?>
                    <div class="alert alert-<?= htmlspecialchars($flashType) ?> mb-3" role="alert">
                        <?= htmlspecialchars($flashMessage) ?>
                    </div>
                <?php endif; ?>
                <nav aria-label="breadcrumb" class="mb-3">
                    <ol class="breadcrumb mb-0 small">
                        <li class="breadcrumb-item"><a href="classes.php" class="text-decoration-none">Classes</a></li>
                        <li class="breadcrumb-item"><a href="course.php?id=<?= urlencode($class['course_id']) ?>" class="text-decoration-none"><?= htmlspecialchars($class['course_short'] ?: $class['course_name']) ?></a></li>
                        <li class="breadcrumb-item active" aria-current="page">Class offering detail</li>
                    </ol>
                </nav>
                <div class="d-flex justify-content-between align-items-start mb-3">
                    <h1 class="h4 mb-0"><?= htmlspecialchars($class['course_name']) ?><?= docInfoIcon('docs/guides/classes.md', 'About classes') ?></h1>
                </div>

                <?php if ($isCancelled) : ?>
                <div class="alert alert-danger d-flex align-items-center mb-3 py-2" role="status">
                    <i class="bi bi-x-circle me-2 fs-5" aria-hidden="true"></i>
                    <span>This class was cancelled.</span>
                </div>
                <?php elseif ($isPast) : ?>
                <div class="alert alert-secondary d-flex align-items-center mb-3 py-2" role="status">
                    <i class="bi bi-clock-history me-2 fs-5" aria-hidden="true"></i>
                    <span>This class took place on <?= date('F j, Y', strtotime($class['start_date'])) ?>.</span>
                </div>
                <?php endif; ?>

                <div class="card mb-4 <?= $isPast ? '' : 'border-primary-subtle' ?>">
                    <div class="card-body p-4">
                        <div class="d-flex align-items-center gap-4">
                            <div class="<?= $isPast ? 'text-body-secondary' : 'text-primary' ?>" style="font-size: 3rem;">
                                <i class="bi bi-calendar-event" aria-hidden="true"></i>
                            </div>
                            <div class="flex-grow-1">
                                <div class="text-body-secondary text-uppercase fw-semibold mb-1"><?= htmlspecialchars($class['delivery_method'] ?? 'Class') ?> offering <?= $isPast ? 'on' : 'scheduled for' ?></div>
                                <h2 class="h4 mb-1">
                                    <?= $class['start_date'] ? date('l, F j, Y', strtotime($class['start_date'])) : 'TBD' ?>
                                </h2>
                                <?php if ($class['end_date'] && $class['end_date'] !== $class['start_date']) : ?>
                                    <div class="text-body-secondary mb-1">through <?= date('l, F j, Y', strtotime($class['end_date'])) ?></div>
                                <?php endif; ?>
                                <div class="fs-6 mt-2">
                                    <?= htmlspecialchars($class['times'] ?? ($class['start_time'] . ' - ' . $class['end_time'])) ?>
                                </div>
                                <?php
                                // A single action row: webinar / evaluation / pre-work / post-work.
                                // Pre/post-work (courses.pre_work/post_work) are stored as URLs; render
                                // only the ones that are real links — imported junk ("none", "N/A",
                                // "TBD") is skipped, never shown as text.
                                $preWorkUrl  = isSafeExternalUrl(trim((string)($class['pre_work']  ?? ''))) ? trim((string)$class['pre_work'])  : '';
                                $postWorkUrl = isSafeExternalUrl(trim((string)($class['post_work'] ?? ''))) ? trim((string)$class['post_work']) : '';
                                ?>
                                <?php if ($class['webinar_link'] || $surveyFormUrl || $preWorkUrl || $postWorkUrl) : ?>
                                <div class="mt-3 d-flex flex-wrap gap-1 align-items-center">
                                    <?php if ($class['webinar_link']) : ?>
                                        <a href="<?= htmlspecialchars($class['webinar_link']) ?>" target="_blank" rel="noopener" class="btn btn-outline-primary">
                                            <i class="bi bi-camera-video me-1" aria-hidden="true"></i>Join Webinar
                                        </a>
                                        <copy-text copy-value="<?= htmlspecialchars($class['webinar_link']) ?>" aria-label="Copy webinar link"></copy-text>
                                    <?php endif; ?>
                                    <?php if ($surveyFormUrl) : ?>
                                        <a href="<?= htmlspecialchars($surveyFormUrl) ?>" target="_blank" rel="noopener" class="btn btn-outline-success">
                                            <i class="bi bi-clipboard2-data me-1" aria-hidden="true"></i>Evaluation Form
                                        </a>
                                        <copy-text copy-value="<?= htmlspecialchars($surveyFormUrl) ?>" aria-label="Copy survey form link"></copy-text>
                                    <?php endif; ?>
                                    <?php if ($preWorkUrl) : ?>
                                        <a href="<?= htmlspecialchars($preWorkUrl) ?>" target="_blank" rel="noopener" class="btn btn-outline-primary">
                                            <i class="bi bi-journal-arrow-up me-1" aria-hidden="true"></i>Pre-work
                                        </a>
                                        <copy-text copy-value="<?= htmlspecialchars($preWorkUrl) ?>" aria-label="Copy pre-work link"></copy-text>
                                    <?php endif; ?>
                                    <?php if ($postWorkUrl) : ?>
                                        <a href="<?= htmlspecialchars($postWorkUrl) ?>" target="_blank" rel="noopener" class="btn btn-outline-primary">
                                            <i class="bi bi-journal-check me-1" aria-hidden="true"></i>Post-work
                                        </a>
                                        <copy-text copy-value="<?= htmlspecialchars($postWorkUrl) ?>" aria-label="Copy post-work link"></copy-text>
                                    <?php endif; ?>
                                </div>
                                <?php endif; ?>
                                <?php if ($classSurveyCount > 0 && $classSurveyId) : ?>
                                <div class="mt-3">
                                    <a href="<?= APP_BASE_PATH ?>/course.php?id=<?= urlencode($class['course_id']) ?>&tab=survey&sv_class=<?= urlencode($class['item_code'] ?? $classId) ?>" class="text-decoration-none">
                                        <i class="bi bi-bar-chart me-1" aria-hidden="true"></i><?= $classSurveyCount ?> survey response<?= $classSurveyCount !== 1 ? 's' : '' ?> — view report
                                    </a>
                                </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>

                <?php if ($class['venue_name_live']) : ?>
                <div class="mb-4 p-3 bg-body-tertiary rounded">
                    <h2 class="h6 text-body-secondary text-uppercase mb-2">Venue</h2>
                    <div class="mb-1"><strong><?= htmlspecialchars($class['venue_name_live']) ?></strong></div>
                    <?php if ($class['address']) : ?>
                    <div class="text-body-secondary small mb-1">
                        <?= htmlspecialchars($class['address']) ?><br>
                        <?= htmlspecialchars($class['city'] ?? '') ?>, <?= htmlspecialchars($class['state_province'] ?? '') ?> <?= htmlspecialchars($class['zip_postal'] ?? '') ?>
                    </div>
                    <?php endif; ?>
                    <?php if ($class['contact_name']) : ?>
                    <div class="small mt-2">
                        <?= htmlspecialchars($class['contact_name']) ?>
                        <?php if ($class['business_phone']) : ?>
                        <br><?= htmlspecialchars($class['business_phone']) ?>
                        <?php endif; ?>
                        <?php if ($class['venue_email_live']) : ?>
                        <br><a href="mailto:<?= htmlspecialchars($class['venue_email_live']) ?>"><?= htmlspecialchars($class['venue_email_live']) ?></a>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                </div>
                <?php endif; ?>

                <?php if ($isPeopleFragment) {
                    ob_end_clean();
                    // Announce the change to assistive tech (the swap doesn't move focus).
                    htmxAnnounce($flashMessage ?: 'People list updated.');
                } ?>
                <div id="class-people-section">
                <?php if ($isPeopleFragment && $flashMessage) : ?>
                <div class="alert alert-<?= htmlspecialchars($flashType) ?> py-1 px-2 small" role="alert"><?= htmlspecialchars($flashMessage) ?></div>
                <?php endif; ?>
                <div class="row g-3 mb-4">
                    <!-- Facilitators -->
                    <div class="col-md-6">
                        <div class="p-3 bg-body-tertiary rounded h-100">
                            <div class="small text-body-secondary text-uppercase fw-semibold mb-2">Facilitator<?= count($facilitatorPeople) > 1 ? 's' : '' ?></div>
                            <?php foreach ($facilitatorPeople as $fp) : ?>
                            <div class="d-flex align-items-center gap-3 mb-2">
                                <?php if (!empty($fp['profile_image'])) : ?>
                                    <img src="<?= APP_BASE_PATH ?>/profile-image.php?id=<?= urlencode($fp['idir']) ?>" alt="" class="rounded-circle" width="40" height="40" style="object-fit: cover;">
                                <?php else : ?>
                                    <?= profilePlaceholder(displayName($fp), 40) ?>
                                <?php endif; ?>
                                <div class="flex-grow-1">
                                    <a href="person.php?id=<?= urlencode($fp['idir']) ?>" class="text-decoration-none fw-semibold"><?= htmlspecialchars(displayName($fp)) ?></a>
                                    <?php if ($fp['title']) : ?>
                                        <div class="text-body-secondary small"><?= htmlspecialchars($fp['title']) ?></div>
                                    <?php endif; ?>
                                </div>
                                <form method="post" class="d-inline"
                                      hx-post="<?= APP_BASE_PATH ?>/class.php?id=<?= urlencode($classId) ?>" hx-target="#class-people-section" hx-swap="outerHTML">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCSRFToken()) ?>">
                                    <input type="hidden" name="action" value="remove_facilitator">
                                    <input type="hidden" name="facilitator_idir" value="<?= htmlspecialchars($fp['idir']) ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-1 border-0" aria-label="Remove"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
                                </form>
                            </div>
                            <?php endforeach; ?>
                            <?php if (empty($facilitatorPeople)) : ?>
                                <p class="text-body-secondary small mb-2">No facilitator assigned.</p>
                            <?php endif; ?>
                            <form method="post" class="mt-2"
                                  hx-post="<?= APP_BASE_PATH ?>/class.php?id=<?= urlencode($classId) ?>" hx-target="#class-people-section" hx-swap="outerHTML">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCSRFToken()) ?>">
                                <input type="hidden" name="action" value="add_facilitator">
                                <?= peoplePickerField($db, [
                                    'name' => 'facilitator_person',
                                    'scope' => 'active',
                                    'allow_external' => true,
                                    'label' => 'Add facilitator',
                                    'placeholder' => 'Type a name or IDIR…',
                                ]) ?>
                            </form>
                        </div>
                    </div>
                    <!-- Assigned Admin --> 
                    <div class="col-md-6">
                        <div class="p-3 bg-body-tertiary rounded h-100">
                            <div class="small text-body-secondary text-uppercase fw-semibold mb-2">Assigned Admin<?= count($assignedPeople) > 1 ? 's' : '' ?></div>
                            <?php foreach ($assignedPeople as $ap) : ?>
                            <div class="d-flex align-items-center gap-3 mb-2">
                                <?php if (!empty($ap['profile_image'])) : ?>
                                    <img src="<?= APP_BASE_PATH ?>/profile-image.php?id=<?= urlencode($ap['idir']) ?>" alt="" class="rounded-circle" width="40" height="40" style="object-fit: cover;">
                                <?php else : ?>
                                    <?= profilePlaceholder(displayName($ap), 40) ?>
                                <?php endif; ?>
                                <div class="flex-grow-1">
                                    <a href="person.php?id=<?= urlencode($ap['idir']) ?>" class="text-decoration-none fw-semibold"><?= htmlspecialchars(displayName($ap)) ?></a>
                                    <?php if ($ap['title']) : ?>
                                        <div class="text-body-secondary small"><?= htmlspecialchars($ap['title']) ?></div>
                                    <?php endif; ?>
                                </div>
                                <?php if (isAdmin()) : ?>
                                <form method="post" class="d-inline"
                                      hx-post="<?= APP_BASE_PATH ?>/class.php?id=<?= urlencode($classId) ?>" hx-target="#class-people-section" hx-swap="outerHTML">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCSRFToken()) ?>">
                                    <input type="hidden" name="action" value="remove_assigned">
                                    <input type="hidden" name="assigned_idir" value="<?= htmlspecialchars($ap['idir']) ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-1 border-0" aria-label="Remove"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
                                </form>
                                <?php endif; ?>
                            </div>
                            <?php endforeach; ?>
                            <?php $addChange = 'Change'; ?>
                            <?php if (empty($assignedPeople)) : ?>
                                <?php $addChange = 'Add'; ?>
                                <p class="text-body-secondary small mb-2">No admin assigned.</p>
                            <?php endif; ?>
                            <?php if (isAdmin()) : ?>
                            <form method="post" class="mt-2"
                                  hx-post="<?= APP_BASE_PATH ?>/class.php?id=<?= urlencode($classId) ?>" hx-target="#class-people-section" hx-swap="outerHTML">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCSRFToken()) ?>">
                                <input type="hidden" name="action" value="add_assigned">
                                <?= peoplePickerField($db, [
                                    'name' => 'assigned_person',
                                    'scope' => 'active',
                                    'label' => "$addChange admin",
                                    'placeholder' => 'Type a name or IDIR…',
                                ]) ?>
                            </form>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                </div><!-- /#class-people-section -->
                <?php if ($isPeopleFragment) {
                    exit;
                } ?>

                <?php if ($requestedByPerson || $modifiedByPerson) : ?>
                <div class="row g-3 mb-4">
                    <?php if ($requestedByPerson) : ?>
                    <div class="<?= $modifiedByPerson ? 'col-md-6' : 'col' ?>">
                        <div class="p-3 bg-body-tertiary rounded h-100">
                            <div class="small text-body-secondary text-uppercase fw-semibold mb-2">Requested<?= !empty($class['requested']) ? ' ' . date('M j, Y', strtotime($class['requested'])) : '' ?></div>
                            <div class="d-flex align-items-center gap-3">
                                <?php if (!empty($requestedByPerson['profile_image'])) : ?>
                                    <img src="<?= APP_BASE_PATH ?>/profile-image.php?id=<?= urlencode($requestedByPerson['idir']) ?>" alt="" class="rounded-circle" width="40" height="40" style="object-fit: cover;">
                                <?php else : ?>
                                    <?= profilePlaceholder(displayName($requestedByPerson), 40) ?>
                                <?php endif; ?>
                                <div>
                                    <a href="person.php?id=<?= urlencode($requestedByPerson['idir']) ?>" class="text-decoration-none fw-semibold"><?= htmlspecialchars(displayName($requestedByPerson)) ?></a>
                                    <?php if ($requestedByPerson['title']) : ?>
                                        <div class="text-body-secondary small"><?= htmlspecialchars($requestedByPerson['title']) ?></div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>
                    <?php if ($modifiedByPerson) : ?>
                    <div class="<?= $requestedByPerson ? 'col-md-6' : 'col' ?>">
                        <div class="p-3 bg-body-tertiary rounded h-100">
                            <div class="small text-body-secondary text-uppercase fw-semibold mb-2">Modified<?= !empty($class['modified']) ? ' ' . date('M j, Y', strtotime($class['modified'])) : '' ?></div>
                            <div class="d-flex align-items-center gap-3">
                                <?php if (!empty($modifiedByPerson['profile_image'])) : ?>
                                    <img src="<?= APP_BASE_PATH ?>/profile-image.php?id=<?= urlencode($modifiedByPerson['idir']) ?>" alt="" class="rounded-circle" width="40" height="40" style="object-fit: cover;">
                                <?php else : ?>
                                    <?= profilePlaceholder(displayName($modifiedByPerson), 40) ?>
                                <?php endif; ?>
                                <div>
                                    <a href="person.php?id=<?= urlencode($modifiedByPerson['idir']) ?>" class="text-decoration-none fw-semibold"><?= htmlspecialchars(displayName($modifiedByPerson)) ?></a>
                                    <?php if ($modifiedByPerson['title']) : ?>
                                        <div class="text-body-secondary small"><?= htmlspecialchars($modifiedByPerson['title']) ?></div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
                <?php endif; ?>

                <?php if (!empty($otherSessions)) : ?>
                <div class="mb-4">
                    <h2 class="h6 text-body-secondary text-uppercase mb-2">Other Sessions <span class="badge bg-secondary-subtle text-secondary-emphasis rounded-pill"><?= count($otherSessions) ?></span></h2>
                    <div class="list-group list-group-flush small">
                        <?php foreach ($otherSessions as $other) :
                            $otherStatusColor = match ($other['status']) {
                                'Active' => 'success',
                                'Cancelled', 'Inactive' => 'danger',
                                'Closed' => 'secondary',
                                default => 'warning',
                            };
    ?>
                        <a href="class.php?id=<?= urlencode($other['class_id']) ?>" class="list-group-item list-group-item-action d-flex justify-content-between align-items-center py-2">
                            <div>
                                <?= $other['start_date'] ? date('M j, Y', strtotime($other['start_date'])) : 'TBD' ?>
                                <?php if ($other['venue_name'] || $other['city']) : ?>
                                    <span class="text-body-secondary">— <?= htmlspecialchars($other['city'] ?: $other['venue_name']) ?></span>
                                <?php endif; ?>
                            </div>
                            <span class="badge bg-<?= $otherStatusColor ?>-subtle text-<?= $otherStatusColor ?>-emphasis"><?= htmlspecialchars($other['status']) ?></span>
                        </a>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>

                </div>

                <div class="col-md-4">
                        
                        <!-- Request Notes -->
                        <?php if ($class['request_notes']) : ?>
                            <div class="card mb-3">
                                <div class="card-header">
                                    <h2 class="h6 mb-0">Request Notes</h2>
                                    <div class="text-body-secondary small">Notes from initial submission.</div>
                                </div>
                                <div class="card-body small" data-show="120">
                                    <div id="request-notes">
                                        <?= nl2br(htmlspecialchars($class['request_notes'])) ?>
                                    </div>
                                </div>
                            </div>
                            <hr>
                        <?php endif; ?>

                        <!-- Notes -->
                        <h2 class="h6 text-body-secondary text-uppercase mb-2">Notes
                            <?php if (count($notes) > 0) : ?>
                                <span class="badge bg-secondary-subtle text-secondary-emphasis"><?= count($notes) ?></span>
                            <?php endif; ?>
                        </h2>

                        <details class="mb-2">
                            <summary class="btn btn-sm btn-outline-success w-100">Add a note</summary>
                            <div class="p-2 mt-2 border rounded">
                                <form method="post" action="class.php?id=<?= urlencode($classId) ?>">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCSRFToken()) ?>">
                                    <input type="hidden" name="action" value="create_note">
                                    <div class="mb-2">
                                        <label for="note-text" class="form-label visually-hidden">Note</label>
                                        <textarea name="Note" id="note-text" class="form-control form-control-sm" rows="3" placeholder="Write a note..." data-easymde data-easymde-min-height="100px"></textarea>
                                    </div>
                                    <button type="submit" class="btn btn-sm btn-success w-100">Add Note</button>
                                </form>
                            </div>
                        </details>

                        <?php foreach ($notes as $note) : ?>
                        <div class="mb-2 p-2 bg-body-secondary rounded small">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <strong><?= htmlspecialchars($note['noted_by_idir'] ?: 'Note') ?></strong>
                                <?php if (isAdmin()) : ?>
                                <form method="post" action="class.php?id=<?= urlencode($classId) ?>">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCSRFToken()) ?>">
                                    <input type="hidden" name="action" value="delete_note">
                                    <input type="hidden" name="noteID" value="<?= htmlspecialchars($note['id']) ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-1 border-0" aria-label="Delete note">
                                        <i class="bi bi-trash"></i>
                                    </button>
                                </form>
                                <?php endif; ?>
                            </div>
                            <div class="text-body-secondary"><?= $parsedown->text($note['note'] ?? '') ?></div>
                            <div class="text-body-tertiary mt-1" style="font-size: 0.75rem;">
                                <?= $note['date'] ? date('M j, Y g:ia', strtotime($note['date'])) : '' ?>
                            </div>
                        </div>
                        <?php endforeach; ?>

                        <?php if (count($notes) === 0) : ?>
                        <p class="text-body-secondary small mb-0">No notes yet.</p>
                        <?php endif; ?>
                    </div>
                </div>

            </div>
        </div>
    </div>
<script type="module">
    import { applyShowHide } from './assets/js/text-utils.js';
    applyShowHide();
</script>
<script type="module" src="./assets/js/copy-text.js"></script>
<?php include 'includes/easymde.php'; ?>
<?php include 'includes/footer.php'; ?>
