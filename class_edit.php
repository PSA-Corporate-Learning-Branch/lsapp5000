<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';

requireAuth(1);

$classId = $_GET['id'] ?? '';
if (!$classId) {
    header('Location: classes.php');
    exit;
}

$base = APP_BASE_PATH;

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();

    $currentUser = getAuthenticatedUser();

    $stmt = $db->prepare("
        UPDATE classes SET
            Status = :status,
            Dedicated = :dedicated,
            ItemCode = :item_code,
            StartDate = :start_date,
            EndDate = :end_date,
            StartTime = :start_time,
            EndTime = :end_time,
            DeliveryMethod = :delivery_method,
            Assigned = :assigned,
            MinEnroll = :min_enroll,
            MaxEnroll = :max_enroll,
            Enrolled = :enrolled,
            ReservedSeats = :reserved,
            PendingApproval = :pending,
            Waitlisted = :waitlisted,
            Dropped = :dropped,
            VenueID = :venue_id,
            VenueName = :venue_name,
            VenueCity = :venue_city,
            VenueAddress = :venue_address,
            VenuePostalCode = :venue_postal,
            VenueContactName = :venue_contact,
            VenuePhone = :venue_phone,
            VenueEmail = :venue_email,
            VenueAttention = :venue_attention,
            venueCost = :venue_cost,
            VenueNotified = :venue_notified,
            ShipDate = :ship_date,
            Shipper = :shipper,
            ShippingStatus = :shipping_status,
            Boxes = :boxes,
            Weight = :weight,
            Courier = :courier,
            TrackingOut = :tracking_out,
            TrackingIn = :tracking_in,
            PickupIn = :pickup_in,
            CheckedBy = :checked_by,
            WebinarLink = :webinar_link,
            WebinarDate = :webinar_date,
            AttendanceReturned = :attendance,
            EvaluationsReturned = :evals_returned,
            EvaluationsSent = :evals_sent,
            EvaluationsLink = :evals_link,
            RequestNotes = :request_notes,
            Modified = :modified,
            ModifiedBy = :modified_by
        WHERE ClassID = :class_id
    ");

    $stmt->execute([
        ':class_id' => $classId,
        ':status' => $_POST['Status'] ?? '',
        ':dedicated' => isset($_POST['Dedicated']) ? 'Dedicated' : 'ELM',
        ':item_code' => strtoupper(trim($_POST['ItemCode'] ?? '')),
        ':start_date' => $_POST['StartDate'] ?? '',
        ':end_date' => $_POST['EndDate'] ?? '',
        ':start_time' => $_POST['StartTime'] ?? '',
        ':end_time' => $_POST['EndTime'] ?? '',
        ':delivery_method' => $_POST['DeliveryMethod'] ?? '',
        ':assigned' => $_POST['Assigned'] ?? '',
        ':min_enroll' => (int)($_POST['MinEnroll'] ?? 0),
        ':max_enroll' => (int)($_POST['MaxEnroll'] ?? 0),
        ':enrolled' => (int)($_POST['Enrolled'] ?? 0),
        ':reserved' => (int)($_POST['ReservedSeats'] ?? 0),
        ':pending' => (int)($_POST['PendingApproval'] ?? 0),
        ':waitlisted' => (int)($_POST['Waitlisted'] ?? 0),
        ':dropped' => (int)($_POST['Dropped'] ?? 0),
        ':venue_id' => $_POST['VenueID'] ?: null,
        ':venue_name' => sanitizeText($_POST['VenueName'] ?? ''),
        ':venue_city' => sanitizeText($_POST['VenueCity'] ?? ''),
        ':venue_address' => sanitizeText($_POST['VenueAddress'] ?? ''),
        ':venue_postal' => trim($_POST['VenuePostalCode'] ?? ''),
        ':venue_contact' => sanitizeText($_POST['VenueContactName'] ?? ''),
        ':venue_phone' => trim($_POST['VenuePhone'] ?? ''),
        ':venue_email' => trim($_POST['VenueEmail'] ?? ''),
        ':venue_attention' => sanitizeText($_POST['VenueAttention'] ?? ''),
        ':venue_cost' => trim($_POST['VenueCost'] ?? ''),
        ':venue_notified' => isset($_POST['VenueNotified']) ? 'Yes' : 'Not',
        ':ship_date' => $_POST['ShipDate'] ?? '',
        ':shipper' => $_POST['Shipper'] ?? '',
        ':shipping_status' => $_POST['ShippingStatus'] ?? '',
        ':boxes' => (int)($_POST['Boxes'] ?? 0),
        ':weight' => (float)($_POST['Weight'] ?? 0),
        ':courier' => $_POST['Courier'] ?? '',
        ':tracking_out' => trim($_POST['TrackingOut'] ?? ''),
        ':tracking_in' => trim($_POST['TrackingIn'] ?? ''),
        ':pickup_in' => trim($_POST['PickupIn'] ?? ''),
        ':checked_by' => $_POST['CheckedBy'] ?? '',
        ':webinar_link' => trim($_POST['WebinarLink'] ?? ''),
        ':webinar_date' => $_POST['WebinarDate'] ?? '',
        ':attendance' => isset($_POST['AttendanceReturned']) ? 'Yes' : 'Not',
        ':evals_returned' => isset($_POST['EvaluationsReturned']) ? 'Yes' : 'Not',
        ':evals_sent' => isset($_POST['EvaluationsSent']) ? 'Yes' : 'Not',
        ':evals_link' => trim($_POST['EvaluationsLink'] ?? ''),
        ':request_notes' => sanitizeText($_POST['RequestNotes'] ?? ''),
        ':modified' => date('Y-m-d H:i:s'),
        ':modified_by' => $currentUser,
    ]);

    require_once __DIR__ . '/includes/class_service.php';
    setClassFacilitators($db, $classId, sanitizeText($_POST['Facilitating'] ?? ''));

    redirectWithFlash($base . '/class.php?id=' . urlencode($classId), 'Class updated.', 'success');
}

