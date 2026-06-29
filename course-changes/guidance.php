<?php
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/Parsedown.php';

requireAuth(1);

// Handle CRUD operations
$message = '';
$messageType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();
    $action = $_POST['action'] ?? '';

    if ($action === 'create') {
        $category = sanitizeText($_POST['category'] ?? '');
        $summary = sanitizeText($_POST['summary'] ?? '');
        $guidance = sanitizeText($_POST['guidance'] ?? '');
        $sort_order = (int)($_POST['sort_order'] ?? 0);
        $active = isset($_POST['active']) ? 1 : 0;

        if (empty($category)) {
            $message = 'Category name is required.';
            $messageType = 'danger';
        } else {
            try {
                $stmt = $db->prepare("INSERT INTO courses_changes_categories (category, summary, guidance, sort_order, active) VALUES (?, ?, ?, ?, ?)");
                $stmt->execute([$category, $summary ?: null, $guidance, $sort_order, $active]);
                $message = 'Guidance category created successfully.';
                $messageType = 'success';
            } catch (PDOException $e) {
                if (strpos($e->getMessage(), 'UNIQUE constraint failed') !== false) {
                    $message = 'A category with this name already exists.';
                    $messageType = 'danger';
                } else {
                    $message = 'Error creating category: ' . $e->getMessage();
                    $messageType = 'danger';
                }
            }
        }
    } elseif ($action === 'update') {
        $id = (int)($_POST['id'] ?? 0);
        $category = sanitizeText($_POST['category'] ?? '');
        $summary = sanitizeText($_POST['summary'] ?? '');
        $guidance = sanitizeText($_POST['guidance'] ?? '');
        $sort_order = (int)($_POST['sort_order'] ?? 0);
        $active = isset($_POST['active']) ? 1 : 0;

        if (empty($category)) {
            $message = 'Category name is required.';
            $messageType = 'danger';
        } else {
            try {
                $stmt = $db->prepare("UPDATE courses_changes_categories SET category = ?, summary = ?, guidance = ?, sort_order = ?, active = ? WHERE id = ?");
                $stmt->execute([$category, $summary ?: null, $guidance, $sort_order, $active, $id]);
                $message = 'Guidance category updated successfully.';
                $messageType = 'success';
            } catch (PDOException $e) {
                if (strpos($e->getMessage(), 'UNIQUE constraint failed') !== false) {
                    $message = 'A category with this name already exists.';
                    $messageType = 'danger';
                } else {
                    $message = 'Error updating category: ' . $e->getMessage();
                    $messageType = 'danger';
                }
            }
        }
    } elseif ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);

        // Check if category is in use
        $checkStmt = $db->prepare("SELECT COUNT(*) FROM courses_changes WHERE category = (SELECT category FROM courses_changes_categories WHERE id = ?)");
        $checkStmt->execute([$id]);
        $inUse = $checkStmt->fetchColumn();

        if ($inUse > 0) {
            $message = 'Cannot delete category because it is currently being used by change requests.';
            $messageType = 'danger';
        } else {
            $stmt = $db->prepare("DELETE FROM courses_changes_categories WHERE id = ?");
            $stmt->execute([$id]);
            $message = 'Guidance category deleted successfully.';
            $messageType = 'success';
        }
    }
}

// Get filter parameters
$search = $_GET['search'] ?? '';
$statusFilter = $_GET['status'] ?? '';
$sortOrder = $_GET['sort'] ?? 'order';

// Build query conditions
$conditions = [];
$params = [];

if ($search) {
    $conditions[] = "(ccc.category LIKE :search OR ccc.guidance LIKE :search)";
    $params[':search'] = '%' . $search . '%';
}

if ($statusFilter === 'active') {
    $conditions[] = "ccc.active = 1";
} elseif ($statusFilter === 'inactive') {
    $conditions[] = "ccc.active = 0";
}

$whereClause = !empty($conditions) ? 'WHERE ' . implode(' AND ', $conditions) : '';

// Sorting
$orderBy = match ($sortOrder) {
    'alpha' => 'ccc.category ASC',
    'status' => 'ccc.active DESC, ccc.sort_order ASC, ccc.category ASC',
    default => 'ccc.sort_order ASC, ccc.category ASC'
};

