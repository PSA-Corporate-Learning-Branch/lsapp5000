<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/vacation_service.php';

requireAuth();

$base = APP_BASE_PATH;
$currentUser = getAuthenticatedUser();

// Directors (people.director = Director/Executive Director) and supers only.
if (!isLeaveDirector($db, $currentUser)) {
    showAccessDenied(
        'Vacation Dashboard Unavailable',
        'The vacation dashboard is only available to directors and super users.'
    );
    exit;
}

// ── POST: update a person's allotment ───────────────────────────────────

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();
    if (($_POST['action'] ?? '') === 'update_allotment') {
        $idir = trim($_POST['idir'] ?? '');
        $days = validateInt($_POST['annual_vacation_days'] ?? '', 0, 366);
        $yearQs = '?year=' . urlencode($_POST['year'] ?? (string) date('Y'))
            . (($_POST['team'] ?? '') !== '' ? '&team=' . urlencode($_POST['team']) : '');
        if ($idir === '' || $days === null) {
            redirectWithFlash("$base/timeoff/dashboard.php$yearQs", 'Vacation days must be between 0 and 366.', 'danger');
        }
        $result = updateAnnualVacationDays($db, $idir, $days);
        redirectWithFlash("$base/timeoff/dashboard.php$yearQs", $result['message'], $result['type']);
    }
}

// ── GET data ────────────────────────────────────────────────────────────

$year = validateInt($_GET['year'] ?? '', 2000, 2100) ?? (int) date('Y');
$teamFilter = trim($_GET['team'] ?? '');

$summary = getVacationSummary($db, $year, $teamFilter ?: null);
$teams = getTeamsWithActivePeople($db);

// Surface unused-vacation "liability": sort least-used first.
$people = $summary['people'];
usort($people, function ($a, $b) {
    if ($a['percent'] !== $b['percent']) {
        return $a['percent'] <=> $b['percent'];
    }
    return $b['remaining'] <=> $a['remaining'];
});

// Expected pace through the year (for at-a-glance "behind" flags).
$currentYear = (int) date('Y');
if ($year < $currentYear) {
    $yearFraction = 1.0;
} elseif ($year > $currentYear) {
    $yearFraction = 0.0;
} else {
    $dayOfYear = (int) date('z') + 1;
    $daysInYear = (int) date('L') === 1 ? 366 : 365;
    $yearFraction = $dayOfYear / $daysInYear;
}

/**
 * Bootstrap contextual colour for a person's vacation pace.
 * Behind pace = at risk of losing vacation (a liability).
 */
$paceClass = function (array $row) use ($yearFraction): string {
    if ($row['allotment'] <= 0) {
        return 'secondary';
    }
    $expected = $row['allotment'] * $yearFraction;
    if ($expected <= 0) {
        return 'secondary';
    }
    $ratio = $row['taken'] / $expected;
    if ($ratio >= 0.85) {
        return 'success';
    }
    if ($ratio >= 0.5) {
        return 'warning';
    }
    return 'danger';
};

// "Behind pace" liability count
$liabilityCount = 0;
foreach ($people as $row) {
    if ($paceClass($row) === 'danger') {
        $liabilityCount++;
    }
}

$totals = $summary['totals'];
$orgPercent = $totals['total_allotment'] > 0
    ? (int) round($totals['total_taken'] / $totals['total_allotment'] * 100)
    : 0;

// Sort the type breakdown by days desc
$byType = $totals['by_type'];
uasort($byType, fn ($a, $b) => $b['days'] <=> $a['days']);

$flash = getFlash();
$message = $flash['message'] ?? '';
$messageType = $flash['type'] ?? 'info';

$fmtDays = fn (float $d): string => rtrim(rtrim(number_format($d, 1), '0'), '.');

$teamQs = $teamFilter ? '&team=' . urlencode($teamFilter) : '';

