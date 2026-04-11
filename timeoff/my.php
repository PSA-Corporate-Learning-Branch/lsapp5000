<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/vacation_service.php';

requireAuth();

$base = APP_BASE_PATH;
$currentUser = getAuthenticatedUser();

// ── POST handlers ───────────────────────────────────────────────────────

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();
    $action = $_POST['action'] ?? '';

    if ($action === 'create') {
        $result = createLeaveEntry($db, [
            'leave_type_id' => $_POST['leave_type_id'] ?? '',
            'start_date' => $_POST['start_date'] ?? '',
            'end_date' => $_POST['end_date'] ?? '',
            'start_portion' => $_POST['start_portion'] ?? 'full',
            'end_portion' => $_POST['end_portion'] ?? 'full',
            'notes' => $_POST['notes'] ?? '',
        ], $currentUser);
        redirectWithFlash("$base/timeoff/my.php", $result['message'], $result['type']);
    }

    if ($action === 'update') {
        $id = validateInt($_POST['id'] ?? '');
        if (!$id) {
            redirectWithFlash("$base/timeoff/my.php", 'Invalid entry.', 'danger');
        }
        $result = updateLeaveEntry($db, $id, [
            'leave_type_id' => $_POST['leave_type_id'] ?? '',
            'start_date' => $_POST['start_date'] ?? '',
            'end_date' => $_POST['end_date'] ?? '',
            'start_portion' => $_POST['start_portion'] ?? 'full',
            'end_portion' => $_POST['end_portion'] ?? 'full',
            'notes' => $_POST['notes'] ?? '',
        ], $currentUser);
        redirectWithFlash("$base/timeoff/my.php", $result['message'], $result['type']);
    }

    if ($action === 'delete') {
        $id = validateInt($_POST['id'] ?? '');
        if (!$id) {
            redirectWithFlash("$base/timeoff/my.php", 'Invalid entry.', 'danger');
        }
        $result = deleteLeaveEntry($db, $id, $currentUser);
        redirectWithFlash("$base/timeoff/my.php", $result['message'], $result['type']);
    }
}

// ── GET data ────────────────────────────────────────────────────────────

$leaveTypes = getLeaveTypes($db);
$year = validateInt($_GET['year'] ?? '') ?? (int) date('Y');
$entries = getMyLeaveEntries($db, $currentUser, $year);
$editId = validateInt($_GET['edit'] ?? '');
$editEntry = $editId ? getLeaveEntry($db, $editId) : null;

// Verify edit entry belongs to current user
if ($editEntry && $editEntry['person_idir'] !== $currentUser && !isAdmin()) {
    $editEntry = null;
    $editId = null;
}

$flash = getFlash();
$message = $flash['message'] ?? '';
$messageType = $flash['type'] ?? 'info';

// Group entries by upcoming vs past
$today = date('Y-m-d');
$upcoming = array_filter($entries, fn ($e) => $e['end_date'] >= $today);
$past = array_filter($entries, fn ($e) => $e['end_date'] < $today);

