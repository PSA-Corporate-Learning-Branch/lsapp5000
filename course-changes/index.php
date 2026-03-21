<?php
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/auth.php';

requireAuth();

// Get filter parameters
$search = $_GET['search'] ?? '';
$progressFilters = $_GET['progress'] ?? ['Not Started', 'In Progress', 'In Review', 'Ready to Publish'];
$categories = $_GET['categories'] ?? [];
$scopes = $_GET['scopes'] ?? [];
$urgentOnly = isset($_GET['urgent_only']);
$assignedTo = $_GET['assigned_to'] ?? '';
$sortOrder = $_GET['sort'] ?? 'newest';

// Ensure arrays
if (!is_array($progressFilters)) {
    $progressFilters = [];
}
if (!is_array($categories)) {
    $categories = [];
}
if (!is_array($scopes)) {
    $scopes = [];
}

// Get filter options from database
$categoryOptions = [];
$stmt = $db->query("SELECT category FROM courses_changes_categories WHERE active = 1 ORDER BY sort_order, category");
while ($row = $stmt->fetch()) {
    $categoryOptions[] = $row['category'];
}

$assigneeOptions = [];
$stmt = $db->query("SELECT DISTINCT assign_to FROM courses_changes WHERE assign_to IS NOT NULL AND assign_to != '' ORDER BY assign_to");
while ($row = $stmt->fetch()) {
    $assigneeOptions[] = $row['assign_to'];
}

// Build query conditions
$conditions = [];
$params = [];

if ($search) {
    $conditions[] = "(c.CourseName LIKE :search OR cc.changeid LIKE :search OR cc.description LIKE :search OR cc.created_by LIKE :search)";
    $params[':search'] = '%' . $search . '%';
}

if (!empty($progressFilters)) {
    $progressPlaceholders = [];
    foreach ($progressFilters as $index => $progress) {
        $placeholder = ':progress' . $index;
        $progressPlaceholders[] = $placeholder;
        $params[$placeholder] = $progress;
    }
    $conditions[] = "cc.progress IN (" . implode(',', $progressPlaceholders) . ")";
}

if (!empty($categories)) {
    $catPlaceholders = [];
    foreach ($categories as $index => $cat) {
        $placeholder = ':cat' . $index;
        $catPlaceholders[] = $placeholder;
        $params[$placeholder] = $cat;
    }
    $conditions[] = "cc.category IN (" . implode(',', $catPlaceholders) . ")";
}

if (!empty($scopes)) {
    $scopePlaceholders = [];
    foreach ($scopes as $index => $scope) {
        $placeholder = ':scope' . $index;
        $scopePlaceholders[] = $placeholder;
        $params[$placeholder] = $scope;
    }
    $conditions[] = "cc.scope IN (" . implode(',', $scopePlaceholders) . ")";
}

if ($urgentOnly) {
    $conditions[] = "cc.urgent = 1";
}

if ($assignedTo === '__unassigned__') {
    $conditions[] = "(cc.assign_to IS NULL OR cc.assign_to = '')";
} elseif ($assignedTo) {
    $conditions[] = "cc.assign_to = :assigned_to";
    $params[':assigned_to'] = $assignedTo;
}

$whereClause = !empty($conditions) ? 'WHERE ' . implode(' AND ', $conditions) : '';

// Sorting
$orderBy = match ($sortOrder) {
    'oldest' => 'cc.date_created ASC',
    'course' => 'c.CourseName ASC, cc.date_created DESC',
    'scope' => "CASE cc.scope WHEN 'Major' THEN 1 WHEN 'Moderate' THEN 2 WHEN 'Minor' THEN 3 ELSE 4 END, cc.date_created DESC",
    default => 'cc.urgent DESC, cc.date_created DESC'
};

$query = "
    SELECT
        cc.*,
        c.CourseName
    FROM courses_changes cc
    LEFT JOIN courses c ON cc.courseid = c.CourseID
    $whereClause
    ORDER BY $orderBy
