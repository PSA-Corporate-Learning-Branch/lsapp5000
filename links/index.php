<?php

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';

requireAuth(1);

$base = APP_BASE_PATH;

// Flash messages
$message = $_GET['msg'] ?? '';
$messageType = $_GET['mt'] ?? 'info';

// Load categories as a tree
$allCategories = $db->query("SELECT * FROM link_categories ORDER BY sort_order, name")->fetchAll(PDO::FETCH_ASSOC);
$categoriesById = [];
$topCategories = [];
$childCategories = [];
foreach ($allCategories as $cat) {
    $categoriesById[$cat['id']] = $cat;
    if ($cat['parent_id']) {
        $childCategories[$cat['parent_id']][] = $cat;
    } else {
        $topCategories[] = $cat;
    }
}

// Selected category
$selectedId = (int)($_GET['category'] ?? 0);
$selectedCategory = $categoriesById[$selectedId] ?? null;

// Links for selected category (including subcategory links)
$categoryLinks = [];
if ($selectedCategory) {
    $categoryIds = [$selectedId];
    // Include child category IDs
    foreach ($childCategories[$selectedId] ?? [] as $child) {
        $categoryIds[] = $child['id'];
    }
    $categoryIds = array_map('intval', $categoryIds);
    $placeholders = implode(',', array_fill(0, count($categoryIds), '?'));
    // nosemgrep: php.lang.security.injection.tainted-sql-string.tainted-sql-string
    $sql = "SELECT l.*, lc.name as category_name"
        . " FROM links l"
        . " JOIN link_categories lc ON l.category_id = lc.id"
        . " WHERE l.category_id IN ($placeholders)"
        . " ORDER BY l.sort_order, l.title";
    // nosemgrep: php.lang.security.injection.tainted-callable.tainted-callable
    $stmt = $db->prepare($sql);
    $stmt->execute($categoryIds);
    $categoryLinks = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// Editing a link?
$editLinkId = (int)($_GET['edit_link'] ?? 0);
$editLink = null;
if ($editLinkId) {
    $stmt = $db->prepare("SELECT * FROM links WHERE id = ?");
    $stmt->execute([$editLinkId]);
    $editLink = $stmt->fetch(PDO::FETCH_ASSOC);
}

// Editing a category?
$editCatId = (int)($_GET['edit_category'] ?? 0);
$editCategory = null;
if ($editCatId) {
    $editCategory = $categoriesById[$editCatId] ?? null;
}

$page_title = 'Link Manager';
include __DIR__ . '/../includes/header.php';
?>

<div class="container py-4">
    <h1 class="mb-4">Link Manager<?= docInfoIcon('docs/guides/link-manager.md', 'About the Link Manager') ?></h1>

    <?php if ($message) : ?>
        <div class="alert alert-<?= htmlspecialchars($messageType) ?> alert-dismissible" role="alert">
            <?= htmlspecialchars($message) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <div class="row g-4">
        <!-- Categories -->
        <div class="col-md-4">
            <div class="card">
                <div class="card-header">
                    <h2 class="h5 mb-0">Categories</h2>
                </div>
                <div class="card-body p-0">
                    <?php if (empty($topCategories)) : ?>
                        <p class="text-body-secondary p-3 mb-0">No categories yet. Create one below.</p>
                    <?php else : ?>
                        <div class="list-group list-group-flush">
                            <?php foreach ($topCategories as $catIdx => $cat) :
                                $isSelected = $selectedId === $cat['id'];
                                $children = $childCategories[$cat['id']] ?? [];
                                $linkCount = $db->prepare("SELECT COUNT(*) FROM links WHERE category_id = ?");
                                $linkCount->execute([$cat['id']]);
                                $count = (int)$linkCount->fetchColumn();
                                ?>
                            <div class="list-group-item <?= $isSelected ? 'active' : '' ?> d-flex justify-content-between align-items-center p-0">
                                <div class="d-flex flex-column px-1">
                                    <?php if ($catIdx > 0) : ?>
                                    <form method="post" action="<?= $base ?>/links/controller.php" class="d-inline">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="move_category_up">
                                        <input type="hidden" name="id" value="<?= htmlspecialchars((string)(int)$cat['id']) ?>">
                                        <input type="hidden" name="return_url" value="<?= $base ?>/links/?category=<?= htmlspecialchars((string)(int)$selectedId) ?>">
                                        <button type="submit" class="btn btn-sm btn-link p-0 <?= $isSelected ? 'text-white' : 'text-body-secondary' ?>" aria-label="Move up"><i class="bi bi-chevron-up" aria-hidden="true"></i></button>
                                    </form>
                                    <?php endif; ?>
                                    <?php if ($catIdx < count($topCategories) - 1) : ?>
                                    <form method="post" action="<?= $base ?>/links/controller.php" class="d-inline">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="move_category_down">
                                        <input type="hidden" name="id" value="<?= htmlspecialchars((string)(int)$cat['id']) ?>">
                                        <input type="hidden" name="return_url" value="<?= $base ?>/links/?category=<?= htmlspecialchars((string)(int)$selectedId) ?>">
                                        <button type="submit" class="btn btn-sm btn-link p-0 <?= $isSelected ? 'text-white' : 'text-body-secondary' ?>" aria-label="Move down"><i class="bi bi-chevron-down" aria-hidden="true"></i></button>
                                    </form>
                                    <?php endif; ?>
                                </div>
                                <a href="<?= $base ?>/links/?category=<?= htmlspecialchars((string)(int)$cat['id']) ?>" class="flex-grow-1 text-decoration-none <?= $isSelected ? 'text-white' : '' ?> py-2"><?= htmlspecialchars($cat['name']) ?></a>
                                <span class="badge <?= $isSelected ? 'text-bg-light' : 'bg-secondary-subtle text-secondary-emphasis' ?> rounded-pill me-2"><?= $count ?></span>
                            </div>
                                <?php foreach ($children as $childIdx => $child) :
                                    $isChildSelected = $selectedId === $child['id'];
                                    $childLinkCount = $db->prepare("SELECT COUNT(*) FROM links WHERE category_id = ?");
                                    $childLinkCount->execute([$child['id']]);
                                    $childCount = (int)$childLinkCount->fetchColumn();
                                    ?>
                            <div class="list-group-item <?= $isChildSelected ? 'active' : '' ?> d-flex justify-content-between align-items-center p-0 ps-4">
                                <div class="d-flex flex-column px-1">
                                    <?php if ($childIdx > 0) : ?>
                                    <form method="post" action="<?= $base ?>/links/controller.php" class="d-inline">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="move_category_up">
                                        <input type="hidden" name="id" value="<?= htmlspecialchars((string)(int)$child['id']) ?>">
                                        <input type="hidden" name="return_url" value="<?= $base ?>/links/?category=<?= htmlspecialchars((string)(int)$selectedId) ?>">
                                        <button type="submit" class="btn btn-sm btn-link p-0 <?= $isChildSelected ? 'text-white' : 'text-body-secondary' ?>" aria-label="Move up"><i class="bi bi-chevron-up" aria-hidden="true"></i></button>
                                    </form>
                                    <?php endif; ?>
                                    <?php if ($childIdx < count($children) - 1) : ?>
                                    <form method="post" action="<?= $base ?>/links/controller.php" class="d-inline">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="move_category_down">
                                        <input type="hidden" name="id" value="<?= htmlspecialchars((string)(int)$child['id']) ?>">
                                        <input type="hidden" name="return_url" value="<?= $base ?>/links/?category=<?= htmlspecialchars((string)(int)$selectedId) ?>">
                                        <button type="submit" class="btn btn-sm btn-link p-0 <?= $isChildSelected ? 'text-white' : 'text-body-secondary' ?>" aria-label="Move down"><i class="bi bi-chevron-down" aria-hidden="true"></i></button>
                                    </form>
                                    <?php endif; ?>
                                </div>
                                <a href="<?= $base ?>/links/?category=<?= htmlspecialchars((string)(int)$child['id']) ?>" class="flex-grow-1 text-decoration-none <?= $isChildSelected ? 'text-white' : '' ?> py-2"><?= htmlspecialchars($child['name']) ?></a>
                                <span class="badge <?= $isChildSelected ? 'text-bg-light' : 'bg-secondary-subtle text-secondary-emphasis' ?> rounded-pill me-2"><?= $childCount ?></span>
                            </div>
                                <?php endforeach; ?>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
                <div class="card-footer">
                    <?php if ($editCategory) : ?>
                    <form method="post" action="<?= $base ?>/links/controller.php">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="update_category">
                        <input type="hidden" name="id" value="<?= htmlspecialchars((string)(int)$editCategory['id']) ?>">
                        <input type="hidden" name="return_url" value="<?= $base ?>/links/?category=<?= htmlspecialchars((string)(int)$editCategory['id']) ?>">
                        <div class="mb-2">
                            <input type="text" class="form-control form-control-sm" name="name" value="<?= htmlspecialchars($editCategory['name']) ?>" required>
                        </div>
                        <div class="mb-2">
                            <label class="visually-hidden" for="edit-category-parent">Parent category</label>
                            <select class="form-select form-select-sm" id="edit-category-parent" name="parent_id">
                                <option value="">Top-level</option>
                                <?php foreach ($topCategories as $cat) :
                                    if ($cat['id'] === $editCategory['id']) {
                                        continue;
                                    }
                                    ?>
                                <option value="<?= htmlspecialchars((string)(int)$cat['id']) ?>" <?= $editCategory['parent_id'] == $cat['id'] ? 'selected' : '' ?>><?= htmlspecialchars($cat['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="d-flex gap-1">
                            <button type="submit" class="btn btn-sm btn-primary">Save</button>
                            <a href="<?= $base ?>/links/?category=<?= htmlspecialchars((string)(int)$editCategory['id']) ?>" class="btn btn-sm btn-outline-secondary">Cancel</a>
                        </div>
                    </form>
                    <?php else : ?>
                    <form method="post" action="<?= $base ?>/links/controller.php">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="create_category">
                        <input type="hidden" name="return_url" value="<?= $base ?>/links/">
                        <div class="input-group input-group-sm mb-2">
                            <input type="text" class="form-control" name="name" placeholder="New category name" required aria-label="New category name">
                        </div>
                        <div class="mb-2">
                            <label class="visually-hidden" for="create-category-parent">Parent category</label>
                            <select class="form-select form-select-sm" id="create-category-parent" name="parent_id">
                                <option value="">Top-level</option>
                                <?php foreach ($topCategories as $cat) : ?>
                                <option value="<?= htmlspecialchars((string)(int)$cat['id']) ?>"><?= htmlspecialchars($cat['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <button type="submit" class="btn btn-sm btn-primary w-100">Add Category</button>
                    </form>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Links for selected category -->
        <div class="col-md-8">
            <?php if ($selectedCategory) : ?>
            <div class="card">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h2 class="h5 mb-0"><?= htmlspecialchars($selectedCategory['name']) ?></h2>
                    <div class="d-flex gap-1">
                        <a href="<?= $base ?>/links/?edit_category=<?= htmlspecialchars((string)(int)$selectedId) ?>" class="btn btn-sm btn-outline-primary">Edit Category</a>
                        <form method="post" action="<?= $base ?>/links/controller.php" class="d-inline">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="delete_category">
                            <input type="hidden" name="id" value="<?= htmlspecialchars((string)(int)$selectedId) ?>">
                            <input type="hidden" name="return_url" value="<?= $base ?>/links/">
                            <button type="submit" class="btn btn-sm btn-outline-danger">Delete Category</button>
                        </form>
                    </div>
                </div>
                <div class="card-body p-0">
                    <?php if (empty($categoryLinks)) : ?>
                        <p class="text-body-secondary p-3 mb-0">No links in this category yet.</p>
                    <?php else : ?>
                        <div class="table-responsive">
                            <table class="table table-hover mb-0">
                                <thead>
                                    <tr>
                                        <th scope="col" style="width: 60px;">Order</th>
                                        <th scope="col">Title</th>
                                        <th scope="col">URL</th>
                                        <th scope="col" class="text-end">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($categoryLinks as $idx => $link) : ?>
                                    <tr>
                                        <td class="text-center">
                                            <div class="d-flex flex-column">
                                                <?php if ($idx > 0) : ?>
                                                <form method="post" action="<?= $base ?>/links/controller.php" class="d-inline">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="action" value="move_link_up">
                                                    <input type="hidden" name="id" value="<?= htmlspecialchars((string)(int)$link['id']) ?>">
                                                    <input type="hidden" name="return_url" value="<?= $base ?>/links/?category=<?= htmlspecialchars((string)(int)$selectedId) ?>">
                                                    <button type="submit" class="btn btn-sm btn-link p-0 text-body-secondary" aria-label="Move up"><i class="bi bi-chevron-up" aria-hidden="true"></i></button>
                                                </form>
                                                <?php endif; ?>
                                                <?php if ($idx < count($categoryLinks) - 1) : ?>
                                                <form method="post" action="<?= $base ?>/links/controller.php" class="d-inline">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="action" value="move_link_down">
                                                    <input type="hidden" name="id" value="<?= htmlspecialchars((string)(int)$link['id']) ?>">
                                                    <input type="hidden" name="return_url" value="<?= $base ?>/links/?category=<?= htmlspecialchars((string)(int)$selectedId) ?>">
                                                    <button type="submit" class="btn btn-sm btn-link p-0 text-body-secondary" aria-label="Move down"><i class="bi bi-chevron-down" aria-hidden="true"></i></button>
                                                </form>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                        <td>
                                            <strong><?= htmlspecialchars($link['title']) ?></strong>
                                            <?php if ($link['category_id'] !== $selectedId) : ?>
                                                <br><span class="badge bg-secondary-subtle text-secondary-emphasis"><?= htmlspecialchars($link['category_name']) ?></span>
                                            <?php endif; ?>
                                            <?php if ($link['description']) : ?>
                                                <br><span class="text-body-secondary small"><?= htmlspecialchars($link['description']) ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td><a href="<?= htmlspecialchars($link['url']) ?>" target="_blank" rel="noopener" class="small"><?= htmlspecialchars($link['url']) ?></a></td>
                                        <td class="text-end">
                                            <div class="d-flex gap-1 justify-content-end">
                                                <a href="<?= $base ?>/links/?category=<?= htmlspecialchars((string)(int)$selectedId) ?>&amp;edit_link=<?= htmlspecialchars((string)(int)$link['id']) ?>" class="btn btn-sm btn-outline-primary" aria-label="Edit link <?= htmlspecialchars($link['title']) ?>"><i class="bi bi-pencil" aria-hidden="true"></i></a>
                                                <form method="post" action="<?= $base ?>/links/controller.php" class="d-inline">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="action" value="delete_link">
                                                    <input type="hidden" name="id" value="<?= htmlspecialchars((string)(int)$link['id']) ?>">
                                                    <input type="hidden" name="return_url" value="<?= $base ?>/links/?category=<?= htmlspecialchars((string)(int)$selectedId) ?>">
                                                    <button type="submit" class="btn btn-sm btn-outline-danger" aria-label="Delete link <?= htmlspecialchars($link['title']) ?>"><i class="bi bi-trash" aria-hidden="true"></i></button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
                <div class="card-footer">
                    <?php if ($editLink) : ?>
                    <h3 class="h6 mb-2">Edit Link</h3>
                    <form method="post" action="<?= $base ?>/links/controller.php">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="update_link">
                        <input type="hidden" name="id" value="<?= htmlspecialchars((string)(int)$editLink['id']) ?>">
                        <input type="hidden" name="return_url" value="<?= $base ?>/links/?category=<?= htmlspecialchars((string)(int)$selectedId) ?>">
                        <div class="row g-2 mb-2">
                            <div class="col-md-5">
                                <input type="text" class="form-control form-control-sm" name="title" value="<?= htmlspecialchars($editLink['title']) ?>" placeholder="Title" required>
                            </div>
                            <div class="col-md-4">
                                <input type="url" class="form-control form-control-sm" name="url" value="<?= htmlspecialchars($editLink['url']) ?>" placeholder="URL" required>
                            </div>
                            <div class="col-md-3">
                                <label class="visually-hidden" for="edit-link-category">Category</label>
                                <select class="form-select form-select-sm" id="edit-link-category" name="category_id">
                                    <?php foreach ($allCategories as $cat) : ?>
                                    <option value="<?= htmlspecialchars((string)(int)$cat['id']) ?>" <?= $editLink['category_id'] == $cat['id'] ? 'selected' : '' ?>><?= htmlspecialchars($cat['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        <div class="mb-2">
                            <input type="text" class="form-control form-control-sm" name="description" value="<?= htmlspecialchars($editLink['description'] ?? '') ?>" placeholder="Description (optional)">
                        </div>
                        <div class="d-flex gap-1">
                            <button type="submit" class="btn btn-sm btn-primary">Save</button>
                            <a href="<?= $base ?>/links/?category=<?= htmlspecialchars((string)(int)$selectedId) ?>" class="btn btn-sm btn-outline-secondary">Cancel</a>
                        </div>
                    </form>
                    <?php else : ?>
                    <h3 class="h6 mb-2">Add Link</h3>
                    <form method="post" action="<?= $base ?>/links/controller.php">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="create_link">
                        <input type="hidden" name="category_id" value="<?= htmlspecialchars((string)(int)$selectedId) ?>">
                        <input type="hidden" name="return_url" value="<?= $base ?>/links/?category=<?= htmlspecialchars((string)(int)$selectedId) ?>">
                        <div class="row g-2 mb-2">
                            <div class="col-md-6">
                                <input type="text" class="form-control form-control-sm" name="title" placeholder="Link title" required>
                            </div>
                            <div class="col-md-6">
                                <input type="url" class="form-control form-control-sm" name="url" placeholder="https://..." required>
                            </div>
                        </div>
                        <div class="mb-2">
                            <input type="text" class="form-control form-control-sm" name="description" placeholder="Description (optional)">
                        </div>
                        <button type="submit" class="btn btn-sm btn-primary">Add Link</button>
                    </form>
                    <?php endif; ?>
                </div>
            </div>
            <?php else : ?>
            <div class="card">
                <div class="card-body text-center py-5">
                    <p class="h5 text-body-secondary mb-3">Select a category</p>
                    <p class="text-body-secondary mb-0">Choose a category from the left to manage its links, or create a new category.</p>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