$page_title = 'My Time Off';
include __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid">
    <div class="row">
        <div class="col-md-3 bg-body-tertiary border-end p-4" style="min-height: 100vh;">
            <h2 class="h5 mb-4">Leave Calendar</h2>
            <ul class="nav flex-column">
                <li class="nav-item">
                    <a class="nav-link text-body-secondary" href="<?= $base ?>/timeoff/">Team Calendar</a>
                </li>
                <li class="nav-item">
                    <a class="nav-link active text-body" href="<?= $base ?>/timeoff/my.php">My Time Off</a>
                </li>
                <?php if (isAdmin()) : ?>
                <li class="nav-item">
                    <a class="nav-link text-body-secondary" href="<?= $base ?>/timeoff/admin.php">Admin</a>
                </li>
                <?php endif; ?>
            </ul>
        </div>

        <div class="col-md-9 p-4">
            <div class="bg-body-secondary-subtle p-4 mb-4 rounded">
                <h1 class="mb-2">My Time Off</h1>
                <p class="text-body-secondary mb-0">
                    Add and manage your vacation and leave entries.
                </p>
            </div>

            <?php if ($message) : ?>
                <div class="alert alert-<?= htmlspecialchars($messageType) ?>"><?= htmlspecialchars($message) ?></div>
            <?php endif; ?>

            <!-- Add / Edit Form -->
            <div class="card bg-body-tertiary-subtle mb-4">
                <div class="card-header bg-transparent">
                    <strong><?= $editEntry ? 'Edit Leave Entry' : 'Add Time Off' ?></strong>
                </div>
                <div class="card-body">
                    <form method="post" action="<?= $base ?>/timeoff/my.php">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="<?= $editEntry ? 'update' : 'create' ?>">
                        <?php if ($editEntry) : ?>
                            <input type="hidden" name="id" value="<?= (int) $editEntry['id'] ?>">
                        <?php endif; ?>

                        <div class="row g-3">
                            <div class="col-md-4">
                                <label for="leave_type_id" class="form-label">Leave Type</label>
                                <select name="leave_type_id" id="leave_type_id" class="form-select" required>
                                    <option value="">Select type...</option>
                                    <?php foreach ($leaveTypes as $lt) : ?>
                                        <option value="<?= (int) $lt['id'] ?>"
                                            <?= ($editEntry && (int) $editEntry['leave_type_id'] === (int) $lt['id']) ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($lt['name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label for="start_date" class="form-label">Start Date</label>
                                <input type="date" name="start_date" id="start_date" class="form-control" required
                                    value="<?= htmlspecialchars($editEntry['start_date'] ?? '') ?>">
                            </div>
                            <div class="col-md-4">
                                <label for="end_date" class="form-label">End Date</label>
                                <input type="date" name="end_date" id="end_date" class="form-control" required
                                    value="<?= htmlspecialchars($editEntry['end_date'] ?? '') ?>">
                            </div>
                            <div class="col-md-3">
                                <label for="start_portion" class="form-label">Start Day</label>
                                <select name="start_portion" id="start_portion" class="form-select">
                                    <option value="full" <?= ($editEntry['start_portion'] ?? '') === 'full' ? 'selected' : '' ?>>Full Day</option>
                                    <option value="am" <?= ($editEntry['start_portion'] ?? '') === 'am' ? 'selected' : '' ?>>Morning Only</option>
                                    <option value="pm" <?= ($editEntry['start_portion'] ?? '') === 'pm' ? 'selected' : '' ?>>Afternoon Only</option>
                                </select>
                            </div>
                            <div class="col-md-3">
                                <label for="end_portion" class="form-label">End Day</label>
                                <select name="end_portion" id="end_portion" class="form-select">
                                    <option value="full" <?= ($editEntry['end_portion'] ?? '') === 'full' ? 'selected' : '' ?>>Full Day</option>
                                    <option value="am" <?= ($editEntry['end_portion'] ?? '') === 'am' ? 'selected' : '' ?>>Morning Only</option>
                                    <option value="pm" <?= ($editEntry['end_portion'] ?? '') === 'pm' ? 'selected' : '' ?>>Afternoon Only</option>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label for="notes" class="form-label">Notes <span class="text-body-secondary">(optional)</span></label>
                                <input type="text" name="notes" id="notes" class="form-control"
                                    value="<?= htmlspecialchars($editEntry['notes'] ?? '') ?>"
                                    placeholder="e.g. family trip, moving day">
                                <div class="alert alert-warning py-2 px-3 mt-2 mb-0 small" role="alert">
                                    Notes are visible to everyone who can view the team leave calendar. Do not include private or medical details.
                                </div>
                            </div>
                        </div>

                        <div class="mt-3">
                            <button type="submit" class="btn btn-primary">
                                <?= $editEntry ? 'Update Entry' : 'Add Time Off' ?>
                            </button>
                            <?php if ($editEntry) : ?>
                                <a href="<?= $base ?>/timeoff/my.php" class="btn btn-outline-secondary ms-2">Cancel</a>
                            <?php endif; ?>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Year navigation -->
            <div class="d-flex justify-content-between align-items-center mb-3">
                <a href="<?= $base ?>/timeoff/my.php?year=<?= $year - 1 ?>" class="btn btn-sm btn-outline-secondary">
                    <i class="bi bi-chevron-left"></i> <?= $year - 1 ?>
                </a>
                <h2 class="h5 mb-0"><?= $year ?></h2>
                <a href="<?= $base ?>/timeoff/my.php?year=<?= $year + 1 ?>" class="btn btn-sm btn-outline-secondary">
                    <?= $year + 1 ?> <i class="bi bi-chevron-right"></i>
                </a>
            </div>

            <!-- Upcoming entries -->
            <?php if ($upcoming) : ?>
            <h5 class="mb-3">Upcoming</h5>
            <div class="card bg-body-tertiary-subtle mb-4">
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover mb-0 align-middle">
                            <thead>
                                <tr>
                                    <th scope="col">Dates</th>
                                    <th scope="col">Type</th>
                                    <th scope="col">Details</th>
                                    <th scope="col">Notes</th>
                                    <th scope="col" class="text-end">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($upcoming as $entry) : ?>
                                <tr>
                                    <td>
                                        <?= date('M j', strtotime($entry['start_date'])) ?>
                                        <?php if ($entry['start_date'] !== $entry['end_date']) : ?>
                                            &ndash; <?= date('M j', strtotime($entry['end_date'])) ?>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span class="badge rounded-pill" style="background-color: <?= htmlspecialchars($entry['leave_color']) ?>">
                                            <?= htmlspecialchars($entry['leave_code']) ?>
                                        </span>
                                    </td>
                                    <td class="text-body-secondary small">
                                        <?php
                                        $details = [];
                                        if ($entry['start_portion'] !== 'full') {
                                            $details[] = 'starts ' . strtoupper($entry['start_portion']);
                                        }
                                        if ($entry['start_date'] !== $entry['end_date'] && $entry['end_portion'] !== 'full') {
                                            $details[] = 'ends ' . strtoupper($entry['end_portion']);
                                        }
                                        echo $details ? implode(', ', $details) : 'Full day(s)';
                                        ?>
                                    </td>
                                    <td class="text-body-secondary small"><?= htmlspecialchars($entry['notes'] ?? '') ?></td>
                                    <td class="text-end text-nowrap">
                                        <a href="<?= $base ?>/timeoff/my.php?edit=<?= (int) $entry['id'] ?>"
                                           class="btn btn-sm btn-outline-secondary">Edit</a>
                                        <form method="post" action="<?= $base ?>/timeoff/my.php" class="d-inline">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="id" value="<?= (int) $entry['id'] ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger"
                                                onclick="return confirm('Delete this leave entry?')">Delete</button>
                                        </form>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <!-- Past entries -->
            <?php if ($past) : ?>
            <h5 class="mb-3">Past</h5>
            <div class="card bg-body-tertiary-subtle mb-4">
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover mb-0 align-middle">
                            <thead>
                                <tr>
                                    <th scope="col">Dates</th>
                                    <th scope="col">Type</th>
                                    <th scope="col">Details</th>
                                    <th scope="col">Notes</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($past as $entry) : ?>
                                <tr class="text-body-secondary">
                                    <td>
                                        <?= date('M j', strtotime($entry['start_date'])) ?>
                                        <?php if ($entry['start_date'] !== $entry['end_date']) : ?>
                                            &ndash; <?= date('M j', strtotime($entry['end_date'])) ?>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span class="badge rounded-pill" style="background-color: <?= htmlspecialchars($entry['leave_color']) ?>; opacity: 0.7">
                                            <?= htmlspecialchars($entry['leave_code']) ?>
                                        </span>
                                    </td>
                                    <td class="small">
                                        <?php
                                        $details = [];
                                        if ($entry['start_portion'] !== 'full') {
                                            $details[] = 'starts ' . strtoupper($entry['start_portion']);
                                        }
                                        if ($entry['start_date'] !== $entry['end_date'] && $entry['end_portion'] !== 'full') {
                                            $details[] = 'ends ' . strtoupper($entry['end_portion']);
                                        }
                                        echo $details ? implode(', ', $details) : 'Full day(s)';
                                        ?>
                                    </td>
                                    <td class="small"><?= htmlspecialchars($entry['notes'] ?? '') ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <?php if (empty($upcoming) && empty($past)) : ?>
                <div class="card bg-body-tertiary-subtle">
                    <div class="card-body text-center py-5">
                        <p class="h5 text-body-secondary mb-3">No leave entries for <?= $year ?></p>
                        <p class="text-body-secondary mb-0">Use the form above to add your time off.</p>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
