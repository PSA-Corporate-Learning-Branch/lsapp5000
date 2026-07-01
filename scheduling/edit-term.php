<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/scheduling_service.php';
require_once __DIR__ . '/../includes/scheduling_gate.php';

requireAuth(1);
requireSchedulingEnabled();

$base = APP_BASE_PATH;
$termId = (int)($_GET['id'] ?? 0);
$term = $termId ? getSchedulingTerm($db, $termId) : null;

if (!$term) {
    header("Location: $base/scheduling/");
    exit;
}

if ($term['status'] !== 'draft') {
    redirectWithFlash($base . '/scheduling/term.php?id=' . $termId, 'Only draft terms can be edited.', 'warning');
}

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();
    $action = $_POST['action'] ?? 'update';

    if ($action === 'delete') {
        $result = deleteSchedulingTerm($db, $termId, getAuthenticatedUser());
        redirectWithFlash($base . '/scheduling/', $result['message'], $result['type']);
    }

    $data = [
        'name' => $_POST['name'] ?? '',
        'start_date' => $_POST['start_date'] ?? '',
        'end_date' => $_POST['end_date'] ?? '',
        'notes' => $_POST['notes'] ?? '',
    ];

    $result = updateSchedulingTerm($db, $termId, $data);
    if ($result['type'] === 'success') {
        redirectWithFlash($base . '/scheduling/term.php?id=' . $termId, $result['message'], 'success');
    }
    $errors[] = $result['message'];
    // Refresh term data for re-render
    $term = array_merge($term, $data);
}

$page_title = 'Edit Term: ' . ($term['name'] ?? '');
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
                    <a class="nav-link text-body-secondary" href="<?= $base ?>/scheduling/term.php?id=<?= htmlspecialchars((string)(int)$termId) ?>">
                        <?= htmlspecialchars($term['name']) ?>
                    </a>
                </li>
            </ul>
        </div>

        <div class="col-md-9 p-4">
            <div class="bg-body-secondary-subtle p-4 mb-4 rounded">
                <h1 class="mb-2">Edit Term</h1>
            </div>

            <?php if ($errors) : ?>
                <div class="alert alert-danger"><?= htmlspecialchars(implode(' ', $errors)) ?></div>
            <?php endif; ?>

            <div class="card bg-body-tertiary-subtle mb-4">
                <div class="card-body">
                    <form method="post">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="update">

                        <div class="mb-3">
                            <label for="name" class="form-label">Term Name</label>
                            <input type="text" class="form-control" id="name" name="name"
                                   value="<?= htmlspecialchars($term['name']) ?>" required>
                        </div>

                        <div class="row mb-3">
                            <div class="col-md-6">
                                <label for="start_date" class="form-label">Start Date</label>
                                <input type="date" class="form-control" id="start_date" name="start_date"
                                       value="<?= htmlspecialchars($term['start_date']) ?>" required>
                            </div>
                            <div class="col-md-6">
                                <label for="end_date" class="form-label">End Date</label>
                                <input type="date" class="form-control" id="end_date" name="end_date"
                                       value="<?= htmlspecialchars($term['end_date']) ?>" required>
                            </div>
                        </div>

                        <div class="mb-3">
                            <label for="notes" class="form-label">Notes</label>
                            <textarea class="form-control" id="notes" name="notes" rows="3"><?= htmlspecialchars($term['notes'] ?? '') ?></textarea>
                        </div>

                        <div class="d-flex gap-2">
                            <button type="submit" class="btn btn-primary">Save Changes</button>
                            <a href="<?= $base ?>/scheduling/term.php?id=<?= htmlspecialchars((string)(int)$termId) ?>" class="btn btn-outline-secondary">Cancel</a>
                        </div>
                    </form>
                </div>
            </div>

            <div class="card border-danger-subtle">
                <div class="card-body">
                    <h2 class="card-title h5 text-danger-emphasis">Delete Term</h2>
                    <p class="text-body-secondary small mb-3">
                        This will permanently delete the term and all its tentative classes and assignments.
                    </p>
                    <form method="post">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="delete">
                        <button type="submit" class="btn btn-sm btn-outline-danger"
                                onclick="return confirm('Delete this term and all its classes?')">Delete Term</button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
