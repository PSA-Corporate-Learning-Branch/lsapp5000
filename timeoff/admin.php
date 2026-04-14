<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/vacation_service.php';

requireAuth(1);

$base = APP_BASE_PATH;

// ── POST handlers ───────────────────────────────────────────────────────

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();
    $action = $_POST['action'] ?? '';

    if ($action === 'update_leave_type') {
        $id = validateInt($_POST['id'] ?? '');
        if ($id) {
            $result = updateLeaveType($db, $id, [
                'name' => $_POST['name'] ?? '',
                'code' => $_POST['code'] ?? '',
                'color' => $_POST['color'] ?? '',
                'counts_against_vacation' => isset($_POST['counts_against_vacation']) ? 1 : 0,
                'active' => isset($_POST['active']) ? 1 : 0,
                'display_order' => $_POST['display_order'] ?? 0,
            ]);
            redirectWithFlash("$base/timeoff/admin.php?tab=types", $result['message'], $result['type']);
        }
    }

    if ($action === 'create_holiday') {
        $result = createHoliday($db, [
            'date' => $_POST['date'] ?? '',
            'name' => $_POST['name'] ?? '',
        ]);
        redirectWithFlash("$base/timeoff/admin.php?tab=holidays", $result['message'], $result['type']);
    }

    if ($action === 'delete_holiday') {
        $id = validateInt($_POST['id'] ?? '');
        if ($id) {
            $result = deleteHoliday($db, $id);
            redirectWithFlash("$base/timeoff/admin.php?tab=holidays", $result['message'], $result['type']);
        }
    }

    if ($action === 'seed_holidays') {
        $seedYear = validateInt($_POST['year'] ?? '');
        if ($seedYear) {
            $result = seedBCHolidays($db, $seedYear);
            redirectWithFlash("$base/timeoff/admin.php?tab=holidays", $result['message'], $result['type']);
        }
    }

    if ($action === 'update_flex') {
        $idir = $_POST['idir'] ?? '';
        $flex = $_POST['flex_schedule'] ?? '';
        if ($idir) {
            $result = updateFlexSchedule($db, $idir, $flex);
            redirectWithFlash("$base/timeoff/admin.php?tab=flex", $result['message'], $result['type']);
        }
    }
}

// ── GET data ────────────────────────────────────────────────────────────

$leaveTypes = getLeaveTypes($db, false);
$holidays = getAllHolidays($db);
$flexPeople = getPeopleFlexSchedules($db);

$flexOptions = [
    '' => 'None',
    'mon-odd' => 'Monday (odd weeks)',
    'mon-even' => 'Monday (even weeks)',
    'mon-every' => 'Monday (every week)',
    'tue-odd' => 'Tuesday (odd weeks)',
    'tue-even' => 'Tuesday (even weeks)',
    'tue-every' => 'Tuesday (every week)',
    'wed-odd' => 'Wednesday (odd weeks)',
    'wed-even' => 'Wednesday (even weeks)',
    'wed-every' => 'Wednesday (every week)',
    'thu-odd' => 'Thursday (odd weeks)',
    'thu-even' => 'Thursday (even weeks)',
    'thu-every' => 'Thursday (every week)',
    'fri-odd' => 'Friday (odd weeks)',
    'fri-even' => 'Friday (even weeks)',
    'fri-every' => 'Friday (every week)',
];
$editTypeId = validateInt($_GET['edit_type'] ?? '');
$editType = $editTypeId ? getLeaveType($db, $editTypeId) : null;

// Active tab: from query param, or auto-detect from context
$activeTab = $_GET['tab'] ?? '';
if (!in_array($activeTab, ['types', 'holidays', 'flex'], true)) {
    $activeTab = $editType ? 'types' : 'flex';
}

$flash = getFlash();
$message = $flash['message'] ?? '';
$messageType = $flash['type'] ?? 'info';

