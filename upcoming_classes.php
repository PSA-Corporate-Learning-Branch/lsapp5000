<?php
require_once 'db_connection.php';

// Get filter parameters
$search = $_GET['search'] ?? '';
$dateFrom = $_GET['date_from'] ?? '';
$dateTo = $_GET['date_to'] ?? '';
$deliveryMethods = $_GET['delivery_methods'] ?? [];
$cities = $_GET['cities'] ?? [];
$statuses = $_GET['statuses'] ?? ['Active'];
$enrollmentStatus = $_GET['enrollment_status'] ?? '';
$sortOrder = $_GET['sort'] ?? 'date';

// Ensure arrays for multi-select filters
if (!is_array($deliveryMethods)) $deliveryMethods = [];
if (!is_array($cities)) $cities = [];
if (!is_array($statuses)) $statuses = [];

// Get filter options from database
$deliveryOptions = [];
$stmt = $db->query("SELECT DISTINCT DeliveryMethod FROM classes WHERE DeliveryMethod IS NOT NULL AND DeliveryMethod <> '' ORDER BY DeliveryMethod");
while ($row = $stmt->fetch()) {
    $deliveryOptions[] = $row['DeliveryMethod'];
}

$cityOptions = [];
$stmt = $db->query("SELECT DISTINCT v.City FROM classes cl LEFT JOIN venues v ON cl.VenueID = v.VenueID WHERE v.City IS NOT NULL ORDER BY v.City");
while ($row = $stmt->fetch()) {
    $cityOptions[] = $row['City'];
}

// Build search conditions
$conditions = ["cl.StartDate >= date('now')", "c.Status = 'Active'"];
$params = [];

// Search filter
if ($search) {
    $conditions[] = "(c.CourseName LIKE :search OR cl.ItemCode LIKE :search OR v.VenueName LIKE :search)";
    $params[':search'] = '%' . $search . '%';
}

// Date range filters
if ($dateFrom) {
    $conditions[] = "cl.StartDate >= :dateFrom";
    $params[':dateFrom'] = $dateFrom;
}

if ($dateTo) {
    $conditions[] = "cl.StartDate <= :dateTo";
    $params[':dateTo'] = $dateTo;
}

// Delivery method filter
if (!empty($deliveryMethods)) {
    $deliveryPlaceholders = [];
    foreach ($deliveryMethods as $index => $method) {
        $placeholder = ':delivery' . $index;
        $deliveryPlaceholders[] = $placeholder;
        $params[$placeholder] = $method;
    }
    $conditions[] = "cl.DeliveryMethod IN (" . implode(',', $deliveryPlaceholders) . ")";
}

// City filter
if (!empty($cities)) {
    $cityPlaceholders = [];
    foreach ($cities as $index => $city) {
        $placeholder = ':city' . $index;
        $cityPlaceholders[] = $placeholder;
        $params[$placeholder] = $city;
    }
    $conditions[] = "v.City IN (" . implode(',', $cityPlaceholders) . ")";
}

// Status filter
if (!empty($statuses)) {
    $statusPlaceholders = [];
    foreach ($statuses as $index => $status) {
        $placeholder = ':status' . $index;
        $statusPlaceholders[] = $placeholder;
        $params[$placeholder] = $status;
    }
    $conditions[] = "cl.Status IN (" . implode(',', $statusPlaceholders) . ")";
}

// Enrollment status filter
if ($enrollmentStatus === 'available') {
    $conditions[] = "(cl.MaxEnroll IS NULL OR cl.Enrolled < cl.MaxEnroll)";
} elseif ($enrollmentStatus === 'full') {
    $conditions[] = "(cl.MaxEnroll IS NOT NULL AND cl.Enrolled >= cl.MaxEnroll)";
} elseif ($enrollmentStatus === 'waitlisted') {
    $conditions[] = "cl.Waitlisted > 0";
}

// Build query
$whereClause = 'WHERE ' . implode(' AND ', $conditions);

// Sorting
$orderBy = match($sortOrder) {
    'course' => 'c.CourseName ASC, cl.StartDate ASC',
    'venue' => 'v.VenueName ASC, cl.StartDate ASC',
    'enrollment' => 'cl.Enrolled DESC, cl.StartDate ASC',
    default => 'CASE WHEN cl.StartDate IS NULL THEN 1 ELSE 0 END, cl.StartDate ASC, c.CourseName'
};

