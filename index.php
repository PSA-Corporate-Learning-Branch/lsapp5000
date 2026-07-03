<?php
require_once __DIR__ . '/includes/auth.php';
$page_title = 'Dashboard';
require_once __DIR__ . '/includes/db_connection.php';
require_once __DIR__ . '/includes/class_calendar.php';
require_once __DIR__ . '/includes/vacation_service.php';

requireAuth();

$isTaxHtmx = !empty($_SERVER['HTTP_HX_REQUEST']) && isset($_GET['tax']);
$isCalHtmx = !empty($_SERVER['HTTP_HX_REQUEST']) && isset($_GET['week']);
if ($isTaxHtmx || $isCalHtmx) {
    ob_start();
} else {
    require_once 'includes/header.php';
}

$base = APP_BASE_PATH;

// Active / inactive course counts
$activeCoursesCount = $db->query("SELECT COUNT(*) FROM courses WHERE status = 'Active'")->fetchColumn();
$inactiveCoursesCount = $db->query("SELECT COUNT(*) FROM courses WHERE status != 'Active'")->fetchColumn();
$hubCoursesCount = $db->query("SELECT COUNT(*) FROM courses WHERE status = 'Active' AND hub_published = 1")->fetchColumn();

// Upcoming classes (start_date >= today)
$upcomingClassesTotal = $db->query("
    SELECT COUNT(*) FROM classes WHERE start_date >= date('now')
")->fetchColumn();

// Upcoming classes in next 30 days
$upcomingClasses30 = $db->query("
    SELECT COUNT(*) FROM classes
    WHERE start_date >= date('now') AND start_date <= date('now', '+30 days')
")->fetchColumn();

// People / instructors
$peopleCount = $db->query("SELECT COUNT(*) FROM people WHERE status = 'Active'")->fetchColumn();
$instructorsCount = $db->query("SELECT COUNT(DISTINCT person_id) FROM courses_people")->fetchColumn();

// Teams with member counts and descriptions
$teamsList = $db->query("
    SELECT t.id, t.name, t.description, t.parent_team_id, COUNT(p.idir) as member_count
    FROM teams t
    LEFT JOIN people p ON p.role = t.id AND p.status = 'Active'
    WHERE t.is_branch = 1
    GROUP BY t.id
    ORDER BY t.sort_order
")->fetchAll();

// Fetch directors (including ED) for the dashboard team cards
$teamDirectorsMap = [];
$executiveDirector = null;
$dirStmt = $db->query("
    SELECT p.idir, p.name, p.preferred_name, p.last_name, p.title, p.profile_image, p.role, p.director
    FROM people p
    INNER JOIN teams t ON p.role = t.id AND t.is_branch = 1
    WHERE p.status = 'Active'
      AND (p.director IN ('Director', 'Executive Director') OR p.director LIKE 'Expanded Leadership%')
    ORDER BY p.director DESC, p.name ASC
");
foreach ($dirStmt as $d) {
    if ($d['director'] === 'Executive Director') {
        $executiveDirector = $d;
    }
    $teamDirectorsMap[$d['role']][] = $d;
}

// Topics with active course counts
$topicsList = $db->query("
    SELECT t.name, t.description, COUNT(c.course_id) as course_count
    FROM topics t
    LEFT JOIN courses c ON c.topic_id = t.id AND c.status = 'Active'
    GROUP BY t.id, t.name
    ORDER BY t.display_order, t.name
")->fetchAll();

// Audiences with active course counts
$audiencesList = $db->query("
    SELECT a.name, a.description, COUNT(c.course_id) as course_count
    FROM audiences a
    LEFT JOIN courses c ON c.audience_id = a.id AND c.status = 'Active'
    GROUP BY a.id, a.name
    ORDER BY a.display_order, a.name
")->fetchAll();

// Delivery methods with active course counts
$deliveryMethodsList = $db->query("
    SELECT dm.name, dm.description, COUNT(c.course_id) as course_count
    FROM delivery_methods dm
    LEFT JOIN courses c ON c.delivery_method_id = dm.id AND c.status = 'Active'
    GROUP BY dm.id, dm.name
    ORDER BY dm.display_order, dm.name
")->fetchAll();

// Partners with active course counts (include id for linking)
$partnersList = $db->query("
    SELECT p.id, p.name, p.description, COUNT(c.course_id) as course_count
    FROM partners p
    LEFT JOIN courses c ON c.learninghub_partner_id = p.id AND c.status = 'Active'
    WHERE p.status = 'active' AND p.name != 'Unknown'
    GROUP BY p.id, p.name
    ORDER BY course_count DESC, p.name
")->fetchAll();

// Platforms with active course counts (courses.platform stores name, not id)
$platformsList = $db->query("
    SELECT p.id, p.name, p.description, p.link, COUNT(c.course_id) as course_count
    FROM platforms p
    INNER JOIN courses c ON c.platform = p.name AND c.status = 'Active'
    GROUP BY p.id, p.name
    HAVING course_count > 0
    ORDER BY course_count DESC, p.name
")->fetchAll();

// Card counts for platform and feature sections (single query).
// moodle_courses now counts Active courses linked to the 'moodle' hosting
// platform via the courses_hosting_platforms junction (the scalar
// courses.hosting_platform column was replaced by a MULTI-select junction).
$cardCounts = $db->query("
    SELECT
        SUM(CASE WHEN hub_published = 1 AND status = 'Active' THEN 1 ELSE 0 END) as hub_courses,
        SUM(CASE WHEN platform = 'PSA Learning System' AND status = 'Active' THEN 1 ELSE 0 END) as psals_courses,
        (
            SELECT COUNT(*) FROM courses c
            WHERE c.status = 'Active'
              AND EXISTS (
                  SELECT 1 FROM courses_hosting_platforms j
                  JOIN hosting_platforms hp ON hp.id = j.hosting_platform_id
                  WHERE j.course_id = c.course_id AND hp.slug = 'moodle'
              )
        ) as moodle_courses
    FROM courses
")->fetch();
$reviewCount = (int)$db->query("SELECT COUNT(*) FROM resource_reviews")->fetchColumn();
$docsCount = (int)$db->query("SELECT COUNT(*) FROM github_docs")->fetchColumn();
$newsletterCount = 0;
try {
    $nlDb = new PDO('sqlite:' . STORAGE_DIR . 'newsletters.db');
    $newsletterCount = (int)$nlDb->query("SELECT COUNT(*) FROM newsletters")->fetchColumn();
    $nlDb = null;
} catch (\Exception $e) {
    // Newsletter DB may not exist
}

// Course team roles with assignment counts and missing counts for steward/developer
$courseTeamRoles = $db->query("
    SELECT ctr.name, ctr.description, ctr.importance, ctr.sort_order,
           COUNT(DISTINCT cp.person_id) as people_count
    FROM course_team_roles ctr
    LEFT JOIN courses_people cp ON cp.role = ctr.name
    GROUP BY ctr.id
    HAVING people_count > 0
    ORDER BY ctr.sort_order
")->fetchAll();

// Week-view calendar: determine week from ?week= param or default to current
$calWeekOffset = (int)($_GET['week'] ?? 0);
$calMonday = new DateTime('monday this week');
if ($calWeekOffset !== 0) {
    $calMonday->modify(($calWeekOffset > 0 ? '+' : '') . $calWeekOffset . ' weeks');
}
$calFriday = (clone $calMonday)->modify('+4 days');
$calWeekStart = $calMonday->format('Y-m-d');
$calWeekEnd = $calFriday->format('Y-m-d');
$calWeekDays = [];
for ($d = 0; $d < 5; $d++) {
    $calWeekDays[] = (clone $calMonday)->modify("+$d days")->format('Y-m-d');
}

$calClasses = $db->prepare("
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
$calClasses->execute([$calWeekEnd, $calWeekStart]);
$calClassRows = $calClasses->fetchAll();

$calClassesByDay = [];
foreach ($calClassRows as $c) {
    foreach (classDatesWithinRange($c['start_date'] ?? null, $c['end_date'] ?? null, $calWeekStart, $calWeekEnd) as $date) {
        $calClassesByDay[$date][] = $c;
    }
}

$calHolidays = getHolidays($db, $calWeekStart, $calWeekEnd);

$currentUser = getCurrentUser();
$calShowTimeOff = canViewTeamCalendar($db, $currentUser['idir']);
$calLeaveByPerson = [];
$calFlexByPerson = [];
$calPeople = [];
if ($calShowTimeOff) {
    $calLeaveEntriesRaw = getTeamLeaveEntries($db, $calWeekStart, $calWeekEnd);
    $calLeaveEntries = array_filter(
        $calLeaveEntriesRaw,
        fn($e) => !in_array(($e['leave_code'] ?? ''), ['PAR', 'LWOP'], true)
    );
    $calLeaveByPerson = buildLeaveCalendarData($calLeaveEntries);
    $calPeople = getCalendarPeople($db);
    foreach ($calPeople as $p) {
        if (!empty($p['flex_schedule'])) {
            foreach ($calWeekDays as $wd) {
                if (isFlexDay($wd, $p['flex_schedule'])) {
                    $calFlexByPerson[$p['idir']][$wd] = true;
                }
            }
        }
    }
}

// Facilitated classes volume — last 12 months
$fcRaw = $db->query("
    SELECT strftime('%Y-%m', c.start_date) as month, COUNT(DISTINCT c.class_id) as class_count
    FROM classes c
    JOIN classes_people cp ON cp.class_id = c.class_id
    WHERE cp.role = 'Facilitator' AND cp.ended_at IS NULL
      AND c.status IN ('Active', 'Closed')
      AND c.start_date >= date('now', '-11 months', 'start of month')
      AND c.start_date < date('now', '+1 month', 'start of month')
    GROUP BY strftime('%Y-%m', c.start_date)
    ORDER BY month
")->fetchAll();

$fcByMonth = [];
for ($i = -11; $i <= 0; $i++) {
    $m = date('Y-m', strtotime("first day of $i months"));
    $fcByMonth[$m] = 0;
}
foreach ($fcRaw as $row) {
    if (isset($fcByMonth[$row['month']])) {
        $fcByMonth[$row['month']] = (int)$row['class_count'];
    }
}
$fcMonths = array_keys($fcByMonth);
$fcValues = array_values($fcByMonth);
$fcMax = max(1, max($fcValues));
$fcNiceMax = (int)(ceil($fcMax / 10) * 10);
$fcTotal = array_sum($fcValues);

// Service request volume — last 12 months
$srRaw = $db->query("
    SELECT substr(date_requested, 1, 7) as month, COUNT(*) as request_count
    FROM classes_changes
    WHERE date_requested IS NOT NULL AND date_requested != ''
    AND date_requested >= date('now', '-11 months', 'start of month')
    AND date_requested < date('now', '+1 month', 'start of month')
    GROUP BY substr(date_requested, 1, 7)
    ORDER BY month
")->fetchAll();

$srByMonth = [];
for ($i = -11; $i <= 0; $i++) {
    $m = date('Y-m', strtotime("first day of $i months"));
    $srByMonth[$m] = 0;
}
foreach ($srRaw as $row) {
    if (isset($srByMonth[$row['month']])) {
        $srByMonth[$row['month']] = (int)$row['request_count'];
    }
}
$srMonths = array_keys($srByMonth);
$srValues = array_values($srByMonth);
$srMax = max(1, max($srValues));
$srNiceMax = (int)(ceil($srMax / 10) * 10);
$srTotal = array_sum($srValues);

// Top GitHub contributors
$topContributors = $db->query("
    SELECT idir, name, preferred_name, last_name, title, profile_image, github_handle,
           github_commits, github_prs, github_issues,
           (github_commits + github_prs + github_issues) as total_activity
    FROM people
    WHERE github_handle IS NOT NULL AND github_handle != ''
    AND github_commits + github_prs + github_issues > 0
    AND status = 'Active'
    ORDER BY total_activity DESC
    LIMIT 3
")->fetchAll(PDO::FETCH_ASSOC);

// Top course stewards
// Top people by course team role (add roles here to show on dashboard)
$topByRole = [];
$dashboardRoles = [
    'Course Steward' => ['icon' => 'bi-shield-check', 'color' => 'primary'],
    'Developer' => ['icon' => 'bi-code-slash', 'color' => 'success'],
];
$topByRoleStmt = $db->prepare("
    SELECT p.idir, p.name, p.preferred_name, p.last_name, p.title, p.profile_image,
           COUNT(*) as course_count
    FROM courses_people cp
    JOIN people p ON p.id = cp.person_id
    JOIN courses c ON cp.course_id = c.course_id
    WHERE cp.role = ? AND p.status = 'Active' AND c.status = 'Active'
    AND cp.ended_at IS NULL
    GROUP BY cp.person_id
    ORDER BY course_count DESC
    LIMIT 3
");
foreach ($dashboardRoles as $roleName => $roleMeta) {
    $topByRoleStmt->execute([$roleName]);
    $topByRole[$roleName] = $topByRoleStmt->fetchAll(PDO::FETCH_ASSOC);
}

?>

<div class="container-fluid mt-4">
    <h1 class="mb-3 text-center">Corporate Learning Branch</h1>
    <div class="row g-3 mb-3 justify-content-center">
        <div class="col-xl-4 col-md-6">
            <div class="card bg-dark-subtle">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-center small text-body-secondary mb-2">
                        <span>Global search</span>
                        <?= docInfoIcon('docs/guides/admin/search.md', 'About global search') ?>
                    </div>
                    <form method="get" action="<?= $base ?>/search.php" role="search">
                        <div class="input-group input-group-lg">
                            <span class="input-group-text border-end-0"><i class="bi bi-search text-body-secondary" aria-hidden="true"></i></span>
                            <input type="search" name="q" class="form-control border-start-0" placeholder="Search courses, people, classes&hellip;" aria-label="Search">
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
    
    <!-- Week-view calendar -->
    <?php if ($isCalHtmx) {
        ob_end_clean();
    } ?>
    <div id="week-calendar">
    <?php
    $isThisWeek = ($calWeekOffset === 0);
    $prevWeek = $calWeekOffset - 1;
    $nextWeek = $calWeekOffset + 1;
    $calWeekLabel = $calMonday->format('M j') . ' – ' . $calFriday->format('M j, Y');
    $totalClassesThisWeek = count($calClassRows);

    $awayByDay = [];
    if ($calShowTimeOff) {
        foreach ($calWeekDays as $wd) {
            $awayCount = 0;
            foreach ($calPeople as $p) {
                $hasLeave = !empty($calLeaveByPerson[$p['idir']][$wd]);
                $hasFlex = !empty($calFlexByPerson[$p['idir']][$wd]);
                if ($hasLeave || $hasFlex) {
                    $awayCount++;
                }
            }
            $awayByDay[$wd] = $awayCount;
        }
    }
    ?>
    <div class="card mb-4">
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
    <?php if ($isCalHtmx) {
        exit;
    } ?>

    <!-- People & Teams -->
    <?php
    $totalMembers = 0;
    $branchTeamCount = 0;
    foreach ($teamsList as $t) {
        if ($t['id'] === 'ExecutiveDirector') {
            continue;
        }
        $totalMembers += $t['member_count'];
        $branchTeamCount++;
    }

    // Count functions
    $totalFunctions = 0;
    try {
        $totalFunctions = (int)$db->query("SELECT COUNT(*) FROM functions")->fetchColumn();
    } catch (PDOException $e) {
        // Table may not exist
    }

    // Count collaborators (active people not on a branch team)
    $collaboratorCount = (int)$db->query("
        SELECT COUNT(*) FROM people
        WHERE status = 'Active'
        AND (role IS NULL OR role = '' OR role NOT IN (SELECT id FROM teams WHERE is_branch = 1))
    ")->fetchColumn();

    ?>

    <?php if ($executiveDirector) : ?>
    <div class="row g-3 my-3 justify-content-center">
        <div class="col-xl-4 col-md-6">
            <div class="card h-100 bg-body-tertiary">
                <div class="card-body p-4">
                    <div class="d-flex align-items-center gap-4">
                        <a href="<?= $base ?>/person.php?id=<?= urlencode($executiveDirector['idir']) ?>" class="flex-shrink-0" aria-hidden="true" tabindex="-1">
                            <?php if (!empty($executiveDirector['profile_image'])) : ?>
                                <img src="<?= $base ?>/profile-image.php?id=<?= urlencode($executiveDirector['idir']) ?>"
                                     alt="<?= htmlspecialchars(displayName($executiveDirector)) ?>"
                                     class="rounded-circle" width="96" height="96" style="object-fit: cover;">
                            <?php else : ?>
                                <?= profilePlaceholder(displayName($executiveDirector), 96) ?>
                            <?php endif; ?>
                        </a>
                        <div>
                            <span class="badge bg-secondary-subtle text-body-emphasis fs-6 mb-1">Executive Director</span>
                            <h2 class="h5 mb-0">
                                <a href="<?= $base ?>/person.php?id=<?= urlencode($executiveDirector['idir']) ?>" class="text-decoration-none"><?= htmlspecialchars(displayName($executiveDirector)) ?></a>
                            </h2>
                            <?php if ($executiveDirector['title']) : ?>
                                <div class="text-body-secondary"><?= htmlspecialchars($executiveDirector['title']) ?></div>
                            <?php endif; ?>
                            <div class="text-body-secondary small mt-1">Corporate Learning Branch</div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <div class="row g-3 mb-5">
        <?php foreach ($teamsList as $team) : ?>
            <?php if ($team['id'] === 'ExecutiveDirector') {
                continue;
            } ?>
            <?php $directors = $teamDirectorsMap[$team['id']] ?? [];
            if ($executiveDirector) {
                $directors = array_filter($directors, fn($m) => $m['idir'] !== $executiveDirector['idir']);
            }
            ?>
            <div class="col-xl-4 col-md-6">
                <div class="card h-100 bg-body-tertiary">
                    <div class="card-body py-4 px-4">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <h2 class="h5 mb-0">
                                <a href="<?= $base ?>/teams.php?team[]=<?= urlencode($team['id']) ?>" class="text-decoration-none"><?= htmlspecialchars($team['name']) ?></a>
                            </h2>
                            <span class="badge bg-primary-subtle text-primary-emphasis fs-6"><?= (int)$team['member_count'] ?> team member<?= (int)$team['member_count'] !== 1 ? 's' : '' ?></span>
                        </div>
                        <?php if (!empty($team['description'])) : ?>
                            <p class="text-body-secondary mb-2"><?= htmlspecialchars($team['description']) ?></p>
                        <?php endif; ?>
                        <?php foreach ($directors as $d) : ?>
                            <div class="d-flex align-items-center gap-2 mt-3">
                                <a href="<?= $base ?>/person.php?id=<?= urlencode($d['idir']) ?>" aria-label="<?= htmlspecialchars(displayName($d)) ?>">
                                    <?php if (!empty($d['profile_image'])) : ?>
                                        <img src="<?= $base ?>/profile-image.php?id=<?= urlencode($d['idir']) ?>"
                                             alt="<?= htmlspecialchars(displayName($d)) ?>"
                                             class="rounded-circle" width="44" height="44" style="object-fit: cover;">
                                    <?php else : ?>
                                        <?= profilePlaceholder(displayName($d), 44) ?>
                                    <?php endif; ?>
                                </a>
                                <div>
                                    <a href="<?= $base ?>/person.php?id=<?= urlencode($d['idir']) ?>" class="text-decoration-none fw-semibold small"><?= htmlspecialchars(displayName($d)) ?></a>
                                    <?php if (!empty($d['title'])) : ?>
                                        <div class="text-body-secondary" style="font-size: 0.75rem;"><?= htmlspecialchars($d['title']) ?></div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <div class="row g-3 mb-5">
        <div class="col">
            <a href="<?= $base ?>/people.php" class="card text-decoration-none h-100 border-0 bg-body-tertiary">
                <div class="card-body text-center py-3">
                    <i class="bi bi-people-fill fs-2 text-primary d-block mb-1" aria-hidden="true"></i>
                    <div class="fs-3 fw-bold text-body"><?= $totalMembers ?></div>
                    <div class="small text-body-secondary">People</div>
                </div>
            </a>
        </div>
        <div class="col">
            <a href="<?= $base ?>/teams.php" class="card text-decoration-none h-100 border-0 bg-body-tertiary">
                <div class="card-body text-center py-3">
                    <i class="bi bi-diagram-3-fill fs-2 text-primary d-block mb-1" aria-hidden="true"></i>
                    <div class="fs-3 fw-bold text-body"><?= $branchTeamCount ?></div>
                    <div class="small text-body-secondary">Teams</div>
                </div>
            </a>
        </div>
        <div class="col">
            <a href="<?= $base ?>/function-map.php" class="card text-decoration-none h-100 border-0 bg-body-tertiary">
                <div class="card-body text-center py-3">
                    <i class="bi bi-gear-wide-connected fs-2 text-primary d-block mb-1" aria-hidden="true"></i>
                    <div class="fs-3 fw-bold text-body"><?= $totalFunctions ?></div>
                    <div class="small text-body-secondary">Functions</div>
                </div>
            </a>
        </div>
        <div class="col">
            <a href="<?= $base ?>/people.php" class="card text-decoration-none h-100 border-0 bg-body-tertiary">
                <div class="card-body text-center py-3">
                    <i class="bi bi-person-plus-fill fs-2 text-primary d-block mb-1" aria-hidden="true"></i>
                    <div class="fs-3 fw-bold text-body"><?= $collaboratorCount ?></div>
                    <div class="small text-body-secondary">Collaborators</div>
                </div>
            </a>
        </div>
    </div>

    <?php
    $topPartners = $db->query("
        SELECT p.id, p.name, p.description, COUNT(c.course_id) as course_count
        FROM partners p
        JOIN courses c ON c.learninghub_partner_id = p.id AND c.status = 'Active' AND c.hub_published = 1
        WHERE p.status = 'active' AND p.name != 'Unknown' AND p.name != 'PSA Corporate Learning Branch'
        GROUP BY p.id
        ORDER BY course_count DESC
        LIMIT 4
    ")->fetchAll();
    ?>
    <?php if (!empty($topPartners)) : ?>
    <div class="card mb-5">
        <div class="card-header">
            <h3 class="h4 mb-2"><i class="bi bi-building me-1" aria-hidden="true"></i> Top 4 Corporate Learning Partners<?= docInfoIcon('docs/guides/partners.md', 'About Learning Partners') ?></h3>
            <p class="text-body-secondary mb-0">In the BC Public Service, corporate learning is a shared space. Corporate learning partners are all committed to offering learning, development and growth opportunities for all our employees.</p>
        </div>
        <div class="card-body">
            <div class="row g-3">
                <?php foreach ($topPartners as $tp) : ?>
                <div class="col-md-3">
                    <a href="<?= $base ?>/courses.php?partners[]=<?= (int)$tp['id'] ?>" class="card text-decoration-none h-100 border-0 bg-body-tertiary">
                        <div class="card-body py-3">
                            <div class="fw-semibold text-body mb-1"><?= htmlspecialchars($tp['name']) ?></div>
                            <?php if ($tp['description']) : ?>
                            <p class="small text-body-secondary mb-2"><?= htmlspecialchars(mb_strimwidth($tp['description'], 0, 100, '...')) ?></p>
                            <?php endif; ?>
                            <span class="badge bg-secondary-subtle text-body-emphasis fs-6"><?= $tp['course_count'] ?> courses</span>
                        </div>
                    </a>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <div class="card-footer">
            <?php
            $totalPartnerCount = (int)$db->query("SELECT COUNT(*) FROM partners WHERE status = 'active' AND name != 'Unknown'")->fetchColumn();
            $otherPartnerCount = $totalPartnerCount - 1 - count($topPartners); // minus CLB minus top 4
            ?>
            <a href="<?= $base ?>/partners/" class="text-decoration-none small"><i class="bi bi-building me-1" aria-hidden="true"></i>All Corporate Learning Partners <?php if ($otherPartnerCount > 0) :
                ?><span class="badge bg-secondary-subtle text-secondary-emphasis rounded-pill"><?= $otherPartnerCount ?> more</span><?php
                     endif; ?></a>
        </div>
    </div>
    <?php endif; ?>

    <!-- Course Team Roles -->
    <div class="card mb-5">
        <div class="card-header">
            <h2 class="h5 mb-0"><a href="<?= $base ?>/course_roles.php" class="text-decoration-none text-reset">Course Team Roles</a><?= docInfoIcon('docs/guides/course-team-roles.md', 'About Course Team Roles') ?></h2>
        </div>
        <div class="card-body">
            <?php
            $primaryRoles = array_filter($courseTeamRoles, fn ($r) => in_array($r['name'], ['Course Steward', 'Developer']));
            $otherRoles = array_filter($courseTeamRoles, fn ($r) => !in_array($r['name'], ['Course Steward', 'Developer']));
            ?>
            <div class="row g-3 mb-3">
                <?php foreach ($primaryRoles as $role) : ?>
                <div class="col-md-6">
                    <a href="<?= $base ?>/course_roles.php?role=<?= urlencode($role['name']) ?>" class="card bg-body-tertiary-subtle h-100 text-decoration-none text-reset">
                        <div class="card-header">
                            <h3 class="h6 mb-0"><?= htmlspecialchars($role['name']) ?> <span class="badge bg-secondary-subtle text-body-emphasis"><?= $role['people_count'] ?> courses assigned</span></h3>
                        </div>
                        <div class="card-body">
                            <?php if (!empty($role['description'])) : ?>
                                <p class="text-body-secondary mb-2"><?= htmlspecialchars($role['description']) ?></p>
                            <?php endif; ?>
                        </div>
                    </a>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php if (!empty($otherRoles)) : ?>
        <div class="card-footer">
            <a href="<?= $base ?>/course_roles.php" class="text-decoration-none small">View all roles <span class="badge bg-secondary-subtle text-secondary-emphasis rounded-pill"><?= count($otherRoles) ?> more</span></a>
        </div>
        <?php endif; ?>
    </div>

    <!-- Course Categorization -->
    <?php
    $taxonomies = [
        'audiences' => ['label' => 'Audiences', 'icon' => 'bi-people-fill', 'desc' => 'Who the courses are designed for.', 'items' => $audiencesList, 'param' => 'audiences[]', 'link' => null],
        'delivery' => ['label' => 'Delivery Methods', 'icon' => 'bi-laptop-fill', 'desc' => 'How courses are delivered to learners.', 'items' => $deliveryMethodsList, 'param' => 'delivery[]', 'link' => null],
        'platforms' => ['label' => 'Platforms', 'icon' => 'bi-grid-3x3-gap-fill', 'desc' => 'Systems and tools where courses are hosted or delivered.', 'items' => $platformsList, 'param' => 'platforms[]', 'link' => null],
        'topics' => ['label' => 'Topics', 'icon' => 'bi-diagram-3-fill', 'desc' => 'Learning topics that courses are organized under.', 'items' => $topicsList, 'param' => 'topics[]', 'link' => null],
    ];
    $activeTax = $_GET['tax'] ?? 'audiences';
    if (!isset($taxonomies[$activeTax])) {
        $activeTax = 'audiences';
    }
    if ($isTaxHtmx) {
        ob_end_clean();
    }
    ?>

    <div id="dashboard-taxonomy">
    <div class="card mb-5">
        <div class="card-header">
            <h2 class="h5 mb-0"><a href="<?= $base ?>/courses.php" class="text-decoration-none text-reset">Course Categorization</a> <span class="badge bg-secondary-subtle text-body-emphasis fs-5"><?= number_format($activeCoursesCount) ?> active courses</span><?= docInfoIcon('docs/guides/admin/taxonomy.md', 'About Course Taxonomies') ?></h2>
        </div>
        <div class="row g-0">
            <div class="col-md-3 border-end">
                <div class="nav flex-column nav-pills p-3">
                    <?php foreach ($taxonomies as $key => $tax) : ?>
                    <a href="?tax=<?= $key ?>" class="nav-link text-start <?= $key === $activeTax ? 'active' : '' ?>"
                       hx-get="?tax=<?= $key ?>" hx-target="#dashboard-taxonomy" hx-swap="outerHTML">
                        <i class="bi <?= $tax['icon'] ?> me-2" aria-hidden="true"></i><?= $tax['label'] ?>
                        <span class="badge bg-secondary-subtle text-secondary-emphasis rounded-pill ms-1"><?= count($tax['items']) ?></span>
                        <div class="small fw-normal mt-1"><?= $tax['desc'] ?></div>
                    </a>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="col-md-9">
                <div class="p-3">
                    <?php
                    $tax = $taxonomies[$activeTax];
                    ?>
                    <div class="list-group list-group-flush">
                        <?php foreach ($tax['items'] as $item) :
                            if ($tax['link']) {
                                $href = $base . '/' . $tax['link'] . (int)$item['id'];
                            } else {
                                $href = $base . '/courses.php?' . $tax['param'] . '=' . urlencode($item['name']);
                            }
                            ?>
                        <a href="<?= $href ?>" class="list-group-item list-group-item-action">
                            <div class="fw-medium"><?= htmlspecialchars($item['name']) ?> <span class="badge bg-secondary-subtle text-body-emphasis rounded-pill"><?= (int)$item['course_count'] ?></span></div>
                            <?php if (!empty($item['description'])) : ?>
                            <div class="small text-body-secondary"><?= htmlspecialchars($item['description']) ?></div>
                            <?php endif; ?>
                        </a>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
    </div>
    <?php if ($isTaxHtmx) {
        exit;
    } ?>


    <div class="row g-3 mb-5">
        <div class="col-md-4">
            <div class="card h-100">
                <div class="card-header">
                    <h3 class="h5 mb-0">Learning<strong>HUB</strong> <span class="badge bg-secondary-subtle text-body-emphasis fs-5"><?= (int)$cardCounts['hub_courses'] ?> courses</span></h3>
                </div>
                <div class="card-body">
                    <p>The PSA Corporate Learning Branch and its partners offer hundreds of courses, available to all BCPS employees. The Learning<strong>HUB</strong> is the place to see that full catalogue of corporate offerings.</p>
                    <h4 class="h6 fw-bold">Not sure where to start?</h4>
                    <p class="mb-0">Get the details on <a href="https://corporatelearning.gww.gov.bc.ca/learninghub/foundational-corporate-learning/" target="_blank">Mandatory and Foundational learning</a> for all employees and people leaders in their first year and beyond.</p>
                </div>
                <div class="card-footer">
                    <a href="https://corporatelearning.gww.gov.bc.ca/learninghub/" class="btn btn-outline-primary" target="_blank" rel="noopener">
                        <i class="bi bi-box-arrow-up-right me-1" aria-hidden="true"></i> Visit the Learning<strong>HUB</strong>
                    </a>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card h-100">
                <div class="card-header">
                    <h3 class="h5 mb-0">PSA Learning System (ELM) <span class="badge bg-secondary-subtle text-body-emphasis fs-5"><?= (int)$cardCounts['psals_courses'] ?> courses</span></h3>
                </div>
                <div class="card-body">
                    <p class="mb-0">The PSA Learning System, also known as "ELM," is the BC Gov's primary course registration system and provides a learning record for employees.</p>
                </div>
                <div class="card-footer">
                    <a href="https://learning.gov.bc.ca/CHIPSPLM/signon.html" class="btn btn-outline-primary" target="_blank" rel="noopener">
                        <i class="bi bi-box-arrow-up-right me-1" aria-hidden="true"></i> Visit PSA Learning System
                    </a>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card h-100">
                <div class="card-header">
                    <h3 class="h5 mb-0">PSA Moodle <span class="badge bg-secondary-subtle text-body-emphasis fs-5"><?= (int)$cardCounts['moodle_courses'] ?> courses</span></h3>
                </div>
                <div class="card-body">
                    <p class="mb-0">PSA Moodle is a virtual learning environment that hosts several different courses, including Curated Pathways and Micro-learning. We self-manage PSA Moodle on the BC Gov Private Cloud and it is fully integrated with PSA Learning System (ELM) via Datamart API endpoints.</p>
                </div>
                <div class="card-footer">
                    <a href="https://learning.gww.gov.bc.ca/login/index.php" class="btn btn-outline-primary" target="_blank" rel="noopener">
                        <i class="bi bi-box-arrow-up-right me-1" aria-hidden="true"></i> Visit PSA Moodle
                    </a>
                </div>
            </div>
        </div>
    </div>

    <div class="card mb-5">
        <div class="card-header">
            <h2 class="h5 mb-0">LSApp Features</h2>
        </div>
        <div class="card-body">
            <div class="row g-3">
                <div class="col-md-4">
                    <div class="card h-100 bg-body-tertiary-subtle">
                        <div class="card-header">
                            <h3 class="h6 mb-0"><i class="bi bi-envelope me-1" aria-hidden="true"></i> Emailer <span class="badge bg-secondary-subtle text-body-emphasis fs-6"><?= $newsletterCount ?> newsletters</span></h3>
                        </div>
                        <div class="card-body">
                            <p class="small text-body-secondary mb-0">Newsletter campaigns, subscriber management, and automated email notifications via CHES.</p>
                        </div>
                        <div class="card-footer">
                            <a href="<?= $base ?>/newsletters/" class="small text-decoration-none">Manage newsletters and campaigns</a>
                        </div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="card h-100 bg-body-tertiary-subtle">
                        <div class="card-header">
                            <h3 class="h6 mb-0"><i class="bi bi-clipboard-check me-1" aria-hidden="true"></i> Resource Reviews <span class="badge bg-secondary-subtle text-body-emphasis fs-6"><?= $reviewCount ?> reviews</span></h3>
                        </div>
                        <div class="card-body">
                            <p class="small text-body-secondary mb-0">Evaluate learning resources against the BCPS Corporate Learning Framework principles.</p>
                        </div>
                        <div class="card-footer">
                            <a href="<?= RESOURCE_REVIEW_BASE_PATH ?>/" class="small text-decoration-none">Create or view resource reviews</a>
                        </div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="card h-100 bg-body-tertiary-subtle">
                        <div class="card-header">
                            <h3 class="h6 mb-0"><i class="bi bi-file-earmark-text me-1" aria-hidden="true"></i> Documentation <span class="badge bg-secondary-subtle text-body-emphasis fs-6"><?= $docsCount ?> docs</span></h3>
                        </div>
                        <div class="card-body">
                            <p class="small text-body-secondary mb-0">Guides, technical reference, and assessment documents for CLB tools and systems.</p>
                        </div>
                        <div class="card-footer">
                            <a href="<?= $base ?>/documentation/" class="small text-decoration-none">Browse documentation</a>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Top Facilitators -->
    <?php
    $topFacilitators = $db->query("
        SELECT p.idir, COUNT(DISTINCT cp.class_id) AS class_count
        FROM classes_people cp
        JOIN people p ON p.id = cp.person_id
        JOIN classes c ON c.class_id = cp.class_id
        WHERE cp.role = 'Facilitator'
          AND cp.ended_at IS NULL
          AND c.status IN ('Active', 'Closed')
          AND c.start_date >= date('now', '-12 months')
        GROUP BY p.idir
        ORDER BY class_count DESC
        LIMIT 3
    ")->fetchAll(PDO::FETCH_ASSOC);

    $topFacil = [];
    foreach ($topFacilitators as $row) {
        $topFacil[$row['idir']] = (int)$row['class_count'];
    }

    $topFacilPeople = [];
    if (!empty($topFacil)) {
        $idirList = array_keys($topFacil);
        $ph = implode(',', array_fill(0, count($idirList), '?'));
        $pfStmt = $db->prepare("SELECT idir, name, preferred_name, last_name, title, profile_image FROM people WHERE idir IN ($ph)");
        $pfStmt->execute($idirList);
        foreach ($pfStmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $topFacilPeople[$p['idir']] = $p;
        }
    }
    ?>
    <?php
    $topAdmins = $db->query("
        SELECT p.idir AS completed_by_idir, COUNT(*) as request_count
        FROM classes_changes cc
        JOIN people p ON p.id = cc.completed_by_person_id
        WHERE cc.completed_by_person_id IS NOT NULL
        AND cc.date_requested >= date('now', '-12 months')
        GROUP BY p.idir
        ORDER BY request_count DESC
        LIMIT 3
    ")->fetchAll(PDO::FETCH_ASSOC);

    $topAdminPeople = [];
    if (!empty($topAdmins)) {
        $adminIdirs = array_column($topAdmins, 'completed_by_idir');
        $ph = implode(',', array_fill(0, count($adminIdirs), '?'));
        $paStmt = $db->prepare("SELECT idir, name, preferred_name, last_name, title, profile_image FROM people WHERE idir IN ($ph)");
        $paStmt->execute($adminIdirs);
        foreach ($paStmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $topAdminPeople[$p['idir']] = $p;
        }
    }

    // Shared line chart helper
    function renderLineChart(array $months, array $values, int $niceMax, int $total, string $label, string $unit): void
    {
        $lW = 400;
        $lH = 160;
        $lML = 36;
        $lMR = 8;
        $lMT = 14;
        $lMB = 30;
        $lSvgW = $lW + $lML + $lMR;
        $lSvgH = $lH + $lMT + $lMB;
        $lCount = count($values);
        ?>
        <svg viewBox="0 0 <?= $lSvgW ?> <?= $lSvgH ?>" class="w-100"
             role="img" aria-label="Line chart of <?= $label ?>. Total: <?= number_format($total) ?> <?= $unit ?> over 12 months.">
            <?php for ($g = 0; $g <= 4; $g++) :
                $yVal = ($niceMax / 4) * $g;
                $yPos = $lMT + $lH - ($lH * ($yVal / $niceMax));
                ?>
            <line x1="<?= $lML ?>" y1="<?= $yPos ?>" x2="<?= $lML + $lW ?>" y2="<?= $yPos ?>"
                  stroke="currentColor" stroke-opacity="0.1" />
            <text x="<?= $lML - 4 ?>" y="<?= $yPos + 4 ?>" text-anchor="end"
                  fill="currentColor" font-size="9" opacity="0.5"><?= number_format($yVal) ?></text>
            <?php endfor; ?>

            <path d="<?php
                $points = [];
            foreach ($values as $idx => $val) {
                $x = $lML + ($lCount > 1 ? $idx / ($lCount - 1) * $lW : $lW / 2);
                $y = $lMT + $lH - ($niceMax > 0 ? ($val / $niceMax) * $lH : 0);
                $points[] = round($x) . ',' . round($y);
            }
                echo 'M' . $points[0];
            for ($i = 1; $i < count($points); $i++) {
                echo ' L' . $points[$i];
            }
                echo ' L' . round($lML + $lW) . ',' . round($lMT + $lH);
                echo ' L' . round($lML) . ',' . round($lMT + $lH) . ' Z';
            ?>" fill="var(--bs-primary)" fill-opacity="0.1" />

            <polyline points="<?= implode(' ', $points) ?>"
                      fill="none" stroke="var(--bs-primary)" stroke-width="2" stroke-linejoin="round" />

            <?php foreach ($values as $idx => $val) :
                $x = $lML + ($lCount > 1 ? $idx / ($lCount - 1) * $lW : $lW / 2);
                $y = $lMT + $lH - ($niceMax > 0 ? ($val / $niceMax) * $lH : 0);
                $monthLabel = date('M', strtotime($months[$idx] . '-01'));
                $isCurrentMonth = ($months[$idx] === date('Y-m'));
                ?>
            <circle cx="<?= round($x) ?>" cy="<?= round($y) ?>" r="3"
                    fill="var(--bs-primary)" opacity="<?= $isCurrentMonth ? '1' : '0.6' ?>">
                <title><?= date('M Y', strtotime($months[$idx] . '-01')) ?>: <?= $val ?> <?= $unit ?></title>
            </circle>
                <?php if ($val > 0) : ?>
            <text x="<?= round($x) ?>" y="<?= round($y) - 7 ?>" text-anchor="middle"
                  fill="currentColor" font-size="8" opacity="0.7"><?= $val ?></text>
                <?php endif; ?>
            <text x="<?= round($x) ?>" y="<?= $lMT + $lH + 11 ?>" text-anchor="middle"
                  fill="currentColor" font-size="8"
                  opacity="<?= $isCurrentMonth ? '0.9' : '0.5' ?>"
                  font-weight="<?= $isCurrentMonth ? 'bold' : 'normal' ?>"><?= substr($monthLabel, 0, 1) ?></text>
                <?php if ($idx === 0 || date('Y', strtotime($months[$idx] . '-01')) !== date('Y', strtotime($months[$idx - 1] . '-01'))) : ?>
            <text x="<?= round($x) ?>" y="<?= $lMT + $lH + 22 ?>" text-anchor="middle"
                  fill="currentColor" font-size="8" opacity="0.4"><?= date('Y', strtotime($months[$idx] . '-01')) ?></text>
                <?php endif; ?>
            <?php endforeach; ?>
        </svg>
        <?php
    }
    ?>

    <!-- Facilitators / Administrators side-by-side -->
    <div class="row g-3 mb-5">
        <!-- Facilitators column -->
        <div class="col-lg-6">
            <?php if (!empty($topFacil)) : ?>
            <div class="card mb-3">
                <div class="card-header">
                    <h2 class="h6 mb-0">Top Facilitators <span class="text-body-secondary small fw-normal">(12 months)</span><?= docInfoIcon('docs/guides/analytics-and-reports.md', 'About analytics and reports') ?></h2>
                </div>
                <div class="card-body">
                    <div class="row g-3">
                    <?php $rank = 0; foreach ($topFacil as $fIdir => $fCount) :
                        $rank++;
                        $fp = $topFacilPeople[$fIdir] ?? null;
                        if (!$fp) {
                            continue;
                        }
                        $medalColor = match ($rank) {
                            1 => 'warning', 2 => 'secondary', 3 => 'danger', default => 'body-secondary'
                        };
    ?>
                    <div class="col">
                        <a href="<?= $base ?>/person.php?id=<?= urlencode($fIdir) ?>" class="card text-decoration-none h-100 border-0 bg-body-tertiary">
                            <div class="card-body text-center py-3 d-flex flex-column align-items-center justify-content-end">
                                <?php if ($rank <= 3) : ?>
                                    <div class="rounded-circle bg-<?= $medalColor ?>-subtle text-<?= $medalColor ?>-emphasis d-inline-flex align-items-center justify-content-center fw-bold mb-1" style="width: 2rem; height: 2rem;"><?= $rank ?><sup class="ms-0" style="font-size: 0.55em;"><?= match ($rank) {
                                        1 => 'st', 2 => 'nd', 3 => 'rd', default => 'th'
                                                                  } ?></sup></div>
                                <?php endif; ?>
                                <?php if (!empty($fp['profile_image'])) : ?>
                                    <img src="<?= $base ?>/profile-image.php?id=<?= urlencode($fIdir) ?>" alt="" class="rounded-circle mb-1" width="48" height="48" style="object-fit: cover;">
                                <?php else : ?>
                                    <div class="mb-1"><?= profilePlaceholder(displayName($fp), 48) ?></div>
                                <?php endif; ?>
                                <div class="fw-semibold text-body small"><?= htmlspecialchars(displayName($fp)) ?></div>
                                <div class="mt-1">
                                    <span class="badge bg-primary-subtle text-primary-emphasis rounded-pill"><?= $fCount ?></span>
                                    <span class="text-body-secondary small">classes</span>
                                </div>
                            </div>
                        </a>
                    </div>
                    <?php endforeach; ?>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <?php if ($fcTotal > 0) : ?>
            <div class="card">
                <div class="card-header">
                    <h2 class="h6 mb-0"><i class="bi bi-graph-up me-1" aria-hidden="true"></i> Classes Facilitated <span class="text-body-secondary small fw-normal">(<?= number_format($fcTotal) ?>)</span><?= docInfoIcon('docs/guides/analytics-and-reports.md', 'About analytics and reports') ?></h2>
                </div>
                <div class="card-body">
                    <?php renderLineChart($fcMonths, $fcValues, $fcNiceMax, $fcTotal, 'classes facilitated', 'classes'); ?>
                </div>
            </div>
            <?php endif; ?>
        </div>

        <!-- Administrators column -->
        <div class="col-lg-6">
            <?php if (!empty($topAdmins)) : ?>
            <div class="card mb-3">
                <div class="card-header">
                    <h2 class="h6 mb-0">Top Administrators <span class="text-body-secondary small fw-normal">(12 months)</span><?= docInfoIcon('docs/guides/analytics-and-reports.md', 'About analytics and reports') ?></h2>
                </div>
                <div class="card-body">
                    <div class="row g-3">
                    <?php $rank = 0; foreach ($topAdmins as $admin) :
                        $rank++;
                        $aIdir = $admin['completed_by_idir'];
                        $aCount = (int)$admin['request_count'];
                        $ap = $topAdminPeople[$aIdir] ?? null;
                        if (!$ap) {
                            continue;
                        }
                        $medalColor = match ($rank) {
                            1 => 'warning', 2 => 'secondary', 3 => 'danger', default => 'body-secondary'
                        };
    ?>
                    <div class="col">
                        <a href="<?= $base ?>/person.php?id=<?= urlencode($aIdir) ?>" class="card text-decoration-none h-100 border-0 bg-body-tertiary">
                            <div class="card-body text-center py-3 d-flex flex-column align-items-center justify-content-end">
                                <?php if ($rank <= 3) : ?>
                                    <div class="rounded-circle bg-<?= $medalColor ?>-subtle text-<?= $medalColor ?>-emphasis d-inline-flex align-items-center justify-content-center fw-bold mb-1" style="width: 2rem; height: 2rem;"><?= $rank ?><sup class="ms-0" style="font-size: 0.55em;"><?= match ($rank) {
                                        1 => 'st', 2 => 'nd', 3 => 'rd', default => 'th'
                                                                  } ?></sup></div>
                                <?php endif; ?>
                                <?php if (!empty($ap['profile_image'])) : ?>
                                    <img src="<?= $base ?>/profile-image.php?id=<?= urlencode($aIdir) ?>" alt="" class="rounded-circle mb-1" width="48" height="48" style="object-fit: cover;">
                                <?php else : ?>
                                    <div class="mb-1"><?= profilePlaceholder(displayName($ap), 48) ?></div>
                                <?php endif; ?>
                                <div class="fw-semibold text-body small"><?= htmlspecialchars(displayName($ap)) ?></div>
                                <div class="mt-1">
                                    <span class="badge bg-primary-subtle text-primary-emphasis rounded-pill"><?= $aCount ?></span>
                                    <span class="text-body-secondary small">requests</span>
                                </div>
                            </div>
                        </a>
                    </div>
                    <?php endforeach; ?>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <?php if ($srTotal > 0) : ?>
            <div class="card">
                <div class="card-header">
                    <h2 class="h6 mb-0"><i class="bi bi-graph-up me-1" aria-hidden="true"></i> Service Requests <span class="text-body-secondary small fw-normal">(<?= number_format($srTotal) ?>)</span><?= docInfoIcon('docs/guides/analytics-and-reports.md', 'About analytics and reports') ?></h2>
                </div>
                <div class="card-body">
                    <?php renderLineChart($srMonths, $srValues, $srNiceMax, $srTotal, 'service requests', 'requests'); ?>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Top Contributors / Top by Course Team Role -->
    <?php
    $hasAnyTop = !empty($topContributors);
    foreach ($topByRole as $rt) {
        if (!empty($rt)) {
            $hasAnyTop = true;
            break;
        }
    }
    ?>
    <?php if ($hasAnyTop) : ?>
    <div class="row g-3 mb-5">
        <?php if (!empty($topContributors)) : ?>
        <div class="col-lg-6">
            <div class="card">
                <div class="card-header">
                    <h2 class="h6 mb-0"><i class="bi bi-github me-1" aria-hidden="true"></i> Top Contributors <span class="text-body-secondary small fw-normal">(all time)</span><?= docInfoIcon('docs/guides/analytics-and-reports.md', 'About analytics and reports') ?></h2>
                </div>
                <div class="card-body">
                    <div class="row g-3">
                    <?php $rank = 0; foreach ($topContributors as $contrib) :
                        $rank++;
                        $medalColor = match ($rank) {
                            1 => 'warning', 2 => 'secondary', 3 => 'danger', default => 'body-secondary'
                        };
    ?>
                    <div class="col">
                        <a href="<?= $base ?>/person.php?id=<?= urlencode($contrib['idir']) ?>" class="card text-decoration-none h-100 border-0 bg-body-tertiary">
                            <div class="card-body text-center py-3 d-flex flex-column align-items-center justify-content-end">
                                <div class="rounded-circle bg-<?= $medalColor ?>-subtle text-<?= $medalColor ?>-emphasis d-inline-flex align-items-center justify-content-center fw-bold mb-1" style="width: 2rem; height: 2rem;"><?= $rank ?><sup class="ms-0" style="font-size: 0.55em;"><?= match ($rank) {
                                    1 => 'st', 2 => 'nd', 3 => 'rd', default => 'th'
                                                              } ?></sup></div>
                                <?php if (!empty($contrib['profile_image'])) : ?>
                                    <img src="<?= $base ?>/profile-image.php?id=<?= urlencode($contrib['idir']) ?>" alt="" class="rounded-circle mb-1" width="48" height="48" style="object-fit: cover;">
                                <?php else : ?>
                                    <div class="mb-1"><?= profilePlaceholder(displayName($contrib), 48) ?></div>
                                <?php endif; ?>
                                <div class="fw-semibold text-body small"><?= htmlspecialchars(displayName($contrib)) ?></div>
                                <div class="text-body-secondary small mt-1">
                                    <?= number_format($contrib['github_commits']) ?> commits &middot;
                                    <?= number_format($contrib['github_prs']) ?> PRs &middot;
                                    <?= number_format($contrib['github_issues']) ?> issues
                                </div>
                            </div>
                        </a>
                    </div>
                    <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <!-- Top by Course Team Role -->
        <?php foreach ($topByRole as $roleName => $roleTop) :
            if (empty($roleTop)) {
                continue;
            }
            $rm = $dashboardRoles[$roleName];
            ?>
        <div class="col-lg-6">
            <div class="card mb-3">
                <div class="card-header">
                    <h2 class="h6 mb-0"><i class="bi <?= $rm['icon'] ?> me-1" aria-hidden="true"></i> Top <?= htmlspecialchars($roleName) ?>s<?= docInfoIcon('docs/guides/course-team-roles.md', 'About Course Team Roles') ?></h2>
                </div>
                <div class="card-body">
                    <div class="row g-3">
                    <?php $rank = 0; foreach ($roleTop as $person) :
                        $rank++;
                        $medalColor = match ($rank) {
                            1 => 'warning', 2 => 'secondary', 3 => 'danger', default => 'body-secondary'
                        };
    ?>
                    <div class="col">
                        <a href="<?= $base ?>/person.php?id=<?= urlencode($person['idir']) ?>" class="card text-decoration-none h-100 border-0 bg-body-tertiary">
                            <div class="card-body text-center py-3 d-flex flex-column align-items-center justify-content-end">
                                <div class="rounded-circle bg-<?= $medalColor ?>-subtle text-<?= $medalColor ?>-emphasis d-inline-flex align-items-center justify-content-center fw-bold mb-1" style="width: 2rem; height: 2rem;"><?= $rank ?><sup class="ms-0" style="font-size: 0.55em;"><?= match ($rank) {
                                    1 => 'st', 2 => 'nd', 3 => 'rd', default => 'th'
                                                              } ?></sup></div>
                                <?php if (!empty($person['profile_image'])) : ?>
                                    <img src="<?= $base ?>/profile-image.php?id=<?= urlencode($person['idir']) ?>" alt="" class="rounded-circle mb-1" width="48" height="48" style="object-fit: cover;">
                                <?php else : ?>
                                    <div class="mb-1"><?= profilePlaceholder(displayName($person), 48) ?></div>
                                <?php endif; ?>
                                <div class="fw-semibold text-body small"><?= htmlspecialchars(displayName($person)) ?></div>
                                <div class="mt-1">
                                    <span class="badge bg-<?= $rm['color'] ?>-subtle text-<?= $rm['color'] ?>-emphasis rounded-pill"><?= $person['course_count'] ?></span>
                                    <span class="text-body-secondary small">courses</span>
                                </div>
                            </div>
                        </a>
                    </div>
                    <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

</div>

<?php require_once 'includes/footer.php'; ?>