$query = "
    SELECT
        ccc.*,
        (SELECT COUNT(*) FROM courses_changes cc WHERE cc.category = ccc.category) AS usage_count
    FROM courses_changes_categories ccc
    $whereClause
    ORDER BY $orderBy
";

$stmt = $db->prepare($query);
$stmt->execute($params);
$categories = $stmt->fetchAll();

// Get category for editing if edit parameter is present
$editCategory = null;
if (isset($_GET['edit'])) {
    $editId = (int)$_GET['edit'];
    $stmt = $db->prepare("SELECT * FROM courses_changes_categories WHERE id = ?");
    $stmt->execute([$editId]);
    $editCategory = $stmt->fetch();
}

$parsedown = new Parsedown();
$parsedown->setSafeMode(true);

$page_title = 'Guidance Management';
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
        <!-- Collapsible Sidebar -->
        <div class="col-md-3 bg-body-tertiary border-end p-4 collapse collapse-horizontal show" id="filterSidebar" style="min-height: 100vh;">
            <h2 class="h5 mb-4">Filters</h2>

            <form method="get" action="">
                <!-- Search -->
                <div class="mb-4">
                    <label for="search-guidance" class="h6 text-body-emphasis fw-semibold mb-3 d-block">Search</label>
                    <input type="text" class="form-control form-control-lg mb-3"
                           id="search-guidance" name="search" value="<?= htmlspecialchars($search) ?>"
                           placeholder="Category name, content...">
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

                <button type="submit" class="btn btn-primary w-100 mb-2">Apply Filters</button>
                <a href="guidance.php" class="btn btn-secondary w-100">Clear All</a>
            </form>

            <!-- Markdown Reference -->
            <hr class="my-4">
            <h2 class="h5 mb-3">Markdown Reference</h2>
            <table class="table table-sm">
                <tbody>
                    <tr><td><code>**bold**</code></td><td><strong>bold</strong></td></tr>
                    <tr><td><code>*italic*</code></td><td><em>italic</em></td></tr>
                    <tr><td><code>`code`</code></td><td><code>code</code></td></tr>
                    <tr><td><code>[link](url)</code></td><td><a href="#">link</a></td></tr>
                </tbody>
            </table>
            <p class="small text-body-secondary mb-1">
                <code>-</code> or <code>*</code> for bullet points
            </p>
            <p class="small text-body-secondary mb-1">
                <code>1.</code> for numbered lists
            </p>
            <p class="small text-body-secondary mb-0">
                <code># Heading</code>, <code>## Heading 2</code>, <code>### Heading 3</code>
            </p>
        </div>

        <!-- Main Content -->
        <div class="col p-4" id="mainContent">
            <?php if ($editCategory) : ?>
            <nav aria-label="breadcrumb" class="mb-3">
                <ol class="breadcrumb">
                    <li class="breadcrumb-item"><a href="index.php" class="text-decoration-none">Change Requests</a></li>
                    <li class="breadcrumb-item"><a href="guidance.php" class="text-decoration-none">Guidance</a></li>
                    <li class="breadcrumb-item active" aria-current="page">Edit: <?= htmlspecialchars($editCategory['category']) ?></li>
                </ol>
            </nav>
            <?php endif; ?>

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
                            <h1 class="mb-2">Guidance Management</h1>
                            <p class="text-body-secondary mb-0">Manage guidance content for change request categories</p>
                        </div>
                    </div>
                    <div class="d-flex align-items-center">
                        <div class="text-body-emphasis me-3">
                            <strong><?= count($categories) ?></strong> categor<?= count($categories) !== 1 ? 'ies' : 'y' ?>
                        </div>
                        <form method="get" class="d-flex me-3">
                            <?php foreach ($_GET as $key => $value) : ?>
                                <?php if ($key !== 'sort') : ?>
                                    <input type="hidden" name="<?= htmlspecialchars($key) ?>" value="<?= htmlspecialchars($value) ?>">
                                <?php endif; ?>
                            <?php endforeach; ?>
                            <label for="sort-order" class="visually-hidden">Sort order</label>
                            <select name="sort" id="sort-order" class="form-select form-select-sm" style="width: auto;" onchange="this.form.submit()">
                                <option value="order" <?= $sortOrder === 'order' ? 'selected' : '' ?>>Sort Order</option>
                                <option value="alpha" <?= $sortOrder === 'alpha' ? 'selected' : '' ?>>Alphabetical</option>
                                <option value="status" <?= $sortOrder === 'status' ? 'selected' : '' ?>>By Status</option>
                            </select>
                            <noscript><button type="submit" class="btn btn-sm btn-primary ms-1">Sort</button></noscript>
                        </form>
                        <div class="d-flex gap-2">
                            <a href="index.php" class="btn btn-outline-primary btn-sm">Change Requests</a>
                            <?php if (!$editCategory) : ?>
                                <button class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#createModal">
                                    Add Category
                                </button>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Messages -->
            <?php if ($message) : ?>
            <div class="alert alert-<?= htmlspecialchars($messageType) ?> alert-dismissible fade show mt-3" role="alert">
                <?= htmlspecialchars($message) ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
            <?php endif; ?>

            <!-- Edit Form (shown when editing) -->
            <?php if ($editCategory) : ?>
            <div class="card mt-3">
                <div class="card-header">
                    <h2 class="h5 mb-0">Edit Category: <?= htmlspecialchars($editCategory['category']) ?></h2>
                </div>
                <div class="card-body">
                    <form method="post">
                        <input type="hidden" name="action" value="update">
                        <input type="hidden" name="id" value="<?= $editCategory['id'] ?>">
                        <?= csrfField() ?>

                        <div class="row">
                            <div class="col-md-8">
                                <div class="mb-3">
                                    <label for="category" class="form-label">Category Name</label>
                                    <input type="text" class="form-control" id="category" name="category"
                                           value="<?= htmlspecialchars($editCategory['category']) ?>" required>
                                </div>
                            </div>
                            <div class="col-md-2">
                                <div class="mb-3">
                                    <label for="sort_order" class="form-label">Sort Order</label>
                                    <input type="number" class="form-control" id="sort_order" name="sort_order"
                                           value="<?= $editCategory['sort_order'] ?>">
                                </div>
                            </div>
                            <div class="col-md-2">
                                <div class="mb-3">
                                    <div class="form-check mt-4">
                                        <input type="checkbox" class="form-check-input" id="active" name="active"
                                               <?= $editCategory['active'] ? 'checked' : '' ?>>
                                        <label class="form-check-label" for="active">Active</label>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="mb-3">
                            <label for="summary" class="form-label">Summary</label>
                            <input type="text" class="form-control" id="summary" name="summary"
                                   value="<?= htmlspecialchars($editCategory['summary'] ?? '') ?>"
                                   placeholder="One-line description shown in the category selection step">
                            <div class="form-text">Shown before the full guidance when choosing a category.</div>
                        </div>

                        <div class="mb-3">
                            <label for="guidance" class="form-label">Guidance Content <small class="text-body-secondary">(Markdown supported)</small></label>
                            <textarea class="form-control" id="guidance" name="guidance" rows="10" data-easymde><?= htmlspecialchars($editCategory['guidance']) ?></textarea>
                        </div>

                        <div class="d-flex gap-2">
                            <button type="submit" class="btn btn-primary">Update Category</button>
                            <a href="guidance.php" class="btn btn-secondary">Cancel</a>
                        </div>
                    </form>
                </div>
            </div>
            <?php endif; ?>

            <?php if (count($categories) > 0) : ?>
                <div class="card bg-body-tertiary-subtle mt-3">
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-hover mb-0 table-striped align-middle">
                                <thead class="table-dark-subtle">
                                    <tr>
                                        <th scope="col">Category</th>
                                        <th scope="col">Guidance</th>
                                        <th scope="col">Order</th>
                                        <th scope="col">In Use</th>
                                        <th scope="col">Status</th>
                                        <th scope="col">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($categories as $category) : ?>
                                    <tr>
                                        <td>
                                            <strong><?= htmlspecialchars($category['category']) ?></strong>
                                        </td>
                                        <td>
                                            <?php if ($category['guidance']) : ?>
                                                <details>
                                                    <summary class="text-primary-emphasis" style="cursor: pointer;">Preview</summary>
                                                    <div class="mt-2 p-2 bg-body-secondary-subtle rounded small">
                                                        <?= $parsedown->text($category['guidance']) ?>
                                                    </div>
                                                </details>
                                            <?php else : ?>
                                                <small class="text-warning-emphasis">No content</small>
                                            <?php endif; ?>
                                        </td>
                                        <td><?= $category['sort_order'] ?></td>
                                        <td>
                                            <?php if ($category['usage_count'] > 0) : ?>
                                                <span class="badge bg-info-subtle text-info-emphasis"><?= $category['usage_count'] ?></span>
                                            <?php else : ?>
                                                <span class="text-body-secondary">0</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ($category['active']) : ?>
                                                <span class="badge bg-success-subtle text-success-emphasis">Active</span>
                                            <?php else : ?>
                                                <span class="badge bg-secondary-subtle text-body-emphasis">Inactive</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <div class="btn-group" role="group" aria-label="Actions for <?= htmlspecialchars($category['category']) ?>">
                                                <a href="guidance.php?edit=<?= $category['id'] ?>" class="btn btn-primary btn-sm">Edit</a>
                                                <?php if ((int)$category['usage_count'] === 0) : ?>
                                                <form method="post" class="d-inline">
                                                    <input type="hidden" name="action" value="delete">
                                                    <input type="hidden" name="id" value="<?= $category['id'] ?>">
                                                    <?= csrfField() ?>
                                                    <button type="submit" class="btn btn-danger btn-sm"
                                                            onclick="return confirm('Delete the &quot;<?= htmlspecialchars($category['category'], ENT_QUOTES) ?>&quot; category? This cannot be undone.')">
                                                        Delete
                                                    </button>
                                                </form>
                                                <?php endif; ?>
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
                        <p class="h5 text-body-secondary mb-3">No guidance categories found</p>
                        <p class="text-body-secondary mb-3">Try adjusting your filters or add a new category.</p>
                        <a href="guidance.php" class="btn btn-secondary">Clear Filters</a>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- Create Modal -->
