<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';

requireAuth();

$base = APP_BASE_PATH;
$message = '';
$messageType = '';

// Handle delete (POST)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete') {
    requireAuth(true);
    requireCSRFToken();
    $deleteId = (int)($_POST['id'] ?? 0);

    // Check for linked courses
    $countStmt = $db->prepare("SELECT COUNT(*) FROM courses_development_partners WHERE development_partner_id = ?");
    $countStmt->execute([$deleteId]);
    $linkedCourses = $countStmt->fetchColumn();

    if ($linkedCourses > 0) {
        $message = "Cannot delete: this partner is linked to $linkedCourses course(s). Remove the course links first.";
        $messageType = 'danger';
    } else {
        $stmt = $db->prepare("DELETE FROM development_partners WHERE id = ?");
        $stmt->execute([$deleteId]);
        $message = 'Development partner deleted.';
        $messageType = 'success';
    }
}

// Check for flash messages from other pages
if (isset($_GET['created'])) {
    $message = 'Development partner created.';
    $messageType = 'success';
} elseif (isset($_GET['updated'])) {
    $message = 'Development partner updated.';
    $messageType = 'success';
}

// Get filter parameters
$search = $_GET['search'] ?? '';
$statusFilter = $_GET['status'] ?? '';
$types = $_GET['types'] ?? [];
$sortOrder = $_GET['sort'] ?? 'name';

if (!is_array($types)) {
    $types = [];
}

// Get filter options from database
$typeOptions = [];
$stmt = $db->query("SELECT DISTINCT type FROM development_partners WHERE type IS NOT NULL AND type != '' ORDER BY type");
while ($row = $stmt->fetch()) {
    $typeOptions[] = $row['type'];
}

// Build query conditions
$conditions = [];
$params = [];

if ($search) {
    $conditions[] = "(dp.name LIKE :search OR dp.description LIKE :search OR dp.contact_name LIKE :search OR dp.contact_email LIKE :search)";
    $params[':search'] = '%' . $search . '%';
}

if ($statusFilter === 'active') {
    $conditions[] = "dp.status = 'active'";
} elseif ($statusFilter === 'inactive') {
    $conditions[] = "dp.status = 'inactive'";
}

if (!empty($types)) {
    $typePlaceholders = [];
    foreach ($types as $index => $type) {
        $placeholder = ':type' . $index;
        $typePlaceholders[] = $placeholder;
        $params[$placeholder] = $type;
    }
    $conditions[] = "dp.type IN (" . implode(',', $typePlaceholders) . ")";
}

$whereClause = !empty($conditions) ? 'WHERE ' . implode(' AND ', $conditions) : '';

// Sorting
$orderBy = match ($sortOrder) {
    'courses' => 'course_count DESC, dp.name ASC',
    'status' => 'dp.status ASC, dp.name ASC',
    'type' => 'dp.type ASC, dp.name ASC',
    default => 'dp.name ASC'
};

$query = "
    SELECT dp.*, COUNT(cdp.course_id) as course_count
    FROM development_partners dp
    LEFT JOIN courses_development_partners cdp ON dp.id = cdp.development_partner_id
    $whereClause
    GROUP BY dp.id
    ORDER BY $orderBy
";

$stmt = $db->prepare($query);
$stmt->execute($params);
$partners = $stmt->fetchAll(PDO::FETCH_ASSOC);

