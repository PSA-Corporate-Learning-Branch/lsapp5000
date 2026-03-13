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

// Pick up flash message from redirect
if (isset($_GET['msg'])) {
    $flashMessage = $_GET['msg'];
    $flashType = $_GET['msgtype'] ?? 'info';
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

$page_title = 'Class Details - ' . htmlspecialchars($class['CourseName']);
include 'includes/header.php';
?>
    <div class="container-fluid">
        <?php if ($flashMessage) : ?>
        <div class="alert alert-<?= htmlspecialchars($flashType) ?> alert-dismissible mb-3" role="alert">
            <?= htmlspecialchars($flashMessage) ?>
        </div>
        <?php endif; ?>

        <!-- Header -->
        <div class="bg-body-secondary-subtle p-4 mb-4 rounded">
            <div class="d-flex justify-content-between align-items-start">
                <div>
                    <nav aria-label="breadcrumb" class="mb-2">
                        <ol class="breadcrumb mb-0">
                            <li class="breadcrumb-item"><a href="upcoming_classes.php" class="text-decoration-none">Classes</a></li>
                            <li class="breadcrumb-item"><a href="course_view.php?id=<?= $class['CourseID'] ?>" class="text-decoration-none">Course Details</a></li>
                            <li class="breadcrumb-item active" aria-current="page">Class Details</li>
                        </ol>
                    </nav>
                    <h1 class="mb-2"><?= htmlspecialchars($class['CourseName']) ?></h1>
                    <p class="text-body-secondary mb-0">
                        <?= $class['StartDate'] ? date('F j, Y', strtotime($class['StartDate'])) : 'TBD' ?>
                        <?php if ($class['ItemCode']) : ?>
                            &bull; Item Code: <code class="text-body-emphasis"><?= htmlspecialchars($class['ItemCode']) ?></code>
                        <?php endif; ?>
                    </p>
                </div>
                <div class="text-end">
                    <span class="badge bg-<?= $class['Status'] === 'Active' ? 'success' : ($class['Status'] === 'Cancelled' ? 'danger' : 'secondary') ?> fs-6">
                        <?= htmlspecialchars($class['Status'] ?? 'N/A') ?>
                    </span>
                </div>
            </div>
        </div>

        <div class="row">
            <!-- Left Column -->
            <div class="col-md-8">
                <!-- Class Information -->
                <div class="card bg-body-tertiary-subtle mb-4">
                    <div class="card-header">
                        <h2 class="h5 mb-0">Class Information</h2>
                    </div>
                    <div class="card-body">
                        <div class="row">
                            <div class="col-sm-6">
                                <div class="mb-3">
                                    <strong>Class ID:</strong><br>
                                    <span class="text-body-secondary"><?= $class['ClassID'] ?></span>
                                </div>
                                <div class="mb-3">
                                    <strong>Start Date:</strong><br>
                                    <span class="text-body-secondary"><?= $class['StartDate'] ? date('F j, Y', strtotime($class['StartDate'])) : 'TBD' ?></span>
                                </div>
                                <div class="mb-3">
                                    <strong>End Date:</strong><br>
                                    <span class="text-body-secondary"><?= $class['EndDate'] ? date('F j, Y', strtotime($class['EndDate'])) : 'TBD' ?></span>
                                </div>
                            </div>
                            <div class="col-sm-6">
                                <div class="mb-3">
                                    <strong>Times:</strong><br>
                                    <span class="text-body-secondary"><?= htmlspecialchars($class['Times'] ?? ($class['StartTime'] . ' - ' . $class['EndTime'])) ?></span>
                                </div>
                                <div class="mb-3">
                                    <strong>Duration:</strong><br>
                                    <span class="text-body-secondary"><?= htmlspecialchars($class['CourseDays'] ?? $class['ClassDays'] ?? 'N/A') ?> days</span>
                                </div>
                                <div class="mb-3">
                                    <strong>Delivery Method:</strong><br>
                                    <span class="text-body-secondary"><?= htmlspecialchars($class['DeliveryMethod'] ?? 'N/A') ?></span>
                                </div>
                            </div>
                        </div>
                        <?php if ($class['WebinarLink']) : ?>
                        <div class="mt-3 pt-3 border-top">
                            <a href="<?= htmlspecialchars($class['WebinarLink']) ?>" target="_blank" class="btn btn-primary">
                                <i class="bi bi-camera-video"></i> Join Webinar
                            </a>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Right Column -->
            <div class="col-md-4">
                <!-- Enrollment -->
                <div class="card bg-body-tertiary-subtle mb-4">
                    <div class="card-header">
                        <h2 class="h5 mb-0">Enrollment</h2>
                    </div>
                    <div class="card-body">
                        <div class="mb-3">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <strong>Enrolled:</strong>
                                <span><strong><?= $class['Enrolled'] ?? 0 ?></strong> / <?= $class['MaxEnroll'] ?? 'N/A' ?></span>
                            </div>
                            <?php if ($class['MaxEnroll'] && $class['Enrolled']) : ?>
                                <?php
                                $percentage = ($class['Enrolled'] / $class['MaxEnroll']) * 100;
                                $progressClass = $percentage >= 90 ? 'bg-danger' : ($percentage >= 75 ? 'bg-warning' : 'bg-success');
                                ?>
                                <div class="progress" style="height: 8px;" role="progressbar" aria-label="Enrollment" aria-valuenow="<?= (int)$class['Enrolled'] ?>" aria-valuemin="0" aria-valuemax="<?= (int)$class['MaxEnroll'] ?>">
                                    <div class="progress-bar <?= $progressClass ?>" style="width: <?= min(100, $percentage) ?>%"></div>
                                </div>
                            <?php endif; ?>
                        </div>

                        <div class="row text-center">
                            <div class="col-6">
                                <div class="border rounded p-2">
                                    <div class="fw-bold text-primary-emphasis"><?= $class['MinEnroll'] ?? 'N/A' ?></div>
                                    <small class="text-body-secondary">Min Required</small>
                                </div>
                            </div>
                            <div class="col-6">
                                <div class="border rounded p-2">
                                    <div class="fw-bold <?= ($class['Waitlisted'] ?? 0) > 0 ? 'text-warning' : 'text-body-secondary' ?>">
                                        <?= $class['Waitlisted'] ?? 0 ?>
                                    </div>
                                    <small class="text-body-secondary">Waitlisted</small>
                                </div>
                            </div>
                        </div>

                        <div class="row text-center mt-2">
                            <div class="col-6">
                                <div class="border rounded p-2">
                                    <div class="fw-bold text-info"><?= $class['ReservedSeats'] ?? 0 ?></div>
                                    <small class="text-body-secondary">Reserved</small>
                                </div>
                            </div>
                            <div class="col-6">
                                <div class="border rounded p-2">
                                    <div class="fw-bold text-secondary"><?= $class['PendingApproval'] ?? 0 ?></div>
                                    <small class="text-body-secondary">Pending</small>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <?php if ($class['VenueName']) : ?>
                <!-- Venue Information -->
                <div class="card bg-body-tertiary-subtle mb-4">
                    <div class="card-header">
                        <h2 class="h5 mb-0">Venue Information</h2>
                    </div>
                    <div class="card-body">
                        <div class="mb-3">
                            <strong><?= htmlspecialchars($class['VenueName']) ?></strong>
                        </div>
                        <?php if ($class['Address']) : ?>
                        <div class="mb-3">
                            <div class="text-body-secondary">
                                <?= htmlspecialchars($class['Address']) ?><br>
                                <?= htmlspecialchars($class['City'] ?? '') ?>, <?= htmlspecialchars($class['StateProvince'] ?? '') ?> <?= htmlspecialchars($class['ZIPPostal'] ?? '') ?>
                            </div>
                        </div>
                        <?php endif; ?>
                        <?php if ($class['ContactName']) : ?>
                        <div class="border-top pt-3">
                            <strong>Contact:</strong><br>
                            <span class="text-body-secondary"><?= htmlspecialchars($class['ContactName']) ?></span>
                            <?php if ($class['BusinessPhone']) : ?>
                                <br><small>Phone: <?= htmlspecialchars($class['BusinessPhone']) ?></small>
                            <?php endif; ?>
                            <?php if ($class['VenueEmail']) : ?>
                                <br><small>Email: <a href="mailto:<?= htmlspecialchars($class['VenueEmail']) ?>"><?= htmlspecialchars($class['VenueEmail']) ?></a></small>
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endif; ?>

                <?php if (count($facilitators) > 0) : ?>
                <!-- Facilitators -->
                <div class="card bg-body-tertiary-subtle mb-4">
                    <div class="card-header">
                        <h2 class="h5 mb-0">Facilitators</h2>
                    </div>
                    <div class="card-body">
                        <?php foreach ($facilitators as $index => $facilitator) : ?>
                        <div class="<?= $index > 0 ? 'border-top pt-3 mt-3' : '' ?>">
                            <div class="d-flex justify-content-between align-items-start">
                                <div>
                                    <strong><?= htmlspecialchars($facilitator['Name']) ?></strong>
                                    <?php if ($facilitator['Title']) : ?>
                                        <br><small class="text-body-secondary"><?= htmlspecialchars($facilitator['Title']) ?></small>
                                    <?php endif; ?>
                                </div>
                                <span class="badge bg-primary"><?= htmlspecialchars($facilitator['Role']) ?></span>
                            </div>
                            <div class="mt-2">
                                <?php if ($facilitator['Email']) : ?>
                                    <small><a href="mailto:<?= htmlspecialchars($facilitator['Email']) ?>" class="text-decoration-none"><?= htmlspecialchars($facilitator['Email']) ?></a></small><br>
                                <?php endif; ?>
                                <?php if ($facilitator['Phone']) : ?>
                                    <small class="text-body-secondary">Phone: <?= htmlspecialchars($facilitator['Phone']) ?></small>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Service Requests & Notes -->
        <div class="row mt-2">
            <div class="col-md-6 mb-4">
                <div class="card bg-body-tertiary-subtle">
                    <div class="card-header">
                        <h2 class="h5 mb-0">Service Requests</h2>
                    </div>
                    <div class="card-body">
                        <?php if ($class['RequestNotes']) : ?>
                        <div class="mb-3 p-3 bg-info-subtle rounded">
                            <strong>Original request notes:</strong><br>
                            <?= nl2br(htmlspecialchars($class['RequestNotes'])) ?>
                        </div>
                        <?php endif; ?>

                        <?php if ($class['Status'] !== 'Inactive') : ?>
                        <details class="mb-3">
                            <summary class="btn btn-sm btn-outline-success">Add a new service request</summary>
                            <div class="p-3 mt-2 border rounded">
                                <p class="text-body-secondary">Request a change to this class. For changes to the course itself, use the <a href="course_view.php?id=<?= urlencode($class['CourseID']) ?>">course page</a>.</p>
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
                                <small>
                                    <?= htmlspecialchars($change['RequestedBy'] ?? '') ?>:
                                </small>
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
                </div>
            </div>

            <div class="col-md-6 mb-4">
                <div class="card bg-body-tertiary-subtle">
                    <div class="card-header">
                        <h2 class="h5 mb-0">Notes</h2>
                    </div>
                    <div class="card-body">
                        <details class="mb-3">
                            <summary class="btn btn-sm btn-outline-success">Add a new note</summary>
                            <div class="p-3 mt-2 border rounded">
                                <form method="post" action="class.php?id=<?= urlencode($classId) ?>">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCSRFToken()) ?>">
                                    <input type="hidden" name="action" value="create_note">
                                    <div class="mb-3">
                                        <label for="note-text" class="form-label">Note</label>
                                        <textarea name="Note" id="note-text" class="form-control" rows="4" required></textarea>
                                    </div>
                                    <button type="submit" class="btn btn-success">Add Note</button>
                                </form>
                            </div>
                        </details>

                        <?php foreach ($notes as $index => $note) : ?>
                        <div class="<?= $index > 0 ? 'border-top pt-3 mt-3' : 'mt-2' ?>">
                            <div class="d-flex justify-content-between align-items-start mb-1">
                                <?php if ($note['NotedBy']) : ?>
                                    <strong><?= htmlspecialchars($note['NotedBy']) ?></strong>
                                <?php else : ?>
                                    <strong>Note</strong>
                                <?php endif; ?>
                                <small class="text-body-secondary">
                                    <?= $note['Date'] ? date('M j, Y', strtotime($note['Date'])) : '' ?>
                                </small>
                            </div>
                            <p class="mb-1"><?= nl2br(htmlspecialchars($note['Note'] ?? '')) ?></p>

                            <?php if (isSuperUser()) : ?>
                            <form method="post" action="class.php?id=<?= urlencode($classId) ?>">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCSRFToken()) ?>">
                                <input type="hidden" name="action" value="delete_note">
                                <input type="hidden" name="noteID" value="<?= htmlspecialchars($note['creqID']) ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger">Delete</button>
                            </form>
                            <?php endif; ?>
                        </div>
                        <?php endforeach; ?>

                        <?php if (count($notes) === 0) : ?>
                        <p class="text-body-secondary mb-0">No notes yet.</p>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
<?php include 'includes/footer.php'; ?>