$query = "
    SELECT
        cl.ClassID,
        cl.ItemCode,
        c.CourseID,
        c.CourseName,
        cl.StartDate,
        cl.EndDate,
        v.VenueName,
        v.City,
        cl.Enrolled,
        cl.Waitlisted,
        cl.MaxEnroll,
        cl.Status,
        cl.DeliveryMethod
    FROM classes cl
    JOIN courses c ON cl.CourseID = c.CourseID
    LEFT JOIN venues v ON cl.VenueID = v.VenueID
    $whereClause
    ORDER BY $orderBy
";

$stmt = $db->prepare($query);
$stmt->execute($params);
$classes = $stmt->fetchAll();

// Get facilitators for each class
$facilitators = [];
if (!empty($classes)) {
    $classIds = array_column($classes, 'ClassID');
    $placeholders = str_repeat('?,', count($classIds) - 1) . '?';
    
    $facilQuery = "
        SELECT 
            cl.ClassID,
            p.Name,
            p.Email,
            cp.Role
        FROM classes cl
        JOIN courses_people cp ON cl.CourseID = cp.CourseID
        JOIN people p ON cp.IDIR = p.IDIR
        WHERE cl.ClassID IN ($placeholders)
        AND cp.Role IN ('Facilitator', 'Instructor', 'Lead')
        ORDER BY cl.ClassID, cp.Role, p.Name
    ";
    
    $facilStmt = $db->prepare($facilQuery);
    $facilStmt->execute($classIds);
    $facilResults = $facilStmt->fetchAll();
    
    foreach ($facilResults as $facil) {
        $facilitators[$facil['ClassID']][] = $facil;
    }
}