$page_title = 'Vacation Dashboard';
include __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid">
    <div class="row">
        <div class="col-md-3 col-lg-2 bg-body-tertiary border-end p-4" style="min-height: 100vh;">
            <h2 class="h5 mb-4">Leave Calendar<?= docInfoIcon('docs/guides/leave-calendar.md', 'About the Leave Calendar') ?></h2>
            <ul class="nav flex-column">
                <li class="nav-item">
                    <a class="nav-link text-body-secondary" href="<?= $base ?>/timeoff/">Team Calendar</a>
                </li>
                <li class="nav-item">
                    <a class="nav-link text-body-secondary" href="<?= $base ?>/timeoff/my.php">My Time Off</a>
                </li>
                <li class="nav-item">
                    <a class="nav-link active text-body" href="<?= $base ?>/timeoff/dashboard.php">Vacation Dashboard</a>
                </li>
                <?php if (isAdmin()) : ?>
                <li class="nav-item">
                    <a class="nav-link text-body-secondary" href="<?= $base ?>/timeoff/admin.php">Admin</a>
                </li>
                <?php endif; ?>
            </ul>

            <hr>

            <form method="get" action="<?= $base ?>/timeoff/dashboard.php">
                <label for="year-filter" class="form-label small text-body-secondary">Year</label>
                <select name="year" id="year-filter" class="form-select form-select-sm mb-3" onchange="this.form.submit()">
                    <?php for ($y = $currentYear + 1; $y >= $currentYear - 3; $y--) : ?>
                        <option value="<?= $y ?>" <?= $y === $year ? 'selected' : '' ?>><?= $y ?></option>
                    <?php endfor; ?>
                </select>

                <label for="team-filter" class="form-label small text-body-secondary">Team</label>
                <select name="team" id="team-filter" class="form-select form-select-sm" onchange="this.form.submit()">
                    <option value="">All Teams</option>
                    <?php foreach ($teams as $t) : ?>
                        <option value="<?= htmlspecialchars($t['id']) ?>" <?= $teamFilter === $t['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($t['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <noscript><button type="submit" class="btn btn-sm btn-outline-secondary mt-2 w-100">Apply</button></noscript>
            </form>
        </div>

        <div class="col-md-9 col-lg-10 p-4">
            <div class="bg-body-secondary-subtle p-4 mb-4 rounded">
                <h1 class="mb-2">Vacation Dashboard <span class="text-body-secondary fs-4"><?= $year ?></span></h1>
                <p class="text-body-secondary mb-0">
                    Track vacation usage against each person's yearly allotment. Encourage staff to use their
                    entitlement — unused vacation is carried as a liability.
                </p>
            </div>

            <?php if ($message) : ?>
                <div class="alert alert-<?= htmlspecialchars($messageType) ?>"><?= htmlspecialchars($message) ?></div>
            <?php endif; ?>

            <!-- Org summary cards -->
            <div class="row g-3 mb-4">
                <div class="col-sm-6 col-lg-3">
                    <div class="card bg-body-tertiary-subtle h-100">
                        <div class="card-body">
                            <div class="text-body-secondary small">People</div>
                            <div class="fs-3 fw-bold"><?= count($people) ?></div>
                        </div>
                    </div>
                </div>
                <div class="col-sm-6 col-lg-3">
                    <div class="card bg-body-tertiary-subtle h-100">
                        <div class="card-body">
                            <div class="text-body-secondary small">Vacation used</div>
                            <div class="fs-3 fw-bold"><?= $fmtDays($totals['total_taken']) ?> <span class="fs-6 text-body-secondary">/ <?= (int) $totals['total_allotment'] ?> days</span></div>
                            <div class="small text-body-secondary"><?= $orgPercent ?>% of allotment</div>
                        </div>
                    </div>
                </div>
                <div class="col-sm-6 col-lg-3">
                    <div class="card bg-body-tertiary-subtle h-100">
                        <div class="card-body">
                            <div class="text-body-secondary small">Unused (liability)</div>
                            <div class="fs-3 fw-bold"><?= $fmtDays($totals['total_remaining']) ?> <span class="fs-6 text-body-secondary">days</span></div>
                        </div>
                    </div>
                </div>
                <div class="col-sm-6 col-lg-3">
                    <div class="card bg-body-tertiary-subtle h-100">
                        <div class="card-body">
                            <div class="text-body-secondary small">Behind pace</div>
                            <div class="fs-3 fw-bold text-danger-emphasis"><?= $liabilityCount ?></div>
                            <div class="small text-body-secondary"><?= $liabilityCount === 1 ? 'person' : 'people' ?> well under pace</div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Per-person vacation progress -->
            <div class="card bg-body-tertiary-subtle mb-4">
                <div class="card-header bg-transparent d-flex justify-content-between align-items-center">
                    <strong>Vacation progress</strong>
                    <span class="small text-body-secondary">Least used first</span>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover mb-0 align-middle">
                            <thead>
                                <tr>
                                    <th scope="col">Name</th>
                                    <th scope="col">Team</th>
                                    <th scope="col" style="min-width: 220px;">Progress</th>
                                    <th scope="col" class="text-end">Used</th>
                                    <th scope="col" class="text-end">Remaining</th>
                                    <th scope="col" style="min-width: 160px;">Allotment</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($people as $row) :
                                    $pace = $paceClass($row);
                                    $barPct = min(100, $row['percent']);
                                    ?>
                                <tr>
                                    <td>
                                        <a href="<?= $base ?>/person.php?id=<?= urlencode($row['idir']) ?>" class="text-decoration-none text-reset fw-semibold">
                                            <?= htmlspecialchars($row['name']) ?>
                                        </a>
                                    </td>
                                    <td class="text-body-secondary small"><?= htmlspecialchars($row['team_name']) ?></td>
                                    <td>
                                        <div class="progress" role="progressbar"
                                             aria-label="Vacation used for <?= htmlspecialchars($row['name']) ?>"
                                             aria-valuenow="<?= $row['percent'] ?>" aria-valuemin="0" aria-valuemax="100"
                                             style="height: 1.1rem;">
                                            <div class="progress-bar bg-<?= $pace ?>" style="width: <?= $barPct ?>%;">
                                                <?= $row['percent'] ?>%
                                            </div>
                                        </div>
                                    </td>
                                    <td class="text-end"><?= $fmtDays($row['taken']) ?></td>
                                    <td class="text-end fw-semibold text-<?= $pace === 'danger' ? 'danger-emphasis' : 'body' ?>">
                                        <?= $fmtDays($row['remaining']) ?>
                                    </td>
                                    <td>
                                        <form method="post" action="<?= $base ?>/timeoff/dashboard.php" class="d-flex gap-1 align-items-center">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="update_allotment">
                                            <input type="hidden" name="idir" value="<?= htmlspecialchars($row['idir']) ?>">
                                            <input type="hidden" name="year" value="<?= $year ?>">
                                            <input type="hidden" name="team" value="<?= htmlspecialchars($teamFilter) ?>">
                                            <input type="number" name="annual_vacation_days" value="<?= (int) $row['allotment'] ?>"
                                                   min="0" max="366" class="form-control form-control-sm" style="width: 5rem;"
                                                   aria-label="Annual vacation days for <?= htmlspecialchars($row['name']) ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-primary">Save</button>
                                        </form>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                                <?php if (empty($people)) : ?>
                                <tr><td colspan="6" class="text-center text-body-secondary py-4">No active people found<?= $teamFilter ? ' for this team' : '' ?>.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- Leave-type breakdown -->
            <div class="card bg-body-tertiary-subtle">
                <div class="card-header bg-transparent"><strong>Leave by type</strong> <span class="small text-body-secondary">working days, all staff, <?= $year ?></span></div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover mb-0 align-middle">
                            <thead>
                                <tr>
                                    <th scope="col">Type</th>
                                    <th scope="col" class="text-end">Working days</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($byType as $code => $t) : ?>
                                <tr>
                                    <td>
                                        <span class="rounded me-2" style="display:inline-block;width:14px;height:14px;background-color:<?= htmlspecialchars($t['color']) ?>"></span>
                                        <?= htmlspecialchars($t['name']) ?>
                                        <code class="ms-1 text-body-secondary"><?= htmlspecialchars($code) ?></code>
                                    </td>
                                    <td class="text-end"><?= $fmtDays($t['days']) ?></td>
                                </tr>
                                <?php endforeach; ?>
                                <?php if (empty($byType)) : ?>
                                <tr><td colspan="2" class="text-center text-body-secondary py-4">No leave recorded for <?= $year ?>.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
