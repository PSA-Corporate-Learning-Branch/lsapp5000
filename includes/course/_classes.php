<?php

/**
 * Course page Classes section (#509).
 *
 * Moved out of the bottom of Course Info into its own main section, with
 * Upcoming / Past / Calendar as its sub-row. Same split as the notes section:
 * courseClassesView() parses the request, courseClassesLoad() owns the
 * queries, courseClassesRender() presents supplied data. course.php renders
 * the same template for the full page and the htmx sub-row swap.
 *
 * Deliberate changes from the inline section:
 *   - Facilitator names come from one query for the course instead of one
 *     query per facilitator per row, run from inside the table markup.
 *   - A classroom/webinar/blended course with no classes still gets the
 *     section, showing an empty state, instead of the section vanishing.
 */

require_once __DIR__ . '/_nav.php';

/**
 * @param array<string, mixed> $get
 * @return array{tab: string, year: int, month: int}
 */
function courseClassesView(array $get, string $today): array
{
    $tab = $get['cl_tab'] ?? 'upcoming';
    if (!is_string($tab) || !in_array($tab, ['upcoming', 'past', 'calendar'], true)) {
        $tab = 'upcoming';
    }
    $todayTs = (int)strtotime($today);
    $year = is_numeric($get['cl_year'] ?? null) ? (int)$get['cl_year'] : (int)date('Y', $todayTs);
    $month = is_numeric($get['cl_month'] ?? null) ? (int)$get['cl_month'] : (int)date('n', $todayTs);
    if ($month < 1) {
        $month = 12;
        $year--;
    }
    if ($month > 12) {
        $month = 1;
        $year++;
    }
    return ['tab' => $tab, 'year' => $year, 'month' => $month];
}

/**
 * What a screen reader hears after htmx swaps in a class view.
 */
function courseClassesAnnouncement(string $tab): string
{
    return match ($tab) {
        'past' => 'Showing past classes.',
        'calendar' => 'Showing the classes calendar.',
        default => 'Showing upcoming classes.',
    };
}

/**
 * @param array{tab: string, year: int, month: int} $view
 * @return array{
 *     total: int,
 *     upcoming: list<array<string, mixed>>,
 *     past: list<array<string, mixed>>,
 *     calendar: ?array{label: string, year: int, month: int, prev: array{year: int, month: int}, next: array{year: int, month: int}, firstDow: int, daysInMonth: int, todayDay: int, days: array<int, list<array<string, mixed>>>}
 * }
 */
