<?php

/**
 * Week at a Glance — the week's classes, holidays, and who is away (#264).
 *
 * Extracted from index.php: queries at 156-216, markup at 338-507, and the
 * derived-data block at 339-360 that used to sit inside the render flow.
 *
 * Deliberate changes from the pre-#264 original:
 *
 * - The `?week=` offset arrives as $ctx['weekOffset'], not $_GET. The widget is
 *   also rendered by the full-page path, where reading superglobals again would
 *   let the loader and the dispatcher disagree about which week this is.
 * - 339-360 (isThisWeek, prevWeek/nextWeek, weekLabel, totalClassesThisWeek,
 *   awayByDay) moved into the loader. It is all derived from the loader's own
 *   result set, and awayByDay in particular is a second pass over people ×
 *   leave — the render half must not be where that lands.
 * - The card lost its `mb-4`. The dispatcher's `.row.g-4` owns the gap between
 *   widgets now; keeping the margin would stack on top of the gutter.
 * - No ob_start/exit. index.php's `?week=` fragment path renders this widget
 *   alone, so there is no surrounding page output left to discard.
 *
 * `<div id="week-calendar">` is the htmx contract, not decoration: the prev/
 * Today/next links target it with hx-swap="outerHTML", so the fragment this
 * widget returns must re-emit the element it is replacing, id and all.
 */

/**
 * @param array{base: string, user: array<string, mixed>, weekOffset: int, tax: string} $ctx
 * @return array{
 *     weekOffset: int,
 *     isThisWeek: bool,
 *     prevWeek: int,
 *     nextWeek: int,
 *     weekStart: string,
 *     weekEnd: string,
 *     weekDays: list<string>,
 *     weekLabel: string,
 *     classRows: list<array<string, mixed>>,
 *     classesByDay: array<string, list<array<string, mixed>>>,
 *     totalClassesThisWeek: int,
 *     holidays: array<string, string>,
 *     showTimeOff: bool,
 *     people: list<array<string, mixed>>,
 *     leaveByPerson: array<string, array<string, mixed>>,
 *     flexByPerson: array<string, array<string, bool>>,
 *     awayByDay: array<string, int>
 * }
 */