$page_title = 'Development Partners';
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
        <div class="col-md-3 bg-body-tertiary border-end p-4 collapse collapse-horizontal show" id="filterSidebar" style="min-height: 100vh;">
            <h2 class="h5 mb-4">Filters</h2>

            <form method="get" action="">
                <!-- Search -->
                <div class="mb-4">
                    <label for="search-partners" class="h6 text-body-emphasis fw-semibold mb-3 d-block">Search</label>
                    <input type="text" class="form-control form-control-lg mb-3"
                           id="search-partners" name="search" value="<?= htmlspecialchars($search) ?>"
                           placeholder="Name, contact, description...">
                </div>

                <!-- Status -->
                <div class="mb-4">
                    <label for="status-filter" class="h6 text-body-emphasis fw-semibold mb-3 d-block">Status</label>
                    <select class="form-select" id="status-filter" name="status">
                        <option value="">All</option>
                        <option value="active" <?= $statusFilter === 'active' ? 'selected' : '' ?>>Active</option>
                        <option value="inactive" <?= $statusFilter === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                    </select>
                </div>

                <!-- Type -->
                <?php if (!empty($typeOptions)) : ?>
                <div class="mb-4">
                    <h3 class="h6 text-body-emphasis fw-semibold mb-3">Type</h3>
                    <?php foreach ($typeOptions as $type) : ?>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="types[]"
                               value="<?= htmlspecialchars($type) ?>"
                               id="type_<?= md5($type) ?>"
                               <?= in_array($type, $types) ? 'checked' : '' ?>>
                        <label class="form-check-label" for="type_<?= md5($type) ?>">
                            <?= htmlspecialchars(ucfirst($type)) ?>
                        </label>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>

                <button type="submit" class="btn btn-primary w-100 mb-2">Apply Filters</button>
                <a href="index.php" class="btn btn-secondary w-100">Clear All</a>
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
                                aria-expanded="true" aria-controls="filterSidebar"
                                aria-label="Toggle sidebar">
                            <i class="bi bi-layout-sidebar" aria-hidden="true"></i>
                        </button>
                        <div>
                            <h1 class="mb-2">Development Partners<?= docInfoIcon('docs/guides/development-partners.md', 'About Development Partners') ?></h1>
                            <p class="text-body-secondary mb-0">External development and consulting partners</p>
                        </div>
                    </div>
                    <div class="d-flex align-items-center">
                        <div class="text-body-emphasis me-3">
                            <strong><?= count($partners) ?></strong> partner<?= count($partners) !== 1 ? 's' : '' ?>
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
                                <option value="name" <?= $sortOrder === 'name' ? 'selected' : '' ?>>By Name</option>
                                <option value="courses" <?= $sortOrder === 'courses' ? 'selected' : '' ?>>By Courses</option>
                                <option value="status" <?= $sortOrder === 'status' ? 'selected' : '' ?>>By Status</option>
                                <option value="type" <?= $sortOrder === 'type' ? 'selected' : '' ?>>By Type</option>
                            </select>
                            <noscript><button type="submit" class="btn btn-sm btn-primary ms-1">Sort</button></noscript>
                        </form>
                        <?php if (isAdmin()) : ?>
                            <a href="<?= $base ?>/partners-development/create.php" class="btn btn-primary btn-sm">Add Partner</a>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <?php if ($message) : ?>
                <div class="alert alert-<?= htmlspecialchars($messageType) ?> mt-3"><?= htmlspecialchars($message) ?></div>
            <?php endif; ?>

            <?php if (count($partners) > 0) : ?>
                <div class="card bg-body-tertiary-subtle mt-3">
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-hover mb-0 table-striped align-middle">
                                <thead class="table-dark-subtle">
                                    <tr>
                                        <th scope="col">Name</th>
                                        <th scope="col">Status</th>
                                        <th scope="col">Type</th>
                                        <th scope="col">Contact</th>
                                        <th scope="col" class="text-center">Courses</th>
                                        <?php if (isAdmin()) : ?>
                                            <th scope="col">Actions</th>
                                        <?php endif; ?>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($partners as $partner) : ?>
                                    <tr>
                                        <td>
                                            <a href="<?= $base ?>/partners-development/view.php?id=<?= $partner['id'] ?>" class="text-decoration-none">
                                                <strong><?= htmlspecialchars($partner['name']) ?></strong>
                                            </a>
                                            <?php if ($partner['description']) : ?>
                                                <br><small class="text-body-secondary"><?= htmlspecialchars(mb_strimwidth($partner['description'], 0, 100, '...')) ?></small>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ($partner['status'] === 'active') : ?>
                                                <span class="badge bg-success-subtle text-success-emphasis">Active</span>
                                            <?php else : ?>
                                                <span class="badge bg-secondary-subtle text-body-emphasis">Inactive</span>
                                            <?php endif; ?>
                                        </td>
                                        <td><?= htmlspecialchars(ucfirst($partner['type'] ?? '')) ?></td>
                                        <td>
                                            <?php if ($partner['contact_name']) : ?>
                                                <?= htmlspecialchars($partner['contact_name']) ?>
                                                <?php if ($partner['contact_email']) : ?>
                                                    <br><small><a href="mailto:<?= htmlspecialchars($partner['contact_email']) ?>"><?= htmlspecialchars($partner['contact_email']) ?></a></small>
                                                <?php endif; ?>
                                            <?php else : ?>
                                                <span class="text-body-secondary">&mdash;</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-center">
                                            <?php if ($partner['course_count'] > 0) : ?>
                                                <a href="<?= $base ?>/partners-development/view.php?id=<?= $partner['id'] ?>"><?= $partner['course_count'] ?></a>
                                            <?php else : ?>
                                                <span class="text-body-secondary">0</span>
                                            <?php endif; ?>
                                        </td>
                                        <?php if (isAdmin()) : ?>
                                        <td>
                                            <div class="btn-group" role="group">
                                                <a href="<?= $base ?>/partners-development/edit.php?id=<?= $partner['id'] ?>" class="btn btn-sm btn-outline-primary">Edit</a>
                                                <?php if ((int)$partner['course_count'] === 0) : ?>
                                                <form method="post" class="d-inline">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="action" value="delete">
                                                    <input type="hidden" name="id" value="<?= $partner['id'] ?>">
                                                    <button type="submit" class="btn btn-sm btn-outline-danger"
                                                            onclick="return confirm('Delete &quot;<?= htmlspecialchars($partner['name'], ENT_QUOTES) ?>&quot;? This cannot be undone.')">
                                                        Delete
                                                    </button>
                                                </form>
                                                <?php endif; ?>
                                            </div>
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
                <div class="card bg-body-tertiary-subtle mt-3">
                    <div class="card-body text-center py-5">
                        <p class="h5 text-body-secondary mb-3">No development partners found</p>
                        <p class="text-body-secondary mb-3">Try adjusting your filters or <a href="<?= $base ?>/partners-development/create.php">add a partner</a>.</p>
                        <a href="index.php" class="btn btn-secondary">Clear Filters</a>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
// Sidebar collapse state persistence
document.addEventListener('DOMContentLoaded', function() {
    var sidebar = document.getElementById('filterSidebar');
    var mainContent = document.getElementById('mainContent');
    var toggleButton = document.querySelector('[data-bs-target="#filterSidebar"]');
    var SIDEBAR_KEY = 'devPartners_sidebarVisible';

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
