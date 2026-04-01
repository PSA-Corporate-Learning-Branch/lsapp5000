<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';

// Require authentication to view upcoming classes
requireAuth();

$base = APP_BASE_PATH;

// Handle claim facilitator
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'claim_facilitator') {
    requireCSRFToken();
    $claimClassId = $_POST['class_id'] ?? '';
    if ($claimClassId) {
        $db->prepare("UPDATE classes SET Facilitating = ? WHERE ClassID = ? AND (Facilitating IS NULL OR Facilitating = '')")
           ->execute([getAuthenticatedUser(), $claimClassId]);
    }
    $tab = $_POST['tab'] ?? 'upcoming';
    header('Location: ' . $base . '/classes.php?tab=' . urlencode($tab));
    exit;
}

// Tab: upcoming (default), past, or calendar
$tab = $_GET['tab'] ?? 'upcoming';
if (!in_array($tab, ['upcoming', 'past', 'calendar'])) {
    $tab = 'upcoming';
}

// Calendar data (loaded only for calendar tab)
$calendarClasses = [];
$calYear = (int)($_GET['cal_year'] ?? date('Y'));
$calMonth = (int)($_GET['cal_month'] ?? date('n'));
// Clamp
if ($calMonth < 1) { $calMonth = 12; $calYear--; }
if ($calMonth > 12) { $calMonth = 1; $calYear++; }

