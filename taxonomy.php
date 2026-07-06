<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';

// Superadmin only
requireAuth(1);

$base = APP_BASE_PATH;

// Which taxonomy are we managing? Default to topics
$activeTab = $_GET['tab'] ?? 'topics';
if (!in_array($activeTab, ['topics', 'audiences', 'delivery_methods', 'learning_outcomes', 'completion_models', 'hosting_platforms', 'course_technologies', 'platforms', 'link_types', 'relationship_types'], true)) {
    $activeTab = 'topics';
}

$tableConfig = [
    'topics' => ['label' => 'Topics', 'singular' => 'Topic'],
    'audiences' => ['label' => 'Audiences', 'singular' => 'Audience'],
    'delivery_methods' => ['label' => 'Delivery Methods', 'singular' => 'Delivery Method'],
    'learning_outcomes' => ['label' => 'Learning Outcomes', 'singular' => 'Learning Outcome'],
    'completion_models' => ['label' => 'Completion Models', 'singular' => 'Completion Model'],
    'hosting_platforms' => ['label' => 'Hosting Platforms', 'singular' => 'Hosting Platform'],
    'course_technologies' => ['label' => 'Course Technologies', 'singular' => 'Course Technology'],
    'platforms' => ['label' => 'Registration Platforms', 'singular' => 'Registration Platform'],
    'link_types' => ['label' => 'Course Link Types', 'singular' => 'Course Link Type'],
    'relationship_types' => ['label' => 'Relationship Types', 'singular' => 'Relationship Type'],
];

$config = $tableConfig[$activeTab];

// The data-driven, service-backed taxonomies (completion models, hosting
// platforms, course technologies) carry richer schemas than the generic
// name/slug CRUD below. Hand them to their dedicated partial, which owns the
// full request (PRG + flash) and renders its own page using the tab config above.
if (in_array($activeTab, ['completion_models', 'hosting_platforms', 'course_technologies'], true)) {
    require __DIR__ . '/includes/taxonomy_service_tab.php';
    return;
}

$message = '';
$messageType = '';

