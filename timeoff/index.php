<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/vacation_service.php';

requireAuth();

$base = APP_BASE_PATH;
$currentUser = getAuthenticatedUser();

if (!canViewTeamCalendar($db, $currentUser)) {
    showAccessDenied(
        'Team Calendar Unavailable',
        'The leave calendar is only available to active branch team members.'
    );
    exit;
}

// ── Date parameters ─────────────────────────────────────────────────────

$year = validateInt($_GET['year'] ?? '') ?? (int) date('Y');
$month = validateInt($_GET['month'] ?? '', 1, 12) ?? (int) date('n');
$teamFilter = trim($_GET['team'] ?? '');

$startDate = sprintf('%04d-%02d-01', $year, $month);
$daysInMonth = (int) date('t', strtotime($startDate));
$endDate = sprintf('%04d-%02d-%02d', $year, $month, $daysInMonth);

$monthName = date('F Y', strtotime($startDate));

// Previous/next month
$prevMonth = $month - 1;
$prevYear = $year;
if ($prevMonth < 1) {
    $prevMonth = 12;
    $prevYear--;
}
$nextMonth = $month + 1;
$nextYear = $year;
if ($nextMonth > 12) {
    $nextMonth = 1;
    $nextYear++;
}

// ── Data ────────────────────────────────────────────────────────────────

$entries = getTeamLeaveEntries($db, $startDate, $endDate, $teamFilter ?: null);
$holidays = getHolidays($db, $startDate, $endDate);
$people = getCalendarPeople($db, $teamFilter ?: null);
$teams = getTeamsWithActivePeople($db);
$calendarData = buildLeaveCalendarData($entries);
$edoType = getEdoLeaveType($db);

// From the team's perspective everyone is simply "out of office" — leave types
// are never shown on this calendar. A single neutral marker is used for all
// leave (and auto-rendered flex days). Type-level detail lives on the
// director/super dashboard and on a person's own profile.
$oooColor = '#6c757d';
$isLeaveDirector = isLeaveDirector($db, $currentUser);

$isHtmx = !empty($_SERVER['HTTP_HX_REQUEST']);

$sort = ($_GET['sort'] ?? '') === 'name-desc' ? 'name-desc' : 'name-asc';
if ($sort === 'name-desc') {
    usort($people, fn ($a, $b) => strcasecmp(displayName($b), displayName($a)));
}

// Build query string fragments for navigation links
$teamQs = $teamFilter ? '&team=' . urlencode($teamFilter) : '';
$sortQs = $sort !== 'name-asc' ? '&sort=' . urlencode($sort) : '';
$filterQs = $teamQs . $sortQs;
$todayDate = date('Y-m-d');

// ── htmx fragment: return only the calendar panel ───────────────────────

if ($isHtmx) {
    ob_start();
}

if (!$isHtmx) {
    $page_title = 'Team Calendar';
    include __DIR__ . '/../includes/header.php';
}
?>

<style>
.timeoff-calendar-scroll {
    max-height: calc(100vh - 16rem);
    overflow: auto;
}

.timeoff-calendar-table thead th {
    position: sticky;
    top: 0;
    z-index: 2;
}

.timeoff-calendar-table thead th:first-child {
    z-index: 4;
}

.timeoff-calendar-table tbody td.position-sticky {
    z-index: 1;
}

.timeoff-calendar-table .timeoff-today {
    box-shadow: inset 2px 0 0 rgba(var(--bs-primary-rgb), 0.65), inset -2px 0 0 rgba(var(--bs-primary-rgb), 0.65);
}

.timeoff-calendar-table thead .timeoff-today {
    background-color: rgba(var(--bs-primary-rgb), 0.16) !important;
}
</style>

