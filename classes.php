<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';
require_once __DIR__ . '/includes/class_calendar.php';

// Require authentication to view upcoming classes
requireAuth();

$base = APP_BASE_PATH;

// Handle claim facilitator
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'claim_facilitator') {
    requireCSRFToken();
    require_once __DIR__ . '/includes/class_service.php';
    $claimClassId = $_POST['class_id'] ?? '';
    if ($claimClassId) {
        $existing = $db->prepare("SELECT 1 FROM classes_people WHERE class_id = ? AND role = 'Facilitator' AND ended_at IS NULL LIMIT 1");
        $existing->execute([$claimClassId]);
        if (!$existing->fetchColumn()) {
            setClassFacilitators($db, $claimClassId, getAuthenticatedUser());
        }
    }
    // Preserve the tab and any active filters so Claim doesn't reset the view.
    $redirectParams = $_POST;
    unset($redirectParams['action'], $redirectParams['class_id'], $redirectParams['csrf_token']);
    header('Location: ' . $base . '/classes.php?' . http_build_query($redirectParams));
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
if ($calMonth < 1) {
    $calMonth = 12;
    $calYear--;
}
if ($calMonth > 12) {
    $calMonth = 1;
    $calYear++;
}

if ($tab === 'calendar') {
    $calStart = sprintf('%04d-%02d-01', $calYear, $calMonth);
    $calEnd = date('Y-m-t', strtotime($calStart));
    $calStmt = $db->prepare("
        SELECT cl.class_id, cl.item_code, cl.start_date, cl.end_date, cl.status,
               cl.delivery_method, cl.enrolled, cl.max_enroll,
               c.course_id, c.course_name, v.venue_name, v.city
        FROM classes cl
        JOIN courses c ON cl.course_id = c.course_id
        LEFT JOIN venues v ON cl.venue_id = v.venue_id
        WHERE cl.start_date <= :end
          AND COALESCE(NULLIF(cl.end_date, ''), cl.start_date) >= :start
        ORDER BY cl.start_date, c.course_name
    ");
    $calStmt->execute([':start' => $calStart, ':end' => $calEnd]);
    foreach ($calStmt->fetchAll() as $cls) {
        foreach (classDatesWithinRange($cls['start_date'] ?? null, $cls['end_date'] ?? null, $calStart, $calEnd) as $date) {
            $day = (int)date('j', strtotime($date));
            $calendarClasses[$day][] = $cls;
        }
    }
}

// Get filter parameters
$search = $_GET['search'] ?? '';
$dateFrom = $_GET['date_from'] ?? '';
$dateTo = $_GET['date_to'] ?? '';
// If "statuses" key is entirely absent, show all (no status filter).
// If it's present but empty (user deliberately cleared all checkboxes), also
// show all. Explicit user filter selections are respected.
$statuses = $_GET['statuses'] ?? [];
$enrollmentStatus = $_GET['enrollment_status'] ?? '';
$sortOrder = $_GET['sort'] ?? 'date';

if (!is_array($statuses)) {
    $statuses = [];
}

// Build search conditions
$conditions = [];
$params = [];

// Date filtering based on tab
$classEndExpr = "COALESCE(NULLIF(cl.end_date, ''), cl.start_date)";
if ($dateFrom && $dateTo) {
    $conditions[] = "cl.start_date <= :dateTo";
    $conditions[] = "$classEndExpr >= :dateFrom";
    $params[':dateFrom'] = $dateFrom;
    $params[':dateTo'] = $dateTo;
} elseif ($dateFrom) {
    $conditions[] = "$classEndExpr >= :dateFrom";
    $params[':dateFrom'] = $dateFrom;
} elseif ($dateTo) {
    $conditions[] = "cl.start_date <= :dateTo";
    $params[':dateTo'] = $dateTo;
} elseif ($tab === 'past') {
    $conditions[] = "$classEndExpr < date('now')";
    $conditions[] = "cl.start_date >= date('now', '-1 year')";
} else {
    $conditions[] = "$classEndExpr >= date('now')";
}

// Search filter
if ($search) {
    $conditions[] = "(c.course_name LIKE :search OR cl.item_code LIKE :search OR v.venue_name LIKE :search)";
    $params[':search'] = '%' . $search . '%';
}


// Status filter
if (!empty($statuses)) {
    $statusPlaceholders = [];
    foreach ($statuses as $index => $status) {
        $placeholder = ':status' . $index;
        $statusPlaceholders[] = $placeholder;
        $params[$placeholder] = $status;
    }
    $conditions[] = "cl.status IN (" . implode(',', $statusPlaceholders) . ")";
}

// Enrollment filter
if ($enrollmentStatus === 'available') {
    $conditions[] = "(cl.max_enroll IS NULL OR cl.enrolled < cl.max_enroll)";
} elseif ($enrollmentStatus === 'full') {
    $conditions[] = "(cl.max_enroll IS NOT NULL AND cl.enrolled >= cl.max_enroll)";
} elseif ($enrollmentStatus === 'waitlisted') {
    $conditions[] = "cl.waitlisted > 0";
} elseif ($enrollmentStatus === 'below_min') {
    $conditions[] = "(cl.min_enroll IS NOT NULL AND cl.min_enroll > 0 AND cl.enrolled < cl.min_enroll)";
} elseif ($enrollmentStatus === 'has_reserved') {
    $conditions[] = "(cl.reserved_seats IS NOT NULL AND cl.reserved_seats > 0)";
} elseif ($enrollmentStatus === 'has_pending') {
    $conditions[] = "(cl.pending_approval IS NOT NULL AND cl.pending_approval > 0)";
}

// Build query
$whereClause = 'WHERE ' . implode(' AND ', $conditions);

// Sorting
$dateDir = $tab === 'past' ? 'DESC' : 'ASC';
$orderBy = match ($sortOrder) {
    'course' => "c.course_name ASC, cl.start_date $dateDir",
    'venue' => "v.venue_name ASC, cl.start_date $dateDir",
    'enrollment' => "cl.enrolled DESC, cl.start_date $dateDir",
    default => "CASE WHEN cl.start_date IS NULL THEN 1 ELSE 0 END, cl.start_date $dateDir, c.course_name"
};

$query = "
    SELECT
        cl.class_id,
        cl.item_code,
        c.course_id,
        c.course_name,
        cl.start_date,
        cl.end_date,
        v.venue_name,
        v.city,
        cl.enrolled,
        cl.waitlisted,
        cl.reserved_seats,
        cl.min_enroll,
        cl.max_enroll,
        cl.status,
        cl.delivery_method,
        (SELECT GROUP_CONCAT(p.idir, ',')
           FROM classes_people cp JOIN people p ON p.id = cp.person_id
           WHERE cp.class_id = cl.class_id AND cp.role = 'Facilitator' AND cp.ended_at IS NULL) AS facilitating,
        cl.webinar_link,
        cl.attendance_returned,
        cl.evaluations_returned
    FROM classes cl
    JOIN courses c ON cl.course_id = c.course_id
    LEFT JOIN venues v ON cl.venue_id = v.venue_id
    $whereClause
    ORDER BY $orderBy
";

$stmt = $db->prepare($query);
$stmt->execute($params);
$classes = $stmt->fetchAll();

// Get facilitators for each class (from the facilitating field — may contain space-separated IDIRs)
$facilitators = [];
if (!empty($classes)) {
    // Collect all unique facilitator IDIRs across all classes
    $allFacilIdirs = [];
    foreach ($classes as $cls) {
        if (!empty($cls['facilitating'])) {
            foreach (preg_split('/[\s,]+/', trim($cls['facilitating'])) as $idir) {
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
        $fpStmt = $db->prepare("SELECT idir, name, preferred_name, last_name, email FROM people WHERE idir IN ($placeholders)");
        $fpStmt->execute($idirList);
        foreach ($fpStmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $facilPeople[$p['idir']] = $p;
        }
    }

    // Map facilitators to classes
    foreach ($classes as $cls) {
        if (!empty($cls['facilitating'])) {
            foreach (preg_split('/[\s,]+/', trim($cls['facilitating'])) as $idir) {
                if ($idir && isset($facilPeople[$idir])) {
                    $facilitators[$cls['class_id']][] = $facilPeople[$idir];
                }
            }
        }
    }
}

$page_title = 'Classes';
$isHtmxRequest = !empty($_SERVER['HTTP_HX_REQUEST']) && isset($_GET['tab']);
$currentDate = new DateTime(date('Y-m-d'));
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
                        <div class="form-text small mb-2">Leave all unchecked to show every status.</div>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="statuses[]" value="Active"
                                   id="status_active" <?= in_array('Active', $statuses) ? 'checked' : '' ?>>
                            <label class="form-check-label" for="status_active">Active</label>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="statuses[]" value="Requested"
                                   id="status_requested" <?= in_array('Requested', $statuses) ? 'checked' : '' ?>>
                            <label class="form-check-label" for="status_requested">Requested</label>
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
                            <label class="form-check-label" for="status_inactive">Inactive <span class="text-body-secondary">(cancelled)</span></label>
                        </div>
                    </div>

                    <!-- Enrollment -->
                    <div class="mb-4">
                        <label for="enrollment-status" class="h6 text-body-emphasis fw-semibold mb-3 d-block">Enrollment</label>
                        <select class="form-select" id="enrollment-status" name="enrollment_status">
                            <option value="">All classes</option>
                            <option value="available" <?= $enrollmentStatus === 'available' ? 'selected' : '' ?>>Spots available</option>
                            <option value="below_min" <?= $enrollmentStatus === 'below_min' ? 'selected' : '' ?>>Below minimum</option>
                            <option value="full" <?= $enrollmentStatus === 'full' ? 'selected' : '' ?>>Full</option>
                            <option value="waitlisted" <?= $enrollmentStatus === 'waitlisted' ? 'selected' : '' ?>>Has waitlist</option>
                            <option value="has_reserved" <?= $enrollmentStatus === 'has_reserved' ? 'selected' : '' ?>>Has reserved seats</option>
                            <option value="has_pending" <?= $enrollmentStatus === 'has_pending' ? 'selected' : '' ?>>Has pending approvals</option>
                        </select>
                    </div>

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
                                aria-expanded="true" aria-controls="filterSidebar"
                                aria-label="Toggle sidebar">
                            <i class="bi bi-layout-sidebar" aria-hidden="true"></i>
                        </button>
                        <h1 class="mb-0">Classes<?= docInfoIcon('docs/guides/courses-and-classes.md', 'About Courses and Classes') ?></h1>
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
                <?php if ($isHtmxRequest) {
                    ob_end_clean();
                    $tabAnnounce = [
                        'upcoming' => 'Showing upcoming classes.',
                        'past' => 'Showing past classes.',
                        'calendar' => 'Showing the classes calendar.',
                    ];
                    htmxAnnounce($tabAnnounce[$tab] ?? 'Classes updated.');
                } ?>
                <?php
                $tabParams = $_GET;
                $tabParams['tab'] = 'upcoming';
                $upcomingUrl = $base . '/classes.php?' . http_build_query($tabParams);
                $tabParams['tab'] = 'past';
                $pastUrl = $base . '/classes.php?' . http_build_query($tabParams);
                $tabParams['tab'] = 'calendar';
                $calendarUrl = $base . '/classes.php?' . http_build_query($tabParams);
                ?>
                <div id="classes-tabs">
                <ul class="nav nav-tabs mb-3">
                    <li class="nav-item">
                        <a id="classes-tab-upcoming" class="nav-link <?= $tab === 'upcoming' ? 'active' : '' ?>" href="<?= $upcomingUrl ?>" hx-get="<?= $upcomingUrl ?>" hx-target="#classes-tabs" hx-swap="outerHTML" hx-push-url="true">Upcoming</a>
                    </li>
                    <li class="nav-item">
                        <a id="classes-tab-past" class="nav-link <?= $tab === 'past' ? 'active' : '' ?>" href="<?= $pastUrl ?>" hx-get="<?= $pastUrl ?>" hx-target="#classes-tabs" hx-swap="outerHTML" hx-push-url="true">Past</a>
                    </li>
                    <li class="nav-item">
                        <a id="classes-tab-calendar" class="nav-link <?= $tab === 'calendar' ? 'active' : '' ?>" href="<?= $calendarUrl ?>" hx-get="<?= $calendarUrl ?>" hx-target="#classes-tabs" hx-swap="outerHTML" hx-push-url="true">Calendar</a>
                    </li>
                </ul>

                <?php if ($tab === 'calendar') : ?>
                    <?php
                    $prevMonth = $calMonth - 1;
                    $prevYear = $calYear;
                    if ($prevMonth < 1) {
                        $prevMonth = 12;
                        $prevYear--;
                    }
                    $nextMonth = $calMonth + 1;
                    $nextYear = $calYear;
                    if ($nextMonth > 12) {
                        $nextMonth = 1;
                        $nextYear++;
                    }

                    $firstDayOfWeek = (int)date('w', mktime(0, 0, 0, $calMonth, 1, $calYear));
                    $daysInMonth = (int)date('t', mktime(0, 0, 0, $calMonth, 1, $calYear));
                    $monthLabel = date('F Y', mktime(0, 0, 0, $calMonth, 1, $calYear));
                    $todayDay = (date('n') == $calMonth && date('Y') == $calYear) ? (int)date('j') : 0;
                    ?>

                    <?php
                    $calPrevParams = $_GET;
                    $calPrevParams['tab'] = 'calendar';
                    $calPrevParams['cal_month'] = $prevMonth;
                    $calPrevParams['cal_year'] = $prevYear;
                    $calNextParams = $_GET;
                    $calNextParams['tab'] = 'calendar';
                    $calNextParams['cal_month'] = $nextMonth;
                    $calNextParams['cal_year'] = $nextYear;
                    $prevCalUrl = $base . '/classes.php?' . http_build_query($calPrevParams);
                    $nextCalUrl = $base . '/classes.php?' . http_build_query($calNextParams);
                    ?>
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <a id="classes-cal-prev" href="<?= $prevCalUrl ?>" class="btn btn-sm btn-outline-secondary" aria-label="Previous month: <?= date('M', mktime(0, 0, 0, $prevMonth, 1)) ?>" hx-get="<?= $prevCalUrl ?>" hx-target="#classes-tabs" hx-swap="outerHTML" hx-push-url="true">
                            <i class="bi bi-chevron-left" aria-hidden="true"></i> <?= date('M', mktime(0, 0, 0, $prevMonth, 1)) ?>
                        </a>
                        <h2 class="h4 mb-0"><?= $monthLabel ?></h2>
                        <a id="classes-cal-next" href="<?= $nextCalUrl ?>" class="btn btn-sm btn-outline-secondary" aria-label="Next month: <?= date('M', mktime(0, 0, 0, $nextMonth, 1)) ?>" hx-get="<?= $nextCalUrl ?>" hx-target="#classes-tabs" hx-swap="outerHTML" hx-push-url="true">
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
                                    <td class="p-1 align-top <?= $isToday ? 'bg-primary-subtle' : '' ?>" style="height: 144px; overflow: hidden;">
                                        <div class="d-flex justify-content-between align-items-start mb-1">
                                            <span class="small fw-semibold <?= $isToday ? 'text-primary-emphasis' : 'text-body-secondary' ?>"><?= $day ?></span>
                                            <?php if (count($dayClasses) > 0) : ?>
                                                <span class="badge bg-secondary-subtle text-secondary-emphasis rounded-pill" style="font-size: 0.65rem;"><?= count($dayClasses) ?></span>
                                            <?php endif; ?>
                                        </div>
                                        <?php foreach (array_slice($dayClasses, 0, 3) as $cls) :
                                            $statusColor = match ($cls['status']) {
                                                'Active' => 'success',
                                                'Inactive' => 'danger',
                                                'Closed' => 'secondary',
                                                default => 'warning',
                                            };
    ?>
                                        <a href="<?= $base ?>/class.php?id=<?= urlencode($cls['class_id']) ?>" class="d-block text-decoration-none mb-1 small rounded py-1 px-1 bg-<?= $statusColor ?>-subtle text-<?= $statusColor ?>-emphasis" style="font-size: 0.7rem; line-height: 1.3; min-height: 24px; overflow: hidden; white-space: nowrap; text-overflow: ellipsis;" title="<?= htmlspecialchars($cls['course_name']) ?><?= $cls['venue_name'] ? ' — ' . htmlspecialchars($cls['venue_name']) : '' ?>">
                                            <?= htmlspecialchars(mb_strimwidth($cls['course_name'], 0, 25, '...')) ?>
                                        </a>
                                        <?php endforeach; ?>
                                        <?php if (count($dayClasses) > 3) : ?>
                                            <a href="<?= $base ?>/classes.php?tab=upcoming&date_from=<?= sprintf('%04d-%02d-%02d', $calYear, $calMonth, $day) ?>&date_to=<?= sprintf('%04d-%02d-%02d', $calYear, $calMonth, $day) ?>" class="d-inline-block small text-body-secondary py-1 px-1" style="font-size: 0.65rem; min-height: 24px;">+<?= count($dayClasses) - 3 ?> more</a>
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
                            <span class="d-inline-block bg-danger-subtle rounded px-2 ms-2 me-1">&nbsp;</span> Inactive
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
                                            <th scope="col">Status</th>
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
                                            <code class="text-body-emphasis"><?= htmlspecialchars($class['item_code'] ?? 'N/A') ?></code>
                                        </td>
                                        <td>
                                            <?php
                                            // The visible link text is just the date, so two classes on
                                            // the same day read identically out of context (screen-reader
                                            // link list). Give each an aria-label with the course name.
                                            if ($class['start_date']) {
                                                $clsDateLabel = formatClassDateRange($class['start_date'] ?? null, $class['end_date'] ?? null);
                                                echo '<a href="class.php?id=' . $class['class_id'] . '" class="text-decoration-none" aria-label="' . htmlspecialchars($class['course_name'] . ', ' . $clsDateLabel) . '">';
                                                echo htmlspecialchars($clsDateLabel);
                                                echo '</a>';
                                            } else {
                                                echo '<a href="class.php?id=' . $class['class_id'] . '" class="text-decoration-none" aria-label="' . htmlspecialchars($class['course_name'] . ', date to be determined') . '">';
                                                echo '<span class="text-warning">TBD</span>';
                                                echo '</a>';
                                            }
                                            ?>
                                        </td>
                                        <td>
                                            <a href="course.php?id=<?= $class['course_id'] ?>" class="text-decoration-none">
                                                <?= htmlspecialchars($class['course_name']) ?>
                                            </a>
                                            <?php if ($class['delivery_method']) : ?>
                                                <br><small class="text-body-secondary"><?= htmlspecialchars($class['delivery_method']) ?></small>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php
                                            $clsStatus = $class['status'] ?? '';
                                            $clsStatusColor = match ($clsStatus) {
                                                'Active' => 'success',
                                                'Inactive' => 'danger',
                                                'Closed' => 'secondary',
                                                default => 'warning',
                                            };
    ?>
                                            <?php if ($clsStatus !== '') : ?>
                                                <span class="badge bg-<?= $clsStatusColor ?>-subtle text-<?= $clsStatusColor ?>-emphasis"><?= htmlspecialchars($clsStatus) ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?= htmlspecialchars(classLocation($class)) ?>
                                        </td>
                                        <td>
                                            <?php
                                            $classId = $class['class_id'];
                                            if (isset($facilitators[$classId]) && count($facilitators[$classId]) > 0) {
                                                $facilNames = [];
                                                foreach ($facilitators[$classId] as $facil) {
                                                    $facilNames[] = '<small><a href="' . APP_BASE_PATH . '/person.php?id=' . urlencode($facil['idir']) . '" class="text-decoration-none">' . htmlspecialchars(shortName($facil)) . '</a></small>';
                                                }
                                                echo implode('<br>', $facilNames);
                                            } else {
                                                echo '<form method="post" class="d-inline">';
                                                echo csrfField();
                                                echo '<input type="hidden" name="action" value="claim_facilitator">';
                                                echo '<input type="hidden" name="class_id" value="' . htmlspecialchars($class['class_id']) . '">';
                                                // Pass current filters so the POST-redirect lands back on the
                                                // same tab with the same filters applied.
                                                foreach ($_GET as $gk => $gv) {
                                                    if (is_array($gv)) {
                                                        foreach ($gv as $gvv) {
                                                            echo '<input type="hidden" name="' . htmlspecialchars($gk) . '[]" value="' . htmlspecialchars((string)$gvv) . '">';
                                                        }
                                                    } else {
                                                        echo '<input type="hidden" name="' . htmlspecialchars($gk) . '" value="' . htmlspecialchars((string)$gv) . '">';
                                                    }
                                                }
                                                if (empty($_GET['tab'])) {
                                                    echo '<input type="hidden" name="tab" value="' . htmlspecialchars($tab) . '">';
                                                }
                                                echo '<button type="submit" class="btn btn-sm btn-outline-secondary py-0 px-2">Claim</button>';
                                                echo '</form>';
                                            }
                                            ?>
                                        </td>
                                        <td>
                                            <div class="">
                                                <div class="me-2">
                                                    <?php $enrollment = ($class['enrolled'] ?? 0) + ($class['reserved_seats'] ?? 0); ?>
                                                    <strong><?= $enrollment ?></strong> / <?= $class['max_enroll'] ?? 'N/A' ?>
                                                </div>
                                                <?php if ($class['max_enroll'] && $class['enrolled']) : ?>
                                                    <?php
                                                    $percentage = ($enrollment / $class['max_enroll']) * 100;
                                                    
                                                    $dateDiff = 31;
                                                    if ($class['start_date']) {
                                                        $startDate = new DateTime($class['start_date']);
                                                        $dateDiff = $currentDate->diff($startDate)->format('%a');
                                                    }

                                                    if ($tab === 'past' || $dateDiff > 30) {
                                                        $progressClass = 'bg-primary';
                                                    }
                                                    elseif (!empty($class['min_enroll']) && $enrollment < $class['min_enroll']) {
                                                        $progressClass = 'bg-danger';
                                                    } 
                                                    elseif ($enrollment < $class['min_enroll'] + (ceil($class['max_enroll'] * 0.1))) {
                                                        $progressClass = 'bg-warning';
                                                    }
                                                    else {
                                                        $progressClass = 'bg-success';
                                                    }
                                                    ?>
                                                    
                                                    <div class="progress" style="width: 60px; height: 8px;" role="progressbar" aria-label="Enrollment" aria-valuenow="<?= $enrollment ?>" aria-valuemin="0" aria-valuemax="<?= $class['max_enroll'] ?>">
                                                        <div class="progress-bar <?= $progressClass ?>" style="width: <?= min(100, $percentage) ?>%"></div>
                                                    </div>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                        <?php if ($tab === 'past') : ?>
                                        <td>
                                            <?php if (($class['attendance_returned'] ?? '') === 'Yes') : ?>
                                                <span class="badge bg-success-subtle text-success-emphasis">Yes</span>
                                            <?php else : ?>
                                                <span class="badge bg-secondary-subtle text-secondary-emphasis">No</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if (($class['evaluations_returned'] ?? '') === 'Yes') : ?>
                                                <span class="badge bg-success-subtle text-success-emphasis">Yes</span>
                                            <?php else : ?>
                                                <span class="badge bg-secondary-subtle text-secondary-emphasis">No</span>
                                            <?php endif; ?>
                                        </td>
                                        <?php else : ?>
                                        <td>
                                            <?php if ($class['waitlisted'] > 0) : ?>
                                                <span class="badge bg-warning text-dark"><?= $class['waitlisted'] ?></span>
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
                <?php if ($tab === 'past') : ?>
                    <p class="small text-body-secondary mt-4 mb-0 text-center">
                        <i class="bi bi-info-circle me-1" aria-hidden="true"></i>
                        Showing classes from the past year. Class information from earlier is available upon request.
                    </p>
                <?php endif; ?>
                </div><!-- /#classes-tabs -->
                <?php if ($isHtmxRequest) {
                    exit;
                } ?>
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