// Handle CRUD POST actions
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    requireCSRFToken();
    $action = $_POST['action'] ?? '';

    if ($action === 'create') {
        $name = sanitizeText($_POST['name'] ?? '');
        $description = sanitizeText($_POST['description'] ?? '');
        $slug = trim($_POST['slug'] ?? '') ?: strtolower(preg_replace('/[^a-z0-9]+/i', '-', $name));
        $displayOrder = (int)($_POST['display_order'] ?? 0);
        $link = trim($_POST['link'] ?? '');

        if (empty($name)) {
            $message = 'Name is required.';
            $messageType = 'danger';
        } else {
            try {
                if ($activeTab === 'platforms') {
                    $platformId = strtolower(preg_replace('/[^a-z0-9]+/i', '-', trim($name)));
                    $stmt = $db->prepare("INSERT INTO platforms (id, name, description, link, slug, display_order) VALUES (?, ?, ?, ?, ?, ?)");
                    $stmt->execute([$platformId, $name, $description, $link ?: null, $slug, $displayOrder]);
                } elseif ($activeTab === 'link_types') {
                    $urlType = in_array($_POST['url_type'] ?? '', ['url', 'path'], true) ? $_POST['url_type'] : 'url';
                    $stmt = $db->prepare("INSERT INTO link_types (name, description, slug, url_type, display_order) VALUES (?, ?, ?, ?, ?)");
                    $stmt->execute([$name, $description, $slug, $urlType, $displayOrder]);
                } elseif ($activeTab === 'relationship_types') {
                    $directionality = in_array($_POST['directionality'] ?? '', ['directional', 'symmetric'], true) ? $_POST['directionality'] : 'directional';
                    // Symmetric types read the same both ways, so they carry no inverse label.
                    $inverseName = $directionality === 'directional' ? (sanitizeText($_POST['inverse_name'] ?? '') ?: null) : null;
                    $stmt = $db->prepare("INSERT INTO relationship_types (name, inverse_name, description, slug, directionality, display_order) VALUES (?, ?, ?, ?, ?, ?)");
                    $stmt->execute([$name, $inverseName, $description, $slug, $directionality, $displayOrder]);
                } else {
                    $stmt = $db->prepare("INSERT INTO {$activeTab} (name, description, slug, display_order) VALUES (?, ?, ?, ?)");
                    $stmt->execute([$name, $description, $slug, $displayOrder]);
                }
                $message = "{$config['singular']} created.";
                $messageType = 'success';
            } catch (\PDOException $e) {
                if (strpos($e->getMessage(), 'UNIQUE constraint') !== false) {
                    $message = "A {$config['singular']} with this name already exists.";
                } else {
                    $message = 'Error: ' . $e->getMessage();
                }
                $messageType = 'danger';
            }
        }
    } elseif ($action === 'update') {
        $id = $activeTab === 'platforms' ? trim($_POST['id'] ?? '') : (int)($_POST['id'] ?? 0);
        $name = sanitizeText($_POST['name'] ?? '');
        $description = sanitizeText($_POST['description'] ?? '');
        $slug = trim($_POST['slug'] ?? '') ?: strtolower(preg_replace('/[^a-z0-9]+/i', '-', $name));
        $displayOrder = (int)($_POST['display_order'] ?? 0);
        $link = trim($_POST['link'] ?? '');

        if (empty($name)) {
            $message = 'Name is required.';
            $messageType = 'danger';
        } else {
            try {
                if ($activeTab === 'platforms') {
                    $stmt = $db->prepare("UPDATE platforms SET name = ?, description = ?, link = ?, slug = ?, display_order = ? WHERE id = ?");
                    $stmt->execute([$name, $description, $link ?: null, $slug, $displayOrder, $id]);
                } elseif ($activeTab === 'link_types') {
                    $urlType = in_array($_POST['url_type'] ?? '', ['url', 'path'], true) ? $_POST['url_type'] : 'url';
                    $stmt = $db->prepare("UPDATE link_types SET name = ?, description = ?, slug = ?, url_type = ?, display_order = ? WHERE id = ?");
                    $stmt->execute([$name, $description, $slug, $urlType, $displayOrder, $id]);
                } elseif ($activeTab === 'relationship_types') {
                    $directionality = in_array($_POST['directionality'] ?? '', ['directional', 'symmetric'], true) ? $_POST['directionality'] : 'directional';
                    $inverseName = $directionality === 'directional' ? (sanitizeText($_POST['inverse_name'] ?? '') ?: null) : null;
                    $stmt = $db->prepare("UPDATE relationship_types SET name = ?, inverse_name = ?, description = ?, slug = ?, directionality = ?, display_order = ? WHERE id = ?");
                    $stmt->execute([$name, $inverseName, $description, $slug, $directionality, $displayOrder, $id]);
                } else {
                    $stmt = $db->prepare("UPDATE {$activeTab} SET name = ?, description = ?, slug = ?, display_order = ? WHERE id = ?");
                    $stmt->execute([$name, $description, $slug, $displayOrder, $id]);
                }
                $message = "{$config['singular']} updated.";
                $messageType = 'success';
            } catch (\PDOException $e) {
                if (strpos($e->getMessage(), 'UNIQUE constraint') !== false) {
                    $message = "A {$config['singular']} with this name already exists.";
                } else {
                    $message = 'Error: ' . $e->getMessage();
                }
                $messageType = 'danger';
            }
        }
    } elseif ($action === 'delete') {
        $id = $activeTab === 'platforms' ? trim($_POST['id'] ?? '') : (int)($_POST['id'] ?? 0);

        // Check usage: count courses referencing this taxonomy item
        if ($activeTab === 'platforms') {
            // courses.platform stores the name, not the id
            $platformName = $db->prepare("SELECT name FROM platforms WHERE id = ?");
            $platformName->execute([$id]);
            $platName = $platformName->fetchColumn();
            $usageStmt = $db->prepare("SELECT COUNT(*) FROM courses WHERE platform = ?");
            $usageStmt->execute([$platName ?: '']);
        } elseif ($activeTab === 'link_types') {
            $usageStmt = $db->prepare("SELECT COUNT(*) FROM courses_links WHERE link_type_id = ?");
            $usageStmt->execute([$id]);
        } elseif ($activeTab === 'relationship_types') {
            $usageStmt = $db->prepare("SELECT COUNT(*) FROM courses_related_courses WHERE relationship_type_id = ?");
            $usageStmt->execute([$id]);
        } elseif ($activeTab === 'learning_outcomes') {
            $usageStmt = $db->prepare("SELECT COUNT(*) FROM courses_learning_outcomes WHERE learning_outcome_id = ?");
            $usageStmt->execute([$id]);
        } else {
            $fkColumn = match ($activeTab) {
                'topics' => 'topic_id',
                'audiences' => 'audience_id',
                'delivery_methods' => 'delivery_method_id',
            };
            $usageStmt = $db->prepare("SELECT COUNT(*) FROM courses WHERE {$fkColumn} = ?");
            $usageStmt->execute([$id]);
        }
        $usageCount = (int)$usageStmt->fetchColumn();

        if ($usageCount > 0) {
            $message = "Cannot delete: {$usageCount} course(s) are using this {$config['singular']}.";
            $messageType = 'danger';
        } else {
            $stmt = $db->prepare("DELETE FROM {$activeTab} WHERE id = ?");
            $stmt->execute([$id]);
            $message = "{$config['singular']} deleted.";
            $messageType = 'success';
        }
    }
}