";

$stmt = $db->prepare($query);
$stmt->execute($params);
$changeRequests = $stmt->fetchAll();

$page_title = 'Change Requests';
include __DIR__ . '/../includes/header.php';
?>

<style>
.collapse-horizontal {
    transition: none !important;
}
#mainContent {
    transition: none !important;
}
@media (max-width: 768px) {
    #filterSidebar {
        position: fixed;
        top: 0;
        left: 0;
        height: 100vh;
        z-index: 1050;
        width: 300px !important;
    }
    #mainContent {
        margin-left: 0 !important;
        width: 100% !important;
    }
}
</style>

<div class="container-fluid">
    <div class="row">
        <!-- Collapsible Sidebar Filters -->
        <div class="col-md-3 bg-body-tertiary-subtle border-end p-4 collapse collapse-horizontal show" id="filterSidebar" style="min-height: 100vh;">
            <h2 class="h5 mb-4">Filters</h2>

            <form method="get" action="">
                <!-- Search -->
                <div class="mb-4">
                    <label for="search-changes" class="h6 text-body-emphasis fw-semibold mb-3 d-block">Search</label>
                    <input type="text" class="form-control form-control-lg mb-3"
                           id="search-changes" name="search" value="<?= htmlspecialchars($search) ?>"
                           placeholder="Course, ID, description...">
                </div>

                <!-- Progress -->
                <div class="mb-4">
                    <h3 class="h6 text-body-emphasis fw-semibold mb-3">Progress</h3>
                    <?php
                    $allProgress = ['Not Started', 'In Progress', 'In Review', 'Ready to Publish', 'Closed'];
                    foreach ($allProgress as $status) :
                    ?>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="progress[]"
                               value="<?= htmlspecialchars($status) ?>"
                               id="progress_<?= md5($status) ?>"
                               <?= in_array($status, $progressFilters) ? 'checked' : '' ?>>
                        <label class="form-check-label" for="progress_<?= md5($status) ?>">
                            <?= htmlspecialchars($status) ?>
                        </label>
                    </div>
                    <?php endforeach; ?>
                </div>

                <!-- Category -->
                <?php if (!empty($categoryOptions)) : ?>
                <div class="mb-4">
                    <h3 class="h6 text-body-emphasis fw-semibold mb-3">Category</h3>
                    <?php foreach ($categoryOptions as $cat) : ?>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="categories[]"
                               value="<?= htmlspecialchars($cat) ?>"
                               id="cat_<?= md5($cat) ?>"
                               <?= in_array($cat, $categories) ? 'checked' : '' ?>>
                        <label class="form-check-label" for="cat_<?= md5($cat) ?>">
                            <?= htmlspecialchars($cat) ?>
                        </label>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>

                <!-- Scope -->
                <div class="mb-4">
                    <h3 class="h6 text-body-emphasis fw-semibold mb-3">Scope</h3>
                    <?php foreach (['Minor', 'Moderate', 'Major'] as $scope) : ?>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="scopes[]"
                               value="<?= $scope ?>"
                               id="scope_<?= strtolower($scope) ?>"
                               <?= in_array($scope, $scopes) ? 'checked' : '' ?>>
                        <label class="form-check-label" for="scope_<?= strtolower($scope) ?>">
                            <?= $scope ?>
                        </label>
                    </div>
                    <?php endforeach; ?>
                </div>

                <!-- Urgency -->
                <div class="mb-4">
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="urgent_only" value="1"
                               id="urgent_only" <?= $urgentOnly ? 'checked' : '' ?>>
                        <label class="form-check-label fw-semibold" for="urgent_only">
                            Urgent only
                        </label>
                    </div>
                </div>

                <!-- Assigned To -->
                <?php if (!empty($assigneeOptions)) : ?>
                <div class="mb-4">
                    <label for="assigned-to" class="h6 text-body-emphasis fw-semibold mb-3 d-block">Assigned To</label>
                    <select class="form-select" id="assigned-to" name="assigned_to">
                        <option value="">All</option>
                        <option value="__unassigned__" <?= $assignedTo === '__unassigned__' ? 'selected' : '' ?>>Unassigned</option>
                        <?php foreach ($assigneeOptions as $assignee) : ?>
                        <option value="<?= htmlspecialchars($assignee) ?>"
                                <?= $assignedTo === $assignee ? 'selected' : '' ?>>
                            <?= htmlspecialchars($assignee) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>

                <button type="submit" class="btn btn-primary w-100 mb-2">Apply Filters</button>
                <a href="index.php" class="btn btn-outline-secondary w-100">Clear All</a>
            </form>
        </div>

        <!-- Main Content -->
        <div class="col p-4" id="mainContent">
            <!-- Header -->
            <div class="bg-body-secondary-subtle p-4 rounded-top mb-0">
                <div class="d-flex align-items-center justify-content-between">
                    <div class="d-flex align-items-center">
                        <!-- Sidebar Toggle -->
                        <button class="btn btn-outline-secondary me-3" type="button"
                                data-bs-toggle="collapse" data-bs-target="#filterSidebar"
                                aria-expanded="true" aria-controls="filterSidebar">
                            Filters
                        </button>
                        <div>
                            <h1 class="mb-2">Change Requests</h1>
                            <p class="text-body-secondary mb-0">Track and manage course change requests</p>
                        </div>
                    </div>
                    <div class="d-flex align-items-center">
                        <div class="text-body-emphasis me-3">
                            <strong><?= count($changeRequests) ?></strong> request<?= count($changeRequests) !== 1 ? 's' : '' ?>
                        </div>
                        <form method="get" class="d-flex me-3">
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
                                <option value="newest" <?= $sortOrder === 'newest' ? 'selected' : '' ?>>Newest First</option>
                                <option value="oldest" <?= $sortOrder === 'oldest' ? 'selected' : '' ?>>Oldest First</option>
                                <option value="course" <?= $sortOrder === 'course' ? 'selected' : '' ?>>By Course</option>
                                <option value="scope" <?= $sortOrder === 'scope' ? 'selected' : '' ?>>By Scope</option>
                            </select>
                            <noscript><button type="submit" class="btn btn-sm btn-primary ms-1">Sort</button></noscript>
                        </form>
                        <div class="d-flex gap-2">
                            <a href="guidance.php" class="btn btn-outline-primary btn-sm">Guidance</a>
                            <a href="create.php" class="btn btn-primary btn-sm">New Request</a>
                        </div>
                    </div>
                </div>
            </div>

            <?php if (count($changeRequests) > 0) : ?>
                <div class="card bg-body-tertiary-subtle mt-3">
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-hover mb-0 table-striped align-middle">
                                <thead class="table-dark-subtle">
                                    <tr>
                                        <th scope="col">Request ID</th>
                                        <th scope="col">Course</th>
                                        <th scope="col">Category</th>
                                        <th scope="col">Scope</th>
                                        <th scope="col">Progress</th>
                                        <th scope="col">Assigned To</th>
                                        <th scope="col">Created</th>
                                        <th scope="col">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($changeRequests as $request) : ?>
                                    <tr>
                                        <td>
                                            <a href="view.php?id=<?= htmlspecialchars($request['changeid']) ?>" class="text-decoration-none">
                                                <code class="text-body-emphasis"><?= htmlspecialchars($request['changeid']) ?></code>
                                            </a>
                                            <?php if ($request['urgent']) : ?>
                                                <span class="badge bg-danger ms-1">Urgent</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ($request['CourseName']) : ?>
                                                <a href="../course.php?id=<?= htmlspecialchars($request['courseid']) ?>" class="text-decoration-none">
                                                    <?= htmlspecialchars($request['CourseName']) ?>
                                                </a>
                                            <?php else : ?>
                                                <span class="text-body-secondary">Unknown Course</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <span class="badge bg-secondary-subtle text-body-emphasis">
                                                <?= htmlspecialchars($request['category'] ?: 'General') ?>
                                            </span>
                                        </td>
                                        <td>
                                            <?php
                                            $scopeClass = match ($request['scope']) {
                                                'Minor' => 'bg-success-subtle text-success-emphasis',
                                                'Moderate' => 'bg-warning-subtle text-warning-emphasis',
                                                'Major' => 'bg-danger-subtle text-danger-emphasis',
                                                default => 'bg-secondary-subtle text-body-emphasis'
                                            };
                                            ?>
                                            <span class="badge <?= $scopeClass ?>">
                                                <?= htmlspecialchars($request['scope'] ?: 'Unknown') ?>
                                            </span>
                                        </td>
                                        <td>
                                            <?php
                                            $statusClass = match ($request['progress']) {
                                                'In Progress' => 'bg-warning-subtle text-warning-emphasis',
                                                'In Review' => 'bg-info-subtle text-info-emphasis',
                                                'Ready to Publish' => 'bg-primary-subtle text-primary-emphasis',
                                                'Closed' => 'bg-success-subtle text-success-emphasis',
                                                default => 'bg-secondary-subtle text-body-emphasis'
                                            };
                                            ?>
                                            <span class="badge <?= $statusClass ?>">
                                                <?= htmlspecialchars($request['progress'] ?: 'Not Started') ?>
                                            </span>
                                        </td>
                                        <td>
                                            <?= htmlspecialchars($request['assign_to'] ?: "\xE2\x80\x94") ?>
                                        </td>
                                        <td>
                                            <?php if ($request['date_created']) : ?>
                                                <?= date('M j, Y', $request['date_created']) ?>
                                            <?php else : ?>
                                                <span class="text-body-secondary">&mdash;</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <div class="btn-group" role="group">
                                                <a href="view.php?id=<?= htmlspecialchars($request['changeid']) ?>" class="btn btn-primary btn-sm">
                                                    View
                                                </a>
                                                <a href="edit.php?id=<?= htmlspecialchars($request['changeid']) ?>" class="btn btn-outline-primary btn-sm">
                                                    Edit
                                                </a>
                                            </div>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            <?php else : ?>
                <div class="card bg-body-tertiary-subtle mt-3">
                    <div class="card-body text-center py-5">
                        <p class="h5 text-body-secondary mb-3">No change requests found</p>
                        <p class="text-body-secondary mb-3">Try adjusting your filters or <a href="create.php">create a new request</a>.</p>
                        <a href="index.php" class="btn btn-outline-secondary">Clear Filters</a>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
// Sidebar collapse state persistence (same pattern as classes.php)
document.addEventListener('DOMContentLoaded', function() {
    var sidebar = document.getElementById('filterSidebar');
    var mainContent = document.getElementById('mainContent');
    var toggleButton = document.querySelector('[data-bs-target="#filterSidebar"]');
    var SIDEBAR_KEY = 'changeRequests_sidebarVisible';

    function saveSidebarState(isVisible) {
        localStorage.setItem(SIDEBAR_KEY, isVisible ? 'true' : 'false');
    }

    function updateLayout(sidebarVisible) {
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

    var saved = localStorage.getItem(SIDEBAR_KEY);
    if (saved === 'false') {
        sidebar.classList.remove('show');
        updateLayout(false);
        toggleButton.setAttribute('aria-expanded', 'false');
    } else {
        updateLayout(true);
    }

    sidebar.addEventListener('shown.bs.collapse', function() {
        updateLayout(true);
        toggleButton.setAttribute('aria-expanded', 'true');
        saveSidebarState(true);
    });
    sidebar.addEventListener('hidden.bs.collapse', function() {
        updateLayout(false);
        toggleButton.setAttribute('aria-expanded', 'false');
        saveSidebarState(false);
    });
});
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
