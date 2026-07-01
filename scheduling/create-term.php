<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/scheduling_service.php';
require_once __DIR__ . '/../includes/scheduling_gate.php';

requireAuth(1);
requireSchedulingEnabled();

$base = APP_BASE_PATH;
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();

    $data = [
        'name' => $_POST['name'] ?? '',
        'start_date' => $_POST['start_date'] ?? '',
        'end_date' => $_POST['end_date'] ?? '',
        'notes' => $_POST['notes'] ?? '',
    ];

    $result = createSchedulingTerm($db, $data, getAuthenticatedUser());
    if ($result['type'] === 'success') {
        redirectWithFlash(
            $base . '/scheduling/term.php?id=' . $result['id'],
            $result['message'],
            'success'
        );
    }
    $errors[] = $result['message'];
}

$page_title = 'Create Scheduling Term';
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
            </ul>
        </div>

        <div class="col-md-9 p-4">
            <div class="bg-body-secondary-subtle p-4 mb-4 rounded">
                <h1 class="mb-2">Create Scheduling Term</h1>
                <p class="text-body-secondary mb-0">
                    Define a term period to start building a tentative class schedule.
                </p>
            </div>

            <?php if ($errors) : ?>
                <div class="alert alert-danger">
                    <?= htmlspecialchars(implode(' ', $errors)) ?>
                </div>
            <?php endif; ?>

            <div class="card bg-body-tertiary-subtle">
                <div class="card-body">
                    <form method="post">
                        <?= csrfField() ?>

                        <div class="mb-3">
                            <label for="name" class="form-label">Term Name</label>
                            <input type="text" class="form-control" id="name" name="name"
                                   value="<?= htmlspecialchars($_POST['name'] ?? '') ?>"
                                   placeholder="e.g. 2026 May-Aug" required>
                        </div>

                        <div class="row mb-3">
                            <div class="col-md-6">
                                <label for="start_date" class="form-label">Start Date</label>
                                <input type="date" class="form-control" id="start_date" name="start_date"
                                       value="<?= htmlspecialchars($_POST['start_date'] ?? '') ?>" required>
                            </div>
                            <div class="col-md-6">
                                <label for="end_date" class="form-label">End Date</label>
                                <input type="date" class="form-control" id="end_date" name="end_date"
                                       value="<?= htmlspecialchars($_POST['end_date'] ?? '') ?>" required>
                            </div>
                        </div>

                        <div class="mb-3">
                            <label for="notes" class="form-label">Notes</label>
                            <textarea class="form-control" id="notes" name="notes" rows="3"><?= htmlspecialchars($_POST['notes'] ?? '') ?></textarea>
                        </div>

                        <div class="d-flex gap-2">
                            <button type="submit" class="btn btn-primary">Create Term</button>
                            <a href="<?= $base ?>/scheduling/" class="btn btn-outline-secondary">Cancel</a>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
