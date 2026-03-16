<?php
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/Parsedown.php';

requireAuth();

// Handle CRUD operations
$message = '';
$messageType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();
    $action = $_POST['action'] ?? '';

    if ($action === 'create') {
        $category = trim($_POST['category'] ?? '');
        $guidance = trim($_POST['guidance'] ?? '');
        $sort_order = (int)($_POST['sort_order'] ?? 0);
        $active = isset($_POST['active']) ? 1 : 0;

        if (empty($category)) {
            $message = 'Category name is required.';
            $messageType = 'danger';
        } else {
            try {
                $stmt = $db->prepare("INSERT INTO courses_changes_categories (category, guidance, sort_order, active) VALUES (?, ?, ?, ?)");
                $stmt->execute([$category, $guidance, $sort_order, $active]);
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
        $category = trim($_POST['category'] ?? '');
        $guidance = trim($_POST['guidance'] ?? '');
        $sort_order = (int)($_POST['sort_order'] ?? 0);
        $active = isset($_POST['active']) ? 1 : 0;

        if (empty($category)) {
            $message = 'Category name is required.';
            $messageType = 'danger';
        } else {
            try {
                $stmt = $db->prepare("UPDATE courses_changes_categories SET category = ?, guidance = ?, sort_order = ?, active = ? WHERE id = ?");
                $stmt->execute([$category, $guidance, $sort_order, $active, $id]);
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

// Get all guidance categories
$stmt = $db->prepare("SELECT * FROM courses_changes_categories ORDER BY sort_order, category");
$stmt->execute();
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

<div class="container-fluid mt-4">
    <nav aria-label="breadcrumb" class="mb-3">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="index.php" class="text-decoration-none">Change Requests</a></li>
            <li class="breadcrumb-item active" aria-current="page">Guidance Management</li>
        </ol>
    </nav>

    <div class="row">
        <div class="col-lg-8">
            <div class="d-flex justify-content-between align-items-center mb-4">
                <div>
                    <h1>Guidance Management</h1>
                    <p class="text-body-secondary mb-0">Manage guidance content for change request categories</p>
                </div>
                <?php if (!$editCategory) : ?>
                    <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#createModal">
                        Add New Category
                    </button>
                <?php endif; ?>
            </div>

            <!-- Messages -->
            <?php if ($message) : ?>
            <div class="alert alert-<?= htmlspecialchars($messageType) ?> alert-dismissible fade show" role="alert">
                <?= htmlspecialchars($message) ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
            <?php endif; ?>

            <!-- Edit Form (shown when editing) -->
            <?php if ($editCategory) : ?>
            <div class="card mb-4">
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
                            <label for="guidance" class="form-label">Guidance Content <small class="text-body-secondary">(Markdown supported)</small></label>
                            <textarea class="form-control" id="guidance" name="guidance" rows="10"><?= htmlspecialchars($editCategory['guidance']) ?></textarea>
                            <div class="form-text">
                                Use Markdown syntax for formatting. Examples: **bold**, *italic*, `code`, [links](url), lists, etc.
                            </div>
                        </div>

                        <div class="d-flex gap-2">
                            <button type="submit" class="btn btn-primary">Update Category</button>
                            <a href="guidance.php" class="btn btn-secondary">Cancel</a>
                        </div>
                    </form>
                </div>
            </div>
            <?php endif; ?>

            <!-- Categories List -->
            <div class="card">
                <div class="card-header">
                    <h2 class="h5 mb-0">Guidance Categories</h2>
                </div>
                <div class="card-body">
                    <?php if (empty($categories)) : ?>
                        <p class="text-body-secondary text-center py-4">No guidance categories found.</p>
                    <?php else : ?>
                        <div class="table-responsive">
                            <table class="table">
                                <thead>
                                    <tr>
                                        <th scope="col">Category</th>
                                        <th scope="col">Sort Order</th>
                                        <th scope="col">Status</th>
                                        <th scope="col">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($categories as $category) : ?>
                                    <tr>
                                        <td>
                                            <strong><?= htmlspecialchars($category['category']) ?></strong>
                                            <?php if ($category['guidance']) : ?>
                                                <br><small class="text-body-secondary">Has guidance content</small>
                                            <?php else : ?>
                                                <br><small class="text-warning">No guidance content</small>
                                            <?php endif; ?>
                                        </td>
                                        <td><?= $category['sort_order'] ?></td>
                                        <td>
                                            <?php if ($category['active']) : ?>
                                                <span class="badge bg-success">Active</span>
                                            <?php else : ?>
                                                <span class="badge bg-secondary">Inactive</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <div class="btn-group" role="group" aria-label="Actions for <?= htmlspecialchars($category['category']) ?>">
                                                <a href="guidance.php?edit=<?= $category['id'] ?>" class="btn btn-primary">Edit</a>
                                                <button type="button" class="btn btn-outline-primary"
                                                        data-bs-toggle="modal" data-bs-target="#previewModal"
                                                        data-category="<?= htmlspecialchars($category['category']) ?>"
                                                        data-guidance="<?= htmlspecialchars($category['guidance']) ?>">
                                                    Preview
                                                </button>
                                                <button type="button" class="btn btn-danger"
                                                        onclick="confirmDelete(<?= $category['id'] ?>, '<?= htmlspecialchars($category['category'], ENT_QUOTES) ?>')">
                                                    Delete
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Sidebar -->
        <div class="col-lg-4">
            <div class="card">
                <div class="card-header">
                    <h2 class="h5 mb-0">Markdown Reference</h2>
                </div>
                <div class="card-body">
                    <h3 class="h6">Common Formatting</h3>
                    <table class="table table-sm">
                        <tbody>
                            <tr><td><code>**bold**</code></td><td><strong>bold</strong></td></tr>
                            <tr><td><code>*italic*</code></td><td><em>italic</em></td></tr>
                            <tr><td><code>`code`</code></td><td><code>code</code></td></tr>
                            <tr><td><code>[link](url)</code></td><td><a href="#">link</a></td></tr>
                        </tbody>
                    </table>

                    <h3 class="h6">Lists</h3>
                    <p><small>
                        Use <code>-</code> or <code>*</code> for bullet points<br>
                        Use <code>1.</code> for numbered lists
                    </small></p>

                    <h3 class="h6">Headings</h3>
                    <p><small>
                        Use <code># Heading 1</code><br>
                        Use <code>## Heading 2</code><br>
                        Use <code>### Heading 3</code>
                    </small></p>
                </div>
            </div>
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
                        <label for="new_guidance" class="form-label">Guidance Content <small class="text-body-secondary">(Markdown supported)</small></label>
                        <textarea class="form-control" id="new_guidance" name="guidance" rows="8"></textarea>
                        <div class="form-text">
                            Use Markdown syntax for formatting. Examples: **bold**, *italic*, `code`, [links](url), lists, etc.
                        </div>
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

<!-- Preview Modal -->
<div class="modal fade" id="previewModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="h5 modal-title" id="previewModalTitle">Preview Guidance</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div id="previewContent"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- Delete Form (hidden) -->
<form id="deleteForm" method="post" style="display: none;">
    <input type="hidden" name="action" value="delete">
    <input type="hidden" name="id" id="deleteId">
    <?= csrfField() ?>
</form>

<script>
document.addEventListener('DOMContentLoaded', function() {
    // Preview modal functionality
    const previewModal = document.getElementById('previewModal');
    if (previewModal) {
        previewModal.addEventListener('show.bs.modal', function(event) {
            const button = event.relatedTarget;
            const category = button.getAttribute('data-category');
            const guidance = button.getAttribute('data-guidance');

            document.getElementById('previewModalTitle').textContent = 'Preview: ' + category;

            if (guidance && guidance.trim()) {
                // Convert markdown to HTML on client side (basic conversion)
                fetch('preview-guidance.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: 'guidance=' + encodeURIComponent(guidance) + '&csrf_token=' + encodeURIComponent(window.csrfToken)
                })
                .then(response => response.text())
                .then(html => {
                    document.getElementById('previewContent').innerHTML = html;
                })
                .catch(error => {
                    document.getElementById('previewContent').innerHTML = '<p class="text-body-secondary">Error loading preview</p>';
                });
            } else {
                document.getElementById('previewContent').innerHTML = '<p class="text-body-secondary">No guidance content available.</p>';
            }
        });
    }
});

function confirmDelete(id, categoryName) {
    if (confirm('Are you sure you want to delete the "' + categoryName + '" category? This action cannot be undone.')) {
        document.getElementById('deleteId').value = id;
        document.getElementById('deleteForm').submit();
    }
}
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