function courseClassesLoad(PDO $db, string $courseId, array $view, string $today): array
{
    $stmt = $db->prepare("
        SELECT c.*, v.venue_name AS venue_name_live, v.city
        FROM classes c
        LEFT JOIN venues v ON c.venue_id = v.venue_id
        WHERE c.course_id = ?
        ORDER BY c.start_date DESC");
    $stmt->execute([$courseId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $facStmt = $db->prepare("
        SELECT cp.class_id, p.idir, p.name, p.preferred_name, p.last_name
        FROM classes_people cp
        JOIN classes c ON c.class_id = cp.class_id
        JOIN people p ON p.id = cp.person_id
        WHERE c.course_id = ? AND cp.role = 'Facilitator' AND cp.ended_at IS NULL
        ORDER BY cp.rowid
    ");
    $facStmt->execute([$courseId]);
    $facilitators = [];
    foreach ($facStmt->fetchAll(PDO::FETCH_ASSOC) as $f) {
        $facilitators[$f['class_id']][] = ['idir' => (string)$f['idir'], 'name' => displayName($f, 'short')];
    }

    $upcoming = [];
    $past = [];
    foreach ($rows as $row) {
        $class = [
            'class_id' => (string)$row['class_id'],
            'item_code' => (string)($row['item_code'] ?? ''),
            'start_date' => $row['start_date'],
            'location' => classLocation($row),
            'status' => $row['status'],
            'enrolled' => (int)($row['enrolled'] ?? 0),
            'max_enroll' => (int)($row['max_enroll'] ?? 0),
            'waitlisted' => (int)($row['waitlisted'] ?? 0),
            'facilitators' => $facilitators[$row['class_id']] ?? [],
        ];
        // Undated classes are still to be scheduled, so they count as upcoming.
        if (($row['start_date'] ?? '9999') >= $today) {
            $upcoming[] = $class;
        } else {
            $past[] = $class;
        }
    }
    usort($upcoming, fn ($a, $b) => ($a['start_date'] ?? '') <=> ($b['start_date'] ?? ''));

    $calendar = null;
    if ($view['tab'] === 'calendar') {
        $calendar = courseClassesCalendar(array_merge($upcoming, $past), $view['year'], $view['month'], $today);
    }

    return ['total' => count($rows), 'upcoming' => $upcoming, 'past' => $past, 'calendar' => $calendar];
}

/**
 * @param list<array<string, mixed>> $classes
 * @return array{label: string, year: int, month: int, prev: array{year: int, month: int}, next: array{year: int, month: int}, firstDow: int, daysInMonth: int, todayDay: int, days: array<int, list<array<string, mixed>>>}
 */
function courseClassesCalendar(array $classes, int $year, int $month, string $today): array
{
    $days = [];
    foreach ($classes as $class) {
        if (empty($class['start_date'])) {
            continue;
        }
        $ts = (int)strtotime((string)$class['start_date']);
        if ((int)date('n', $ts) === $month && (int)date('Y', $ts) === $year) {
            $days[(int)date('j', $ts)][] = $class;
        }
    }
    ksort($days);
    foreach ($days as &$dayClasses) {
        usort($dayClasses, fn ($a, $b) => strcmp($a['class_id'], $b['class_id']));
    }
    unset($dayClasses);

    $first = mktime(0, 0, 0, $month, 1, $year);
    $todayTs = (int)strtotime($today);
    $isThisMonth = (int)date('n', $todayTs) === $month && (int)date('Y', $todayTs) === $year;

    return [
        'label' => date('F Y', $first),
        'year' => $year,
        'month' => $month,
        'prev' => $month === 1 ? ['year' => $year - 1, 'month' => 12] : ['year' => $year, 'month' => $month - 1],
        'next' => $month === 12 ? ['year' => $year + 1, 'month' => 1] : ['year' => $year, 'month' => $month + 1],
        'firstDow' => (int)date('w', $first),
        'daysInMonth' => (int)date('t', $first),
        'todayDay' => $isThisMonth ? (int)date('j', $todayTs) : 0,
        'days' => $days,
    ];
}

/**
 * @param array{total: int, upcoming: list<array<string, mixed>>, past: list<array<string, mixed>>, calendar: ?array<string, mixed>} $data
 * @param array{base: string, courseId: string, view: array{tab: string, year: int, month: int}} $ctx
 */
function courseClassesRender(array $data, array $ctx): void
{
    $base = $ctx['base'];
    $tab = $ctx['view']['tab'];
    $self = '?id=' . urlencode($ctx['courseId']) . '&tab=classes&cl_tab=';
    $statusTone = static fn (?string $status): string => match ($status ?? '') {
        'Active' => 'success',
        'Cancelled', 'Inactive' => 'danger',
        'Closed', 'Completed' => 'secondary',
        default => 'warning',
    };
    ?>
<div id="course-classes-tabs">
    <h2 class="visually-hidden">Classes</h2>
    <?php courseSubNavRender('Class views', [
        ['id' => 'cl-tab-upcoming', 'label' => 'Upcoming', 'badge' => count($data['upcoming']), 'href' => $self . 'upcoming', 'active' => $tab === 'upcoming'],
        ['id' => 'cl-tab-past', 'label' => 'Past', 'badge' => count($data['past']), 'href' => $self . 'past', 'active' => $tab === 'past'],
        ['id' => 'cl-tab-calendar', 'label' => 'Calendar', 'href' => $self . 'calendar', 'active' => $tab === 'calendar'],
    ], 'course-classes-tabs'); ?>

    <?php if ($tab === 'calendar' && $data['calendar'] !== null) :
        $cal = $data['calendar'];
        $prevHref = $self . 'calendar&cl_month=' . $cal['prev']['month'] . '&cl_year=' . $cal['prev']['year'];
        $nextHref = $self . 'calendar&cl_month=' . $cal['next']['month'] . '&cl_year=' . $cal['next']['year'];
        ?>
    <div class="d-flex justify-content-between align-items-center mb-3">
        <a id="cl-cal-prev" href="<?= htmlspecialchars($prevHref) ?>" class="btn btn-sm btn-outline-secondary" aria-label="Previous month" hx-get="<?= htmlspecialchars($prevHref) ?>" hx-target="#course-classes-tabs" hx-swap="outerHTML" hx-push-url="true"><i class="bi bi-chevron-left" aria-hidden="true"></i></a>
        <h3 class="h5 mb-0"><?= htmlspecialchars($cal['label']) ?></h3>
        <a id="cl-cal-next" href="<?= htmlspecialchars($nextHref) ?>" class="btn btn-sm btn-outline-secondary" aria-label="Next month" hx-get="<?= htmlspecialchars($nextHref) ?>" hx-target="#course-classes-tabs" hx-swap="outerHTML" hx-push-url="true"><i class="bi bi-chevron-right" aria-hidden="true"></i></a>
    </div>
    <div class="table-responsive">
        <table class="table table-bordered mb-0" style="table-layout: fixed;">
            <thead><tr><?php foreach (['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'] as $dayName) :
                ?><th scope="col" class="text-center small text-body-secondary p-2"><?= $dayName ?></th><?php
                       endforeach; ?></tr></thead>
            <tbody>
            <?php
            $day = 1;
            for ($week = 0; $week < 6 && $day <= $cal['daysInMonth']; $week++) : ?>
                <tr>
                <?php for ($dow = 0; $dow < 7; $dow++) :
                    if (($week === 0 && $dow < $cal['firstDow']) || $day > $cal['daysInMonth']) : ?>
                    <td class="bg-body-tertiary p-1" style="height: 90px;"></td>
                        <?php continue;
                    endif;
                    $isToday = $day === $cal['todayDay'];
                    $dayClasses = $cal['days'][$day] ?? []; ?>
                    <td class="p-1 align-top <?= $isToday ? 'bg-primary-subtle' : '' ?>" style="height: 90px;">
                        <div class="d-flex justify-content-between">
                            <span class="small fw-semibold <?= $isToday ? 'text-primary-emphasis' : 'text-body-secondary' ?>"><?= $day ?></span>
                            <?php if ($dayClasses) :
                                ?><span class="badge bg-secondary-subtle text-secondary-emphasis rounded-pill" style="font-size: 0.6rem;"><?= count($dayClasses) ?></span><?php
                            endif; ?>
                        </div>
                        <?php foreach (array_slice($dayClasses, 0, 2) as $class) :
                            $tone = $statusTone($class['status']); ?>
                        <a href="<?= $base ?>/class.php?id=<?= urlencode($class['class_id']) ?>" class="d-block text-decoration-none mb-1 rounded px-1 bg-<?= $tone ?>-subtle text-<?= $tone ?>-emphasis" style="font-size: 0.65rem; overflow: hidden; white-space: nowrap; text-overflow: ellipsis;" title="<?= htmlspecialchars($class['location']) ?>"><?= htmlspecialchars($class['location']) ?></a>
                        <?php endforeach; ?>
                        <?php if (count($dayClasses) > 2) :
                            ?><span class="small text-body-secondary" style="font-size: 0.6rem;">+<?= count($dayClasses) - 2 ?></span><?php
                        endif; ?>
                    </td>
                    <?php $day++;
                endfor; ?>
                </tr>
            <?php endfor; ?>
            </tbody>
        </table>
    </div>
    <?php else :
        $list = $tab === 'past' ? $data['past'] : $data['upcoming'];
        if ($list) : ?>
    <div class="card">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-sm table-hover mb-0">
                    <thead>
                        <tr>
                            <th scope="col">Item Code</th>
                            <th scope="col">Date</th>
                            <th scope="col">Location</th>
                            <th scope="col">Status</th>
                            <th scope="col">Facilitator</th>
                            <th scope="col">Enrolled</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($list as $class) :
                            $tone = $statusTone($class['status']);
                            $facilitatorLinks = array_map(
                                fn ($f) => '<a href="' . $base . '/person.php?id=' . urlencode($f['idir']) . '" class="text-decoration-none">' . htmlspecialchars($f['name']) . '</a>',
                                $class['facilitators']
                            ); ?>
                        <tr>
                            <td><?php if ($class['item_code'] !== '') :
                                ?><code class="text-body-emphasis"><?= htmlspecialchars($class['item_code']) ?></code><?php
                                else :
                                    ?><span class="text-body-secondary">—</span><?php
                                endif; ?></td>
                            <td class="text-nowrap">
                                <a href="<?= $base ?>/class.php?id=<?= urlencode($class['class_id']) ?>" class="text-decoration-none">
                                <?php if ($class['start_date']) : ?>
                                    <?= date('M j, Y', (int)strtotime($class['start_date'])) ?>
                                <?php else : ?>
                                    <span class="text-warning">TBD</span>
                                <?php endif; ?>
                                </a>
                            </td>
                            <td><?= htmlspecialchars($class['location']) ?></td>
                            <td><span class="badge bg-<?= $tone ?>-subtle text-<?= $tone ?>-emphasis"><?= htmlspecialchars($class['status'] ?? 'N/A') ?></span></td>
                            <td class="small"><?= $facilitatorLinks ? implode(', ', $facilitatorLinks) : '—' ?></td>
                            <td>
                                <?= $class['enrolled'] ?>/<?= $class['max_enroll'] ?: '?' ?>
                                <?php if ($class['waitlisted'] > 0) : ?>
                                    <small class="text-warning ms-1"><?= $class['waitlisted'] ?> wait</small>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
        <?php else : ?>
    <p class="text-body-secondary">No <?= $tab ?> classes.</p>
        <?php endif; ?>
    <?php endif; ?>
</div><!-- /#course-classes-tabs -->
    <?php
}
