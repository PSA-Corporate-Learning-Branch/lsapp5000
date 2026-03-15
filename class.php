<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';

// Require authentication to view class details
requireAuth();

$classId = $_GET['id'] ?? 0;

if (!$classId) {
    header('Location: upcoming_classes.php');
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
        $request = trim($_POST['Request'] ?? '');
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
                    VALUES (?, ?, ?, ?, ?, datetime('now'), ?, 'Pending', '', '', ?, ?, '', ?)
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
        $noteText = trim($_POST['Note'] ?? '');

        if ($noteText) {
            $noteId = $userIdir . '-' . date('Ymd-His');
            $stmt = $db->prepare("
                INSERT INTO classes_notes (creqID, ClassID, Date, NotedBy, Note)
                VALUES (?, ?, datetime('now'), ?, ?)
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
        $response = trim($_POST['Response'] ?? '');
        if ($reqId) {
            $stmt = $db->prepare("
                UPDATE classes_changes
                SET Status = 'Completed', CompletedBy = ?, CompletedDate = datetime('now'), Response = ?
                WHERE creqID = ? AND ClassID = ?
            ");
            $stmt->execute([$userIdir, $response, $reqId, $classId]);
            $flashMessage = 'Service request marked complete.';
            $flashType = 'success';
        }
    } elseif ($action === 'delete_note' && isSuperUser()) {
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
    header('Location: upcoming_classes.php');
    exit;
}

// Get facilitators for this class
$facilStmt = $db->prepare("
    SELECT
        p.Name,
        p.Email,
        p.Phone,
        p.Title,
        cp.Role
    FROM courses_people cp
    JOIN people p ON cp.IDIR = p.IDIR
    WHERE cp.CourseID = :courseId
    AND cp.Role IN ('Facilitator', 'Instructor', 'Lead')
    ORDER BY cp.Role, p.Name
");
$facilStmt->execute([':courseId' => $class['CourseID']]);
$facilitators = $facilStmt->fetchAll();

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

// Status badge colour
$statusColour = 'secondary';
if ($class['Status'] === 'Active') {
    $statusColour = 'success';
} elseif ($class['Status'] === 'Inactive' || $class['Status'] === 'Cancelled') {
    $statusColour = 'danger';
} elseif ($class['Status'] === 'Requested') {
    $statusColour = 'info';
}

// Enrollment percentage
$percentage = 0;
$progressClass = 'bg-success';
if ($class['MaxEnroll'] && $class['Enrolled']) {
    $percentage = ($class['Enrolled'] / $class['MaxEnroll']) * 100;
    $progressClass = $percentage >= 90 ? 'bg-danger' : ($percentage >= 75 ? 'bg-warning' : 'bg-success');
}

$page_title = htmlspecialchars($class['CourseName']) . ' — Class Details';
include 'includes/header.php';
?>
    <div class="container-fluid">
        <div class="row">
            <!-- Sidebar -->
            <div class="col-md-3 bg-body-tertiary-subtle border-end p-4" style="min-height: 100vh;">
                <!-- Enrollment -->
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
                <div class="row text-center g-2 mb-1">
                    <div class="col-6"><small class="text-body-secondary">Min</small><br><strong><?= $class['MinEnroll'] ?? 'N/A' ?></strong></div>
                    <div class="col-6"><small class="text-body-secondary">Waitlisted</small><br><strong class="<?= ($class['Waitlisted'] ?? 0) > 0 ? 'text-warning' : '' ?>"><?= $class['Waitlisted'] ?? 0 ?></strong></div>
                </div>
                <div class="row text-center g-2">
                    <div class="col-6"><small class="text-body-secondary">Reserved</small><br><strong><?= $class['ReservedSeats'] ?? 0 ?></strong></div>
                    <div class="col-6"><small class="text-body-secondary">Pending</small><br><strong><?= $class['PendingApproval'] ?? 0 ?></strong></div>
                </div>

                <?php if (count($facilitators) > 0) : ?>
                <!-- Facilitators -->
                <h2 class="h6 text-body-secondary text-uppercase mt-4 mb-2">Facilitators</h2>
                    <?php foreach ($facilitators as $facilitator) : ?>
                <div class="mb-2">
                    <strong><?= htmlspecialchars($facilitator['Name']) ?></strong>
                    <span class="badge bg-primary-subtle text-primary-emphasis"><?= htmlspecialchars($facilitator['Role']) ?></span>
                        <?php if ($facilitator['Email']) : ?>
                    <br><small><a href="mailto:<?= htmlspecialchars($facilitator['Email']) ?>" class="text-decoration-none"><?= htmlspecialchars($facilitator['Email']) ?></a></small>
                        <?php endif; ?>
                </div>
                    <?php endforeach; ?>
                <?php endif; ?>

                <?php if ($class['RequestNotes']) : ?>
                <h2 class="h6 text-body-secondary text-uppercase mt-4 mb-2">Request Notes</h2>
                <div class="p-3 bg-info-subtle rounded">
                    <?= nl2br(htmlspecialchars($class['RequestNotes'])) ?>
                </div>
                <?php endif; ?>
            </div>

            <!-- Main Content -->
            <div class="col p-4">
                <nav aria-label="breadcrumb" class="mb-3">
                    <ol class="breadcrumb mb-0 small">
                        <li class="breadcrumb-item"><a href="upcoming_classes.php" class="text-decoration-none">Classes</a></li>
                        <li class="breadcrumb-item"><a href="course.php?id=<?= urlencode($class['CourseID']) ?>" class="text-decoration-none"><?= htmlspecialchars($class['CourseShort'] ?: $class['CourseName']) ?></a></li>
                        <li class="breadcrumb-item active" aria-current="page">Detail</li>
                    </ol>
                </nav>

                <div class="d-flex justify-content-between align-items-start mb-1">
                    <h1 class="h4 mb-0"><?= htmlspecialchars($class['CourseName']) ?></h1>
                    <?php if (isSuperUser()) : ?>
                        <a href="<?= APP_BASE_PATH ?>/class_edit.php?id=<?= urlencode($classId) ?>" class="btn btn-sm btn-outline-primary">
                            <i class="bi bi-pencil"></i> Edit Class
                        </a>
                    <?php endif; ?>
                </div>
                <div class="mb-3">
                    <span class="badge bg-<?= $statusColour ?>"><?= htmlspecialchars($class['Status'] ?? 'N/A') ?></span>
                    <?php if ($class['Dedicated'] === 'Dedicated') : ?>
                        <span class="badge bg-warning text-dark">Dedicated</span>
                    <?php endif; ?>
                    <?php if ($class['ItemCode']) : ?>
                        <span class="badge bg-secondary-subtle text-body-emphasis border"><?= htmlspecialchars($class['ItemCode']) ?></span>
                    <?php endif; ?>
                </div>

                <div class="mb-4 d-flex flex-wrap gap-4 align-items-start">
                    <div>
                        <h2 class="h5 mb-1">
                            <?= $class['StartDate'] ? date('D M j, Y', strtotime($class['StartDate'])) : 'TBD' ?>
                            <?php if ($class['EndDate'] && $class['EndDate'] !== $class['StartDate']) : ?>
                                &ndash; <?= date('D M j, Y', strtotime($class['EndDate'])) ?>
                            <?php endif; ?>
                        </h2>
                        <div class="text-body-secondary">
                            <?= htmlspecialchars($class['Times'] ?? ($class['StartTime'] . ' - ' . $class['EndTime'])) ?>
                            &bull; <?= htmlspecialchars($class['CourseDays'] ?? $class['ClassDays'] ?? 'N/A') ?> day(s)
                            &bull; <?= htmlspecialchars($class['DeliveryMethod'] ?? 'N/A') ?>
                        </div>
                    </div>
                    <?php if ($class['WebinarLink']) : ?>
                    <a href="<?= htmlspecialchars($class['WebinarLink']) ?>" target="_blank"
                       class="btn btn-outline-primary">
                        Join Webinar
                    </a>
                    <?php endif; ?>
                </div>

                <?php if ($class['VenueName']) : ?>
                <div class="mb-4 p-3 bg-body-tertiary-subtle rounded">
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

                <?php if ($flashMessage) : ?>
                <div class="alert alert-<?= htmlspecialchars($flashType) ?> mb-3" role="alert">
                    <?= htmlspecialchars($flashMessage) ?>
                </div>
                <?php endif; ?>

                <div class="row">
                    <!-- Service Requests -->
                    <div class="col-lg-6 mb-4">
                        <h2 class="h5 mb-3">Service Requests</h2>

                        <?php if ($class['Status'] !== 'Inactive') : ?>
                        <details class="mb-3">
                            <summary class="btn btn-sm btn-outline-success">Add a new service request</summary>
                            <div class="p-3 mt-2 border rounded">
                                <p class="text-body-secondary small">Request a change to this class. For course-level changes, use the <a href="course.php?id=<?= urlencode($class['CourseID']) ?>">course page</a>.</p>
                                <form method="post" action="class.php?id=<?= urlencode($classId) ?>">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCSRFToken()) ?>">
                                    <input type="hidden" name="action" value="create_sr">

                                    <fieldset class="mb-3">
                                        <legend class="h6">What would you like to change?</legend>
                                        <div class="form-check">
                                            <input class="form-check-input" type="radio" name="RequestType" id="sr-cancel" value="Cancel" required>
                                            <label class="form-check-label" for="sr-cancel">Cancellation</label>
                                        </div>
                                        <div class="form-check">
                                            <input class="form-check-input" type="radio" name="RequestType" id="sr-date" value="Date">
                                            <label class="form-check-label" for="sr-date">Date change</label>
                                        </div>
                                        <div class="form-check">
                                            <input class="form-check-input" type="radio" name="RequestType" id="sr-venue" value="Venue">
                                            <label class="form-check-label" for="sr-venue">Venue change</label>
                                        </div>
                                        <div class="form-check">
                                            <input class="form-check-input" type="radio" name="RequestType" id="sr-other" value="Other">
                                            <label class="form-check-label" for="sr-other">Other</label>
                                        </div>
                                    </fieldset>

                                    <div class="mb-3">
                                        <label for="sr-request" class="form-label">Details</label>
                                        <textarea name="Request" id="sr-request" class="form-control" rows="4" required placeholder="Describe the change needed"></textarea>
                                    </div>

                                    <div class="mb-3">
                                        <label for="sr-scheduled" class="form-label">Do not action until</label>
                                        <input type="date" name="Scheduled" id="sr-scheduled" class="form-control">
                                        <div class="form-text">Leave blank for ASAP.</div>
                                    </div>

                                    <button type="submit" class="btn btn-success">Submit Service Request</button>
                                </form>
                            </div>
                        </details>
                        <?php else : ?>
                        <div class="alert alert-secondary mb-3">This class is inactive. Service requests cannot be submitted.</div>
                        <?php endif; ?>

                        <?php if (count($pendingChanges) > 0) : ?>
                        <h3 class="h6 mt-3">Pending</h3>
                            <?php foreach ($pendingChanges as $change) : ?>
                        <div class="my-2 p-3 bg-warning-subtle rounded">
                            <div class="d-flex justify-content-between align-items-start mb-1">
                                <strong><?= htmlspecialchars($change['RequestType'] ?? 'Change') ?></strong>
                                <small class="text-body-secondary">
                                    <?= $change['DateRequested'] ? date('M j, Y', strtotime($change['DateRequested'])) : '' ?>
                                </small>
                            </div>
                                <?php if (!empty($change['Scheduled'])) : ?>
                            <div class="mb-1"><small><strong>Action on:</strong> <?= htmlspecialchars($change['Scheduled']) ?></small></div>
                                <?php endif; ?>
                            <div class="mb-1">
                                <small><?= htmlspecialchars($change['RequestedBy'] ?? '') ?>:</small>
                            </div>
                            <p class="mb-2"><?= nl2br(htmlspecialchars($change['Request'] ?? '')) ?></p>

                                <?php if (isSuperUser()) : ?>
                            <div class="d-flex gap-2">
                                <details>
                                    <summary class="btn btn-sm btn-outline-success">Complete</summary>
                                    <form method="post" action="class.php?id=<?= urlencode($classId) ?>" class="mt-2">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCSRFToken()) ?>">
                                        <input type="hidden" name="action" value="complete_sr">
                                        <input type="hidden" name="reqID" value="<?= htmlspecialchars($change['creqID']) ?>">
                                        <label for="response-<?= htmlspecialchars($change['creqID']) ?>" class="form-label">Response (optional)</label>
                                        <textarea name="Response" id="response-<?= htmlspecialchars($change['creqID']) ?>" class="form-control mb-2" rows="2"></textarea>
                                        <button type="submit" class="btn btn-sm btn-success">Mark Complete</button>
                                    </form>
                                </details>
                                <form method="post" action="class.php?id=<?= urlencode($classId) ?>">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCSRFToken()) ?>">
                                    <input type="hidden" name="action" value="delete_sr">
                                    <input type="hidden" name="reqID" value="<?= htmlspecialchars($change['creqID']) ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-danger">Delete</button>
                                </form>
                            </div>
                                <?php endif; ?>
                        </div>
                            <?php endforeach; ?>
                        <?php endif; ?>

                        <?php if (count($completedChanges) > 0) : ?>
                        <details class="mt-3">
                            <summary class="text-body-secondary">Completed requests (<?= count($completedChanges) ?>)</summary>
                            <?php foreach ($completedChanges as $change) : ?>
                            <div class="my-2 p-3 bg-body-secondary rounded">
                                <div class="d-flex justify-content-between align-items-start mb-1">
                                    <strong><?= htmlspecialchars($change['RequestType'] ?? 'Change') ?></strong>
                                    <small class="text-body-secondary">
                                        <?= $change['DateRequested'] ? date('M j, Y', strtotime($change['DateRequested'])) : '' ?>
                                    </small>
                                </div>
                                <p class="mb-1"><?= nl2br(htmlspecialchars($change['Request'] ?? '')) ?></p>
                                <?php if ($change['Response']) : ?>
                                <div class="alert alert-info p-2 mb-1">
                                    <small><strong>Response:</strong> <?= htmlspecialchars($change['Response']) ?></small>
                                </div>
                                <?php endif; ?>
                                <small class="text-body-secondary">
                                    Completed <?= $change['CompletedDate'] ? date('M j, Y', strtotime($change['CompletedDate'])) : '' ?>
                                    <?= $change['CompletedBy'] ? 'by ' . htmlspecialchars($change['CompletedBy']) : '' ?>
                                </small>

                                <?php if (isSuperUser()) : ?>
                                <form method="post" action="class.php?id=<?= urlencode($classId) ?>" class="mt-1">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCSRFToken()) ?>">
                                    <input type="hidden" name="action" value="delete_sr">
                                    <input type="hidden" name="reqID" value="<?= htmlspecialchars($change['creqID']) ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-danger">Delete</button>
                                </form>
                                <?php endif; ?>
                            </div>
                            <?php endforeach; ?>
                        </details>
                        <?php endif; ?>

                        <?php if (count($changes) === 0 && $class['Status'] === 'Inactive') : ?>
                        <p class="text-body-secondary mb-0">No service requests.</p>
                        <?php endif; ?>
                    </div>

                    <!-- Notes -->
                    <div class="col-lg-6 mb-4">
                        <h2 class="h5 mb-3">Notes</h2>

                        <details class="mb-3">
                            <summary class="btn btn-sm btn-outline-success">Add a new note</summary>
                            <div class="p-3 mt-2 border rounded">
                                <form method="post" action="class.php?id=<?= urlencode($classId) ?>">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCSRFToken()) ?>">
                                    <input type="hidden" name="action" value="create_note">
                                    <div class="mb-3">
                                        <label for="note-text" class="form-label">Note</label>
                                        <textarea name="Note" id="note-text" class="form-control" rows="3" required></textarea>
                                    </div>
                                    <button type="submit" class="btn btn-success">Add Note</button>
                                </form>
                            </div>
                        </details>

                        <?php if (count($notes) === 0) : ?>
                        <p class="text-body-secondary mb-0">No notes yet.</p>
                        <?php else : ?>
                        <div class="card">
                            <div class="list-group list-group-flush">
                                <?php foreach ($notes as $note) : ?>
                                <div class="list-group-item">
                                    <div class="d-flex justify-content-between align-items-center mb-2">
                                        <div>
                                            <?php if ($note['NotedBy']) : ?>
                                                <strong><i class="bi bi-person-circle"></i> <?= htmlspecialchars($note['NotedBy']) ?></strong>
                                            <?php else : ?>
                                                <strong>Note</strong>
                                            <?php endif; ?>
                                            <small class="text-body-secondary ms-2">
                                                <?= $note['Date'] ? date('M j, Y \a\t g:ia', strtotime($note['Date'])) : '' ?>
                                            </small>
                                        </div>
                                        <?php if (isSuperUser()) : ?>
                                        <form method="post" action="class.php?id=<?= urlencode($classId) ?>">
                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCSRFToken()) ?>">
                                            <input type="hidden" name="action" value="delete_note">
                                            <input type="hidden" name="noteID" value="<?= htmlspecialchars($note['creqID']) ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-1" aria-label="Delete note">
                                                <i class="bi bi-trash"></i>
                                            </button>
                                        </form>
                                        <?php endif; ?>
                                    </div>
                                    <div class="text-body-secondary"><?= nl2br(htmlspecialchars($note['Note'] ?? '')) ?></div>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
<?php include 'includes/footer.php'; ?>
