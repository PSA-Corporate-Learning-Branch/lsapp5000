<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/scheduling_config_service.php';
require_once __DIR__ . '/../includes/scheduling_gate.php';

requireAuth(1);
requireSchedulingEnabled();

$base = APP_BASE_PATH;

if (!isAdmin()) {
    redirectWithFlash($base . '/scheduling/', 'Admin access required.', 'danger');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();
    $action = $_POST['action'] ?? '';
    $result = ['message' => '', 'type' => ''];

    switch ($action) {
        case 'create':
            $result = createSchedulingFrequency($db, [
                'slug' => $_POST['slug'] ?? '',
                'label' => $_POST['label'] ?? '',
                'recurrence_pattern' => $_POST['recurrence_pattern'] ?? '',
                'description' => $_POST['description'] ?? '',
            ]);
            break;
        case 'update':
            $id = (int)($_POST['id'] ?? 0);
            if ($id > 0) {
                $result = updateSchedulingFrequency($db, $id, [
                    'slug' => $_POST['slug'] ?? '',
                    'label' => $_POST['label'] ?? '',
                    'recurrence_pattern' => $_POST['recurrence_pattern'] ?? '',
                    'description' => $_POST['description'] ?? '',
                ]);
            }
            break;
        case 'reorder':
            $id = (int)($_POST['id'] ?? 0);
            $delta = (int)($_POST['delta'] ?? 0);
            if ($id > 0) {
                $result = reorderSchedulingFrequency($db, $id, $delta);
            }
            break;
        case 'toggle_active':
            $id = (int)($_POST['id'] ?? 0);
            if ($id > 0) {
                $result = toggleSchedulingFrequencyActive($db, $id);
            }
            break;
    }

    redirectWithFlash(
        $base . '/scheduling/frequencies.php',
        $result['message'] ?: 'Done.',
        $result['type'] ?: 'info'
    );
}

$frequencies = listSchedulingFrequencies($db, false);
$flash = getFlash();
$message = $flash['message'] ?? '';
$messageType = $flash['type'] ?? 'info';

$editId = (int)($_GET['edit'] ?? 0);
$editRow = $editId ? getSchedulingFrequency($db, $editId) : null;