$page_title = 'Upcoming Classes';
include 'includes/header.php';
?>

    <div class="container-fluid">
        <div class="row">
            <!-- Sidebar Filters -->
            <div class="col-md-3 bg-body-tertiary-subtle border-end p-4" style="min-height: 100vh;">
                <h5 class="mb-4">Filters</h5>

                <form method="get" action="">
                    <!-- Search -->
                    <div class="mb-4">
                        <h6 class="text-body-emphasis fw-semibold mb-3">Search Classes</h6>
                        <input type="text" class="form-control form-control-lg mb-3"
                               name="search" value="<?= htmlspecialchars($search) ?>"
                               placeholder="Course, item code, venue...">
                    </div>

                    <!-- Date Range -->
                    <div class="mb-4">
                        <h6 class="text-body-emphasis fw-semibold mb-3">Date Range</h6>
                        <div class="mb-2">
                            <label for="date_from" class="form-label small">From</label>
                            <input type="date" class="form-control" id="date_from" name="date_from"
                                   value="<?= htmlspecialchars($dateFrom) ?>">
                        </div>
                        <div>
                            <label for="date_to" class="form-label small">To</label>
                            <input type="date" class="form-control" id="date_to" name="date_to"
                                   value="<?= htmlspecialchars($dateTo) ?>">
                        </div>
                    </div>

                    <!-- Status -->
                    <div class="mb-4">
                        <h6 class="text-body-emphasis fw-semibold mb-3">Status</h6>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="statuses[]" value="Active"
                                   id="status_active" <?= in_array('Active', $statuses) ? 'checked' : '' ?>>
                            <label class="form-check-label" for="status_active">Active</label>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="statuses[]" value="Pending"
                                   id="status_pending" <?= in_array('Pending', $statuses) ? 'checked' : '' ?>>
                            <label class="form-check-label" for="status_pending">Pending</label>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="statuses[]" value="Closed"
                                   id="status_closed" <?= in_array('Closed', $statuses) ? 'checked' : '' ?>>
                            <label class="form-check-label" for="status_closed">Closed</label>
                        </div>
                    </div>

                    <!-- Enrollment Status -->
                    <div class="mb-4">
                        <h6 class="text-body-emphasis fw-semibold mb-3">Enrollment Status</h6>
                        <select class="form-select" name="enrollment_status">
                            <option value="">All Classes</option>
                            <option value="available" <?= $enrollmentStatus === 'available' ? 'selected' : '' ?>>Spots Available</option>
                            <option value="full" <?= $enrollmentStatus === 'full' ? 'selected' : '' ?>>Full</option>
                            <option value="waitlisted" <?= $enrollmentStatus === 'waitlisted' ? 'selected' : '' ?>>Has Waitlist</option>
                        </select>
                    </div>

                    <!-- Delivery Methods -->
                    <?php if (!empty($deliveryOptions)): ?>
                    <div class="mb-4">
                        <h6 class="text-body-emphasis fw-semibold mb-3">Delivery Method</h6>
                        <?php foreach ($deliveryOptions as $method): ?>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="delivery_methods[]"
                                   value="<?= htmlspecialchars($method) ?>"
                                   id="delivery_<?= md5($method) ?>"
                                   <?= in_array($method, $deliveryMethods) ? 'checked' : '' ?>>
                            <label class="form-check-label" for="delivery_<?= md5($method) ?>">
                                <?= htmlspecialchars($method) ?>
                            </label>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>

                    <!-- Cities -->
                    <?php if (!empty($cityOptions)): ?>
                    <div class="mb-4">
                        <h6 class="text-body-emphasis fw-semibold mb-3">Location</h6>
                        <select class="form-select" name="cities[]" multiple size="6">
                            <?php foreach ($cityOptions as $city): ?>
                            <option value="<?= htmlspecialchars($city) ?>"
                                    <?= in_array($city, $cities) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($city) ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-text small">Hold Ctrl/Cmd for multiple</div>
                    </div>
                    <?php endif; ?>

                    <button type="submit" class="btn btn-primary w-100 mb-2">Apply Filters</button>
                    <a href="upcoming_classes.php" class="btn btn-outline-secondary w-100">Clear All</a>
                </form>
            </div>

            <!-- Main Content -->
            <div class="col-md-9 p-4">
                <!-- Header -->
                <div class="bg-body-secondary-subtle p-4 rounded-top mb-0">
                    <div class="d-flex align-items-center justify-content-between">
                        <div>
                            <h1 class="mb-2">Upcoming Classes</h1>
                            <p class="text-body-secondary mb-0">Current and upcoming scheduled classes</p>
                        </div>
                        <div class="d-flex align-items-center">
                            <div class="text-body-emphasis me-3">
                                <strong><?= count($classes) ?></strong> class<?= count($classes) !== 1 ? 'es' : '' ?>
                            </div>
                            <form method="get" class="d-flex">
                                <?php foreach ($_GET as $key => $value): ?>
                                    <?php if ($key !== 'sort'): ?>
                                        <?php if (is_array($value)): ?>
                                            <?php foreach ($value as $v): ?>
                                                <input type="hidden" name="<?= htmlspecialchars($key) ?>[]" value="<?= htmlspecialchars($v) ?>">
                                            <?php endforeach; ?>
                                        <?php else: ?>
                                            <input type="hidden" name="<?= htmlspecialchars($key) ?>" value="<?= htmlspecialchars($value) ?>">
                                        <?php endif; ?>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                                <select name="sort" class="form-select form-select-sm" style="width: auto;" onchange="this.form.submit()">
                                    <option value="date" <?= $sortOrder === 'date' ? 'selected' : '' ?>>Sort by Date</option>
                                    <option value="course" <?= $sortOrder === 'course' ? 'selected' : '' ?>>Sort by Course</option>
                                    <option value="venue" <?= $sortOrder === 'venue' ? 'selected' : '' ?>>Sort by Venue</option>
                                    <option value="enrollment" <?= $sortOrder === 'enrollment' ? 'selected' : '' ?>>Sort by Enrollment</option>
                                </select>
                            </form>
                        </div>
                    </div>
                </div>

                <?php if (count($classes) > 0): ?>
                    <div class="card bg-body-tertiary-subtle mt-3">
                        <div class="card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-hover mb-0 table-striped align-middle">
                                    <thead class="table-dark-subtle">
                                        <tr>
                                            <th scope="col">Item Code</th>
                                            <th scope="col" width="185">Start Date</th>
                                            <th scope="col">Course Name</th>
                                            <th scope="col">Location</th>
                                            <th scope="col">Facilitators</th>
                                            <th scope="col">Enrollment</th>
                                            <th scope="col">Waitlisted</th>
                                            <th scope="col">Status</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                <?php foreach ($classes as $class): ?>
                                    <tr>
                                        <td>
                                            <code class="text-body-emphasis"><?= htmlspecialchars($class['ItemCode'] ?? 'N/A') ?></code>
                                        </td>
                                        <td>
                                            <?php 
                                            if ($class['StartDate']) {
                                                echo '<a href="class_detail.php?id=' . $class['ClassID'] . '" class="text-decoration-none">';
                                                echo '' . date('D M j', strtotime($class['StartDate'])) . '';
                                                echo '</a>';
                                            } else {
                                                echo '<a href="class_detail.php?id=' . $class['ClassID'] . '" class="text-decoration-none">';
                                                echo '<span class="text-warning">TBD</span>';
                                                echo '</a>';
                                            }
                                            ?>
                                        </td>
                                        <td>
                                            <a href="course_view.php?id=<?= $class['CourseID'] ?>" class="text-decoration-none">
                                                <?= htmlspecialchars($class['CourseName']) ?>
                                            </a>
                                            <?php if ($class['DeliveryMethod']): ?>
                                                <br><small class="text-body-secondary"><?= htmlspecialchars($class['DeliveryMethod']) ?></small>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ($class['VenueName']): ?>
                                                <strong><?= htmlspecialchars($class['VenueName']) ?></strong>
                                                <?php if ($class['City']): ?>
                                                    <br><small class="text-body-secondary"><?= htmlspecialchars($class['City']) ?></small>
                                                <?php endif; ?>
                                            <?php else: ?>
                                                <span class="text-body-secondary">TBD</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php 
                                            $classId = $class['ClassID'];
                                            if (isset($facilitators[$classId]) && count($facilitators[$classId]) > 0) {
                                                $facilNames = [];
                                                foreach ($facilitators[$classId] as $facil) {
                                                    $facilNames[] = '<small>' . htmlspecialchars($facil['Name']) . '</small>';
                                                }
                                                echo implode('<br>', $facilNames);
                                            } else {
                                                echo '<span class="text-body-secondary">TBD</span>';
                                            }
                                            ?>
                                        </td>
                                        <td>
                                            <div class="d-flex align-items-center">
                                                <div class="me-2">
                                                    <strong><?= $class['Enrolled'] ?? 0 ?></strong> / <?= $class['MaxEnroll'] ?? 'N/A' ?>
                                                </div>
                                                <?php if ($class['MaxEnroll'] && $class['Enrolled']): ?>
                                                    <?php 
                                                    $percentage = ($class['Enrolled'] / $class['MaxEnroll']) * 100;
                                                    $progressClass = $percentage >= 90 ? 'bg-danger' : ($percentage >= 75 ? 'bg-warning' : 'bg-success');
                                                    ?>
                                                    <div class="progress" style="width: 60px; height: 8px;">
                                                        <div class="progress-bar <?= $progressClass ?>" style="width: <?= min(100, $percentage) ?>%"></div>
                                                    </div>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                        <td>
                                            <?php if ($class['Waitlisted'] > 0): ?>
                                                <span class="badge bg-warning text-dark"><?= $class['Waitlisted'] ?></span>
                                            <?php else: ?>
                                                <span class="text-body-secondary">0</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <span class="badge bg-<?= $class['Status'] === 'Active' ? 'success' : ($class['Status'] === 'Cancelled' ? 'danger' : 'secondary') ?>">
                                                <?= htmlspecialchars($class['Status']) ?>
                                            </span>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                    </tbody>
                                                </table>
                            </div>
                        </div>
                    </div>
                <?php else: ?>
                    <div class="card bg-body-tertiary-subtle">
                        <div class="card-body text-center py-5">
                            <h5 class="text-body-secondary mb-3">No upcoming classes scheduled</h5>
                            <p class="text-body-secondary mb-0">There are currently no classes scheduled for future dates.</p>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
<?php include 'includes/footer.php'; ?>