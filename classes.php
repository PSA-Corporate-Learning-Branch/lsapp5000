<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';

// Require authentication to view upcoming classes
requireAuth();

$base = APP_BASE_PATH;

// Tab: upcoming (default) or past
$tab = $_GET['tab'] ?? 'upcoming';
if (!in_array($tab, ['upcoming', 'past'])) {
    $tab = 'upcoming';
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

$page_title = 'Classes';
include 'includes/header.php';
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
                <ul class="nav nav-tabs mb-3">
                    <li class="nav-item">
                        <a class="nav-link <?= $tab === 'upcoming' ? 'active' : '' ?>" href="<?= $base ?>/classes.php?tab=upcoming">Upcoming</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link <?= $tab === 'past' ? 'active' : '' ?>" href="<?= $base ?>/classes.php?tab=past">Past</a>
                    </li>
                </ul>

                <?php if (count($classes) > 0) : ?>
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
                                            <?php if ($class['VenueName']) : ?>
                                                <strong><?= htmlspecialchars($class['VenueName']) ?></strong>
                                                <?php if ($class['City']) : ?>
                                                    <br><small class="text-body-secondary"><?= htmlspecialchars($class['City']) ?></small>
                                                <?php endif; ?>
                                            <?php else : ?>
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
                    <div class="card bg-body-tertiary-subtle">
                        <div class="card-body text-center py-5">
                            <p class="h5 text-body-secondary mb-3">No classes found</p>
                            <p class="text-body-secondary mb-0">Try adjusting your filters or date range.</p>
                        </div>
                    </div>
                <?php endif; ?>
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