$page_title = 'Scheduling Frequencies';
include __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid">
    <div class="row">
        <div class="col-md-3 bg-body-tertiary border-end p-4" style="min-height: 100vh;">
            <h2 class="h5 mb-4">Scheduling</h2>
            <ul class="nav flex-column">
                <li class="nav-item">
                    <a class="nav-link text-body-secondary" href="<?= $base ?>/scheduling/">All Terms</a>
                </li>
                <li class="nav-item">
                    <a class="nav-link text-body-secondary" href="<?= $base ?>/scheduling/my-schedule.php">My Assignments</a>
                </li>
                <li class="nav-item">
                    <a class="nav-link active text-body-emphasis" href="<?= $base ?>/scheduling/frequencies.php">Frequencies</a>
                </li>
            </ul>
        </div>

        <div class="col-md-9 p-4">
            <div class="bg-body-secondary-subtle p-4 mb-4 rounded">
                <h1 class="mb-2">Scheduling Frequencies</h1>
                <p class="text-body-secondary mb-0">
                    Pre-defined cadences used by course scheduling configs and — eventually — by course-level
                    auto-scheduling. Each frequency maps to a <code>recurrence_pattern</code> that can expand
                    into tentative class series.
                </p>
            </div>

            <?php if ($message) : ?>
                <div class="alert alert-<?= htmlspecialchars($messageType) ?>"><?= htmlspecialchars($message) ?></div>
            <?php endif; ?>

            <div class="card bg-body-tertiary-subtle mb-4">
                <div class="card-header">
                    <h2 class="h6 mb-0"><?= $editRow ? 'Edit Frequency' : 'Add Frequency' ?></h2>
                </div>
                <div class="card-body">
                    <form method="post" action="<?= $base ?>/scheduling/frequencies.php">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="<?= $editRow ? 'update' : 'create' ?>">
                        <?php if ($editRow) : ?>
                            <input type="hidden" name="id" value="<?= htmlspecialchars((string)(int)$editRow['id']) ?>">
                        <?php endif; ?>
                        <div class="row g-2">
                            <div class="col-md-3">
                                <label for="freq-slug" class="form-label small mb-1">Slug</label>
                                <input type="text" id="freq-slug" name="slug" class="form-control form-control-sm"
                                       value="<?= htmlspecialchars($editRow['slug'] ?? '') ?>"
                                       required pattern="[a-z0-9\-]+">
                            </div>
                            <div class="col-md-3">
                                <label for="freq-label" class="form-label small mb-1">Label</label>
                                <input type="text" id="freq-label" name="label" class="form-control form-control-sm"
                                       value="<?= htmlspecialchars($editRow['label'] ?? '') ?>" required>
                            </div>
                            <div class="col-md-3">
                                <label for="freq-pattern" class="form-label small mb-1">Recurrence pattern</label>
                                <select id="freq-pattern" name="recurrence_pattern" class="form-select form-select-sm" required>
                                    <?php foreach (['daily','weekly','biweekly','monthly'] as $p) : ?>
                                        <option value="<?= $p ?>" <?= ($editRow['recurrence_pattern'] ?? '') === $p ? 'selected' : '' ?>>
                                            <?= $p ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-3">
                                <label for="freq-description" class="form-label small mb-1">Description (optional)</label>
                                <input type="text" id="freq-description" name="description" class="form-control form-control-sm"
                                       value="<?= htmlspecialchars($editRow['description'] ?? '') ?>">
                            </div>
                        </div>
                        <div class="mt-3">
                            <button type="submit" class="btn btn-sm btn-primary">
                                <?= $editRow ? 'Save changes' : 'Add frequency' ?>
                            </button>
                            <?php if ($editRow) : ?>
                                <a href="<?= $base ?>/scheduling/frequencies.php" class="btn btn-sm btn-outline-secondary">Cancel</a>
                            <?php endif; ?>
                        </div>
                    </form>
                </div>
            </div>

            <div class="card bg-body-tertiary-subtle">
                <div class="card-body p-0">
                    <table class="table table-sm mb-0 align-middle">
                        <thead>
                            <tr>
                                <th style="width: 6rem;">Order</th>
                                <th>Slug</th>
                                <th>Label</th>
                                <th>Pattern</th>
                                <th>Active</th>
                                <th>Description</th>
                                <th class="text-end">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($frequencies as $f) : ?>
                                <tr class="<?= (int)$f['is_active'] === 0 ? 'opacity-50' : '' ?>">
                                    <td>
                                        <form method="post" action="<?= $base ?>/scheduling/frequencies.php" class="d-inline">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="reorder">
                                            <input type="hidden" name="id" value="<?= (int)$f['id'] ?>">
                                            <input type="hidden" name="delta" value="-1">
                                            <button type="submit" class="btn btn-sm btn-outline-secondary py-0 px-1 border-0" aria-label="Move up">
                                                <i class="bi bi-arrow-up"></i>
                                            </button>
                                        </form>
                                        <form method="post" action="<?= $base ?>/scheduling/frequencies.php" class="d-inline">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="reorder">
                                            <input type="hidden" name="id" value="<?= (int)$f['id'] ?>">
                                            <input type="hidden" name="delta" value="1">
                                            <button type="submit" class="btn btn-sm btn-outline-secondary py-0 px-1 border-0" aria-label="Move down">
                                                <i class="bi bi-arrow-down"></i>
                                            </button>
                                        </form>
                                        <span class="text-body-secondary small ms-1"><?= (int)$f['display_order'] ?></span>
                                    </td>
                                    <td><code class="small"><?= htmlspecialchars($f['slug']) ?></code></td>
                                    <td><?= htmlspecialchars($f['label']) ?></td>
                                    <td><code class="small"><?= htmlspecialchars($f['recurrence_pattern']) ?></code></td>
                                    <td>
                                        <form method="post" action="<?= $base ?>/scheduling/frequencies.php" class="d-inline">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="toggle_active">
                                            <input type="hidden" name="id" value="<?= (int)$f['id'] ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-<?= (int)$f['is_active'] === 1 ? 'success' : 'secondary' ?> py-0 px-2">
                                                <?= (int)$f['is_active'] === 1 ? 'Active' : 'Inactive' ?>
                                            </button>
                                        </form>
                                    </td>
                                    <td class="small text-body-secondary"><?= htmlspecialchars((string)($f['description'] ?? '')) ?></td>
                                    <td class="text-end">
                                        <a href="<?= $base ?>/scheduling/frequencies.php?edit=<?= (int)$f['id'] ?>"
                                           class="btn btn-sm btn-outline-secondary">Edit</a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            <?php if (empty($frequencies)) : ?>
                                <tr>
                                    <td colspan="7" class="text-center text-body-secondary py-4">No frequencies yet.</td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