if ($tab === 'calendar') {
    $calStart = sprintf('%04d-%02d-01', $calYear, $calMonth);
    $calEnd = date('Y-m-t', strtotime($calStart));
    $calStmt = $db->prepare("
        SELECT cl.ClassID, cl.ItemCode, cl.StartDate, cl.EndDate, cl.Status,
               cl.DeliveryMethod, cl.Enrolled, cl.MaxEnroll,
               c.CourseID, c.CourseName, v.VenueName, v.City
        FROM classes cl
        JOIN courses c ON cl.CourseID = c.CourseID
        LEFT JOIN venues v ON cl.VenueID = v.VenueID
        WHERE cl.StartDate >= :start AND cl.StartDate <= :end
        ORDER BY cl.StartDate, c.CourseName
    ");
    $calStmt->execute([':start' => $calStart, ':end' => $calEnd]);
    foreach ($calStmt->fetchAll() as $cls) {
        $day = (int)date('j', strtotime($cls['StartDate']));
        $calendarClasses[$day][] = $cls;
    }
}

// Get filter parameters
$search = $_GET['search'] ?? '';
$dateFrom = $_GET['date_from'] ?? '';
$dateTo = $_GET['date_to'] ?? '';
$deliveryMethods = $_GET['delivery_methods'] ?? [];
$cities = $_GET['cities'] ?? [];
$statuses = $_GET['statuses'] ?? ($tab === 'past' ? ['Closed', 'Active', 'Inactive'] : ['Active']);
$enrollmentStatus = $_GET['enrollment_status'] ?? '';
$sortOrder = $_GET['sort'] ?? 'date';

// Ensure arrays for multi-select filters
if (!is_array($deliveryMethods)) {
    $deliveryMethods = [];
}
if (!is_array($cities)) {
    $cities = [];
}
if (!is_array($statuses)) {
    $statuses = [];
}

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
$conditions = [];
$params = [];

// Date filtering based on tab
if ($dateFrom) {
    $conditions[] = "cl.StartDate >= :dateFrom";
    $params[':dateFrom'] = $dateFrom;
} elseif (!$dateTo) {
    if ($tab === 'past') {
        $conditions[] = "cl.EndDate < date('now')";
    } else {
        $conditions[] = "cl.StartDate >= date('now')";
    }
}

if ($dateTo) {
    $conditions[] = "cl.StartDate <= :dateTo";
    $params[':dateTo'] = $dateTo;
}

// Search filter
if ($search) {
    $conditions[] = "(c.CourseName LIKE :search OR cl.ItemCode LIKE :search OR v.VenueName LIKE :search)";
    $params[':search'] = '%' . $search . '%';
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
$dateDir = $tab === 'past' ? 'DESC' : 'ASC';
$orderBy = match ($sortOrder) {
    'course' => "c.CourseName ASC, cl.StartDate $dateDir",
    'venue' => "v.VenueName ASC, cl.StartDate $dateDir",
    'enrollment' => "cl.Enrolled DESC, cl.StartDate $dateDir",
    default => "CASE WHEN cl.StartDate IS NULL THEN 1 ELSE 0 END, cl.StartDate $dateDir, c.CourseName"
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
        cl.DeliveryMethod,
        cl.Facilitating,
        cl.WebinarLink,
        cl.Attendance,
        cl.Survey
    FROM classes cl
    JOIN courses c ON cl.CourseID = c.CourseID
    LEFT JOIN venues v ON cl.VenueID = v.VenueID
    $whereClause
    ORDER BY $orderBy
";

$stmt = $db->prepare($query);
$stmt->execute($params);
$classes = $stmt->fetchAll();

// Get facilitators for each class (from the Facilitating field — may contain space-separated IDIRs)
$facilitators = [];
if (!empty($classes)) {
    // Collect all unique facilitator IDIRs across all classes
    $allFacilIdirs = [];
    foreach ($classes as $cls) {
        if (!empty($cls['Facilitating'])) {
            foreach (preg_split('/[\s,]+/', trim($cls['Facilitating'])) as $idir) {
                if ($idir) {
                    $allFacilIdirs[$idir] = true;
                }
            }
        }
    }

    // Batch-load all facilitator people records
    $facilPeople = [];
    if (!empty($allFacilIdirs)) {
        $idirList = array_keys($allFacilIdirs);
        $placeholders = implode(',', array_fill(0, count($idirList), '?'));
        $fpStmt = $db->prepare("SELECT IDIR, Name, preferred_name, last_name, Email FROM people WHERE IDIR IN ($placeholders)");
        $fpStmt->execute($idirList);
        foreach ($fpStmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $facilPeople[$p['IDIR']] = $p;
        }
    }

    // Map facilitators to classes
    foreach ($classes as $cls) {
        if (!empty($cls['Facilitating'])) {
            foreach (preg_split('/[\s,]+/', trim($cls['Facilitating'])) as $idir) {
                if ($idir && isset($facilPeople[$idir])) {
                    $facilitators[$cls['ClassID']][] = $facilPeople[$idir];
                }
            }
        }
    }
}

$page_title = 'Classes';
$isHtmxRequest = !empty($_SERVER['HTTP_HX_REQUEST']) && isset($_GET['tab']);
if ($isHtmxRequest) {
    ob_start();
} else {
    include 'includes/header.php';
}
?>

<style>
/* Remove all transitions for instant hide/show */
.collapse-horizontal {
    transition: none !important;
}

/* Table responsiveness when sidebar is collapsed */
.table-responsive {
    width: 100%;
}

/* Ensure proper spacing for hamburger button */
.btn-outline-secondary i {
    font-size: 1.1rem;
}

/* No transitions for main content */
#mainContent {
    transition: none !important;
}

/* Make table more compact when needed */
.table-sm th, .table-sm td {
    padding: 0.5rem;
    font-size: 0.875rem;
}

@media (max-width: 768px) {
    /* On mobile, hide sidebar by default */
    #filterSidebar {
        position: fixed;
        top: 0;
        left: 0;
        height: 100vh;
        z-index: 1050;
        width: 300px !important;
    }

    /* Adjust main content on mobile */
    #mainContent {
        margin-left: 0 !important;
        width: 100% !important;
    }
}
</style>

    <div class="container-fluid">
        <div class="row">
            <!-- Collapsible Sidebar Filters -->
            <div class="col-md-3 bg-body-tertiary border-end p-4 collapse collapse-horizontal show" id="filterSidebar" style="min-height: 100vh;">
                <h2 class="h5 mb-4">Filters</h2>

                <form method="get" action="">
                    <input type="hidden" name="tab" value="<?= htmlspecialchars($tab) ?>">
                    <!-- Search -->
                    <div class="mb-4">
                        <label for="search-classes" class="h6 text-body-emphasis fw-semibold mb-3 d-block">Search Classes</label>
                        <input type="text" class="form-control form-control-lg mb-3"
                               id="search-classes" name="search" value="<?= htmlspecialchars($search) ?>"
                               placeholder="Course, item code, venue...">
                    </div>

                    <!-- Date Range -->
                    <div class="mb-4">
                        <h3 class="h6 text-body-emphasis fw-semibold mb-3">Date Range</h3>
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
                        <h3 class="h6 text-body-emphasis fw-semibold mb-3">Status</h3>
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
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="statuses[]" value="Inactive"
                                   id="status_inactive" <?= in_array('Inactive', $statuses) ? 'checked' : '' ?>>
                            <label class="form-check-label" for="status_inactive">Inactive</label>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="statuses[]" value="Cancelled"
                                   id="status_cancelled" <?= in_array('Cancelled', $statuses) ? 'checked' : '' ?>>
                            <label class="form-check-label" for="status_cancelled">Cancelled</label>
                        </div>
                    </div>

                    <!-- Enrollment Status -->
                    <div class="mb-4">
                        <label for="enrollment-status" class="h6 text-body-emphasis fw-semibold mb-3 d-block">Enrollment Status</label>
                        <select class="form-select" id="enrollment-status" name="enrollment_status">
                            <option value="">All Classes</option>
                            <option value="available" <?= $enrollmentStatus === 'available' ? 'selected' : '' ?>>Spots Available</option>
                            <option value="full" <?= $enrollmentStatus === 'full' ? 'selected' : '' ?>>Full</option>
                            <option value="waitlisted" <?= $enrollmentStatus === 'waitlisted' ? 'selected' : '' ?>>Has Waitlist</option>
                        </select>
                    </div>

                    <!-- Delivery Methods -->
                    <?php if (!empty($deliveryOptions)) : ?>
                    <div class="mb-4">
                        <h3 class="h6 text-body-emphasis fw-semibold mb-3">Delivery Method</h3>
                        <?php foreach ($deliveryOptions as $method) : ?>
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
                    <?php if (!empty($cityOptions)) : ?>
                    <div class="mb-4">
                        <label for="cities-filter" class="h6 text-body-emphasis fw-semibold mb-3 d-block">Location</label>
                        <select class="form-select" id="cities-filter" name="cities[]" multiple size="6">
                            <?php foreach ($cityOptions as $city) : ?>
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
                    <a href="classes.php?tab=<?= htmlspecialchars($tab) ?>" class="btn btn-secondary w-100">Clear All</a>
                </form>
            </div>

            <!-- Main Content -->
            <div class="col p-4" id="mainContent">
                <!-- Header -->
                <div class="d-flex align-items-center justify-content-between mb-3">
                    <div class="d-flex align-items-center">
                        <button class="btn btn-outline-secondary me-3" type="button"
                                data-bs-toggle="collapse" data-bs-target="#filterSidebar"
                                aria-expanded="true" aria-controls="filterSidebar">
                            Filters
                        </button>
                        <h1 class="mb-0">Classes</h1>
                    </div>
                    <div class="d-flex align-items-center gap-2">
                        <span class="text-body-emphasis"><strong><?= count($classes) ?></strong> class<?= count($classes) !== 1 ? 'es' : '' ?></span>
                        <form method="get" class="d-flex">
                            <?php foreach ($_GET as $key => $value) : ?>
                                <?php if ($key !== 'sort') : ?>
                                    <?php if (is_array($value)) : ?>
                                        <?php foreach ($value as $v) : ?>
                                            <input type="hidden" name="<?= htmlspecialchars($key) ?>[]" value="<?= htmlspecialchars($v) ?>">
                                        <?php endforeach; ?>
                                    <?php else : ?>
                                        <input type="hidden" name="<?= htmlspecialchars($key) ?>" value="<?= htmlspecialchars($value) ?>">
                                    <?php endif; ?>
                                <?php endif; ?>
                            <?php endforeach; ?>
                            <label for="sort-order" class="visually-hidden">Sort order</label>
                            <select name="sort" id="sort-order" class="form-select form-select-sm" style="width: auto;" onchange="this.form.submit()">
                                <option value="date" <?= $sortOrder === 'date' ? 'selected' : '' ?>>Sort by Date</option>
                                <option value="course" <?= $sortOrder === 'course' ? 'selected' : '' ?>>Sort by Course</option>
                                <option value="venue" <?= $sortOrder === 'venue' ? 'selected' : '' ?>>Sort by Venue</option>
                                <option value="enrollment" <?= $sortOrder === 'enrollment' ? 'selected' : '' ?>>Sort by Enrollment</option>
                            </select>
                            <noscript><button type="submit" class="btn btn-sm btn-primary ms-1">Sort</button></noscript>
                        </form>
                    </div>
                </div>

                <!-- Tabs -->
                <?php if ($isHtmxRequest) { ob_end_clean(); } ?>
                <?php
                $tabParams = $_GET;
                $tabParams['tab'] = 'upcoming'; $upcomingUrl = $base . '/classes.php?' . http_build_query($tabParams);
                $tabParams['tab'] = 'past'; $pastUrl = $base . '/classes.php?' . http_build_query($tabParams);
                $tabParams['tab'] = 'calendar'; $calendarUrl = $base . '/classes.php?' . http_build_query($tabParams);
                ?>
                <div id="classes-tabs">
                <ul class="nav nav-tabs mb-3">
                    <li class="nav-item">
                        <a class="nav-link <?= $tab === 'upcoming' ? 'active' : '' ?>" href="<?= $upcomingUrl ?>" hx-get="<?= $upcomingUrl ?>" hx-target="#classes-tabs" hx-swap="outerHTML" hx-push-url="true">Upcoming</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link <?= $tab === 'past' ? 'active' : '' ?>" href="<?= $pastUrl ?>" hx-get="<?= $pastUrl ?>" hx-target="#classes-tabs" hx-swap="outerHTML" hx-push-url="true">Past</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link <?= $tab === 'calendar' ? 'active' : '' ?>" href="<?= $calendarUrl ?>" hx-get="<?= $calendarUrl ?>" hx-target="#classes-tabs" hx-swap="outerHTML" hx-push-url="true">Calendar</a>
                    </li>
                </ul>

                <?php if ($tab === 'calendar') : ?>
                    <?php
                    $prevMonth = $calMonth - 1;
                    $prevYear = $calYear;
                    if ($prevMonth < 1) { $prevMonth = 12; $prevYear--; }
                    $nextMonth = $calMonth + 1;
                    $nextYear = $calYear;
                    if ($nextMonth > 12) { $nextMonth = 1; $nextYear++; }

                    $firstDayOfWeek = (int)date('w', mktime(0, 0, 0, $calMonth, 1, $calYear));
                    $daysInMonth = (int)date('t', mktime(0, 0, 0, $calMonth, 1, $calYear));
                    $monthLabel = date('F Y', mktime(0, 0, 0, $calMonth, 1, $calYear));
                    $today = date('Y-m-d');
                    $todayDay = (date('n') == $calMonth && date('Y') == $calYear) ? (int)date('j') : 0;
                    ?>

                    <?php
                    $calPrevParams = $_GET; $calPrevParams['tab'] = 'calendar'; $calPrevParams['cal_month'] = $prevMonth; $calPrevParams['cal_year'] = $prevYear;
                    $calNextParams = $_GET; $calNextParams['tab'] = 'calendar'; $calNextParams['cal_month'] = $nextMonth; $calNextParams['cal_year'] = $nextYear;
                    $prevCalUrl = $base . '/classes.php?' . http_build_query($calPrevParams);
                    $nextCalUrl = $base . '/classes.php?' . http_build_query($calNextParams);
                    ?>
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <a href="<?= $prevCalUrl ?>" class="btn btn-sm btn-outline-secondary" aria-label="Previous month" hx-get="<?= $prevCalUrl ?>" hx-target="#classes-tabs" hx-swap="outerHTML" hx-push-url="true">
                            <i class="bi bi-chevron-left" aria-hidden="true"></i> <?= date('M', mktime(0, 0, 0, $prevMonth, 1)) ?>
                        </a>
                        <h2 class="h4 mb-0"><?= $monthLabel ?></h2>
                        <a href="<?= $nextCalUrl ?>" class="btn btn-sm btn-outline-secondary" aria-label="Next month" hx-get="<?= $nextCalUrl ?>" hx-target="#classes-tabs" hx-swap="outerHTML" hx-push-url="true">
                            <?= date('M', mktime(0, 0, 0, $nextMonth, 1)) ?> <i class="bi bi-chevron-right" aria-hidden="true"></i>
                        </a>
                    </div>

                    <div class="table-responsive">
                        <table class="table table-bordered mb-0" style="table-layout: fixed;">
                            <thead>
                                <tr>
                                    <?php foreach (['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'] as $dayName) : ?>
                                        <th class="text-center small text-body-secondary p-2" style="width: 14.28%;"><?= $dayName ?></th>
                                    <?php endforeach; ?>
                                </tr>
                            </thead>
                            <tbody>
                                <?php
                                $day = 1;
                                $started = false;
                                for ($week = 0; $week < 6 && $day <= $daysInMonth; $week++) :
                                    ?>
                                <tr>
                                    <?php for ($dow = 0; $dow < 7; $dow++) :
                                        if (!$started && $dow < $firstDayOfWeek) : ?>
                                        <td class="bg-body-tertiary p-1" style="min-height: 100px;"></td>
                                        <?php continue;
                                        endif;
                                        $started = true;
                                        if ($day > $daysInMonth) : ?>
                                        <td class="bg-body-tertiary p-1"></td>
                                        <?php continue;
                                        endif;

                                        $isToday = $day === $todayDay;
                                        $dayClasses = $calendarClasses[$day] ?? [];
                                        ?>
                                    <td class="p-1 align-top <?= $isToday ? 'bg-primary-subtle' : '' ?>" style="min-height: 100px; height: 110px; overflow: hidden;">
                                        <div class="d-flex justify-content-between align-items-start mb-1">
                                            <span class="small fw-semibold <?= $isToday ? 'text-primary' : 'text-body-secondary' ?>"><?= $day ?></span>
                                            <?php if (count($dayClasses) > 0) : ?>
                                                <span class="badge bg-secondary-subtle text-secondary-emphasis rounded-pill" style="font-size: 0.65rem;"><?= count($dayClasses) ?></span>
                                            <?php endif; ?>
                                        </div>
                                        <?php foreach (array_slice($dayClasses, 0, 3) as $cls) :
                                            $statusColor = match ($cls['Status']) {
                                                'Active' => 'success',
                                                'Cancelled', 'Inactive' => 'danger',
                                                'Closed' => 'secondary',
                                                default => 'warning',
                                            };
                                            ?>
                                        <a href="<?= $base ?>/class.php?id=<?= urlencode($cls['ClassID']) ?>" class="d-block text-decoration-none mb-1 small rounded px-1 bg-<?= $statusColor ?>-subtle text-<?= $statusColor ?>-emphasis" style="font-size: 0.7rem; line-height: 1.3; overflow: hidden; white-space: nowrap; text-overflow: ellipsis;" title="<?= htmlspecialchars($cls['CourseName']) ?><?= $cls['VenueName'] ? ' — ' . htmlspecialchars($cls['VenueName']) : '' ?>">
                                            <?= htmlspecialchars(mb_strimwidth($cls['CourseName'], 0, 25, '...')) ?>
                                        </a>
                                        <?php endforeach; ?>
                                        <?php if (count($dayClasses) > 3) : ?>
                                            <a href="<?= $base ?>/classes.php?tab=upcoming&date_from=<?= sprintf('%04d-%02d-%02d', $calYear, $calMonth, $day) ?>&date_to=<?= sprintf('%04d-%02d-%02d', $calYear, $calMonth, $day) ?>" class="small text-body-secondary" style="font-size: 0.65rem;">+<?= count($dayClasses) - 3 ?> more</a>
                                        <?php endif; ?>
                                    </td>
                                        <?php $day++; ?>
                                    <?php endfor; ?>
                                </tr>
                                <?php endfor; ?>
                            </tbody>
                        </table>
                    </div>

                    <div class="d-flex justify-content-between align-items-center mt-2">
                        <div class="small text-body-secondary">
                            <span class="d-inline-block bg-primary-subtle rounded px-2 me-1">&nbsp;</span> Today
                            <span class="d-inline-block bg-success-subtle rounded px-2 ms-2 me-1">&nbsp;</span> Active
                            <span class="d-inline-block bg-warning-subtle rounded px-2 ms-2 me-1">&nbsp;</span> Pending
                            <span class="d-inline-block bg-danger-subtle rounded px-2 ms-2 me-1">&nbsp;</span> Cancelled
                            <span class="d-inline-block bg-secondary-subtle rounded px-2 ms-2 me-1">&nbsp;</span> Closed
                        </div>
                        <a href="<?= $base ?>/documentation/ical-subscribe.php" class="btn btn-sm btn-outline-secondary">
                            <i class="bi bi-calendar-plus me-1" aria-hidden="true"></i>Subscribe (iCal)
                        </a>
                    </div>

                <?php elseif (count($classes) > 0) : ?>
                    <div class="card bg-body-tertiary-subtle mt-3">
                        <div class="card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-hover mb-0 table-striped align-middle">
                                    <thead class="table-dark-subtle">
                                        <tr>
                                            <th scope="col">Item Code</th>
                                            <th scope="col" width="185"><?= $tab === 'past' ? 'Date' : 'Start Date' ?></th>
                                            <th scope="col">Course Name</th>
                                            <th scope="col">Location</th>
                                            <th scope="col">Facilitators</th>
                                            <th scope="col">Enrollment</th>
                                            <?php if ($tab === 'past') : ?>
                                            <th scope="col">Attendance</th>
                                            <th scope="col">Survey</th>
                                            <?php else : ?>
                                            <th scope="col">Waitlisted</th>
                                            <?php endif; ?>
                                        </tr>
                                    </thead>
                                    <tbody>
                                <?php foreach ($classes as $class) : ?>
                                    <tr>
                                        <td>
                                            <code class="text-body-emphasis"><?= htmlspecialchars($class['ItemCode'] ?? 'N/A') ?></code>
                                        </td>
                                        <td>
                                            <?php
                                            if ($class['StartDate']) {
                                                echo '<a href="class.php?id=' . $class['ClassID'] . '" class="text-decoration-none">';
                                                echo '' . date('D M j', strtotime($class['StartDate'])) . '';
                                                echo '</a>';
                                            } else {
                                                echo '<a href="class.php?id=' . $class['ClassID'] . '" class="text-decoration-none">';
                                                echo '<span class="text-warning">TBD</span>';
                                                echo '</a>';
                                            }
                                            ?>
                                        </td>
                                        <td>
                                            <a href="course.php?id=<?= $class['CourseID'] ?>" class="text-decoration-none">
                                                <?= htmlspecialchars($class['CourseName']) ?>
                                            </a>
                                            <?php if ($class['DeliveryMethod']) : ?>
                                                <br><small class="text-body-secondary"><?= htmlspecialchars($class['DeliveryMethod']) ?></small>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?= htmlspecialchars(classLocation($class)) ?>
                                        </td>
                                        <td>
                                            <?php
                                            $classId = $class['ClassID'];
                                            if (isset($facilitators[$classId]) && count($facilitators[$classId]) > 0) {
                                                $facilNames = [];
                                                foreach ($facilitators[$classId] as $facil) {
                                                    $facilNames[] = '<small><a href="' . APP_BASE_PATH . '/person.php?id=' . urlencode($facil['IDIR']) . '" class="text-decoration-none">' . htmlspecialchars(shortName($facil)) . '</a></small>';
                                                }
                                                echo implode('<br>', $facilNames);
                                            } else {
                                                echo '<form method="post" class="d-inline">';
                                                echo csrfField();
                                                echo '<input type="hidden" name="action" value="claim_facilitator">';
                                                echo '<input type="hidden" name="class_id" value="' . htmlspecialchars($class['ClassID']) . '">';
                                                echo '<input type="hidden" name="tab" value="' . htmlspecialchars($tab) . '">';
                                                echo '<button type="submit" class="btn btn-sm btn-outline-secondary py-0 px-2">Claim</button>';
                                                echo '</form>';
                                            }
                                            ?>
                                        </td>
                                        <td>
                                            <div class="">
                                                <div class="me-2">
                                                    <strong><?= $class['Enrolled'] ?? 0 ?></strong> / <?= $class['MaxEnroll'] ?? 'N/A' ?>
                                                </div>
                                                <?php if ($class['MaxEnroll'] && $class['Enrolled']) : ?>
                                                    <?php
                                                    $percentage = ($class['Enrolled'] / $class['MaxEnroll']) * 100;
                                                    $progressClass = $percentage >= 90 ? 'bg-danger' : ($percentage >= 75 ? 'bg-warning' : 'bg-success');
                                                    ?>
                                                    <div class="progress" style="width: 60px; height: 8px;" role="progressbar" aria-label="Enrollment" aria-valuenow="<?= (int)$class['Enrolled'] ?>" aria-valuemin="0" aria-valuemax="<?= (int)$class['MaxEnroll'] ?>">
                                                        <div class="progress-bar <?= $progressClass ?>" style="width: <?= min(100, $percentage) ?>%"></div>
                                                    </div>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                        <?php if ($tab === 'past') : ?>
                                        <td>
                                            <?php if (!empty($class['Attendance'])) : ?>
                                                <span class="badge bg-success-subtle text-success-emphasis">Yes</span>
                                            <?php else : ?>
                                                <span class="badge bg-secondary-subtle text-secondary-emphasis">No</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if (!empty($class['Survey'])) : ?>
                                                <span class="badge bg-success-subtle text-success-emphasis">Yes</span>
                                            <?php else : ?>
                                                <span class="badge bg-secondary-subtle text-secondary-emphasis">No</span>
                                            <?php endif; ?>
                                        </td>
                                        <?php else : ?>
                                        <td>
                                            <?php if ($class['Waitlisted'] > 0) : ?>
                                                <span class="badge bg-warning text-dark"><?= $class['Waitlisted'] ?></span>
                                            <?php else : ?>
                                                <span class="text-body-secondary">0</span>
                                            <?php endif; ?>
                                        </td>
                                        <?php endif; ?>
                                    </tr>
                                <?php endforeach; ?>
                                    </tbody>
                                                </table>
                            </div>
                        </div>
                    </div>
                <?php else : ?>
                    <div class="card bg-body-tertiary">
                        <div class="card-body text-center py-5">
                            <p class="h5 text-body-secondary mb-3">No classes found</p>
                            <p class="text-body-secondary mb-0">Try adjusting your filters or date range.</p>
                        </div>
                    </div>
                <?php endif; ?>
                </div><!-- /#classes-tabs -->
                <?php if ($isHtmxRequest) { exit; } ?>
            </div>
        </div>
    </div>

