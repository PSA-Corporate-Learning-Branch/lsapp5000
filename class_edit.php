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
            status = :status,
            dedicated = :dedicated,
            item_code = :item_code,
            start_date = :start_date,
            end_date = :end_date,
            start_time = :start_time,
            end_time = :end_time,
            delivery_method = :delivery_method,
            assigned_person_id = :assigned_person_id,
            min_enroll = :min_enroll,
            max_enroll = :max_enroll,
            enrolled = :enrolled,
            reserved_seats = :reserved,
            pending_approval = :pending,
            waitlisted = :waitlisted,
            dropped = :dropped,
            venue_id = :venue_id,
            venue_name = :venue_name,
            venue_city = :venue_city,
            venue_address = :venue_address,
            venue_postal_code = :venue_postal,
            venue_contact_name = :venue_contact,
            venue_phone = :venue_phone,
            venue_email = :venue_email,
            venue_attention = :venue_attention,
            venue_cost = :venue_cost,
            venue_notified = :venue_notified,
            ship_date = :ship_date,
            shipping_status = :shipping_status,
            boxes = :boxes,
            weight = :weight,
            courier = :courier,
            tracking_out = :tracking_out,
            tracking_in = :tracking_in,
            pickup_in = :pickup_in,
            webinar_link = :webinar_link,
            webinar_date = :webinar_date,
            attendance_returned = :attendance,
            evaluations_returned = :evals_returned,
            evaluations_sent = :evals_sent,
            evaluations_link = :evals_link,
            request_notes = :request_notes,
            modified = :modified,
            modified_by_person_id = (SELECT id FROM people WHERE idir = :modified_by_idir COLLATE NOCASE)
        WHERE class_id = :class_id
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
        ':assigned_person_id' => resolvePersonId($db, (string)($_POST['Assigned'] ?? '')),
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
        ':shipping_status' => $_POST['ShippingStatus'] ?? '',
        ':boxes' => (int)($_POST['Boxes'] ?? 0),
        ':weight' => (float)($_POST['Weight'] ?? 0),
        ':courier' => $_POST['Courier'] ?? '',
        ':tracking_out' => trim($_POST['TrackingOut'] ?? ''),
        ':tracking_in' => trim($_POST['TrackingIn'] ?? ''),
        ':pickup_in' => trim($_POST['PickupIn'] ?? ''),
        ':webinar_link' => trim($_POST['WebinarLink'] ?? ''),
        ':webinar_date' => $_POST['WebinarDate'] ?? '',
        ':attendance' => isset($_POST['AttendanceReturned']) ? 'Yes' : 'Not',
        ':evals_returned' => isset($_POST['EvaluationsReturned']) ? 'Yes' : 'Not',
        ':evals_sent' => isset($_POST['EvaluationsSent']) ? 'Yes' : 'Not',
        ':evals_link' => trim($_POST['EvaluationsLink'] ?? ''),
        ':request_notes' => sanitizeText($_POST['RequestNotes'] ?? ''),
        ':modified' => date('Y-m-d H:i:s'),
        ':modified_by_idir' => $currentUser,
    ]);

    require_once __DIR__ . '/includes/class_service.php';
    setClassFacilitators($db, $classId, $_POST['Facilitating'] ?? []);

    redirectWithFlash($base . '/class.php?id=' . urlencode($classId), 'Class updated.', 'success');
}