// Flash messages from query params
if (isset($_GET['created'])) {
    $message = "{$config['singular']} created.";
    $messageType = 'success';
}

// Get filter params
$search = $_GET['search'] ?? '';
$sortOrder = $_GET['sort'] ?? 'order';

// Build query
$conditions = [];
$params = [];

if ($search) {
    $conditions[] = "t.name LIKE :search";
    $params[':search'] = '%' . $search . '%';
}

$whereClause = !empty($conditions) ? 'WHERE ' . implode(' AND ', $conditions) : '';

$fkColumn = match ($activeTab) {
    'topics' => 'topic_id',
    'audiences' => 'audience_id',
    'delivery_methods' => 'delivery_method_id',
    'learning_outcomes' => 'learning_outcome_id',
    'platforms' => 'platform',
    'link_types' => 'link_type_id',
    'relationship_types' => 'relationship_type_id',
};

$orderBy = match ($sortOrder) {
    'alpha' => 't.name ASC',
    'usage' => 'course_count DESC, t.display_order ASC',
    default => 't.display_order ASC, t.name ASC'
};

// Count usage — link_types counts courses_links rows, relationship_types counts
// courses_related_courses edges, others count courses
if ($activeTab === 'link_types') {
    $courseCountExpr = "(SELECT COUNT(*) FROM courses_links cl WHERE cl.link_type_id = t.id)";
} elseif ($activeTab === 'relationship_types') {
    $courseCountExpr = "(SELECT COUNT(*) FROM courses_related_courses crc WHERE crc.relationship_type_id = t.id)";
} elseif ($activeTab === 'learning_outcomes') {
    $courseCountExpr = "(SELECT COUNT(*) FROM courses_learning_outcomes clo WHERE clo.learning_outcome_id = t.id)";
} elseif ($activeTab === 'platforms') {
    $courseCountExpr = "(SELECT COUNT(*) FROM courses c WHERE c.platform = t.name AND c.status = 'Active')";
} else {
    $courseCountExpr = "(SELECT COUNT(*) FROM courses c WHERE c.{$fkColumn} = t.id AND c.status = 'Active')";
}

$query = "
    SELECT t.*,
        {$courseCountExpr} AS course_count
    FROM {$activeTab} t
    {$whereClause}
    ORDER BY {$orderBy}
";

$stmt = $db->prepare($query);
$stmt->execute($params);
$items = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Get item for editing
$editItem = null;
if (isset($_GET['edit'])) {
    $editId = $activeTab === 'platforms' ? trim($_GET['edit']) : (int)$_GET['edit'];
    $editStmt = $db->prepare("SELECT * FROM {$activeTab} WHERE id = ?");
    $editStmt->execute([$editId]);
    $editItem = $editStmt->fetch(PDO::FETCH_ASSOC);
}