<div class="modal fade" id="createModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="h5 modal-title">Add New Guidance Category</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="post">
                <input type="hidden" name="action" value="create">
                <?= csrfField() ?>
                <div class="modal-body">
                    <div class="row">
                        <div class="col-md-8">
                            <div class="mb-3">
                                <label for="new_category" class="form-label">Category Name</label>
                                <input type="text" class="form-control" id="new_category" name="category" required>
                            </div>
                        </div>
                        <div class="col-md-2">
                            <div class="mb-3">
                                <label for="new_sort_order" class="form-label">Sort Order</label>
                                <input type="number" class="form-control" id="new_sort_order" name="sort_order" value="0">
                            </div>
                        </div>
                        <div class="col-md-2">
                            <div class="mb-3">
                                <div class="form-check mt-4">
                                    <input type="checkbox" class="form-check-input" id="new_active" name="active" checked>
                                    <label class="form-check-label" for="new_active">Active</label>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label for="new_summary" class="form-label">Summary</label>
                        <input type="text" class="form-control" id="new_summary" name="summary"
                               placeholder="One-line description shown in the category selection step">
                    </div>

                    <div class="mb-3">
                        <label for="new_guidance" class="form-label">Guidance Content <small class="text-body-secondary">(Markdown supported)</small></label>
                        <textarea class="form-control" id="new_guidance" name="guidance" rows="8" data-easymde></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary">Create Category</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
// Sidebar collapse state persistence
document.addEventListener('DOMContentLoaded', function() {
    var sidebar = document.getElementById('filterSidebar');
    var mainContent = document.getElementById('mainContent');
    var toggleButton = document.querySelector('[data-bs-target="#filterSidebar"]');
    var SIDEBAR_KEY = 'guidance_sidebarVisible';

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

<?php include __DIR__ . '/../includes/easymde.php'; ?>
<?php include __DIR__ . '/../includes/footer.php'; ?>
