<?php

/**
 * Saved Queries Dashboard
 * Lists all saved SQL queries with actions to run, edit, and delete.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';

requireAuth(true);

$base = APP_BASE_PATH;

// Flash message
$flash = getFlash();

$search = trim($_GET['search'] ?? '');

$conditions = [];
$params = [];
if ($search !== '') {
    $conditions[] = "(name LIKE :search OR description LIKE :search OR sql_text LIKE :search)";
    $params[':search'] = '%' . $search . '%';
}

$where = $conditions ? 'WHERE ' . implode(' AND ', $conditions) : '';
$stmt = $db->prepare("SELECT * FROM saved_queries $where ORDER BY updated_at DESC");
$stmt->execute($params);
$queries = $stmt->fetchAll();

$page_title = 'Saved Queries';
include __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid mt-4">
    <div class="row justify-content-center">
        <div class="col-lg-10">

            <?php if ($flash) : ?>
                <div class="alert alert-<?= htmlspecialchars($flash['type']) ?>" role="alert">
                    <?= htmlspecialchars($flash['message']) ?>
                </div>
            <?php endif; ?>

            <div class="bg-body-secondary-subtle p-4 rounded mb-4">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <h1 class="mb-1">Saved Queries<?= docInfoIcon('docs/guides/admin/saved-queries.md', 'About saved queries') ?></h1>
                        <p class="text-body-secondary mb-0"><?= count($queries) ?> saved quer<?= count($queries) === 1 ? 'y' : 'ies' ?></p>
                    </div>
                    <a href="<?= $base ?>/queries/create.php" class="btn btn-primary">
                        <i class="bi bi-plus-lg me-1" aria-hidden="true"></i> New Query
                    </a>
                </div>
            </div>

            <form method="get" class="mb-4">
                <div class="input-group">
                    <input type="text" name="search" class="form-control" placeholder="Search queries..."
                           value="<?= htmlspecialchars($search) ?>" aria-label="Search queries">
                    <button type="submit" class="btn btn-outline-secondary">Search</button>
                    <?php if ($search) : ?>
                        <a href="<?= $base ?>/queries/" class="btn btn-secondary">Clear</a>
                    <?php endif; ?>
                </div>
            </form>

            <?php if (empty($queries)) : ?>
                <div class="card">
                    <div class="card-body text-center text-body-secondary py-5">
                        <i class="bi bi-database fs-1 d-block mb-3" aria-hidden="true"></i>
                        <p class="mb-3">No saved queries yet.</p>
                        <a href="<?= $base ?>/queries/create.php" class="btn btn-primary">Create Your First Query</a>
                    </div>
                </div>
            <?php else : ?>
                <div class="table-responsive">
                    <table class="table table-hover align-middle">
                        <thead>
                            <tr>
                                <th>Name</th>
                                <th>Description</th>
                                <th class="text-center">Params</th>
                                <th>Created By</th>
                                <th>Updated</th>
                                <th><span class="visually-hidden">Actions</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($queries as $q) :
                                $paramDefs = json_decode($q['parameters_json'] ?? '[]', true) ?: [];
                                ?>
                            <tr>
                                <td>
                                    <a href="<?= $base ?>/queries/run.php?id=<?= $q['id'] ?>" class="text-decoration-none fw-semibold">
                                        <?= htmlspecialchars($q['name']) ?>
                                    </a>
                                </td>
                                <td class="text-body-secondary small"><?= htmlspecialchars($q['description'] ?? '') ?></td>
                                <td class="text-center">
                                    <?php if (!empty($paramDefs)) : ?>
                                        <span class="badge bg-info-subtle text-info-emphasis"><?= count($paramDefs) ?></span>
                                    <?php else : ?>
                                        <span class="text-body-secondary">—</span>
                                    <?php endif; ?>
                                </td>
                                <td class="small"><?= htmlspecialchars($q['created_by']) ?></td>
                                <td class="small text-nowrap"><?= date('M j, Y', strtotime($q['updated_at'])) ?></td>
                                <td class="text-end text-nowrap">
                                    <a href="<?= $base ?>/queries/run.php?id=<?= $q['id'] ?>" class="btn btn-sm btn-outline-primary" title="Run">
                                        <i class="bi bi-play-fill" aria-hidden="true"></i> Run
                                    </a>
                                    <a href="<?= $base ?>/queries/edit.php?id=<?= $q['id'] ?>" class="btn btn-sm btn-outline-secondary" title="Edit">
                                        <i class="bi bi-pencil" aria-hidden="true"></i>
                                    </a>
                                    <form method="post" action="<?= $base ?>/queries/controller.php" class="d-inline">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="id" value="<?= $q['id'] ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-danger" title="Delete">
                                            <i class="bi bi-trash" aria-hidden="true"></i>
                                        </button>
                                    </form>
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

<?php include __DIR__ . '/../includes/footer.php'; ?>