<script>
// Enhanced sidebar behavior with localStorage
document.addEventListener('DOMContentLoaded', function() {
    const sidebar = document.getElementById('filterSidebar');
    const mainContent = document.getElementById('mainContent');
    const toggleButton = document.querySelector('[data-bs-target="#filterSidebar"]');

    // Storage key for sidebar preference
    const SIDEBAR_STORAGE_KEY = 'upcomingClasses_sidebarVisible';

    // Function to save sidebar state
    function saveSidebarState(isVisible) {
        localStorage.setItem(SIDEBAR_STORAGE_KEY, isVisible ? 'true' : 'false');
    }

    // Function to get saved sidebar state (defaults to true/visible)
    function getSavedSidebarState() {
        const saved = localStorage.getItem(SIDEBAR_STORAGE_KEY);
        return saved !== null ? saved === 'true' : true; // Default to visible
    }

    // Function to update main content layout
    function updateMainContentLayout(sidebarVisible) {
        if (window.innerWidth >= 768) {
            if (sidebarVisible) {
                mainContent.classList.remove('col-12');
                mainContent.classList.add('col');
            } else {
                mainContent.classList.remove('col');
                mainContent.classList.add('col-12');
            }
        }
    }

    // Restore saved sidebar state on page load
    const savedState = getSavedSidebarState();
    if (!savedState) {
        // Hide sidebar if preference was to hide it
        sidebar.classList.remove('show');
        updateMainContentLayout(false);
        toggleButton.setAttribute('aria-expanded', 'false');
    } else {
        // Ensure sidebar is visible if preference was to show it
        sidebar.classList.add('show');
        updateMainContentLayout(true);
        toggleButton.setAttribute('aria-expanded', 'true');
    }

    // Handle sidebar state changes
    sidebar.addEventListener('shown.bs.collapse', function () {
        // Sidebar is shown
        updateMainContentLayout(true);
        toggleButton.setAttribute('aria-expanded', 'true');
        saveSidebarState(true);
    });

    sidebar.addEventListener('hidden.bs.collapse', function () {
        // Sidebar is hidden
        updateMainContentLayout(false);
        toggleButton.setAttribute('aria-expanded', 'false');
        saveSidebarState(false);
    });

    // Handle window resize
    window.addEventListener('resize', function() {
        if (window.innerWidth < 768) {
            // Mobile: ensure sidebar is properly positioned
            if (sidebar.classList.contains('show')) {
                document.body.style.overflow = 'hidden';
            }
        } else {
            // Desktop: restore normal behavior
            document.body.style.overflow = '';
            // Update layout for current sidebar state
            updateMainContentLayout(sidebar.classList.contains('show'));
        }
    });

    // Handle mobile sidebar backdrop
    if (window.innerWidth < 768) {
        sidebar.addEventListener('shown.bs.collapse', function () {
            document.body.style.overflow = 'hidden';
        });

        sidebar.addEventListener('hidden.bs.collapse', function () {
            document.body.style.overflow = '';
        });
    }
});
</script>

<?php include 'includes/footer.php'; ?>