<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';
require_once __DIR__ . '/includes/Parsedown.php';

// Require authentication to view class details
requireAuth();

$classId = $_GET['id'] ?? 0;

if (!$classId) {
    header('Location: classes.php');
    exit;
}

$authUser = getCurrentUser();
$userIdir = $authUser['IDIR'] ?? '';
$flashMessage = '';
$flashType = '';

// Handle POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCSRFToken($_POST['csrf_token'] ?? '')) {
    $action = $_POST['action'] ?? '';

    if ($action === 'create_sr') {
        $requestType = $_POST['RequestType'] ?? '';
        $request = sanitizeText($_POST['Request'] ?? '');
        $scheduled = $_POST['Scheduled'] ?? '';
        $allowedTypes = ['Cancel', 'Date', 'Venue', 'Other'];

        if ($request && in_array($requestType, $allowedTypes, true)) {
            // Fetch class details for the SR record
            $clsStmt = $db->prepare("
                SELECT cl.ClassID, c.CourseName, cl.StartDate, v.City
                FROM classes cl
                JOIN courses c ON cl.CourseID = c.CourseID
                LEFT JOIN venues v ON cl.VenueID = v.VenueID
                WHERE cl.ClassID = ?
            ");
            $clsStmt->execute([$classId]);
            $clsInfo = $clsStmt->fetch();

            if ($clsInfo) {
                $creqId = date('Ymd-His');
                $stmt = $db->prepare("
                    INSERT INTO classes_changes
                        (creqID, ClassID, CourseName, StartDate, City, DateRequested,
                         RequestedBy, Status, CompletedBy, CompletedDate, Request,
                         RequestType, Response, Scheduled)
                    VALUES (?, ?, ?, ?, ?, datetime('now', 'localtime'), ?, 'Pending', '', '', ?, ?, '', ?)
                ");
                $stmt->execute([
                    $creqId,
                    $classId,
                    $clsInfo['CourseName'],
                    $clsInfo['StartDate'] ?? '',
                    $clsInfo['City'] ?? '',
                    $userIdir,
                    $request,
                    $requestType,
                    $scheduled,
                ]);
                $flashMessage = 'Service request submitted.';
                $flashType = 'success';
            }
        }
    } elseif ($action === 'create_note') {
        $noteText = sanitizeText($_POST['Note'] ?? '');

        if ($noteText) {
            $noteId = $userIdir . '-' . date('Ymd-His');
            $stmt = $db->prepare("
                INSERT INTO classes_notes (creqID, ClassID, Date, NotedBy, Note)
                VALUES (?, ?, datetime('now', 'localtime'), ?, ?)
            ");
            $stmt->execute([$noteId, $classId, $userIdir, $noteText]);
            $flashMessage = 'Note added.';
            $flashType = 'success';
        }
    } elseif ($action === 'delete_sr' && isSuperUser()) {
        $reqId = $_POST['reqID'] ?? '';
        if ($reqId) {
            $stmt = $db->prepare("DELETE FROM classes_changes WHERE creqID = ? AND ClassID = ?");
            $stmt->execute([$reqId, $classId]);
            $flashMessage = 'Service request deleted.';
            $flashType = 'warning';
        }
    } elseif ($action === 'complete_sr' && isSuperUser()) {
        $reqId = $_POST['reqID'] ?? '';
        $response = sanitizeText($_POST['Response'] ?? '');
        if ($reqId) {
            $stmt = $db->prepare("
                UPDATE classes_changes
                SET Status = 'Completed', CompletedBy = ?, CompletedDate = datetime('now', 'localtime'), Response = ?
                WHERE creqID = ? AND ClassID = ?
            ");
            $stmt->execute([$userIdir, $response, $reqId, $classId]);
            $flashMessage = 'Service request marked complete.';
            $flashType = 'success';
        }
    } elseif ($action === 'add_facilitator' && isAdmin()) {
        $addIdir = trim($_POST['facilitator_idir'] ?? '');
        if ($addIdir) {
            $cur = $db->prepare("SELECT Facilitating FROM classes WHERE ClassID = ?");
            $cur->execute([$classId]);
            $existing = trim($cur->fetchColumn() ?: '');
            $idirs = $existing ? preg_split('/[\s,]+/', $existing) : [];
            if (!in_array($addIdir, $idirs)) {
                $idirs[] = $addIdir;
                $db->prepare("UPDATE classes SET Facilitating = ? WHERE ClassID = ?")->execute([implode(' ', $idirs), $classId]);
            }
            $flashMessage = 'Facilitator added.';
            $flashType = 'success';
        }
    } elseif ($action === 'remove_facilitator' && isAdmin()) {
        $removeIdir = trim($_POST['facilitator_idir'] ?? '');
        if ($removeIdir) {
            $cur = $db->prepare("SELECT Facilitating FROM classes WHERE ClassID = ?");
            $cur->execute([$classId]);
            $existing = trim($cur->fetchColumn() ?: '');
            $idirs = array_filter(preg_split('/[\s,]+/', $existing), fn($i) => $i !== $removeIdir);
            $db->prepare("UPDATE classes SET Facilitating = ? WHERE ClassID = ?")->execute([implode(' ', $idirs) ?: null, $classId]);
            $flashMessage = 'Facilitator removed.';
            $flashType = 'warning';
        }
    } elseif ($action === 'add_assigned' && isAdmin()) {
        $addIdir = trim($_POST['assigned_idir'] ?? '');
        if ($addIdir) {
            $cur = $db->prepare("SELECT Assigned FROM classes WHERE ClassID = ?");
            $cur->execute([$classId]);
            $existing = trim($cur->fetchColumn() ?: '');
            $idirs = ($existing && $existing !== 'Unassigned') ? preg_split('/[\s,]+/', $existing) : [];
            if (!in_array($addIdir, $idirs)) {
                $idirs[] = $addIdir;
                $db->prepare("UPDATE classes SET Assigned = ? WHERE ClassID = ?")->execute([implode(' ', $idirs), $classId]);
            }
            $flashMessage = 'Admin assigned.';
            $flashType = 'success';
        }
    } elseif ($action === 'remove_assigned' && isAdmin()) {
        $removeIdir = trim($_POST['assigned_idir'] ?? '');
        if ($removeIdir) {
            $cur = $db->prepare("SELECT Assigned FROM classes WHERE ClassID = ?");
            $cur->execute([$classId]);
            $existing = trim($cur->fetchColumn() ?: '');
            $idirs = array_filter(preg_split('/[\s,]+/', $existing), fn($i) => $i !== $removeIdir);
            $db->prepare("UPDATE classes SET Assigned = ? WHERE ClassID = ?")->execute([implode(' ', $idirs) ?: null, $classId]);
            $flashMessage = 'Admin removed.';
            $flashType = 'warning';
        }
    } elseif ($action === 'delete_note' && isAdmin()) {
        $noteId = $_POST['noteID'] ?? '';
        if ($noteId) {
            $stmt = $db->prepare("DELETE FROM classes_notes WHERE creqID = ? AND ClassID = ?");
            $stmt->execute([$noteId, $classId]);
            $flashMessage = 'Note deleted.';
            $flashType = 'warning';
        }
    }

    // Redirect to prevent form resubmission
    $redirect = 'class.php?id=' . urlencode($classId);
    if ($flashMessage) {
        $redirect .= '&msg=' . urlencode($flashMessage) . '&msgtype=' . urlencode($flashType);
    }
    header('Location: ' . $redirect);
    exit;
}

// Pick up flash message from redirect or session
if (isset($_GET['msg'])) {
    $flashMessage = $_GET['msg'];
    $flashType = $_GET['msgtype'] ?? 'info';
} elseif (isset($_SESSION['settings_message'])) {
    $flashMessage = $_SESSION['settings_message'];
    $flashType = $_SESSION['settings_message_type'] ?? 'info';
    unset($_SESSION['settings_message'], $_SESSION['settings_message_type']);
}

// Get class details
$classStmt = $db->prepare("
    SELECT
        cl.*,
        c.CourseName,
        c.CourseShort,
        c.CourseDescription,
        c.Prerequisites,
        c.ClassDays,
        c.StartTime as CourseStartTime,
        c.EndTime as CourseEndTime,
        c.CHEFSFormID,
        v.VenueName,
        v.ContactName,
        v.BusinessPhone,
        v.Address,
        v.City,
        v.StateProvince,
        v.ZIPPostal,
        v.email as VenueEmail
    FROM classes cl
    JOIN courses c ON cl.CourseID = c.CourseID
    LEFT JOIN venues v ON cl.VenueID = v.VenueID
    WHERE cl.ClassID = :id
");
$classStmt->execute([':id' => $classId]);
$class = $classStmt->fetch();

if (!$class) {
    header('Location: classes.php');
    exit;
}

// Get facilitators — the Facilitating field can contain space-separated IDIRs
$facilitatorPeople = [];
if (!empty($class['Facilitating'])) {
    $facilIdirs = preg_split('/[\s,]+/', trim($class['Facilitating']));
    $facilIdirs = array_filter($facilIdirs);
    if (!empty($facilIdirs)) {
        $fpPlaceholders = implode(',', array_fill(0, count($facilIdirs), '?'));
        $fpStmt = $db->prepare("SELECT IDIR, Name, preferred_name, last_name, Title, Email, profile_image FROM people WHERE IDIR IN ($fpPlaceholders)");
        $fpStmt->execute($facilIdirs);
        $facilitatorPeople = $fpStmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
$assignedPeople = [];
if (!empty($class['Assigned']) && $class['Assigned'] !== 'Unassigned') {
    $assignedIdirs = array_filter(preg_split('/[\s,]+/', trim($class['Assigned'])));
    if (!empty($assignedIdirs)) {
        $apPlaceholders = implode(',', array_fill(0, count($assignedIdirs), '?'));
        $apStmt = $db->prepare("SELECT IDIR, Name, preferred_name, last_name, Title, Email, profile_image FROM people WHERE IDIR IN ($apPlaceholders)");
        $apStmt->execute($assignedIdirs);
        $assignedPeople = $apStmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

// Look up requested by and modified by
$requestedByPerson = null;
if (!empty($class['RequestedBy'])) {
    $rbStmt = $db->prepare("SELECT IDIR, Name, preferred_name, last_name, Title, profile_image FROM people WHERE IDIR = ?");
    $rbStmt->execute([$class['RequestedBy']]);
    $requestedByPerson = $rbStmt->fetch(PDO::FETCH_ASSOC);
}
$modifiedByPerson = null;
if (!empty($class['ModifiedBy'])) {
    $mbStmt = $db->prepare("SELECT IDIR, Name, preferred_name, last_name, Title, profile_image FROM people WHERE IDIR = ?");
    $mbStmt->execute([$class['ModifiedBy']]);
    $modifiedByPerson = $mbStmt->fetch(PDO::FETCH_ASSOC);
}

// Other sessions with the same item code
$otherSessions = [];
if (!empty($class['ItemCode'])) {
    $otherStmt = $db->prepare("
        SELECT cl.ClassID, cl.StartDate, cl.EndDate, cl.Status, v.VenueName, v.City
        FROM classes cl
        LEFT JOIN venues v ON cl.VenueID = v.VenueID
        WHERE cl.ItemCode = :itemCode AND cl.ClassID != :classId
        ORDER BY cl.StartDate DESC
    ");
    $otherStmt->execute([':itemCode' => $class['ItemCode'], ':classId' => $classId]);
    $otherSessions = $otherStmt->fetchAll();
}

// Get class changes/notes
$changesStmt = $db->prepare("
    SELECT *
    FROM classes_changes
    WHERE ClassID = :classId
    ORDER BY DateRequested DESC
");
$changesStmt->execute([':classId' => $classId]);
$changes = $changesStmt->fetchAll();

$notesStmt = $db->prepare("
    SELECT *
    FROM classes_notes
    WHERE ClassID = :classId
    ORDER BY Date DESC
");
$notesStmt->execute([':classId' => $classId]);
$notes = $notesStmt->fetchAll();

// Separate pending and completed SRs
$pendingChanges = array_filter($changes, fn($c) => ($c['Status'] ?? '') === 'Pending');
$completedChanges = array_filter($changes, fn($c) => ($c['Status'] ?? '') !== 'Pending');

// Is this class in the past?
$isPast = !empty($class['EndDate']) && strtotime($class['EndDate']) < strtotime('today');
$isCancelled = $class['Status'] === 'Inactive' || $class['Status'] === 'Cancelled';
$classStatus = (string)($class['Status'] ?? '');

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
if (!empty($class['CHEFSFormID'])) {
    $surveyFormUrl = 'https://submit.digital.gov.bc.ca/app/form/submit?f=' . urlencode($class['CHEFSFormID'])
        . '&classCode=' . urlencode($class['ItemCode'] ?? $classId);
}

// Enrollment percentage
$percentage = 0;
$progressClass = 'bg-success';
if ($class['MaxEnroll'] && $class['Enrolled']) {
    $percentage = ($class['Enrolled'] / $class['MaxEnroll']) * 100;
    $progressClass = $percentage >= 90 ? 'bg-danger' : ($percentage >= 75 ? 'bg-warning' : 'bg-success');
}

// Check for survey responses for this class
$classSurveyCount = 0;
$classSurveyId = null;
if (!empty($class['CHEFSFormID'])) {
    try {
        require_once __DIR__ . '/includes/surveys_db.php';
        $svDb = getSurveysDb();
        $svStmt = $svDb->prepare("SELECT s.id, COUNT(r.id) as cnt FROM surveys s LEFT JOIN responses r ON r.survey_id = s.id AND r.class_code = ? WHERE s.form_id = ? GROUP BY s.id");
        $svStmt->execute([$class['ItemCode'] ?? $classId, $class['CHEFSFormID']]);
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
$page_title = htmlspecialchars($class['CourseName']) . ' — Class Details';
include 'includes/header.php';
?>
    <div class="container-fluid">
        <div class="row">
            <!-- Sidebar -->
            <div class="col-md-3 bg-body-tertiary border-end p-4" style="min-height: 100vh;">
                <?php if ($statusPanel !== null) : ?>
                <div class="p-3 rounded border border-2 <?= $statusPanel['card'] ?> mb-3 shadow-sm">
                    <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                        <h2 class="h6 text-uppercase mb-0">Class Status</h2>
                        <span class="badge <?= $statusPanel['badge'] ?>"><?= htmlspecialchars($classStatus) ?></span>
                    </div>
                    <p class="fw-semibold mb-1"><?= htmlspecialchars($statusPanel['headline']) ?></p>
                    <p class="small mb-0"><?= htmlspecialchars($statusPanel['detail']) ?></p>
                </div>
                <?php endif; ?>

                <!-- Enrollment -->
                <div class="p-3 bg-body-secondary rounded mb-3">
                    <h2 class="h6 text-body-secondary text-uppercase mb-2">Enrollment</h2>
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <span>Enrolled</span>
                        <strong><?= $class['Enrolled'] ?? 0 ?> / <?= $class['MaxEnroll'] ?? 'N/A' ?></strong>
                    </div>
                    <?php if ($class['MaxEnroll'] && $class['Enrolled']) : ?>
                    <div class="progress mb-2" style="height: 6px;" role="progressbar"
                         aria-label="Enrollment" aria-valuenow="<?= (int)$class['Enrolled'] ?>"
                         aria-valuemin="0" aria-valuemax="<?= (int)$class['MaxEnroll'] ?>">
                        <div class="progress-bar <?= $progressClass ?>" style="width: <?= min(100, $percentage) ?>%"></div>
                    </div>
                    <?php endif; ?>
                    <div class="row text-center g-2">
                        <div class="col-3"><small class="text-body-secondary">Min</small><br><strong><?= $class['MinEnroll'] ?? 'N/A' ?></strong></div>
                        <div class="col-3"><small class="text-body-secondary">Wait</small><br><strong class="<?= ($class['Waitlisted'] ?? 0) > 0 ? 'text-warning' : '' ?>"><?= $class['Waitlisted'] ?? 0 ?></strong></div>
                        <div class="col-3"><small class="text-body-secondary">Rsrvd</small><br><strong><?= $class['ReservedSeats'] ?? 0 ?></strong></div>
                        <div class="col-3"><small class="text-body-secondary">Pndg</small><br><strong><?= $class['PendingApproval'] ?? 0 ?></strong></div>
                    </div>
                </div>

                <!-- Class Details -->
                <div class="small mb-3">
                    <table class="table table-sm table-borderless mb-0">
                        <tbody>
                            <?php if ($class['Status']) : ?>
                            <tr>
                                <td class="text-body-secondary ps-0">Status</td>
                                <td class="text-end pe-0"><span class="badge bg-<?= $statusColour ?>"><?= htmlspecialchars($class['Status']) ?></span></td>
                            </tr>
                            <?php endif; ?>
                            <?php if ($class['ItemCode']) : ?>
                            <tr>
                                <td class="text-body-secondary ps-0">Item Code</td>
                                <td class="text-end pe-0">
                                    <code><?= htmlspecialchars($class['ItemCode']) ?></code>
                                    <button type="button" class="btn btn-sm btn-link p-0 ms-1 text-body-secondary copy-btn" data-copy="<?= htmlspecialchars($class['ItemCode']) ?>" aria-label="Copy item code"><i class="bi bi-clipboard" aria-hidden="true"></i></button>
                                </td>
                            </tr>
                            <?php endif; ?>
                            <tr>
                                <td class="text-body-secondary ps-0">Delivery</td>
                                <td class="text-end pe-0"><?= htmlspecialchars($class['DeliveryMethod'] ?? 'N/A') ?></td>
                            </tr>
                            <tr>
                                <td class="text-body-secondary ps-0">Duration</td>
                                <td class="text-end pe-0"><?= htmlspecialchars($class['CourseDays'] ?? $class['ClassDays'] ?? 'N/A') ?> day(s)</td>
                            </tr>
                            <tr>
                                <td class="text-body-secondary ps-0">Time</td>
                                <td class="text-end pe-0"><?= htmlspecialchars($class['Times'] ?? ($class['StartTime'] . ' - ' . $class['EndTime'])) ?></td>
                            </tr>
                            <?php if ($class['Dedicated'] === 'Dedicated') : ?>
                            <tr>
                                <td class="text-body-secondary ps-0">Type</td>
                                <td class="text-end pe-0"><span class="badge bg-warning text-dark">Dedicated</span></td>
                            </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <!-- Service Requests -->
                <h2 class="h6 text-body-secondary text-uppercase mb-2">Service Requests
                    <?php if (count($pendingChanges) > 0) : ?>
                        <span class="badge bg-warning text-dark"><?= count($pendingChanges) ?></span>
                    <?php endif; ?>
                </h2>

                <?php
                $isActiveClass = $class['Status'] === 'Active';
                $isRequestedClass = $class['Status'] === 'Requested';
                ?>
                <?php if ($class['Status'] !== 'Inactive') : ?>
                <details class="mb-2" id="sr-form-details">
                    <summary class="btn btn-sm btn-outline-success w-100">New service request</summary>
                    <div class="p-2 mt-2 border rounded">
                        <p class="small text-body-secondary mb-2">What would you like to change?</p>
                        <form method="post" action="class.php?id=<?= urlencode($classId) ?>" id="sr-form">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCSRFToken()) ?>">
                            <input type="hidden" name="action" value="create_sr">

                            <fieldset class="mb-2">
                                <legend class="visually-hidden">Request type</legend>
                                <div class="form-check">
                                    <input class="form-check-input sr-type-radio" type="radio" name="RequestType" id="sr-cancel" value="Cancel">
                                    <label class="form-check-label small" for="sr-cancel">Cancellation</label>
                                </div>
                                <div class="form-check">
                                    <input class="form-check-input sr-type-radio" type="radio" name="RequestType" id="sr-date" value="Date">
                                    <label class="form-check-label small" for="sr-date">Date change</label>
                                </div>
                                <div class="form-check">
                                    <input class="form-check-input sr-type-radio" type="radio" name="RequestType" id="sr-venue" value="Venue">
                                    <label class="form-check-label small" for="sr-venue">Venue change</label>
                                </div>
                                <div class="form-check">
                                    <input class="form-check-input sr-type-radio" type="radio" name="RequestType" id="sr-other" value="Other">
                                    <label class="form-check-label small" for="sr-other">Other</label>
                                </div>
                            </fieldset>

                            <div class="sr-guidance alert alert-warning-subtle small py-2 mb-2" id="sr-guidance-cancel" style="display:none;">
                                Please state the reason for the cancellation.
                            </div>
                            <div class="sr-guidance alert alert-warning-subtle small py-2 mb-2" id="sr-guidance-date" style="display:none;">
                                <?php if ($isActiveClass) : ?>
                                    After a class has been processed into ELM (is Active with an ITEM code), changing a start date requires cancelling the class and submitting a new service request for the new date.
                                <?php else : ?>
                                    Please provide the new preferred date. If the class is already Active, a cancellation and new request will be needed instead.
                                <?php endif; ?>
                            </div>
                            <div class="sr-guidance alert alert-warning-subtle small py-2 mb-2" id="sr-guidance-venue" style="display:none;">
                                We can change a venue within a city. If you need to change the city, please submit a cancellation request along with a new service request.
                            </div>

                            <div id="sr-fields" style="display:none;">
                                <div class="mb-2">
                                    <label for="sr-request" class="form-label visually-hidden">Details</label>
                                    <textarea name="Request" id="sr-request" class="form-control form-control-sm" rows="3" placeholder="Describe the change needed"></textarea>
                                </div>

                                <div class="mb-2">
                                    <label for="sr-scheduled" class="form-label small">Do not action until</label>
                                    <input type="date" name="Scheduled" id="sr-scheduled" class="form-control form-control-sm">
                                    <div class="form-text small">Leave blank for ASAP</div>
                                </div>

                                <button type="submit" class="btn btn-sm btn-success w-100" id="sr-submit">Submit Request</button>
                            </div>

                            <noscript>
                                <div class="mb-2 mt-2">
                                    <textarea name="Request" class="form-control form-control-sm" rows="3" required placeholder="Describe the change needed"></textarea>
                                </div>
                                <div class="mb-2">
                                    <label class="form-label small">Do not action until</label>
                                    <input type="date" name="Scheduled" class="form-control form-control-sm">
                                </div>
                                <button type="submit" class="btn btn-sm btn-success w-100">Submit</button>
                            </noscript>
                        </form>
                    </div>
                </details>
                <?php else : ?>
                <p class="text-body-secondary small">Inactive — no new requests.</p>
                <?php endif; ?>

                <?php foreach ($pendingChanges as $change) : ?>
                <div class="mb-2 p-2 bg-warning-subtle rounded small">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <strong><?= htmlspecialchars($change['RequestType'] ?? 'Change') ?></strong>
                        <small class="text-body-secondary">
                            <?= $change['DateRequested'] ? date('M j', strtotime($change['DateRequested'])) : '' ?>
                        </small>
                    </div>
                    <?php if (!empty($change['Scheduled'])) : ?>
                    <div class="mb-1"><small><strong>Action on:</strong> <?= htmlspecialchars($change['Scheduled']) ?></small></div>
                    <?php endif; ?>
                    <div class="mb-1 text-body-secondary"><?= nl2br(htmlspecialchars($change['Request'] ?? '')) ?></div>
                    <div class="text-body-tertiary mb-1" style="font-size: 0.75rem;"><?= htmlspecialchars($change['RequestedBy'] ?? '') ?></div>

                    <?php if (isSuperUser()) : ?>
                    <div class="d-flex gap-1">
                        <details class="flex-fill">
                            <summary class="btn btn-sm btn-outline-success py-0 w-100">Complete</summary>
                            <form method="post" action="class.php?id=<?= urlencode($classId) ?>" class="mt-1">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCSRFToken()) ?>">
                                <input type="hidden" name="action" value="complete_sr">
                                <input type="hidden" name="reqID" value="<?= htmlspecialchars($change['creqID']) ?>">
                                <label for="response-<?= htmlspecialchars($change['creqID']) ?>" class="visually-hidden">Response</label>
                                <textarea name="Response" id="response-<?= htmlspecialchars($change['creqID']) ?>" class="form-control form-control-sm mb-1" rows="2" placeholder="Response (optional)"></textarea>
                                <button type="submit" class="btn btn-sm btn-success w-100 py-0">Done</button>
                            </form>
                        </details>
                        <form method="post" action="class.php?id=<?= urlencode($classId) ?>">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCSRFToken()) ?>">
                            <input type="hidden" name="action" value="delete_sr">
                            <input type="hidden" name="reqID" value="<?= htmlspecialchars($change['creqID']) ?>">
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
                            <strong><?= htmlspecialchars($change['RequestType'] ?? 'Change') ?></strong>
                            <small class="text-body-secondary">
                                <?= $change['DateRequested'] ? date('M j', strtotime($change['DateRequested'])) : '' ?>
                            </small>
                        </div>
                        <div class="text-body-secondary"><?= nl2br(htmlspecialchars($change['Request'] ?? '')) ?></div>
                        <?php if ($change['Response']) : ?>
                        <div class="mt-1 p-1 bg-info-subtle rounded">
                            <small><strong>Response:</strong> <?= htmlspecialchars($change['Response']) ?></small>
                        </div>
                        <?php endif; ?>
                        <div class="text-body-tertiary mt-1" style="font-size: 0.75rem;">
                            Completed <?= $change['CompletedDate'] ? date('M j, Y', strtotime($change['CompletedDate'])) : '' ?>
                            <?= $change['CompletedBy'] ? 'by ' . htmlspecialchars($change['CompletedBy']) : '' ?>
                        </div>
                        <?php if (isSuperUser()) : ?>
                        <form method="post" action="class.php?id=<?= urlencode($classId) ?>" class="mt-1">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCSRFToken()) ?>">
                            <input type="hidden" name="action" value="delete_sr">
                            <input type="hidden" name="reqID" value="<?= htmlspecialchars($change['creqID']) ?>">
                            <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-1 border-0" aria-label="Delete request">
                                <i class="bi bi-trash"></i>
                            </button>
                        </form>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                </details>
                <?php endif; ?>

                <?php if (count($changes) === 0 && $class['Status'] === 'Inactive') : ?>
                <p class="text-body-secondary small mb-0">No service requests.</p>
                <?php endif; ?>
            </div>

            <!-- Main Content -->
            <div class="col p-4">
                <div class="row">
                <div class="col-md-8">
                <nav aria-label="breadcrumb" class="mb-3">
                    <ol class="breadcrumb mb-0 small">
                        <li class="breadcrumb-item"><a href="classes.php" class="text-decoration-none">Classes</a></li>
                        <li class="breadcrumb-item"><a href="course.php?id=<?= urlencode($class['CourseID']) ?>" class="text-decoration-none"><?= htmlspecialchars($class['CourseShort'] ?: $class['CourseName']) ?></a></li>
                        <li class="breadcrumb-item active" aria-current="page">Class offering detail</li>
                    </ol>
                </nav>
                <div class="d-flex justify-content-between align-items-start mb-3">
                    <h1 class="h4 mb-0"><?= htmlspecialchars($class['CourseName']) ?></h1>
                    <?php if (isAdmin()) : ?>
                        <a href="<?= APP_BASE_PATH ?>/class_edit.php?id=<?= urlencode($classId) ?>" class="btn btn-sm btn-outline-primary">
Edit Class
                        </a>
                    <?php endif; ?>
                </div>

                <?php if ($isCancelled) : ?>
                <div class="alert alert-danger d-flex align-items-center mb-3 py-2" role="status">
                    <i class="bi bi-x-circle me-2 fs-5" aria-hidden="true"></i>
                    <span>This class was cancelled.</span>
                </div>
                <?php elseif ($isPast) : ?>
                <div class="alert alert-secondary d-flex align-items-center mb-3 py-2" role="status">
                    <i class="bi bi-clock-history me-2 fs-5" aria-hidden="true"></i>
                    <span>This class took place on <?= date('F j, Y', strtotime($class['StartDate'])) ?>.</span>
                </div>
                <?php endif; ?>

                <div class="card mb-4 <?= $isPast ? '' : 'border-primary-subtle' ?>">
                    <div class="card-body p-4">
                        <div class="d-flex align-items-center gap-4">
                            <div class="<?= $isPast ? 'text-body-secondary' : 'text-primary' ?>" style="font-size: 3rem;">
                                <i class="bi bi-calendar-event" aria-hidden="true"></i>
                            </div>
                            <div class="flex-grow-1">
                                <div class="text-body-secondary text-uppercase fw-semibold mb-1"><?= htmlspecialchars($class['DeliveryMethod'] ?? 'Class') ?> offering <?= $isPast ? 'on' : 'scheduled for' ?></div>
                                <h2 class="h4 mb-1">
                                    <?= $class['StartDate'] ? date('l, F j, Y', strtotime($class['StartDate'])) : 'TBD' ?>
                                </h2>
                                <?php if ($class['EndDate'] && $class['EndDate'] !== $class['StartDate']) : ?>
                                    <div class="text-body-secondary mb-1">through <?= date('l, F j, Y', strtotime($class['EndDate'])) ?></div>
                                <?php endif; ?>
                                <div class="fs-6 mt-2">
                                    <?= htmlspecialchars($class['Times'] ?? ($class['StartTime'] . ' - ' . $class['EndTime'])) ?>
                                </div>
                                <?php if ($class['WebinarLink'] || $surveyFormUrl) : ?>
                                <div class="mt-3 d-flex flex-wrap gap-2">
                                    <?php if ($class['WebinarLink']) : ?>
                                    <a href="<?= htmlspecialchars($class['WebinarLink']) ?>" target="_blank" rel="noopener" class="btn btn-outline-primary">
                                        <i class="bi bi-camera-video me-1" aria-hidden="true"></i>Join Webinar
                                    </a>
                                    <button type="button" class="btn btn-outline-secondary copy-btn" data-copy="<?= htmlspecialchars($class['WebinarLink']) ?>" aria-label="Copy webinar link">
                                        <i class="bi bi-clipboard me-1" aria-hidden="true"></i>Copy Link
                                    </button>
                                    <?php endif; ?>
                                    <?php if ($surveyFormUrl) : ?>
                                    <a href="<?= htmlspecialchars($surveyFormUrl) ?>" target="_blank" rel="noopener" class="btn btn-outline-success">
                                        <i class="bi bi-clipboard2-data me-1" aria-hidden="true"></i>Evaluation Form
                                    </a>
                                    <button type="button" class="btn btn-outline-secondary copy-btn" data-copy="<?= htmlspecialchars($surveyFormUrl) ?>" aria-label="Copy survey form link">
                                        <i class="bi bi-clipboard me-1" aria-hidden="true"></i>Copy
                                    </button>
                                    <?php endif; ?>
                                </div>
                                <?php endif; ?>
                                <?php if ($classSurveyCount > 0 && $classSurveyId) : ?>
                                <div class="mt-3">
                                    <a href="<?= APP_BASE_PATH ?>/course.php?id=<?= urlencode($class['CourseID']) ?>&tab=survey&sv_class=<?= urlencode($class['ItemCode'] ?? $classId) ?>" class="text-decoration-none">
                                        <i class="bi bi-bar-chart me-1" aria-hidden="true"></i><?= $classSurveyCount ?> survey response<?= $classSurveyCount !== 1 ? 's' : '' ?> — view report
                                    </a>
                                </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>

                <?php if ($class['VenueName']) : ?>
                <div class="mb-4 p-3 bg-body-tertiary rounded">
                    <h2 class="h6 text-body-secondary text-uppercase mb-2">Venue</h2>
                    <div class="mb-1"><strong><?= htmlspecialchars($class['VenueName']) ?></strong></div>
                    <?php if ($class['Address']) : ?>
                    <div class="text-body-secondary small mb-1">
                        <?= htmlspecialchars($class['Address']) ?><br>
                        <?= htmlspecialchars($class['City'] ?? '') ?>, <?= htmlspecialchars($class['StateProvince'] ?? '') ?> <?= htmlspecialchars($class['ZIPPostal'] ?? '') ?>
                    </div>
                    <?php endif; ?>
                    <?php if ($class['ContactName']) : ?>
                    <div class="small mt-2">
                        <?= htmlspecialchars($class['ContactName']) ?>
                        <?php if ($class['BusinessPhone']) : ?>
                        <br><?= htmlspecialchars($class['BusinessPhone']) ?>
                        <?php endif; ?>
                        <?php if ($class['VenueEmail']) : ?>
                        <br><a href="mailto:<?= htmlspecialchars($class['VenueEmail']) ?>"><?= htmlspecialchars($class['VenueEmail']) ?></a>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                </div>
                <?php endif; ?>

                <?php
                // Load people list for add dropdowns (only if admin)
                $peopleList = [];
                if (isAdmin()) {
                    $peopleList = $db->query("SELECT IDIR, Name, preferred_name, last_name FROM people WHERE Status = 'Active' ORDER BY Name")->fetchAll(PDO::FETCH_ASSOC);
                }
                ?>
                <div class="row g-3 mb-4">
                    <div class="col-md-6">
                        <div class="p-3 bg-body-tertiary rounded h-100">
                            <div class="small text-body-secondary text-uppercase fw-semibold mb-2">Facilitator<?= count($facilitatorPeople) > 1 ? 's' : '' ?></div>
                            <?php foreach ($facilitatorPeople as $fp) : ?>
                            <div class="d-flex align-items-center gap-3 mb-2">
                                <?php if (!empty($fp['profile_image'])) : ?>
                                    <img src="<?= APP_BASE_PATH ?>/profile-image.php?id=<?= urlencode($fp['IDIR']) ?>" alt="" class="rounded-circle" width="40" height="40" style="object-fit: cover;">
                                <?php else : ?>
                                    <?= profilePlaceholder(displayName($fp), 40) ?>
                                <?php endif; ?>
                                <div class="flex-grow-1">
                                    <a href="person.php?id=<?= urlencode($fp['IDIR']) ?>" class="text-decoration-none fw-semibold"><?= htmlspecialchars(displayName($fp)) ?></a>
                                    <?php if ($fp['Title']) : ?>
                                        <div class="text-body-secondary small"><?= htmlspecialchars($fp['Title']) ?></div>
                                    <?php endif; ?>
                                </div>
                                <?php if (isAdmin()) : ?>
                                <form method="post" class="d-inline">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCSRFToken()) ?>">
                                    <input type="hidden" name="action" value="remove_facilitator">
                                    <input type="hidden" name="facilitator_idir" value="<?= htmlspecialchars($fp['IDIR']) ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-1 border-0" aria-label="Remove"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
                                </form>
                                <?php endif; ?>
                            </div>
                            <?php endforeach; ?>
                            <?php if (empty($facilitatorPeople)) : ?>
                                <p class="text-body-secondary small mb-2">No facilitator assigned.</p>
                            <?php endif; ?>
                            <?php if (isAdmin()) : ?>
                            <form method="post" class="d-flex gap-1 mt-2">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCSRFToken()) ?>">
                                <input type="hidden" name="action" value="add_facilitator">
                                <select name="facilitator_idir" class="form-select form-select-sm" required aria-label="Select facilitator">
                                    <option value="">Add facilitator...</option>
                                    <?php foreach ($peopleList as $p) : ?>
                                    <option value="<?= htmlspecialchars($p['IDIR']) ?>"><?= htmlspecialchars(displayName($p)) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <button type="submit" class="btn btn-sm btn-outline-success" aria-label="Add facilitator"><i class="bi bi-plus" aria-hidden="true"></i></button>
                            </form>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="p-3 bg-body-tertiary rounded h-100">
                            <div class="small text-body-secondary text-uppercase fw-semibold mb-2">Assigned Admin<?= count($assignedPeople) > 1 ? 's' : '' ?></div>
                            <?php foreach ($assignedPeople as $ap) : ?>
                            <div class="d-flex align-items-center gap-3 mb-2">
                                <?php if (!empty($ap['profile_image'])) : ?>
                                    <img src="<?= APP_BASE_PATH ?>/profile-image.php?id=<?= urlencode($ap['IDIR']) ?>" alt="" class="rounded-circle" width="40" height="40" style="object-fit: cover;">
                                <?php else : ?>
                                    <?= profilePlaceholder(displayName($ap), 40) ?>
                                <?php endif; ?>
                                <div class="flex-grow-1">
                                    <a href="person.php?id=<?= urlencode($ap['IDIR']) ?>" class="text-decoration-none fw-semibold"><?= htmlspecialchars(displayName($ap)) ?></a>
                                    <?php if ($ap['Title']) : ?>
                                        <div class="text-body-secondary small"><?= htmlspecialchars($ap['Title']) ?></div>
                                    <?php endif; ?>
                                </div>
                                <?php if (isAdmin()) : ?>
                                <form method="post" class="d-inline">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCSRFToken()) ?>">
                                    <input type="hidden" name="action" value="remove_assigned">
                                    <input type="hidden" name="assigned_idir" value="<?= htmlspecialchars($ap['IDIR']) ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-1 border-0" aria-label="Remove"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
                                </form>
                                <?php endif; ?>
                            </div>
                            <?php endforeach; ?>
                            <?php if (empty($assignedPeople)) : ?>
                                <p class="text-body-secondary small mb-2">No admin assigned.</p>
                            <?php endif; ?>
                            <?php if (isAdmin()) : ?>
                            <form method="post" class="d-flex gap-1 mt-2">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCSRFToken()) ?>">
                                <input type="hidden" name="action" value="add_assigned">
                                <select name="assigned_idir" class="form-select form-select-sm" required aria-label="Select administrator">
                                    <option value="">Add admin...</option>
                                    <?php foreach ($peopleList as $p) : ?>
                                    <option value="<?= htmlspecialchars($p['IDIR']) ?>"><?= htmlspecialchars(displayName($p)) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <button type="submit" class="btn btn-sm btn-outline-success" aria-label="Add administrator"><i class="bi bi-plus" aria-hidden="true"></i></button>
                            </form>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <?php if ($requestedByPerson || $modifiedByPerson) : ?>
                <div class="row g-3 mb-4">
                    <?php if ($requestedByPerson) : ?>
                    <div class="<?= $modifiedByPerson ? 'col-md-6' : 'col' ?>">
                        <div class="p-3 bg-body-tertiary rounded h-100">
                            <div class="small text-body-secondary text-uppercase fw-semibold mb-2">Requested<?= !empty($class['Requested']) ? ' ' . date('M j, Y', strtotime($class['Requested'])) : '' ?></div>
                            <div class="d-flex align-items-center gap-3">
                                <?php if (!empty($requestedByPerson['profile_image'])) : ?>
                                    <img src="<?= APP_BASE_PATH ?>/profile-image.php?id=<?= urlencode($requestedByPerson['IDIR']) ?>" alt="" class="rounded-circle" width="40" height="40" style="object-fit: cover;">
                                <?php else : ?>
                                    <?= profilePlaceholder(displayName($requestedByPerson), 40) ?>
                                <?php endif; ?>
                                <div>
                                    <a href="person.php?id=<?= urlencode($requestedByPerson['IDIR']) ?>" class="text-decoration-none fw-semibold"><?= htmlspecialchars(displayName($requestedByPerson)) ?></a>
                                    <?php if ($requestedByPerson['Title']) : ?>
                                        <div class="text-body-secondary small"><?= htmlspecialchars($requestedByPerson['Title']) ?></div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>
                    <?php if ($modifiedByPerson) : ?>
                    <div class="<?= $requestedByPerson ? 'col-md-6' : 'col' ?>">
                        <div class="p-3 bg-body-tertiary rounded h-100">
                            <div class="small text-body-secondary text-uppercase fw-semibold mb-2">Modified<?= !empty($class['Modified']) ? ' ' . date('M j, Y', strtotime($class['Modified'])) : '' ?></div>
                            <div class="d-flex align-items-center gap-3">
                                <?php if (!empty($modifiedByPerson['profile_image'])) : ?>
                                    <img src="<?= APP_BASE_PATH ?>/profile-image.php?id=<?= urlencode($modifiedByPerson['IDIR']) ?>" alt="" class="rounded-circle" width="40" height="40" style="object-fit: cover;">
                                <?php else : ?>
                                    <?= profilePlaceholder(displayName($modifiedByPerson), 40) ?>
                                <?php endif; ?>
                                <div>
                                    <a href="person.php?id=<?= urlencode($modifiedByPerson['IDIR']) ?>" class="text-decoration-none fw-semibold"><?= htmlspecialchars(displayName($modifiedByPerson)) ?></a>
                                    <?php if ($modifiedByPerson['Title']) : ?>
                                        <div class="text-body-secondary small"><?= htmlspecialchars($modifiedByPerson['Title']) ?></div>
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
                            $otherStatusColor = match ($other['Status']) {
                                'Active' => 'success',
                                'Cancelled', 'Inactive' => 'danger',
                                'Closed' => 'secondary',
                                default => 'warning',
                            };
    ?>
                        <a href="class.php?id=<?= urlencode($other['ClassID']) ?>" class="list-group-item list-group-item-action d-flex justify-content-between align-items-center py-2">
                            <div>
                                <?= $other['StartDate'] ? date('M j, Y', strtotime($other['StartDate'])) : 'TBD' ?>
                                <?php if ($other['VenueName'] || $other['City']) : ?>
                                    <span class="text-body-secondary">— <?= htmlspecialchars($other['City'] ?: $other['VenueName']) ?></span>
                                <?php endif; ?>
                            </div>
                            <span class="badge bg-<?= $otherStatusColor ?>-subtle text-<?= $otherStatusColor ?>-emphasis"><?= htmlspecialchars($other['Status']) ?></span>
                        </a>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>

                <?php if ($flashMessage) : ?>
                <div class="alert alert-<?= htmlspecialchars($flashType) ?> mb-3" role="alert">
                    <?= htmlspecialchars($flashMessage) ?>
                </div>
                <?php endif; ?>

                </div>

                <div class="col-md-4">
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
                                <strong><?= htmlspecialchars($note['NotedBy'] ?: 'Note') ?></strong>
                                <?php if (isAdmin()) : ?>
                                <form method="post" action="class.php?id=<?= urlencode($classId) ?>">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCSRFToken()) ?>">
                                    <input type="hidden" name="action" value="delete_note">
                                    <input type="hidden" name="noteID" value="<?= htmlspecialchars($note['creqID']) ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-1 border-0" aria-label="Delete note">
                                        <i class="bi bi-trash"></i>
                                    </button>
                                </form>
                                <?php endif; ?>
                            </div>
                            <div class="text-body-secondary"><?= $parsedown->text($note['Note'] ?? '') ?></div>
                            <div class="text-body-tertiary mt-1" style="font-size: 0.75rem;">
                                <?= $note['Date'] ? date('M j, Y g:ia', strtotime($note['Date'])) : '' ?>
                            </div>
                        </div>
                        <?php endforeach; ?>

                        <?php if (count($notes) === 0) : ?>
                        <p class="text-body-secondary small mb-0">No notes yet.</p>
                        <?php endif; ?>

                        <?php if ($class['RequestNotes']) : ?>
                        <hr>
                        <details>
                            <summary class="h6 text-body-secondary text-uppercase">Request Notes</summary>
                            <div class="p-2 bg-info-subtle rounded small mt-2">
                                <?= nl2br(htmlspecialchars($class['RequestNotes'])) ?>
                            </div>
                        </details>
                        <?php endif; ?>
                    </div>
                </div>

            </div>
        </div>
    </div>
<script>
(function () {
    var form = document.getElementById('sr-form');
    if (!form) return;

    var radios = form.querySelectorAll('.sr-type-radio');
    var fields = document.getElementById('sr-fields');
    var guidances = form.querySelectorAll('.sr-guidance');
    var isActive = <?= $isActiveClass ? 'true' : 'false' ?>;

    // Hide the noscript fallback fields (they only show when JS is off)
    var noscript = form.querySelector('noscript');

    radios.forEach(function (radio) {
        radio.addEventListener('change', function () {
            // Hide all guidance
            guidances.forEach(function (g) { g.style.display = 'none'; });

            var type = this.value;

            // Show relevant guidance
            var guidance = document.getElementById('sr-guidance-' + type.toLowerCase());
            if (guidance) guidance.style.display = 'block';

            // For date changes on active classes, don't show the submit — they need to cancel instead
            if (type === 'Date' && isActive) {
                fields.style.display = 'none';
            } else {
                fields.style.display = 'block';
            }
        });
    });
})();
</script>
<script>
document.querySelectorAll('.copy-btn').forEach(function (btn) {
    btn.addEventListener('click', function () {
        var text = this.getAttribute('data-copy');
        navigator.clipboard.writeText(text).then(function () {
            var icon = btn.querySelector('i');
            icon.className = 'bi bi-check2';
            setTimeout(function () { icon.className = 'bi bi-clipboard'; }, 1500);
        });
    });
});
</script>
<?php include 'includes/easymde.php'; ?>
<?php include 'includes/footer.php'; ?>