$page_title = 'Taxonomy: ' . $config['label'];
include 'includes/header.php';
?>

<style>
.collapse-horizontal { transition: none !important; }
#mainContent { transition: none !important; }
@media (max-width: 768px) {
    #filterSidebar { position: fixed; top: 0; left: 0; height: 100vh; z-index: 1050; width: 300px !important; }
    #mainContent { margin-left: 0 !important; width: 100% !important; }
}
</style>

<div class="container-fluid">
    <div class="row">
        <!-- Sidebar -->
        <div class="col-md-3 bg-body-tertiary border-end p-4 collapse collapse-horizontal show" id="filterSidebar" style="min-height: 100vh;">

            <!-- Taxonomy Navigation -->
            <h2 class="h5 mb-3">Taxonomy</h2>
            <div class="list-group mb-4">
                <?php foreach ($tableConfig as $key => $cfg) : ?>
                <a href="?tab=<?= $key ?>" class="list-group-item list-group-item-action <?= $activeTab === $key ? 'active' : '' ?>">
                    <?= $cfg['label'] ?>
                </a>
                <?php endforeach; ?>
            </div>

            <!-- Filters -->
            <h2 class="h5 mb-3">Filters</h2>
            <form method="get" action="">
                <input type="hidden" name="tab" value="<?= htmlspecialchars($activeTab) ?>">

                <div class="mb-4">
                    <label for="search-taxonomy" class="h6 text-body-emphasis fw-semibold mb-3 d-block">Search</label>
                    <input type="text" class="form-control form-control-lg mb-3"
                           id="search-taxonomy" name="search" value="<?= htmlspecialchars($search) ?>"
                           placeholder="Name...">
                </div>

                <button type="submit" class="btn btn-primary w-100 mb-2">Apply Filters</button>
                <a href="?tab=<?= htmlspecialchars($activeTab) ?>" class="btn btn-secondary w-100">Clear All</a>
            </form>
        </div>

        <!-- Main Content -->
        <div class="col p-4" id="mainContent">
            <?php if ($editItem) : ?>
            <nav aria-label="breadcrumb" class="mb-3">
                <ol class="breadcrumb">
                    <li class="breadcrumb-item"><a href="?tab=<?= htmlspecialchars($activeTab) ?>" class="text-decoration-none"><?= $config['label'] ?></a></li>
                    <li class="breadcrumb-item active" aria-current="page">Edit: <?= htmlspecialchars($editItem['name']) ?></li>
                </ol>
            </nav>
            <?php endif; ?>

            <!-- Header -->
            <div class="bg-body-secondary-subtle p-4 rounded-top mb-0">
                <div class="d-flex align-items-center justify-content-between">
                    <div class="d-flex align-items-center">
                        <button class="btn btn-outline-secondary me-3" type="button"
                                data-bs-toggle="collapse" data-bs-target="#filterSidebar"
                                aria-expanded="true" aria-controls="filterSidebar"
                                aria-label="Toggle sidebar">
                            <i class="bi bi-layout-sidebar" aria-hidden="true"></i>
                        </button>
                        <div>
                            <h1 class="mb-2"><?= $config['label'] ?><?= docInfoIcon('docs/guides/admin/taxonomy.md', 'About course taxonomy') ?></h1>
                            <p class="text-body-secondary mb-0">Manage <?= strtolower($config['label']) ?> used to categorize courses</p>
                        </div>
                    </div>
                    <div class="d-flex align-items-center">
                        <div class="text-body-emphasis me-3">
                            <strong><?= count($items) ?></strong> <?= strtolower(count($items) !== 1 ? $config['label'] : $config['singular']) ?>
                        </div>
                        <form method="get" class="d-flex me-3">
                            <input type="hidden" name="tab" value="<?= htmlspecialchars($activeTab) ?>">
                            <?php if ($search) : ?>
                                <input type="hidden" name="search" value="<?= htmlspecialchars($search) ?>">
                            <?php endif; ?>
                            <label for="sort-order" class="visually-hidden">Sort order</label>
                            <select name="sort" id="sort-order" class="form-select form-select-sm" style="width: auto;" onchange="this.form.submit()">
                                <option value="order" <?= $sortOrder === 'order' ? 'selected' : '' ?>>Display Order</option>
                                <option value="alpha" <?= $sortOrder === 'alpha' ? 'selected' : '' ?>>Alphabetical</option>
                                <option value="usage" <?= $sortOrder === 'usage' ? 'selected' : '' ?>>By Usage</option>
                            </select>
                            <noscript><button type="submit" class="btn btn-sm btn-primary ms-1">Sort</button></noscript>
                        </form>
                    </div>
                </div>
            </div>

            <?php if ($message) : ?>
                <div class="alert alert-<?= htmlspecialchars($messageType) ?> mt-3"><?= htmlspecialchars($message) ?></div>
            <?php endif; ?>

            <!-- Edit Form -->
            <?php if ($editItem) : ?>
            <div class="card mt-3">
                <div class="card-header">
                    <h2 class="h5 mb-0">Edit <?= $config['singular'] ?></h2>
                </div>
                <div class="card-body">
                    <form method="post">
                        <input type="hidden" name="action" value="update">
                        <input type="hidden" name="id" value="<?= $editItem['id'] ?>">
                        <?= csrfField() ?>
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="edit_name" class="form-label">Name</label>
                                    <input type="text" class="form-control" id="edit_name" name="name"
                                           value="<?= htmlspecialchars($editItem['name']) ?>" required>
                                </div>
                            </div>
                            <div class="col-md-3">
                                <div class="mb-3">
                                    <label for="edit_slug" class="form-label">Slug <small class="text-body-secondary">(auto-generated if blank)</small></label>
                                    <input type="text" class="form-control" id="edit_slug" name="slug"
                                           value="<?= htmlspecialchars($editItem['slug'] ?? '') ?>">
                                </div>
                            </div>
                            <div class="col-md-3">
                                <div class="mb-3">
                                    <label for="edit_order" class="form-label">Display Order</label>
                                    <input type="number" class="form-control" id="edit_order" name="display_order"
                                           value="<?= (int)$editItem['display_order'] ?>">
                                </div>
                            </div>
                        </div>
                        <div class="mb-3">
                            <label for="edit_description" class="form-label">Description</label>
                            <textarea class="form-control" id="edit_description" name="description" rows="3"><?= htmlspecialchars($editItem['description'] ?? '') ?></textarea>
                        </div>
                        <?php if ($activeTab === 'platforms') : ?>
                        <div class="mb-3">
                            <label for="edit_link" class="form-label">Link <small class="text-body-secondary">(optional URL)</small></label>
                            <input type="url" class="form-control" id="edit_link" name="link"
                                   value="<?= htmlspecialchars($editItem['link'] ?? '') ?>" placeholder="https://...">
                        </div>
                        <?php endif; ?>
                        <?php if ($activeTab === 'link_types') : ?>
                        <div class="mb-3">
                            <label for="edit_url_type" class="form-label">Value Type</label>
                            <select class="form-select" id="edit_url_type" name="url_type">
                                <option value="url" <?= ($editItem['url_type'] ?? 'url') === 'url' ? 'selected' : '' ?>>URL (https://...)</option>
                                <option value="path" <?= ($editItem['url_type'] ?? '') === 'path' ? 'selected' : '' ?>>Path (\\server\share)</option>
                            </select>
                        </div>
                        <?php endif; ?>
                        <?php if ($activeTab === 'relationship_types') : ?>
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="edit_directionality" class="form-label">Directionality</label>
                                    <select class="form-select" id="edit_directionality" name="directionality">
                                        <option value="directional" <?= ($editItem['directionality'] ?? 'directional') === 'directional' ? 'selected' : '' ?>>Directional (reads differently on each course)</option>
                                        <option value="symmetric" <?= ($editItem['directionality'] ?? '') === 'symmetric' ? 'selected' : '' ?>>Symmetric (reads the same on both)</option>
                                    </select>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="edit_inverse_name" class="form-label">Inverse label <small class="text-body-secondary">(directional only)</small></label>
                                    <input type="text" class="form-control" id="edit_inverse_name" name="inverse_name"
                                           value="<?= htmlspecialchars($editItem['inverse_name'] ?? '') ?>" placeholder="e.g. Prerequisite for">
                                </div>
                            </div>
                        </div>
                        <?php endif; ?>
                        <div class="d-flex gap-2">
                            <button type="submit" class="btn btn-primary">Update</button>
                            <a href="?tab=<?= htmlspecialchars($activeTab) ?>" class="btn btn-secondary">Cancel</a>
                        </div>
                    </form>
                </div>
            </div>
            <?php endif; ?>

            <!-- Add New (inline, always visible unless editing) -->
            <?php if (!$editItem) : ?>
            <div class="card mt-3">
                <div class="card-body">
                    <form method="post">
                        <input type="hidden" name="action" value="create">
                        <?= csrfField() ?>
                        <div class="row align-items-end">
                            <div class="col-md-5">
                                <label for="new_name" class="form-label fw-semibold">Add <?= $config['singular'] ?></label>
                                <input type="text" class="form-control" id="new_name" name="name" placeholder="Name" required>
                            </div>
                            <div class="col-md-3">
                                <label for="new_slug" class="form-label">Slug <small class="text-body-secondary">(optional)</small></label>
                                <input type="text" class="form-control" id="new_slug" name="slug" placeholder="auto-generated">
                            </div>
                            <div class="col-md-2">
                                <label for="new_order" class="form-label">Order</label>
                                <input type="number" class="form-control" id="new_order" name="display_order" value="0">
                            </div>
                            <div class="col-md-2">
                                <button type="submit" class="btn btn-primary w-100">Add</button>
                            </div>
                        </div>
                        <div class="mt-3">
                            <label for="new_description" class="form-label">Description <small class="text-body-secondary">(optional)</small></label>
                            <textarea class="form-control" id="new_description" name="description" rows="2" placeholder="Brief description of this <?= strtolower($config['singular']) ?>"></textarea>
                        </div>
                        <?php if ($activeTab === 'platforms') : ?>
                        <div class="mt-3">
                            <label for="new_link" class="form-label">Link <small class="text-body-secondary">(optional URL)</small></label>
                            <input type="url" class="form-control" id="new_link" name="link" placeholder="https://...">
                        </div>
                        <?php endif; ?>
                        <?php if ($activeTab === 'link_types') : ?>
                        <div class="mt-3">
                            <label for="new_url_type" class="form-label">Value Type</label>
                            <select class="form-select" id="new_url_type" name="url_type">
                                <option value="url">URL (https://...)</option>
                                <option value="path">Path (\\server\share)</option>
                            </select>
                        </div>
                        <?php endif; ?>
                        <?php if ($activeTab === 'relationship_types') : ?>
                        <div class="row mt-3">
                            <div class="col-md-6">
                                <label for="new_directionality" class="form-label">Directionality</label>
                                <select class="form-select" id="new_directionality" name="directionality">
                                    <option value="directional">Directional (reads differently on each course)</option>
                                    <option value="symmetric">Symmetric (reads the same on both)</option>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label for="new_inverse_name" class="form-label">Inverse label <small class="text-body-secondary">(directional only)</small></label>
                                <input type="text" class="form-control" id="new_inverse_name" name="inverse_name" placeholder="e.g. Prerequisite for">
                            </div>
                        </div>
                        <?php endif; ?>
                    </form>
                </div>
            </div>
            <?php endif; ?>

            <!-- Items Table -->
            <?php if (count($items) > 0) : ?>
            <div class="card bg-body-tertiary-subtle mt-3">
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover mb-0 table-striped align-middle">
                            <thead class="table-dark-subtle">
                                <tr>
                                    <th scope="col">Name</th>
                                    <th scope="col">Slug</th>
                                    <?php if ($activeTab === 'platforms') : ?>
                                        <th scope="col">Link</th>
                                    <?php endif; ?>
                                    <th scope="col">Order</th>
                                    <th scope="col" class="text-center"><?= $activeTab === 'link_types' ? 'Links' : ($activeTab === 'relationship_types' ? 'Uses' : 'Courses') ?></th>
                                    <th scope="col">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($items as $item) : ?>
                                <tr>
                                    <td>
                                        <strong><?= htmlspecialchars($item['name']) ?></strong>
                                        <?php if (!empty($item['description'])) : ?>
                                            <br><small class="text-body-secondary"><?= htmlspecialchars($item['description']) ?></small>
                                        <?php endif; ?>
                                        <?php if ($activeTab === 'relationship_types') : ?>
                                            <br><span class="badge bg-secondary-subtle text-secondary-emphasis"><?= htmlspecialchars(ucfirst((string)$item['directionality'])) ?></span>
                                            <?php if ($item['directionality'] === 'directional' && !empty($item['inverse_name'])) : ?>
                                                <small class="text-body-secondary ms-1">inverse: <em><?= htmlspecialchars($item['inverse_name']) ?></em></small>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                    </td>
                                    <td><code class="text-body-secondary"><?= htmlspecialchars($item['slug'] ?? '') ?></code></td>
                                    <?php if ($activeTab === 'platforms') : ?>
                                        <td><?php if (!empty($item['link'])) :
                                            ?><a href="<?= htmlspecialchars($item['link']) ?>" target="_blank" rel="noopener" class="text-truncate d-inline-block" style="max-width: 200px;"><?= htmlspecialchars($item['link']) ?></a><?php
                                            endif; ?></td>
                                    <?php endif; ?>
                                    <td><?= (int)$item['display_order'] ?></td>
                                    <td class="text-center">
                                        <?php if ($item['course_count'] > 0 && !in_array($activeTab, ['link_types', 'relationship_types', 'learning_outcomes'], true)) : ?>
                                            <a href="<?= $base ?>/courses.php?<?= urlencode(strtolower($config['label'])) ?>[]=<?= urlencode($item['name']) ?>">
                                                <?= $item['course_count'] ?>
                                            </a>
                                        <?php elseif ($item['course_count'] > 0) : ?>
                                            <?= $item['course_count'] ?>
                                        <?php else : ?>
                                            <span class="text-body-secondary">0</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div class="btn-group" role="group">
                                            <a href="?tab=<?= htmlspecialchars($activeTab) ?>&edit=<?= $item['id'] ?>"
                                               class="btn btn-primary btn-sm">Edit</a>
                                            <?php if ((int)$item['course_count'] === 0) : ?>
                                            <form method="post" class="d-inline">
                                                <input type="hidden" name="action" value="delete">
                                                <input type="hidden" name="id" value="<?= $item['id'] ?>">
                                                <?= csrfField() ?>
                                                <button type="submit" class="btn btn-danger btn-sm"
                                                        onclick="return confirm('Delete &quot;<?= htmlspecialchars($item['name'], ENT_QUOTES) ?>&quot;? This cannot be undone.')">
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
                    <p class="h5 text-body-secondary mb-3">No <?= strtolower($config['label']) ?> found</p>
                    <p class="text-body-secondary">Try adjusting your search or add a new <?= strtolower($config['singular']) ?> above.</p>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    var sidebar = document.getElementById('filterSidebar');
    var mainContent = document.getElementById('mainContent');
    var toggleButton = document.querySelector('[data-bs-target="#filterSidebar"]');
    var SIDEBAR_KEY = 'taxonomy_sidebarVisible';
    function saveSidebarState(v) { localStorage.setItem(SIDEBAR_KEY, v ? 'true' : 'false'); }
    function updateLayout(v) {
        if (window.innerWidth >= 768) {
            mainContent.classList.toggle('col-12', !v);
            mainContent.classList.toggle('col', v);
        }
    }
    var saved = localStorage.getItem(SIDEBAR_KEY);
    if (saved === 'false') { sidebar.classList.remove('show'); updateLayout(false); toggleButton.setAttribute('aria-expanded', 'false'); }
    else { updateLayout(true); }
    sidebar.addEventListener('shown.bs.collapse', function() { updateLayout(true); toggleButton.setAttribute('aria-expanded', 'true'); saveSidebarState(true); });
    sidebar.addEventListener('hidden.bs.collapse', function() { updateLayout(false); toggleButton.setAttribute('aria-expanded', 'false'); saveSidebarState(false); });
});
</script>

<?php include 'includes/footer.php'; ?>