function dashboardLoadWeekCalendar(PDO $db, array $ctx): array
{
    // Cast is load-bearing, not defensive: `isThisWeek` below compares strictly, so a
    // string '0' arriving from a dispatcher that forgot to cast $_GET['week'] would
    // leave the Today button enabled on the current week. Old line 157 cast at the
    // $_GET read; that read now lives outside this file, so the cast lands here.
    $weekOffset = (int)$ctx['weekOffset'];
    $monday = new DateTime('monday this week');
    if ($weekOffset !== 0) {
        $monday->modify(($weekOffset > 0 ? '+' : '') . $weekOffset . ' weeks');
    }
    $friday = (clone $monday)->modify('+4 days');
    $weekStart = $monday->format('Y-m-d');
    $weekEnd = $friday->format('Y-m-d');
    $weekDays = [];
    for ($d = 0; $d < 5; $d++) {
        $weekDays[] = (clone $monday)->modify("+$d days")->format('Y-m-d');
    }

    $stmt = $db->prepare("
        SELECT cl.class_id, cl.course_name, cl.start_date, cl.end_date, cl.start_time, cl.end_time,
               cl.venue_name, cl.venue_city, cl.delivery_method, cl.webinar_link, cl.enrolled, cl.status
        FROM classes cl
        WHERE cl.start_date <= ?
          AND COALESCE(NULLIF(cl.end_date, ''), cl.start_date) >= ?
          AND cl.delivery_method IN ('Webinar', 'Blended', 'Classroom')
          -- Active = still running; Closed/Concluded = ran but since closed (kept on the
          -- calendar for history, shown muted). Cancelled/Inactive/Deleted stay hidden.
          AND cl.status IN ('Active', 'Closed', 'Concluded')
        ORDER BY cl.start_date, cl.start_time
    ");
    $stmt->execute([$weekEnd, $weekStart]);
    $classRows = $stmt->fetchAll();

    $classesByDay = [];
    foreach ($classRows as $c) {
        foreach (classDatesWithinRange($c['start_date'] ?? null, $c['end_date'] ?? null, $weekStart, $weekEnd) as $date) {
            $classesByDay[$date][] = $c;
        }
    }

    $holidays = getHolidays($db, $weekStart, $weekEnd);

    $showTimeOff = canViewTeamCalendar($db, $ctx['user']['idir']);
    $leaveByPerson = [];
    $flexByPerson = [];
    $people = [];
    $awayByDay = [];
    if ($showTimeOff) {
        $leaveEntriesRaw = getTeamLeaveEntries($db, $weekStart, $weekEnd);
        // getTeamLeaveEntries() inner-joins leave_types, so leave_code is always
        // present and non-null; the pre-#264 `?? ''` was dead and PHPStan says so
        // now that this lives under the stricter includes/ config.
        $leaveEntries = array_filter(
            $leaveEntriesRaw,
            fn($e) => !in_array($e['leave_code'], ['PAR', 'LWOP'], true)
        );
        $leaveByPerson = buildLeaveCalendarData($leaveEntries);
        $people = getCalendarPeople($db);
        foreach ($people as $p) {
            if (!empty($p['flex_schedule'])) {
                foreach ($weekDays as $wd) {
                    if (isFlexDay($wd, $p['flex_schedule'])) {
                        $flexByPerson[$p['idir']][$wd] = true;
                    }
                }
            }
        }

        foreach ($weekDays as $wd) {
            $awayCount = 0;
            foreach ($people as $p) {
                $hasLeave = !empty($leaveByPerson[$p['idir']][$wd]);
                $hasFlex = !empty($flexByPerson[$p['idir']][$wd]);
                if ($hasLeave || $hasFlex) {
                    $awayCount++;
                }
            }
            $awayByDay[$wd] = $awayCount;
        }
    }

    return [
        'weekOffset'           => $weekOffset,
        'isThisWeek'           => ($weekOffset === 0),
        'prevWeek'             => $weekOffset - 1,
        'nextWeek'             => $weekOffset + 1,
        'weekStart'            => $weekStart,
        'weekEnd'              => $weekEnd,
        'weekDays'             => $weekDays,
        'weekLabel'            => $monday->format('M j') . ' – ' . $friday->format('M j, Y'),
        'classRows'            => $classRows,
        'classesByDay'         => $classesByDay,
        'totalClassesThisWeek' => count($classRows),
        'holidays'             => $holidays,
        'showTimeOff'          => $showTimeOff,
        'people'               => $people,
        'leaveByPerson'        => $leaveByPerson,
        'flexByPerson'         => $flexByPerson,
        'awayByDay'            => $awayByDay,
    ];
}

/**
 * @param array{
 *     isThisWeek: bool,
 *     prevWeek: int,
 *     nextWeek: int,
 *     weekDays: list<string>,
 *     weekLabel: string,
 *     classesByDay: array<string, list<array<string, mixed>>>,
 *     totalClassesThisWeek: int,
 *     holidays: array<string, string>,
 *     showTimeOff: bool,
 *     people: list<array<string, mixed>>,
 *     leaveByPerson: array<string, array<string, mixed>>,
 *     flexByPerson: array<string, array<string, bool>>,
 *     awayByDay: array<string, int>
 * } $data
 * @param array{base: string, user: array<string, mixed>, weekOffset: int, tax: string} $ctx
 */
function dashboardRenderWeekCalendar(array $data, array $ctx): void
{
    $base = $ctx['base'];
    $isThisWeek = $data['isThisWeek'];
    $prevWeek = $data['prevWeek'];
    $nextWeek = $data['nextWeek'];
    $calWeekDays = $data['weekDays'];
    $calWeekLabel = $data['weekLabel'];
    $calClassesByDay = $data['classesByDay'];
    $totalClassesThisWeek = $data['totalClassesThisWeek'];
    $calHolidays = $data['holidays'];
    $calShowTimeOff = $data['showTimeOff'];
    $calPeople = $data['people'];
    $calLeaveByPerson = $data['leaveByPerson'];
    $calFlexByPerson = $data['flexByPerson'];
    $awayByDay = $data['awayByDay'];
    ?>
    <div id="week-calendar">
    <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center position-relative">
            <div>
                <h2 class="h5 mb-0 d-inline">
                    <i class="bi bi-calendar-week me-1" aria-hidden="true"></i> Week at a Glance<?= docInfoIcon('docs/guides/calendar.md', 'About calendars') ?>
                </h2>
                <?php if ($totalClassesThisWeek > 0) : ?>
                    <span class="badge bg-secondary-subtle text-body-emphasis ms-1"><?= $totalClassesThisWeek ?> class<?= $totalClassesThisWeek !== 1 ? 'es' : '' ?></span>
                <?php endif; ?>
            </div>
            <div class="d-flex align-items-center gap-2 position-absolute top-50 start-50 translate-middle">
                <a href="<?= $base ?>/?week=<?= $prevWeek ?>"
                   hx-get="<?= $base ?>/?week=<?= $prevWeek ?>"
                   hx-target="#week-calendar" hx-swap="outerHTML"
                   class="btn btn-sm btn-outline-secondary" aria-label="Previous week">
                    <i class="bi bi-chevron-left" aria-hidden="true"></i>
                </a>
                <?php if (!$isThisWeek) : ?>
                    <a href="<?= $base ?>/"
                       hx-get="<?= $base ?>/?week=0"
                       hx-target="#week-calendar" hx-swap="outerHTML"
                       class="btn btn-sm btn-outline-secondary">Today</a>
                <?php else : ?>
                    <span class="btn btn-sm btn-outline-secondary disabled" aria-disabled="true">Today</span>
                <?php endif; ?>
                <a href="<?= $base ?>/?week=<?= $nextWeek ?>"
                   hx-get="<?= $base ?>/?week=<?= $nextWeek ?>"
                   hx-target="#week-calendar" hx-swap="outerHTML"
                   class="btn btn-sm btn-outline-secondary" aria-label="Next week">
                    <i class="bi bi-chevron-right" aria-hidden="true"></i>
                </a>
            </div>
            <span class="fw-semibold small text-nowrap"><?= $calWeekLabel ?></span>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
            <table class="table table-bordered mb-0" style="table-layout: fixed;">
                <thead>
                    <tr>
                        <?php foreach ($calWeekDays as $wd) :
                            $isToday = ($wd === date('Y-m-d'));
                            $holiday = $calHolidays[$wd] ?? null;
                            ?>
                            <th class="text-center small py-2 <?= $isToday ? 'bg-primary-subtle' : '' ?> <?= $holiday ? 'bg-danger-subtle' : '' ?>" style="width: 20%;">
                                <div class="fw-semibold"><?= date('l', strtotime($wd)) ?></div>
                                <div class="<?= $isToday ? 'fw-bold' : 'text-body-secondary' ?>"><?= date('M j', strtotime($wd)) ?></div>
                                <?php if ($holiday) : ?>
                                    <div class="text-danger small"><?= htmlspecialchars($holiday) ?></div>
                                <?php endif; ?>
                            </th>
                        <?php endforeach; ?>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        <?php foreach ($calWeekDays as $wd) :
                            $isToday = ($wd === date('Y-m-d'));
                            $holiday = $calHolidays[$wd] ?? null;
                            $dayClasses = $calClassesByDay[$wd] ?? [];
                            ?>
                            <td class="align-top p-1 <?= $isToday ? 'bg-primary-subtle bg-opacity-25' : '' ?> <?= $holiday ? 'bg-danger-subtle bg-opacity-25' : '' ?>" style="min-height: 100px;">
                                <?php if ($holiday && empty($dayClasses)) : ?>
                                    <div class="text-center text-body-secondary small py-3">Holiday</div>
                                <?php endif; ?>
                                <?php foreach ($dayClasses as $cl) :
                                    $dmIcon = match ($cl['delivery_method']) {
                                        'Webinar' => 'bi-camera-video',
                                        'Classroom' => 'bi-building',
                                        'Blended' => 'bi-layers',
                                        default => 'bi-calendar-event',
                                    };
                                    $dmColor = match ($cl['delivery_method']) {
                                        'Webinar' => 'primary',
                                        'Classroom' => 'success',
                                        'Blended' => 'info',
                                        default => 'secondary',
                                    };
                                    // Classes that are no longer Active (Closed, Completed, etc.) stay on the
                                    // calendar for historical context but are visually muted with a status badge.
                                    $clStatus = $cl['status'] ?? '';
                                    $isActiveClass = ($clStatus === 'Active');
                                    $location = classLocation($cl); ?>
                                    <a href="<?= $base ?>/class.php?id=<?= urlencode($cl['class_id']) ?>"
                                       class="d-block text-decoration-none border border-<?= $dmColor ?>-subtle rounded p-2 mb-1 bg-<?= $dmColor ?>-subtle bg-opacity-10">
                                        <div class="d-flex align-items-center gap-2">
                                            <i class="bi <?= $dmIcon ?> text-<?= $dmColor ?>-emphasis flex-shrink-0" style="font-size: 1.4rem;" aria-hidden="true"></i>
                                            <div style="min-width: 0;">
                                                <div class="fw-semibold text-truncate<?= $isActiveClass ? '' : ' text-decoration-line-through' ?>" style="font-size: 0.7rem;"><?= htmlspecialchars($cl['course_name'] ?? 'Unknown') ?></div>
                                                <?php if (!$isActiveClass && $clStatus !== '') : ?>
                                                    <div><span class="badge bg-secondary-subtle text-body-secondary" style="font-size: 0.55rem;"><?= htmlspecialchars($clStatus) ?></span></div>
                                                <?php endif; ?>
                                                <?php if (!empty($cl['start_time'])) : ?>
                                                    <div class="text-body-secondary" style="font-size: 0.65rem;"><?= htmlspecialchars($cl['start_time']) ?><?= !empty($cl['end_time']) ? '–' . htmlspecialchars($cl['end_time']) : '' ?></div>
                                                <?php endif; ?>
                                                <?php if ($location) : ?>
                                                    <div class="text-body-secondary text-truncate" style="font-size: 0.65rem;"><?= htmlspecialchars($location) ?></div>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    </a>
                                <?php endforeach; ?>
                            </td>
                        <?php endforeach; ?>
                    </tr>
                    <?php if ($calShowTimeOff) : ?>
                    <tr>
                        <td colspan="5" class="py-1 px-2 small fw-semibold bg-body-secondary text-center position-relative">
                            <span><i class="bi bi-person-dash me-1" aria-hidden="true"></i> Team members on leave or flex this week</span>
                            <a href="<?= $base ?>/timeoff/" class="text-decoration-none fw-normal position-absolute end-0 top-50 translate-middle-y pe-2">Full leave calendar <i class="bi bi-arrow-right" aria-hidden="true"></i></a>
                        </td>
                    </tr>
                    <tr>
                        <?php foreach ($calWeekDays as $wd) :
                            $isToday = ($wd === date('Y-m-d'));
                            $away = $awayByDay[$wd] ?? 0;
                            $holiday = $calHolidays[$wd] ?? null;
                            $dayAwayPeople = [];
                            foreach ($calPeople as $p) {
                                $hasLeave = !empty($calLeaveByPerson[$p['idir']][$wd]);
                                $hasFlex = !empty($calFlexByPerson[$p['idir']][$wd]);
                                if ($hasLeave || $hasFlex) {
                                    $dayAwayPeople[] = $p;
                                }
                            }
                            ?>
                            <td class="align-top p-1 <?= $isToday ? 'bg-primary-subtle bg-opacity-25' : '' ?> <?= $holiday ? 'bg-danger-subtle bg-opacity-25' : '' ?>">
                                <?php if ($holiday) : ?>
                                    <div class="text-center text-body-secondary small py-1">—</div>
                                <?php elseif (empty($dayAwayPeople)) : ?>
                                    <div class="text-center text-body-secondary py-1" style="font-size: 0.7rem;">No one away</div>
                                <?php else : ?>
                                    <?php foreach ($dayAwayPeople as $awayPerson) : ?>
                                        <div class="text-truncate" style="font-size: 0.7rem;">
                                            <a href="<?= $base ?>/person.php?id=<?= urlencode($awayPerson['idir']) ?>" class="text-decoration-none"><?= htmlspecialchars(displayName($awayPerson, 'short')) ?></a>
                                        </div>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </td>
                        <?php endforeach; ?>
                    </tr>
                    <?php endif; ?>
                </tbody>
            </table>
            </div>
        </div>
    </div>
    </div><!-- /#week-calendar -->
    <?php
}