$page_title = 'Leave Calendar Admin';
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
                    <a class="nav-link text-body-secondary" href="<?= $base ?>/timeoff/my.php">My Time Off</a>
                </li>
                <?php if (isAdmin()) : ?>
                <li class="nav-item">
                    <a class="nav-link active text-body" href="<?= $base ?>/timeoff/admin.php">Admin</a>
                </li>
                <?php endif; ?>
            </ul>
        </div>

        <div class="col-md-9 p-4">
            <div class="bg-body-secondary-subtle p-4 mb-4 rounded">
                <h1 class="mb-2">Leave Calendar Admin</h1>
                <p class="text-body-secondary mb-0">Manage leave types and stat holidays.</p>
            </div>

            <?php if ($message) : ?>
                <div class="alert alert-<?= htmlspecialchars($messageType) ?>"><?= htmlspecialchars($message) ?></div>
            <?php endif; ?>

            <!-- Tabs -->
            <ul class="nav nav-tabs mb-4">
                <li class="nav-item">
                    <a class="nav-link <?= $activeTab === 'flex' ? 'active' : '' ?>"
                       href="<?= $base ?>/timeoff/admin.php?tab=flex">Flex Schedules</a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= $activeTab === 'holidays' ? 'active' : '' ?>"
                       href="<?= $base ?>/timeoff/admin.php?tab=holidays">Stat Holidays</a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= $activeTab === 'types' ? 'active' : '' ?>"
                       href="<?= $base ?>/timeoff/admin.php?tab=types">Leave Types</a>
                </li>
            </ul>

            <?php if ($activeTab === 'flex') : ?>
            <!-- ── Flex Schedules ──────────────────────────────────────── -->
            <p class="text-body-secondary small mb-3">
                Set each person's flex day. The calendar will automatically show EDO on the matching day and week cycle.
                "Odd/even" refers to ISO week number parity.
            </p>

            <div class="card bg-body-tertiary-subtle mb-4">
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover mb-0 align-middle">
                            <thead>
                                <tr>
                                    <th scope="col">Name</th>
                                    <th scope="col">Team</th>
                                    <th scope="col">Flex Schedule</th>
                                    <th scope="col" class="text-end">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($flexPeople as $fp) : ?>
                                <tr>
                                    <td><?= htmlspecialchars(displayName($fp)) ?></td>
                                    <td class="text-body-secondary"><?= htmlspecialchars($fp['team_name']) ?></td>
                                    <td>
                                        <form method="post" action="<?= $base ?>/timeoff/admin.php" id="flex-<?= htmlspecialchars($fp['IDIR']) ?>">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="update_flex">
                                            <input type="hidden" name="idir" value="<?= htmlspecialchars($fp['IDIR']) ?>">
                                            <select name="flex_schedule" class="form-select form-select-sm" style="width: auto; display: inline-block;" aria-label="Flex schedule for <?= htmlspecialchars(displayName($fp)) ?>">
                                                <?php foreach ($flexOptions as $val => $label) : ?>
                                                    <option value="<?= htmlspecialchars($val) ?>"
                                                        <?= ($fp['flex_schedule'] ?? '') === $val ? 'selected' : '' ?>>
                                                        <?= htmlspecialchars($label) ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </form>
                                    </td>
                                    <td class="text-end">
                                        <button type="submit" form="flex-<?= htmlspecialchars($fp['IDIR']) ?>"
                                            class="btn btn-sm btn-outline-primary">Save</button>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <?php elseif ($activeTab === 'holidays') : ?>
            <!-- ── Stat Holidays ───────────────────────────────────────── -->

            <!-- Add holiday form -->
            <div class="card bg-body-tertiary-subtle mb-3">
                <div class="card-header bg-transparent"><strong>Add Holiday</strong></div>
                <div class="card-body">
                    <form method="post" action="<?= $base ?>/timeoff/admin.php" class="row g-3 align-items-end">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="create_holiday">
                        <div class="col-md-3">
                            <label for="holiday_date" class="form-label">Date</label>
                            <input type="date" name="date" id="holiday_date" class="form-control" required>
                        </div>
                        <div class="col-md-5">
                            <label for="holiday_name" class="form-label">Holiday Name</label>
                            <input type="text" name="name" id="holiday_name" class="form-control" required
                                placeholder="e.g. BC Day">
                        </div>
                        <div class="col-md-2">
                            <button type="submit" class="btn btn-primary w-100">Add</button>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Seed holidays -->
            <div class="card bg-body-tertiary-subtle mb-3">
                <div class="card-body">
                    <form method="post" action="<?= $base ?>/timeoff/admin.php" class="row g-3 align-items-end">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="seed_holidays">
                        <div class="col-md-3">
                            <label for="seed_year" class="form-label">Seed BC Holidays for Year</label>
                            <input type="number" name="year" id="seed_year" class="form-control"
                                value="<?= (int) date('Y') + 1 ?>" min="2020" max="2040" required>
                        </div>
                        <div class="col-md-3">
                            <button type="submit" class="btn btn-outline-primary w-100">
                                <i class="bi bi-calendar-plus me-1"></i> Seed Holidays
                            </button>
                        </div>
                        <div class="col-md-6">
                            <p class="text-body-secondary small mb-0">
                                Automatically adds all 12 BC stat holidays for the specified year. Skips dates that already exist.
                            </p>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Holiday list -->
            <div class="card bg-body-tertiary-subtle mb-4">
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover mb-0 align-middle">
                            <thead>
                                <tr>
                                    <th scope="col">Date</th>
                                    <th scope="col">Day</th>
                                    <th scope="col">Name</th>
                                    <th scope="col" class="text-end">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($holidays as $h) : ?>
                                <tr>
                                    <td><?= htmlspecialchars($h['date']) ?></td>
                                    <td class="text-body-secondary"><?= date('l', strtotime($h['date'])) ?></td>
                                    <td><?= htmlspecialchars($h['name']) ?></td>
                                    <td class="text-end">
                                        <form method="post" action="<?= $base ?>/timeoff/admin.php" class="d-inline">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="delete_holiday">
                                            <input type="hidden" name="id" value="<?= (int) $h['id'] ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger"
                                                onclick="return confirm('Delete this holiday?')">Delete</button>
                                        </form>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                                <?php if (empty($holidays)) : ?>
                                <tr>
                                    <td colspan="4" class="text-center text-body-secondary py-4">No holidays configured. Use the form above to add some.</td>
                                </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <?php elseif ($activeTab === 'types') : ?>
            <!-- ── Leave Types ─────────────────────────────────────────── -->

                <?php if ($editType) : ?>
            <div class="card bg-body-tertiary-subtle mb-3">
                <div class="card-header bg-transparent"><strong>Edit Leave Type</strong></div>
                <div class="card-body">
                    <form method="post" action="<?= $base ?>/timeoff/admin.php">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="update_leave_type">
                        <input type="hidden" name="id" value="<?= htmlspecialchars((string)(int) $editType['id']) ?>">
                        <div class="row g-3">
                            <div class="col-md-2">
                                <label for="code" class="form-label">Code</label>
                                <input type="text" name="code" id="code" class="form-control"
                                    value="<?= htmlspecialchars($editType['code']) ?>" required>
                            </div>
                            <div class="col-md-3">
                                <label for="name" class="form-label">Name</label>
                                <input type="text" name="name" id="name" class="form-control"
                                    value="<?= htmlspecialchars($editType['name']) ?>" required>
                            </div>
                            <div class="col-md-2">
                                <label for="color" class="form-label">Color</label>
                                <input type="color" name="color" id="color" class="form-control form-control-color"
                                    value="<?= htmlspecialchars($editType['color']) ?>">
                            </div>
                            <div class="col-md-2">
                                <label for="display_order" class="form-label">Order</label>
                                <input type="number" name="display_order" id="display_order" class="form-control"
                                    value="<?= htmlspecialchars((string)(int) $editType['display_order']) ?>">
                            </div>
                            <div class="col-md-3 d-flex flex-column justify-content-end gap-2">
                                <div class="form-check">
                                    <input type="checkbox" name="counts_against_vacation" id="counts_vac" class="form-check-input"
                                        <?= $editType['counts_against_vacation'] ? 'checked' : '' ?>>
                                    <label class="form-check-label" for="counts_vac">Counts against vacation</label>
                                </div>
                                <div class="form-check">
                                    <input type="checkbox" name="active" id="active" class="form-check-input"
                                        <?= $editType['active'] ? 'checked' : '' ?>>
                                    <label class="form-check-label" for="active">Active</label>
                                </div>
                            </div>
                        </div>
                        <div class="mt-3">
                            <button type="submit" class="btn btn-primary">Save Changes</button>
                            <a href="<?= $base ?>/timeoff/admin.php?tab=types" class="btn btn-outline-secondary ms-2">Cancel</a>
                        </div>
                    </form>
                </div>
            </div>
                <?php endif; ?>

            <div class="card bg-body-tertiary-subtle mb-4">
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover mb-0 align-middle">
                            <thead>
                                <tr>
                                    <th scope="col">Color</th>
                                    <th scope="col">Code</th>
                                    <th scope="col">Name</th>
                                    <th scope="col">Counts</th>
                                    <th scope="col">Status</th>
                                    <th scope="col">Order</th>
                                    <th scope="col" class="text-end">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($leaveTypes as $lt) : ?>
                                <tr class="<?= $lt['active'] ? '' : 'text-body-secondary' ?>">
                                    <td>
                                        <span class="rounded" style="display:inline-block;width:20px;height:20px;background-color:<?= htmlspecialchars($lt['color']) ?>"></span>
                                    </td>
                                    <td><code><?= htmlspecialchars($lt['code']) ?></code></td>
                                    <td><?= htmlspecialchars($lt['name']) ?></td>
                                    <td><?= $lt['counts_against_vacation'] ? 'Yes' : 'No' ?></td>
                                    <td>
                                        <span class="badge bg-<?= $lt['active'] ? 'success' : 'secondary' ?>-subtle text-<?= $lt['active'] ? 'success' : 'secondary' ?>-emphasis">
                                            <?= $lt['active'] ? 'Active' : 'Inactive' ?>
                                        </span>
                                    </td>
                                    <td><?= (int) $lt['display_order'] ?></td>
                                    <td class="text-end">
                                        <a href="<?= $base ?>/timeoff/admin.php?tab=types&edit_type=<?= (int) $lt['id'] ?>"
                                           class="btn btn-sm btn-outline-secondary">Edit</a>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