// Load class
$classStmt = $db->prepare("
    SELECT cl.*, c.CourseName, c.CourseShort,
           (SELECT GROUP_CONCAT(p.IDIR, ',')
              FROM classes_people cp JOIN people p ON p.id = cp.person_id
              WHERE cp.ClassID = cl.ClassID AND cp.Role = 'Facilitator' AND cp.ended_at IS NULL) AS Facilitating
    FROM classes cl
    JOIN courses c ON cl.CourseID = c.CourseID
    WHERE cl.ClassID = :id
");
$classStmt->execute([':id' => $classId]);
$class = $classStmt->fetch();

if (!$class) {
    header('Location: classes.php');
    exit;
}

// Load venues for dropdown
$venues = $db->query("SELECT VenueID, VenueName, City FROM venues WHERE Active = 'Active' ORDER BY VenueName")->fetchAll(PDO::FETCH_ASSOC);

// Load people for assignment dropdowns
$people = $db->query("SELECT IDIR, Name FROM people WHERE Status = 'Active' ORDER BY Name")->fetchAll(PDO::FETCH_ASSOC);

// Delivery methods
$deliveryMethods = $db->query("SELECT name FROM delivery_methods ORDER BY display_order")->fetchAll(PDO::FETCH_COLUMN);

// Status options
$statuses = ['Draft', 'Requested', 'Pending', 'Active', 'Closed', 'Inactive', 'Deleted'];

// Shipping statuses
$shippingStatuses = ['To Ship', 'Shipped', 'Arrived', 'Returned', 'No Ship'];

$page_title = 'Edit Class — ' . htmlspecialchars($class['CourseName']);
include 'includes/header.php';
?>

<div class="container-fluid mt-4">
    <nav aria-label="breadcrumb">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= $base ?>/classes.php">Classes</a></li>
            <li class="breadcrumb-item"><a href="<?= $base ?>/class.php?id=<?= htmlspecialchars(urlencode($classId)) ?>"><?= htmlspecialchars($class['CourseShort'] ?: $class['CourseName']) ?></a></li>
            <li class="breadcrumb-item active">Edit</li>
        </ol>
    </nav>

    <form method="post">
        <?= csrfField() ?>

        <!-- Header -->
        <div class="d-flex justify-content-between align-items-center mb-4">
            <div>
                <h1 class="h4 mb-1"><?= htmlspecialchars($class['CourseName']) ?></h1>
                <small class="text-body-secondary">
                    Requested <?= htmlspecialchars($class['Requested'] ?? 'N/A') ?>
                    by <?= htmlspecialchars($class['RequestedBy'] ?? 'N/A') ?>
                </small>
            </div>
            <div class="d-flex gap-2">
                <a href="<?= $base ?>/class.php?id=<?= htmlspecialchars(urlencode($classId)) ?>" class="btn btn-outline-secondary">Cancel</a>
                <button type="submit" class="btn btn-success">Save Class</button>
            </div>
        </div>

        <!-- Top row: core class fields -->
        <div class="row g-3 mb-4">
            <div class="col-md-2">
                <label for="Status" class="form-label">Status</label>
                <select class="form-select" id="Status" name="Status">
                    <?php foreach ($statuses as $s) : ?>
                        <option <?= ($class['Status'] ?? '') === $s ? 'selected' : '' ?>><?= $s ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label for="DeliveryMethod" class="form-label">Method</label>
                <select class="form-select" id="DeliveryMethod" name="DeliveryMethod">
                    <option value="">—</option>
                    <?php foreach ($deliveryMethods as $dm) : ?>
                        <option <?= ($class['DeliveryMethod'] ?? '') === $dm ? 'selected' : '' ?>><?= htmlspecialchars($dm) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label for="Facilitating" class="form-label">Facilitating</label>
                <input type="text" class="form-control" id="Facilitating" name="Facilitating"
                       value="<?= htmlspecialchars($class['Facilitating'] ?? '') ?>">
            </div>
            <div class="col-md-2">
                <label for="Assigned" class="form-label">Assigned</label>
                <select class="form-select" id="Assigned" name="Assigned">
                    <option value="">Unassigned</option>
                    <?php foreach ($people as $p) : ?>
                        <option value="<?= htmlspecialchars($p['IDIR']) ?>"
                                <?= ($class['Assigned'] ?? '') === $p['IDIR'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($p['Name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-1">
                <label for="MinEnroll" class="form-label">Min</label>
                <input type="number" class="form-control" id="MinEnroll" name="MinEnroll"
                       value="<?= (int)($class['MinEnroll'] ?? 0) ?>">
            </div>
            <div class="col-md-1">
                <label for="MaxEnroll" class="form-label">Max</label>
                <input type="number" class="form-control" id="MaxEnroll" name="MaxEnroll"
                       value="<?= (int)($class['MaxEnroll'] ?? 0) ?>">
            </div>
            <div class="col-md-2">
                <div class="form-check mt-4">
                    <input type="checkbox" class="form-check-input" id="Dedicated" name="Dedicated"
                           <?= ($class['Dedicated'] ?? '') === 'Dedicated' ? 'checked' : '' ?>>
                    <label class="form-check-label" for="Dedicated">Dedicated</label>
                </div>
            </div>
        </div>

        <!-- Dates row -->
        <div class="row g-3 mb-4">
            <div class="col-md-2">
                <label for="ItemCode" class="form-label">Item Code</label>
                <input type="text" class="form-control" id="ItemCode" name="ItemCode"
                       value="<?= htmlspecialchars($class['ItemCode'] ?? '') ?>">
            </div>
            <div class="col-md-2">
                <label for="StartDate" class="form-label">Start Date</label>
                <input type="date" class="form-control" id="StartDate" name="StartDate"
                       value="<?= htmlspecialchars($class['StartDate'] ?? '') ?>">
            </div>
            <div class="col-md-2">
                <label for="EndDate" class="form-label">End Date</label>
                <input type="date" class="form-control" id="EndDate" name="EndDate"
                       value="<?= htmlspecialchars($class['EndDate'] ?? '') ?>">
            </div>
            <div class="col-md-2">
                <label for="StartTime" class="form-label">Start Time</label>
                <input type="time" class="form-control" id="StartTime" name="StartTime"
                       value="<?= htmlspecialchars($class['StartTime'] ?? '') ?>">
            </div>
            <div class="col-md-2">
                <label for="EndTime" class="form-label">End Time</label>
                <input type="time" class="form-control" id="EndTime" name="EndTime"
                       value="<?= htmlspecialchars($class['EndTime'] ?? '') ?>">
            </div>
        </div>

        <!-- Enrollment row -->
        <div class="row g-3 mb-4">
            <div class="col-md-2">
                <label for="Enrolled" class="form-label">Enrolled</label>
                <input type="number" class="form-control" id="Enrolled" name="Enrolled"
                       value="<?= (int)($class['Enrolled'] ?? 0) ?>">
            </div>
            <div class="col-md-2">
                <label for="ReservedSeats" class="form-label">Reserved</label>
                <input type="number" class="form-control" id="ReservedSeats" name="ReservedSeats"
                       value="<?= (int)($class['ReservedSeats'] ?? 0) ?>">
            </div>
            <div class="col-md-2">
                <label for="PendingApproval" class="form-label">Pending</label>
                <input type="number" class="form-control" id="PendingApproval" name="PendingApproval"
                       value="<?= (int)($class['PendingApproval'] ?? 0) ?>">
            </div>
            <div class="col-md-2">
                <label for="Waitlisted" class="form-label">Waitlisted</label>
                <input type="number" class="form-control" id="Waitlisted" name="Waitlisted"
                       value="<?= (int)($class['Waitlisted'] ?? 0) ?>">
            </div>
            <div class="col-md-2">
                <label for="Dropped" class="form-label">Dropped</label>
                <input type="number" class="form-control" id="Dropped" name="Dropped"
                       value="<?= (int)($class['Dropped'] ?? 0) ?>">
            </div>
        </div>

        <hr>

        <!-- Three-column: Venue / Shipping / Misc -->
        <div class="row g-4">
            <!-- Venue -->
            <div class="col-md-4">
                <fieldset>
                    <legend class="h5">Venue</legend>
                    <div class="p-3 bg-body-tertiary-subtle rounded">
                        <div class="mb-3">
                            <label for="VenueSelect" class="form-label">Select Venue</label>
                            <select class="form-select" id="VenueSelect" name="VenueID">
                                <option value="">— Custom / TBD —</option>
                                <?php foreach ($venues as $v) : ?>
                                    <option value="<?= (int)$v['VenueID'] ?>"
                                            <?= (int)($class['VenueID'] ?? 0) === (int)$v['VenueID'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($v['VenueName']) ?> (<?= htmlspecialchars($v['City']) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="mb-2">
                            <label for="VenueName" class="form-label">Venue Name</label>
                            <input type="text" class="form-control" id="VenueName" name="VenueName"
                                   value="<?= htmlspecialchars($class['VenueName'] ?? '') ?>">
                        </div>
                        <div class="mb-2">
                            <label for="VenueCity" class="form-label">City</label>
                            <input type="text" class="form-control" id="VenueCity" name="VenueCity"
                                   value="<?= htmlspecialchars($class['VenueCity'] ?? '') ?>">
                        </div>
                        <div class="mb-2">
                            <label for="VenueAddress" class="form-label">Address</label>
                            <input type="text" class="form-control" id="VenueAddress" name="VenueAddress"
                                   value="<?= htmlspecialchars($class['VenueAddress'] ?? '') ?>">
                        </div>
                        <div class="mb-2">
                            <label for="VenuePostalCode" class="form-label">Postal Code</label>
                            <input type="text" class="form-control" id="VenuePostalCode" name="VenuePostalCode"
                                   value="<?= htmlspecialchars($class['VenuePostalCode'] ?? '') ?>">
                        </div>
                        <div class="mb-2">
                            <label for="VenueContactName" class="form-label">Contact Name</label>
                            <input type="text" class="form-control" id="VenueContactName" name="VenueContactName"
                                   value="<?= htmlspecialchars($class['VenueContactName'] ?? '') ?>">
                        </div>
                        <div class="mb-2">
                            <label for="VenuePhone" class="form-label">Phone</label>
                            <input type="text" class="form-control" id="VenuePhone" name="VenuePhone"
                                   value="<?= htmlspecialchars($class['VenuePhone'] ?? '') ?>">
                        </div>
                        <div class="mb-2">
                            <label for="VenueEmail" class="form-label">Email</label>
                            <input type="email" class="form-control" id="VenueEmail" name="VenueEmail"
                                   value="<?= htmlspecialchars($class['VenueEmail'] ?? '') ?>">
                        </div>
                        <div class="mb-2">
                            <label for="VenueAttention" class="form-label">Attention</label>
                            <input type="text" class="form-control" id="VenueAttention" name="VenueAttention"
                                   value="<?= htmlspecialchars($class['VenueAttention'] ?? '') ?>">
                        </div>
                        <div class="mb-0">
                            <label for="VenueCost" class="form-label">Venue Cost</label>
                            <input type="text" class="form-control" id="VenueCost" name="VenueCost"
                                   value="<?= htmlspecialchars($class['venueCost'] ?? '') ?>">
                        </div>
                    </div>
                </fieldset>
            </div>

            <!-- Shipping -->
            <div class="col-md-4">
                <fieldset>
                    <legend class="h5">Shipping</legend>
                    <div class="p-3 bg-body-tertiary-subtle rounded">
                        <div class="form-check mb-3">
                            <input type="checkbox" class="form-check-input" id="VenueNotified" name="VenueNotified"
                                   <?= ($class['VenueNotified'] ?? '') === 'Yes' ? 'checked' : '' ?>>
                            <label class="form-check-label" for="VenueNotified">Venue Notified</label>
                        </div>

                        <div class="mb-3">
                            <label for="ShippingStatus" class="form-label">Shipping Status</label>
                            <select class="form-select" id="ShippingStatus" name="ShippingStatus">
                                <option value="">—</option>
                                <?php foreach ($shippingStatuses as $ss) : ?>
                                    <option <?= ($class['ShippingStatus'] ?? '') === $ss ? 'selected' : '' ?>><?= $ss ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="row g-2 mb-3">
                            <div class="col-6">
                                <label for="ShipDate" class="form-label">Ship Date</label>
                                <input type="date" class="form-control" id="ShipDate" name="ShipDate"
                                       value="<?= htmlspecialchars($class['ShipDate'] ?? '') ?>">
                            </div>
                            <div class="col-6">
                                <label for="Shipper" class="form-label">Shipper</label>
                                <select class="form-select" id="Shipper" name="Shipper">
                                    <option value="">Unassigned</option>
                                    <?php foreach ($people as $p) : ?>
                                        <option value="<?= htmlspecialchars($p['IDIR']) ?>"
                                                <?= ($class['Shipper'] ?? '') === $p['IDIR'] ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($p['Name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="row g-2 mb-3">
                            <div class="col-6">
                                <label for="Boxes" class="form-label">Boxes</label>
                                <input type="number" class="form-control" id="Boxes" name="Boxes"
                                       value="<?= (int)($class['Boxes'] ?? 0) ?>">
                            </div>
                            <div class="col-6">
                                <label for="Weight" class="form-label">Weight</label>
                                <input type="text" class="form-control" id="Weight" name="Weight"
                                       value="<?= htmlspecialchars($class['Weight'] ?? '') ?>">
                            </div>
                        </div>

                        <div class="mb-3">
                            <label for="CheckedBy" class="form-label">Checked By</label>
                            <select class="form-select" id="CheckedBy" name="CheckedBy">
                                <option value="">Not Checked</option>
                                <?php foreach ($people as $p) : ?>
                                    <option value="<?= htmlspecialchars($p['IDIR']) ?>"
                                            <?= ($class['CheckedBy'] ?? '') === $p['IDIR'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($p['Name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="mb-3">
                            <label for="Courier" class="form-label">Courier</label>
                            <input type="text" class="form-control" id="Courier" name="Courier"
                                   value="<?= htmlspecialchars($class['Courier'] ?? '') ?>">
                        </div>

                        <div class="row g-2 mb-3">
                            <div class="col-6">
                                <label for="TrackingOut" class="form-label">Tracking Out</label>
                                <input type="text" class="form-control" id="TrackingOut" name="TrackingOut"
                                       value="<?= htmlspecialchars($class['TrackingOut'] ?? '') ?>">
                            </div>
                            <div class="col-6">
                                <label for="TrackingIn" class="form-label">Tracking In</label>
                                <input type="text" class="form-control" id="TrackingIn" name="TrackingIn"
                                       value="<?= htmlspecialchars($class['TrackingIn'] ?? '') ?>">
                            </div>
                        </div>

                        <div class="mb-0">
                            <label for="PickupIn" class="form-label">Incoming Pickup #</label>
                            <input type="text" class="form-control" id="PickupIn" name="PickupIn"
                                   value="<?= htmlspecialchars($class['PickupIn'] ?? '') ?>">
                        </div>
                    </div>
                </fieldset>
            </div>

            <!-- Misc -->
            <div class="col-md-4">
                <fieldset>
                    <legend class="h5">Webinar &amp; Evaluations</legend>
                    <div class="p-3 bg-body-tertiary-subtle rounded">
                        <div class="row g-2 mb-3">
                            <div class="col-6">
                                <label for="WebinarDate" class="form-label">Webinar Date</label>
                                <input type="date" class="form-control" id="WebinarDate" name="WebinarDate"
                                       value="<?= htmlspecialchars($class['WebinarDate'] ?? '') ?>">
                            </div>
                            <div class="col-6">
                                <label for="WebinarLink" class="form-label">Webinar Link</label>
                                <input type="url" class="form-control" id="WebinarLink" name="WebinarLink"
                                       value="<?= htmlspecialchars($class['WebinarLink'] ?? '') ?>">
                            </div>
                        </div>

                        <div class="mb-3">
                            <label for="EvaluationsLink" class="form-label">Evaluations Link</label>
                            <input type="url" class="form-control" id="EvaluationsLink" name="EvaluationsLink"
                                   value="<?= htmlspecialchars($class['EvaluationsLink'] ?? '') ?>">
                        </div>

                        <div class="row g-2 mb-3">
                            <div class="col-4">
                                <div class="form-check">
                                    <input type="checkbox" class="form-check-input" id="EvaluationsSent" name="EvaluationsSent"
                                           <?= ($class['EvaluationsSent'] ?? '') === 'Yes' ? 'checked' : '' ?>>
                                    <label class="form-check-label" for="EvaluationsSent">Evals Sent</label>
                                </div>
                            </div>
                            <div class="col-4">
                                <div class="form-check">
                                    <input type="checkbox" class="form-check-input" id="EvaluationsReturned" name="EvaluationsReturned"
                                           <?= ($class['EvaluationsReturned'] ?? '') === 'Yes' ? 'checked' : '' ?>>
                                    <label class="form-check-label" for="EvaluationsReturned">Evals Returned</label>
                                </div>
                            </div>
                            <div class="col-4">
                                <div class="form-check">
                                    <input type="checkbox" class="form-check-input" id="AttendanceReturned" name="AttendanceReturned"
                                           <?= ($class['AttendanceReturned'] ?? '') === 'Yes' ? 'checked' : '' ?>>
                                    <label class="form-check-label" for="AttendanceReturned">Roster Returned</label>
                                </div>
                            </div>
                        </div>

                        <div class="mb-0">
                            <label for="RequestNotes" class="form-label">Request Notes</label>
                            <textarea class="form-control" id="RequestNotes" name="RequestNotes" rows="5"><?= htmlspecialchars($class['RequestNotes'] ?? '') ?></textarea>
                            <div class="form-text text-warning-emphasis">
                                These are the original request notes. Use the Notes feature on the class page for admin notes.
                            </div>
                        </div>
                    </div>
                </fieldset>
            </div>
        </div>

        <!-- Bottom save -->
        <div class="d-flex justify-content-end gap-2 mt-4 mb-4">
            <a href="<?= $base ?>/class.php?id=<?= htmlspecialchars(urlencode($classId)) ?>" class="btn btn-outline-secondary">Cancel</a>
            <button type="submit" class="btn btn-success">Save Class</button>
        </div>
    </form>
</div>

<?php require_once 'includes/footer.php'; ?>