<?php if (!$isHtmx) : ?>
<div class="container-fluid">
    <div class="row">
        <div class="col-md-3 col-lg-2 bg-body-tertiary border-end p-4" style="min-height: 100vh;">
            <h2 class="h5 mb-4">Leave Calendar<?= docInfoIcon('docs/guides/leave-calendar.md', 'About the Leave Calendar') ?></h2>
            <ul class="nav flex-column">
                <li class="nav-item">
                    <a class="nav-link active text-body" href="<?= $base ?>/timeoff/">Team Calendar</a>
                </li>
                <li class="nav-item">
                    <a class="nav-link text-body-secondary" href="<?= $base ?>/timeoff/my.php">My Time Off</a>
                </li>
                <?php if ($isLeaveDirector) : ?>
                <li class="nav-item">
                    <a class="nav-link text-body-secondary" href="<?= $base ?>/timeoff/dashboard.php">Vacation Dashboard</a>
                </li>
                <?php endif; ?>
                <?php if (isAdmin()) : ?>
                <li class="nav-item">
                    <a class="nav-link text-body-secondary" href="<?= $base ?>/timeoff/admin.php">Admin</a>
                </li>
                <?php endif; ?>
            </ul>

            <hr>

            <!-- Team filter -->
            <label for="team-filter" class="form-label small text-body-secondary">Filter by Team</label>
            <form method="get" action="<?= $base ?>/timeoff/">
                <input type="hidden" name="year" value="<?= $year ?>">
                <input type="hidden" name="month" value="<?= $month ?>">
                <select name="team" id="team-filter" class="form-select form-select-sm" onchange="this.form.submit()">
                    <option value="">All Teams</option>
                    <?php foreach ($teams as $t) : ?>
                        <option value="<?= htmlspecialchars($t['id']) ?>"
                            <?= $teamFilter === $t['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($t['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <noscript><button type="submit" class="btn btn-sm btn-outline-secondary mt-2 w-100">Apply</button></noscript>
            </form>

            <hr>

            <!-- Legend -->
            <p class="small text-body-secondary mb-2">Legend</p>
            <div class="d-flex align-items-center mb-1">
                <span class="rounded me-2" style="display:inline-block;width:14px;height:14px;background-color:<?= htmlspecialchars($oooColor) ?>"></span>
                <span class="small">Out of office</span>
            </div>
            <div class="d-flex align-items-center mb-1">
                <span class="rounded me-2 bg-body-secondary" style="display:inline-block;width:14px;height:14px"></span>
                <span class="small">Weekend</span>
            </div>
            <div class="d-flex align-items-center mb-1">
                <span class="rounded me-2" style="display:inline-block;width:14px;height:14px;background-color:#ffc107"></span>
                <span class="small">Stat Holiday</span>
            </div>
            <div class="d-flex align-items-center mb-1">
                <span class="me-2 text-success-emphasis fw-bold" style="display:inline-block;width:14px;text-align:center;font-size:0.75rem;">$</span>
                <span class="small">Payday</span>
            </div>
        </div>

        <div class="col-md-9 col-lg-10 p-4">
            <h1 class="visually-hidden">Team Calendar</h1>
<?php endif; ?>

            <!-- Calendar panel (htmx swappable) -->
            <div id="calendar-panel">

            <!-- Month navigation -->
            <div class="d-flex justify-content-between align-items-center mb-3">
                <a href="<?= $base ?>/timeoff/?year=<?= $prevYear ?>&month=<?= $prevMonth . $filterQs ?>"
                   hx-get="<?= $base ?>/timeoff/?year=<?= $prevYear ?>&month=<?= $prevMonth . $filterQs ?>"
                   hx-target="#calendar-panel" hx-swap="outerHTML"
                   class="btn btn-sm btn-outline-secondary">
                    <i class="bi bi-chevron-left"></i> <?= date('M', mktime(0, 0, 0, $prevMonth, 1, $prevYear)) ?>
                </a>
                <h2 class="h4 mb-0"><?= $monthName ?></h2>
                <a href="<?= $base ?>/timeoff/?year=<?= $nextYear ?>&month=<?= $nextMonth . $filterQs ?>"
                   hx-get="<?= $base ?>/timeoff/?year=<?= $nextYear ?>&month=<?= $nextMonth . $filterQs ?>"
                   hx-target="#calendar-panel" hx-swap="outerHTML"
                   class="btn btn-sm btn-outline-secondary">
                    <?= date('M', mktime(0, 0, 0, $nextMonth, 1, $nextYear)) ?> <i class="bi bi-chevron-right"></i>
                </a>
            </div>

            <?php if (empty($people)) : ?>
                <div class="card bg-body-tertiary-subtle">
                    <div class="card-body text-center py-5">
                        <p class="text-body-secondary mb-0">No active people found<?= $teamFilter ? ' for this team' : '' ?>.</p>
                    </div>
                </div>
            <?php else : ?>
            <div class="card bg-body-tertiary-subtle">
                <div class="card-body p-0">
                    <div class="table-responsive timeoff-calendar-scroll">
                        <table class="table table-bordered table-hover table-sm mb-0 small timeoff-calendar-table" style="table-layout: fixed;">
                            <colgroup>
                                <col style="width: 160px; min-width: 160px;">
                                <?php for ($d = 1; $d <= $daysInMonth; $d++) : ?>
                                <col style="width: 34px; min-width: 34px;">
                                <?php endfor; ?>
                            </colgroup>
                            <thead class="bg-body-tertiary">
                                <tr>
                                    <?php $toggleSort = $sort === 'name-asc' ? 'name-desc' : 'name-asc'; ?>
                                    <th scope="col" class="position-sticky start-0 bg-body-tertiary" style="z-index: 2;">
                                        <a href="<?= $base ?>/timeoff/?year=<?= $year ?>&month=<?= $month ?>&sort=<?= $toggleSort . $teamQs ?>"
                                           class="text-decoration-none text-reset">
                                            Name <i class="bi bi-arrow-<?= $sort === 'name-asc' ? 'down' : 'up' ?> small"></i>
                                        </a>
                                    </th>
                                    <?php for ($d = 1; $d <= $daysInMonth; $d++) :
                                        $dateStr = sprintf('%04d-%02d-%02d', $year, $month, $d);
                                        $isWe = isWeekend($dateStr);
                                        $isHol = isset($holidays[$dateStr]);
                                        $isToday = $dateStr === $todayDate;
                                        $dow = date('D', strtotime($dateStr));
                                        $headerClass = $isHol ? 'bg-warning-subtle' : ($isWe ? 'bg-body-secondary' : '');
                                        if ($isToday) {
                                            $headerClass .= ' timeoff-today';
                                        }
                                        ?>
                                        <?php
                                        $isPayday = !$isWe && (int)(new DateTime($dateStr))->format('N') === 5
                                            && ((int)(new DateTime($dateStr))->format('W') % 2) === 1;
                                        ?>
                                    <th scope="col" class="text-center p-0 <?= $headerClass ?>"
                                        <?php if ($isHol) : ?>
                                        title="<?= htmlspecialchars($holidays[$dateStr]) ?>"
                                        <?php elseif ($isPayday) : ?>
                                        title="Payday"
                                        <?php endif; ?>>
                                        <div class="text-body-secondary" style="font-size: 0.65rem; line-height: 1;"><?= substr($dow, 0, 1) ?></div>
                                        <div style="line-height: 1;"><?= $d ?><?php if ($isPayday) :
                                            ?><span class="text-success-emphasis" style="font-size: 0.5rem; vertical-align: super;">$</span><?php
                                                                     endif; ?></div>
                                    </th>
                                    <?php endfor; ?>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($people as $person) :
                                    $idir = $person['idir'];
                                    $name = displayName($person);
                                    $personLeave = $calendarData[$idir] ?? [];
                                    ?>
                                <tr>
                                    <td class="text-nowrap text-truncate position-sticky start-0 bg-body-tertiary pe-2" style="z-index: 1; max-width: 160px;"
                                        title="<?= htmlspecialchars($name) ?>">
                                        <a href="<?= $base ?>/person.php?id=<?= urlencode($idir) ?>" class="text-decoration-none text-reset"><?= htmlspecialchars($name) ?></a>
                                    </td>
                                    <?php for ($d = 1; $d <= $daysInMonth; $d++) :
                                        $dateStr = sprintf('%04d-%02d-%02d', $year, $month, $d);
                                        $isWe = isWeekend($dateStr);
                                        $isHol = isset($holidays[$dateStr]);
                                        $isToday = $dateStr === $todayDate;
                                        $dayLeave = $personLeave[$dateStr] ?? [];
                                        $isFlex = !$isWe && !$isHol && !$dayLeave && $edoType
                                            && isFlexDay($dateStr, $person['flex_schedule'] ?? null);

                                        // Cell background
                                        $cellStyle = '';
                                        $cellClass = 'text-center p-0';
                                        $cellTitle = '';

                                        if ($isHol) {
                                            $cellClass .= ' bg-warning-subtle';
                                            $cellTitle = $holidays[$dateStr];
                                        } elseif ($isWe) {
                                            $cellClass .= ' bg-body-secondary';
                                        }

                                        if ($dayLeave) {
                                            // Type is intentionally hidden — everyone shows as out of office.
                                            $leave = $dayLeave[0]; // primary leave entry
                                            $portion = $leave['portion'];
                                            $cellTitle = 'Out of office';
                                            if ($portion === 'am') {
                                                $cellTitle = 'Out of office (morning)';
                                            } elseif ($portion === 'pm') {
                                                $cellTitle = 'Out of office (afternoon)';
                                            }

                                            if ($portion === 'full') {
                                                $cellStyle = 'background-color: ' . htmlspecialchars($oooColor) . '; color: ' . contrastTextColor($oooColor) . ';';
                                                $cellClass = 'text-center p-0';
                                            }
                                        } elseif ($isFlex) {
                                            // Flex/EDO days are shown as out of office too — everyone reads the same.
                                            $cellStyle = 'background-color: ' . htmlspecialchars($oooColor) . '; color: ' . contrastTextColor($oooColor) . ';';
                                            $cellClass = 'text-center p-0';
                                            $cellTitle = 'Out of office';
                                        }

                                        if ($isToday) {
                                            $cellClass .= ' timeoff-today';
                                        }
                                        ?>
                                    <td class="<?= $cellClass ?>" style="<?= $cellStyle ?>"
                                        title="<?= htmlspecialchars($cellTitle) ?>">
                                        <?php if ($dayLeave) :
                                            $leave = $dayLeave[0];
                                            if ($leave['portion'] === 'full') : ?>
                                                <span style="font-size: 0.6rem;">OOO</span>
                                            <?php elseif ($leave['portion'] === 'am') : ?>
                                                <div style="height: 50%; background-color: <?= htmlspecialchars($oooColor) ?>; line-height: 1.2;">&nbsp;</div>
                                                <div style="height: 50%;">&nbsp;</div>
                                            <?php elseif ($leave['portion'] === 'pm') : ?>
                                                <div style="height: 50%;">&nbsp;</div>
                                                <div style="height: 50%; background-color: <?= htmlspecialchars($oooColor) ?>; line-height: 1.2;">&nbsp;</div>
                                            <?php endif; ?>
                                        <?php elseif ($isFlex) : ?>
                                            <span style="font-size: 0.6rem;">OOO</span>
                                        <?php endif; ?>
                                    </td>
                                    <?php endfor; ?>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- Summary -->
            <div class="mt-3 text-body-secondary small">
                <?php
                $totalEntries = count($entries);
                $uniquePeople = count(array_unique(array_column($entries, 'person_idir')));
                ?>
                <?= $totalEntries ?> leave <?= $totalEntries === 1 ? 'entry' : 'entries' ?> from
                <?= $uniquePeople ?> <?= $uniquePeople === 1 ? 'person' : 'people' ?> in <?= $monthName ?>.
                Showing <?= count($people) ?> active staff<?= $teamFilter ? ' in ' . htmlspecialchars($teamFilter) : '' ?>.
            </div>
            <?php endif; ?>

            </div><!-- #calendar-panel -->

<?php if (!$isHtmx) : ?>
        </div>
    </div>
</div>

    <?php include __DIR__ . '/../includes/footer.php'; ?>
<?php endif; ?>

<?php
if ($isHtmx) {
    $html = ob_get_clean();
    echo $html;
}
?>