// Load class
$classStmt = $db->prepare("
    SELECT cl.*, c.course_name, c.course_short,
        (SELECT GROUP_CONCAT(p.id, ',')
            FROM classes_people cp 
            JOIN people p ON p.id = cp.person_id
            WHERE cp.class_id = cl.class_id 
            AND cp.role = 'Facilitator' 
            AND cp.ended_at IS NULL) AS facilitating_ids,
        assigned_p.idir AS assigned_idir,
        rb_p.idir AS requested_by_idir,
        rb_p.name AS requested_by_name,
        v.venue_name AS venue_name_live,
        v.contact_name,
        v.business_phone,
        v.address,
        v.city,
        v.state_province,
        v.zip_postal,
        v.email AS venue_email_live,
        v.active AS venue_active
    FROM classes cl
    JOIN courses c ON cl.course_id = c.course_id
    LEFT JOIN people assigned_p ON assigned_p.id = cl.assigned_person_id
    LEFT JOIN people rb_p ON rb_p.id = cl.requested_by_person_id
    LEFT JOIN venues v ON cl.venue_id = v.venue_id
    WHERE cl.class_id = :id
");
$classStmt->execute([':id' => $classId]);
$class = $classStmt->fetch();

if (!$class) {
    header('Location: classes.php');
    exit;
}

// Load venues for dropdown
$venues = $db->query("SELECT venue_id, venue_name, city, active FROM venues ORDER BY venue_name")->fetchAll(PDO::FETCH_ASSOC);

// Delivery methods
$deliveryMethods = $db->query("SELECT name FROM delivery_methods ORDER BY display_order")->fetchAll(PDO::FETCH_COLUMN);

// Status options
$statuses = ['Draft', 'Requested', 'Pending', 'Active', 'Closed', 'Inactive', 'Deleted'];

// Shipping statuses
$shippingStatuses = ['To Ship', 'Shipped', 'Arrived', 'Returned', 'No Ship'];

$page_title = 'Edit Class — ' . htmlspecialchars($class['course_name']);
include 'includes/header.php';
?>

<div class="container-fluid mt-4">
    <nav aria-label="breadcrumb">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= $base ?>/classes.php">Classes</a></li>
            <li class="breadcrumb-item"><a href="<?= $base ?>/class.php?id=<?= htmlspecialchars(urlencode($classId)) ?>"><?= htmlspecialchars($class['course_short'] ?: $class['course_name']) ?></a></li>
            <li class="breadcrumb-item active">Edit</li>
        </ol>
    </nav>

    <form method="post">
        <?= csrfField() ?>

        <!-- Header -->
        <div class="d-flex justify-content-between align-items-center mb-4">
            <div>
                <h1 class="h4 mb-1"><?= htmlspecialchars($class['course_name']) ?><?= docInfoIcon('docs/guides/classes.md', 'About classes') ?></h1>
                <small class="text-body-secondary">
                    Requested <?= htmlspecialchars($class['requested'] ?? 'N/A') ?>
                    by <?= htmlspecialchars($class['requested_by_name'] ?: $class['requested_by_idir'] ?: 'N/A') ?>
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
                        <option <?= ($class['status'] ?? '') === $s ? 'selected' : '' ?>><?= $s ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label for="DeliveryMethod" class="form-label">Method</label>
                <select class="form-select" id="DeliveryMethod" name="DeliveryMethod">
                    <option value="">—</option>
                    <?php foreach ($deliveryMethods as $dm) : ?>
                        <option <?= ($class['delivery_method'] ?? '') === $dm ? 'selected' : '' ?>><?= htmlspecialchars($dm) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-4">
                <?php
                $facilitatorIds = array_values(array_filter(array_map(
                    'intval',
                    explode(',', (string)($class['facilitating_ids'] ?? ''))
                )));
                ?>
                <?= peopleMultiPickerField($db, [
                    'name' => 'Facilitating',
                    'scope' => 'active',
                    'label' => 'Facilitating',
                    'row_label' => 'Facilitator',
                    'add_label' => 'Add facilitator',
                    'selected_ids' => $facilitatorIds,
                    'blank_rows' => 1,
                ]) ?>
            </div>
            <div class="col-md-2">
                <?= peoplePickerField($db, [
                    'name' => 'Assigned',
                    'scope' => 'active',
                    'label' => 'Assigned',
                    'placeholder' => 'Unassigned — type a name…',
                    'selected' => $class['assigned_person_id'] ?? '',
                    'auto_submit' => false,
                    'show_submit' => false,
                ]) ?>
            </div>
            <div class="col-md-1">
                <label for="MinEnroll" class="form-label">Min</label>
                <input type="number" class="form-control" id="MinEnroll" name="MinEnroll"
                       value="<?= (int)($class['min_enroll'] ?? 0) ?>">
            </div>
            <div class="col-md-1">
                <label for="MaxEnroll" class="form-label">Max</label>
                <input type="number" class="form-control" id="MaxEnroll" name="MaxEnroll"
                       value="<?= (int)($class['max_enroll'] ?? 0) ?>">
            </div>
            <div class="col-md-2">
                <div class="form-check mt-4">
                    <input type="checkbox" class="form-check-input" id="Dedicated" name="Dedicated"
                           <?= ($class['dedicated'] ?? '') === 'Dedicated' ? 'checked' : '' ?>>
                    <label class="form-check-label" for="Dedicated">Dedicated</label>
                </div>
            </div>
        </div>

        <!-- Dates row -->
        <div class="row g-3 mb-4">
            <div class="col-md-2">
                <label for="ItemCode" class="form-label">Item Code</label>
                <input type="text" class="form-control" id="ItemCode" name="ItemCode"
                       value="<?= htmlspecialchars($class['item_code'] ?? '') ?>">
            </div>
            <div class="col-md-2">
                <label for="StartDate" class="form-label">Start Date</label>
                <input type="date" class="form-control" id="StartDate" name="StartDate"
                       value="<?= htmlspecialchars($class['start_date'] ?? '') ?>">
            </div>
            <div class="col-md-2">
                <label for="EndDate" class="form-label">End Date</label>
                <input type="date" class="form-control" id="EndDate" name="EndDate"
                       value="<?= htmlspecialchars($class['end_date'] ?? '') ?>">
            </div>
            <div class="col-md-2">
                <label for="StartTime" class="form-label">Start Time</label>
                <input type="time" class="form-control" id="StartTime" name="StartTime"
                       value="<?= htmlspecialchars($class['start_time'] ?? '') ?>">
            </div>
            <div class="col-md-2">
                <label for="EndTime" class="form-label">End Time</label>
                <input type="time" class="form-control" id="EndTime" name="EndTime"
                       value="<?= htmlspecialchars($class['end_time'] ?? '') ?>">
            </div>
        </div>

        <!-- Enrollment row -->
        <div class="row g-3 mb-4">
            <div class="col-md-2">
                <label for="Enrolled" class="form-label">Enrolled</label>
                <input type="number" class="form-control" id="Enrolled" name="Enrolled"
                       value="<?= (int)($class['enrolled'] ?? 0) ?>">
            </div>
            <div class="col-md-2">
                <label for="ReservedSeats" class="form-label">Reserved</label>
                <input type="number" class="form-control" id="ReservedSeats" name="ReservedSeats"
                       value="<?= (int)($class['reserved_seats'] ?? 0) ?>">
            </div>
            <div class="col-md-2">
                <label for="PendingApproval" class="form-label">Pending</label>
                <input type="number" class="form-control" id="PendingApproval" name="PendingApproval"
                       value="<?= (int)($class['pending_approval'] ?? 0) ?>">
            </div>
            <div class="col-md-2">
                <label for="Waitlisted" class="form-label">Waitlisted</label>
                <input type="number" class="form-control" id="Waitlisted" name="Waitlisted"
                       value="<?= (int)($class['waitlisted'] ?? 0) ?>">
            </div>
            <div class="col-md-2">
                <label for="Dropped" class="form-label">Dropped</label>
                <input type="number" class="form-control" id="Dropped" name="Dropped"
                       value="<?= (int)($class['dropped'] ?? 0) ?>">
            </div>
        </div>

        <hr>

        <!-- Three-column: Venue / Shipping / Misc -->
        <div class="row g-4">
            <!-- Venue -->
            <div class="col-md-4">
                <fieldset>
                    <legend class="h5">Venue<?= docInfoIcon('docs/guides/venues.md', 'About venues') ?></legend>
                    <div class="p-3 bg-body-tertiary-subtle rounded">
                        <div class="mb-3">
                            <label for="VenueSelect" class="form-label">Select Venue</label>
                            <?= $class['venue_active'] === 0 ? '<i class="bi bi-exclamation-triangle text-warning-emphasis"></i>' : '' ?>
                            <?php $city = $class['city'] ?? ''; ?>
                            <select class="form-select" id="VenueSelect" name="VenueID">
                                <option value="">— Custom / TBD —</option>
                                <?php foreach ($venues as $v) : ?>
                                    <?php if (!empty($city) && $v['city'] !== $city) {
                                        continue;
                                    } ?>
                                    <?php if ($v['active'] === 1 || (int)($class['venue_id'] ?? 0) === (int)$v['venue_id']) : ?>
                                        <option value="<?= (int)$v['venue_id'] ?>"
                                                <?= (int)($class['venue_id'] ?? 0) === (int)$v['venue_id'] ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($v['venue_name']) ?> (<?= htmlspecialchars($v['city']) ?>)
                                        </option>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </select>
                            <?php if ($class['venue_active'] === 0) : ?>
                                <div class="alert alert-warning py-1 mt-1" role="alert">
                                    Current assigned <a href="<?= $base ?>/venue.php?id=<?= htmlspecialchars(urlencode($class['venue_id'])) ?>">venue</a> is inactive.
                                </div>
                            <?php endif; ?>
                        </div>

                        <div class="mb-2">
                            <label for="VenueName" class="form-label">Venue Name</label>
                            <input type="text" class="form-control" id="VenueName" name="VenueName"
                                   value="<?= htmlspecialchars($class['venue_name'] ?? '') ?>">
                        </div>
                        <div class="mb-2">
                            <label for="VenueCity" class="form-label">City</label>
                            <input type="text" class="form-control" id="VenueCity" name="VenueCity"
                                   value="<?= htmlspecialchars($class['venue_city'] ?? '') ?>">
                        </div>
                        <div class="mb-2">
                            <label for="VenueAddress" class="form-label">Address</label>
                            <input type="text" class="form-control" id="VenueAddress" name="VenueAddress"
                                   value="<?= htmlspecialchars($class['venue_address'] ?? '') ?>">
                        </div>
                        <div class="mb-2">
                            <label for="VenuePostalCode" class="form-label">Postal Code</label>
                            <input type="text" class="form-control" id="VenuePostalCode" name="VenuePostalCode"
                                   value="<?= htmlspecialchars($class['venue_postal_code'] ?? '') ?>">
                        </div>
                        <div class="mb-2">
                            <label for="VenueContactName" class="form-label">Contact Name</label>
                            <input type="text" class="form-control" id="VenueContactName" name="VenueContactName"
                                   value="<?= htmlspecialchars($class['venue_contact_name'] ?? '') ?>">
                        </div>
                        <div class="mb-2">
                            <label for="VenuePhone" class="form-label">Phone</label>
                            <input type="text" class="form-control" id="VenuePhone" name="VenuePhone"
                                   value="<?= htmlspecialchars($class['venue_phone'] ?? '') ?>">
                        </div>
                        <div class="mb-2">
                            <label for="VenueEmail" class="form-label">Email</label>
                            <input type="email" class="form-control" id="VenueEmail" name="VenueEmail"
                                   value="<?= htmlspecialchars($class['venue_email'] ?? '') ?>">
                        </div>
                        <div class="mb-2">
                            <label for="VenueAttention" class="form-label">Attention</label>
                            <input type="text" class="form-control" id="VenueAttention" name="VenueAttention"
                                   value="<?= htmlspecialchars($class['venue_attention'] ?? '') ?>">
                        </div>
                        <div class="mb-0">
                            <label for="VenueCost" class="form-label">Venue Cost</label>
                            <input type="text" class="form-control" id="VenueCost" name="VenueCost"
                                   value="<?= htmlspecialchars($class['venue_cost'] ?? '') ?>">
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
                                   <?= ($class['venue_notified'] ?? '') === 'Yes' ? 'checked' : '' ?>>
                            <label class="form-check-label" for="VenueNotified">Venue Notified</label>
                        </div>

                        <div class="mb-3">
                            <label for="ShippingStatus" class="form-label">Shipping Status</label>
                            <select class="form-select" id="ShippingStatus" name="ShippingStatus">
                                <option value="">—</option>
                                <?php foreach ($shippingStatuses as $ss) : ?>
                                    <option <?= ($class['shipping_status'] ?? '') === $ss ? 'selected' : '' ?>><?= $ss ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="row g-2 mb-3">
                            <div class="col-6">
                                <label for="ShipDate" class="form-label">Ship Date</label>
                                <input type="date" class="form-control" id="ShipDate" name="ShipDate"
                                       value="<?= htmlspecialchars($class['ship_date'] ?? '') ?>">
                            </div>
                            <div class="col-6">
                                <label for="Boxes" class="form-label">Boxes</label>
                                <input type="number" class="form-control" id="Boxes" name="Boxes"
                                       value="<?= (int)($class['boxes'] ?? 0) ?>">
                            </div>
                        </div>

                        <div class="mb-3">
                            <label for="Weight" class="form-label">Weight</label>
                            <input type="text" class="form-control" id="Weight" name="Weight"
                                   value="<?= htmlspecialchars($class['weight'] ?? '') ?>">
                        </div>

                        <div class="mb-3">
                            <label for="Courier" class="form-label">Courier</label>
                            <input type="text" class="form-control" id="Courier" name="Courier"
                                   value="<?= htmlspecialchars($class['courier'] ?? '') ?>">
                        </div>

                        <div class="row g-2 mb-3">
                            <div class="col-6">
                                <label for="TrackingOut" class="form-label">Tracking Out</label>
                                <input type="text" class="form-control" id="TrackingOut" name="TrackingOut"
                                       value="<?= htmlspecialchars($class['tracking_out'] ?? '') ?>">
                            </div>
                            <div class="col-6">
                                <label for="TrackingIn" class="form-label">Tracking In</label>
                                <input type="text" class="form-control" id="TrackingIn" name="TrackingIn"
                                       value="<?= htmlspecialchars($class['tracking_in'] ?? '') ?>">
                            </div>
                        </div>

                        <div class="mb-0">
                            <label for="PickupIn" class="form-label">Incoming Pickup #</label>
                            <input type="text" class="form-control" id="PickupIn" name="PickupIn"
                                   value="<?= htmlspecialchars($class['pickup_in'] ?? '') ?>">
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
                                       value="<?= htmlspecialchars($class['webinar_date'] ?? '') ?>">
                            </div>
                            <div class="col-6">
                                <label for="WebinarLink" class="form-label">Webinar Link</label>
                                <input type="url" class="form-control" id="WebinarLink" name="WebinarLink"
                                       value="<?= htmlspecialchars($class['webinar_link'] ?? '') ?>">
                            </div>
                        </div>

                        <div class="mb-3">
                            <label for="EvaluationsLink" class="form-label">Evaluations Link</label>
                            <input type="url" class="form-control" id="EvaluationsLink" name="EvaluationsLink"
                                   value="<?= htmlspecialchars($class['evaluations_link'] ?? '') ?>">
                        </div>

                        <div class="row g-2 mb-3">
                            <div class="col-4">
                                <div class="form-check">
                                    <input type="checkbox" class="form-check-input" id="EvaluationsSent" name="EvaluationsSent"
                                           <?= ($class['evaluations_sent'] ?? '') === 'Yes' ? 'checked' : '' ?>>
                                    <label class="form-check-label" for="EvaluationsSent">Evals Sent</label>
                                </div>
                            </div>
                            <div class="col-4">
                                <div class="form-check">
                                    <input type="checkbox" class="form-check-input" id="EvaluationsReturned" name="EvaluationsReturned"
                                           <?= ($class['evaluations_returned'] ?? '') === 'Yes' ? 'checked' : '' ?>>
                                    <label class="form-check-label" for="EvaluationsReturned">Evals Returned</label>
                                </div>
                            </div>
                            <div class="col-4">
                                <div class="form-check">
                                    <input type="checkbox" class="form-check-input" id="AttendanceReturned" name="AttendanceReturned"
                                           <?= ($class['attendance_returned'] ?? '') === 'Yes' ? 'checked' : '' ?>>
                                    <label class="form-check-label" for="AttendanceReturned">Roster Returned</label>
                                </div>
                            </div>
                        </div>

                        <div class="mb-0">
                            <label for="RequestNotes" class="form-label">Request Notes</label>
                            <textarea class="form-control" id="RequestNotes" name="RequestNotes" rows="5"><?= htmlspecialchars($class['request_notes'] ?? '') ?></textarea>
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
