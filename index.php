<?php
require_once __DIR__ . '/includes/auth.php';
$page_title = 'Dashboard';
require_once __DIR__ . '/includes/db_connection.php';

requireAuth();
require_once 'includes/header.php';

$base = APP_BASE_PATH;

// Active / inactive course counts
$activeCoursesCount = $db->query("SELECT COUNT(*) FROM courses WHERE Status = 'Active'")->fetchColumn();
$inactiveCoursesCount = $db->query("SELECT COUNT(*) FROM courses WHERE Status != 'Active'")->fetchColumn();
$hubCoursesCount = $db->query("SELECT COUNT(*) FROM courses WHERE Status = 'Active' AND HUBInclude = 'Yes'")->fetchColumn();

// Upcoming classes (StartDate >= today)
$upcomingClassesTotal = $db->query("
    SELECT COUNT(*) FROM classes WHERE StartDate >= date('now')
")->fetchColumn();

// Upcoming classes in next 30 days
$upcomingClasses30 = $db->query("
    SELECT COUNT(*) FROM classes
    WHERE StartDate >= date('now') AND StartDate <= date('now', '+30 days')
")->fetchColumn();

// People / instructors
$peopleCount = $db->query("SELECT COUNT(*) FROM people WHERE Status = 'Active'")->fetchColumn();
$instructorsCount = $db->query("SELECT COUNT(DISTINCT IDIR) FROM courses_people")->fetchColumn();

// Teams with member counts and descriptions
$teamsList = $db->query("
    SELECT t.id, t.name, t.description, t.parent_team_id, COUNT(p.IDIR) as member_count
    FROM teams t
    LEFT JOIN people p ON p.Role = t.id AND p.Status = 'Active'
    WHERE t.is_branch = 1
    GROUP BY t.id
    ORDER BY t.sort_order
")->fetchAll();

// Fetch team members with profile images for the dashboard avatar grid
$teamMembersMap = [];
$membersStmt = $db->query("
    SELECT p.IDIR, p.Name, p.preferred_name, p.last_name, p.Title, p.profile_image, p.Role, p.Director
    FROM people p
    INNER JOIN teams t ON p.Role = t.id AND t.is_branch = 1
    WHERE p.Status = 'Active'
    ORDER BY p.Director DESC, p.Name ASC
");
foreach ($membersStmt as $member) {
    $teamMembersMap[$member['Role']][] = $member;
}

// Topics with active course counts
$topicsList = $db->query("
    SELECT t.name, t.description, COUNT(c.CourseID) as course_count
    FROM topics t
    LEFT JOIN courses c ON c.topic_id = t.id AND c.Status = 'Active'
    GROUP BY t.id, t.name
    ORDER BY t.display_order, t.name
")->fetchAll();

// Audiences with active course counts
$audiencesList = $db->query("
    SELECT a.name, a.description, COUNT(c.CourseID) as course_count
    FROM audiences a
    LEFT JOIN courses c ON c.audience_id = a.id AND c.Status = 'Active'
    GROUP BY a.id, a.name
    ORDER BY a.display_order, a.name
")->fetchAll();

// Delivery methods with active course counts
$deliveryMethodsList = $db->query("
    SELECT dm.name, dm.description, COUNT(c.CourseID) as course_count
    FROM delivery_methods dm
    LEFT JOIN courses c ON c.delivery_method_id = dm.id AND c.Status = 'Active'
    GROUP BY dm.id, dm.name
    ORDER BY dm.display_order, dm.name
")->fetchAll();

// Partners with active course counts (include id for linking)
$partnersList = $db->query("
    SELECT p.id, p.name, p.description, COUNT(c.CourseID) as course_count
    FROM partners p
    LEFT JOIN courses c ON c.LearningHubPartner = p.id AND c.Status = 'Active'
    WHERE p.status = 'active' AND p.name != 'Unknown'
    GROUP BY p.id, p.name
    ORDER BY course_count DESC, p.name
")->fetchAll();

// Platforms with active course counts (courses.Platform stores name, not id)
$platformsList = $db->query("
    SELECT p.id, p.name, p.description, p.link, COUNT(c.CourseID) as course_count
    FROM platforms p
    INNER JOIN courses c ON c.Platform = p.name AND c.Status = 'Active'
    GROUP BY p.id, p.name
    HAVING course_count > 0
    ORDER BY course_count DESC, p.name
")->fetchAll();

// Enrolment over time — last 12 months (including current month)
$enrolmentRaw = $db->query("
    SELECT strftime('%Y-%m', StartDate) as month,
           SUM(COALESCE(Enrolled, 0)) as total_enrolled,
           COUNT(*) as class_count
    FROM classes
    WHERE StartDate >= date('now', '-11 months', 'start of month')
      AND StartDate < date('now', '+1 month', 'start of month')
    GROUP BY strftime('%Y-%m', StartDate)
    ORDER BY month
")->fetchAll();

$enrolmentByMonth = [];
for ($i = -11; $i <= 0; $i++) {
    $m = date('Y-m', strtotime("first day of $i months"));
    $enrolmentByMonth[$m] = 0;
}
foreach ($enrolmentRaw as $row) {
    if (isset($enrolmentByMonth[$row['month']])) {
        $enrolmentByMonth[$row['month']] = (int)$row['total_enrolled'];
    }
}
$enrolmentMonths = array_keys($enrolmentByMonth);
$enrolmentValues = array_values($enrolmentByMonth);
$enrolmentMax = max(1, max($enrolmentValues));
$enrolmentNiceMax = ceil($enrolmentMax / 10) * 10;

// Upcoming classes list (next 2 days, extending over weekends)
$dayOfWeek = date('w');
$daysToAdd = 2;
if ($dayOfWeek >= 4) {
    $daysToAdd = 2 + (7 - $dayOfWeek + 1);
}

$upcomingClasses = $db->query("
    SELECT cl.ClassID, cl.CourseName, cl.StartDate, cl.StartTime,
           cl.VenueName, cl.VenueCity
    FROM classes cl
    WHERE cl.StartDate > date('now')
    AND cl.StartDate <= date('now', '+" . $daysToAdd . " days')
    ORDER BY cl.StartDate ASC
    LIMIT 10
")->fetchAll();

// Facilitated classes volume — last 12 months
$fcRaw = $db->query("
    SELECT strftime('%Y-%m', StartDate) as month, COUNT(*) as class_count
    FROM classes
    WHERE Facilitating IS NOT NULL AND Facilitating != ''
    AND Status IN ('Active', 'Closed')
    AND StartDate >= date('now', '-11 months', 'start of month')
    AND StartDate < date('now', '+1 month', 'start of month')
    GROUP BY strftime('%Y-%m', StartDate)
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
    SELECT substr(DateRequested, 1, 7) as month, COUNT(*) as request_count
    FROM classes_changes
    WHERE DateRequested IS NOT NULL AND DateRequested != ''
    AND DateRequested >= date('now', '-11 months', 'start of month')
    AND DateRequested < date('now', '+1 month', 'start of month')
    GROUP BY substr(DateRequested, 1, 7)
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
    SELECT IDIR, Name, preferred_name, last_name, Title, profile_image, github_handle,
           github_commits, github_prs, github_issues,
           (github_commits + github_prs + github_issues) as total_activity
    FROM people
    WHERE github_handle IS NOT NULL AND github_handle != ''
    AND github_commits + github_prs + github_issues > 0
    AND Status = 'Active'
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
    SELECT cp.IDIR, p.Name, p.preferred_name, p.last_name, p.Title, p.profile_image,
           COUNT(*) as course_count
    FROM courses_people cp
    JOIN people p ON cp.IDIR = p.IDIR
    JOIN courses c ON cp.CourseID = c.CourseID
    WHERE cp.Role = ? AND p.Status = 'Active' AND c.Status = 'Active'
    AND cp.Date = (SELECT MAX(cp2.Date) FROM courses_people cp2 WHERE cp2.CourseID = cp.CourseID AND cp2.Role = cp.Role)
    GROUP BY cp.IDIR
    ORDER BY course_count DESC
    LIMIT 3
");
foreach ($dashboardRoles as $roleName => $roleMeta) {
    $topByRoleStmt->execute([$roleName]);
    $topByRole[$roleName] = $topByRoleStmt->fetchAll(PDO::FETCH_ASSOC);
}

// Recent classes (last 7 days)
$recentClasses = $db->query("
    SELECT cl.ClassID, cl.CourseName, cl.StartDate, cl.StartTime,
           cl.VenueName, cl.VenueCity
    FROM classes cl
    WHERE cl.StartDate >= date('now', '-7 days')
    AND cl.StartDate <= date('now')
    ORDER BY cl.StartDate DESC
    LIMIT 5
")->fetchAll();
?>

<div class="container-fluid mt-4">
    <h1 class="mb-3 text-center">Corporate Learning Branch</h1>
    <form method="get" action="<?= $base ?>/search.php" role="search" class="mb-4 mx-auto" style="max-width: 600px;">
        <div class="input-group input-group-lg">
            <span class="input-group-text bg-body-tertiary border-end-0"><i class="bi bi-search text-body-secondary" aria-hidden="true"></i></span>
            <input type="search" name="q" class="form-control border-start-0 bg-body-tertiary" placeholder="Search courses, people, classes&hellip;" aria-label="Search">
        </div>
    </form>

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
        WHERE Status = 'Active'
        AND (Role IS NULL OR Role = '' OR Role NOT IN (SELECT id FROM teams WHERE is_branch = 1))
    ")->fetchColumn();

    // Find the Executive Director across all teams
    $executiveDirector = null;
    foreach ($teamMembersMap as $teamId => $members) {
        foreach ($members as $m) {
            if (($m['Director'] ?? '') === 'Executive Director') {
                $executiveDirector = $m;
                break 2;
            }
        }
    }
    ?>

    <?php if ($executiveDirector) : ?>
    <div class="row g-3 mb-3 justify-content-center">
        <div class="col-xl-4 col-md-6">
            <div class="card h-100 bg-body-tertiary">
                <div class="card-body p-4">
                    <div class="d-flex align-items-center gap-4">
                        <a href="<?= $base ?>/person.php?id=<?= urlencode($executiveDirector['IDIR']) ?>" class="flex-shrink-0" aria-hidden="true" tabindex="-1">
                            <?php if (!empty($executiveDirector['profile_image'])) : ?>
                                <img src="<?= $base ?>/profile-image.php?id=<?= urlencode($executiveDirector['IDIR']) ?>"
                                     alt="<?= htmlspecialchars(displayName($executiveDirector)) ?>"
                                     class="rounded-circle" width="96" height="96" style="object-fit: cover;">
                            <?php else : ?>
                                <?= profilePlaceholder(displayName($executiveDirector), 96) ?>
                            <?php endif; ?>
                        </a>
                        <div>
                            <span class="badge bg-primary-subtle text-primary-emphasis mb-1">Executive Director</span>
                            <h2 class="h5 mb-0">
                                <a href="<?= $base ?>/person.php?id=<?= urlencode($executiveDirector['IDIR']) ?>" class="text-decoration-none"><?= htmlspecialchars(displayName($executiveDirector)) ?></a>
                            </h2>
                            <?php if ($executiveDirector['Title']) : ?>
                                <div class="text-body-secondary"><?= htmlspecialchars($executiveDirector['Title']) ?></div>
                            <?php endif; ?>
                            <div class="text-body-secondary small mt-1">Corporate Learning Branch</div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <div class="row g-3 mb-4">
        <?php foreach ($teamsList as $team) : ?>
            <?php if ($team['id'] === 'ExecutiveDirector') {
                continue;
            } ?>
            <?php $members = $teamMembersMap[$team['id']] ?? [];
            // Exclude the ED from the team card — they're shown above
            if ($executiveDirector) {
                $members = array_filter($members, fn($m) => $m['IDIR'] !== $executiveDirector['IDIR']);
            }
            ?>
            <div class="col-xl-4 col-md-6">
                <div class="card h-100 bg-body-tertiary">
                    <div class="card-body py-4 px-4">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <h3 class="h5 mb-0">
                                <a href="<?= $base ?>/teams.php?team[]=<?= urlencode($team['id']) ?>" class="text-decoration-none"><?= htmlspecialchars($team['name']) ?></a>
                            </h3>
                        </div>
                        <?php if (!empty($team['description'])) : ?>
                            <p class="text-body-secondary mb-2"><?= htmlspecialchars($team['description']) ?></p>
                        <?php endif; ?>
                        <?php if (!empty($members)) :
                            $directors = array_filter($members, fn($m) => !empty($m['Director']));
                            $others = array_filter($members, fn($m) => empty($m['Director']));
                            ?>
                            <?php foreach ($directors as $d) : ?>
                                <div class="d-flex align-items-center gap-2 mt-3">
                                    <a href="<?= $base ?>/person.php?id=<?= urlencode($d['IDIR']) ?>" aria-label="<?= htmlspecialchars(displayName($d)) ?>">
                                        <?php if (!empty($d['profile_image'])) : ?>
                                            <img src="<?= $base ?>/profile-image.php?id=<?= urlencode($d['IDIR']) ?>"
                                                 alt="<?= htmlspecialchars(displayName($d)) ?>"
                                                 class="rounded-circle" width="44" height="44" style="object-fit: cover;">
                                        <?php else : ?>
                                            <?= profilePlaceholder(displayName($d), 44) ?>
                                        <?php endif; ?>
                                    </a>
                                    <div>
                                        <a href="<?= $base ?>/person.php?id=<?= urlencode($d['IDIR']) ?>" class="text-decoration-none fw-semibold small"><?= htmlspecialchars(displayName($d)) ?></a>
                                        <?php if (!empty($d['Title'])) : ?>
                                            <div class="text-body-secondary" style="font-size: 0.75rem;"><?= htmlspecialchars($d['Title']) ?></div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                            <?php if (!empty($others)) : ?>
                                <div class="d-flex flex-wrap gap-1 mt-3">
                                    <?php foreach ($others as $m) : ?>
                                        <a href="<?= $base ?>/person.php?id=<?= urlencode($m['IDIR']) ?>"
                                           aria-label="<?= htmlspecialchars(displayName($m)) ?>"
                                           data-bs-toggle="tooltip" data-bs-html="true"
                                           title="<?= htmlspecialchars(displayName($m)) ?><?= !empty($m['Title']) ? ' — ' . htmlspecialchars($m['Title']) : '' ?>"
                                           data-bs-title="<strong><?= htmlspecialchars(displayName($m)) ?></strong><?= !empty($m['Title']) ? '<br><span class=&quot;opacity-75&quot;>' . htmlspecialchars($m['Title']) . '</span>' : '' ?>"
                                           style="display: inline-block;">
                                            <?= profilePlaceholder(displayName($m), 32) ?>
                                        </a>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        <?php else : ?>
                            <p class="small text-body-secondary mb-0 mt-2">No active members</p>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <div class="row g-3 mb-4">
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

    <!-- Classes — Upcoming / Recent / Enrolment chart -->
    <h2>Webinars and In-person Classes</h2>
    <div class="row g-3 mb-4">
        <div class="col-lg-4 col-md-6">
            <div class="card h-100">
                <div class="card-header bg-success-subtle">
                    <h3 class="h6 mb-0"><i class="bi bi-calendar-plus" aria-hidden="true"></i> Upcoming Classes</h3>
                </div>
                <div class="card-body">
                    <?php if (empty($upcomingClasses)) : ?>
                        <p class="text-body-secondary">No classes in the next few days</p>
                    <?php else : ?>
                        <div class="list-group list-group-flush">
                            <?php foreach ($upcomingClasses as $class) : ?>
                            <a href="<?= $base ?>/class.php?id=<?= urlencode($class['ClassID']) ?>" class="list-group-item list-group-item-action">
                                <div class="d-flex w-100 justify-content-between">
                                    <h3 class="h6 mb-1"><?= htmlspecialchars($class['CourseName'] ?? 'Unknown Course') ?></h3>
                                    <small class="text-body-secondary"><?= !empty($class['StartDate']) ? date('M j, D', strtotime($class['StartDate'])) : 'TBD' ?></small>
                                </div>
                                <small class="text-body-secondary">
                                    <i class="bi bi-geo-alt" aria-hidden="true"></i> <?= htmlspecialchars($class['VenueName'] ?: ($class['VenueCity'] ?: 'TBD')) ?>
                                    <?php if (!empty($class['StartTime'])) : ?>
                                        | <i class="bi bi-clock" aria-hidden="true"></i> <?= htmlspecialchars($class['StartTime']) ?>
                                    <?php endif; ?>
                                </small>
                            </a>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="col-lg-4 col-md-6">
            <div class="card h-100">
                <div class="card-header bg-info-subtle">
                    <h3 class="h6 mb-0"><i class="bi bi-clock-history" aria-hidden="true"></i> Recent Classes (Last 7 Days)</h3>
                </div>
                <div class="card-body">
                    <?php if (empty($recentClasses)) : ?>
                        <p class="text-body-secondary">No classes in the last 7 days</p>
                    <?php else : ?>
                        <div class="list-group list-group-flush">
                            <?php foreach ($recentClasses as $class) : ?>
                            <a href="<?= $base ?>/class.php?id=<?= urlencode($class['ClassID']) ?>" class="list-group-item list-group-item-action">
                                <div class="d-flex w-100 justify-content-between">
                                    <h3 class="h6 mb-1"><?= htmlspecialchars($class['CourseName'] ?? 'Unknown Course') ?></h3>
                                    <small class="text-body-secondary"><?= !empty($class['StartDate']) ? date('M j, D', strtotime($class['StartDate'])) : 'TBD' ?></small>
                                </div>
                                <small class="text-body-secondary">
                                    <i class="bi bi-geo-alt" aria-hidden="true"></i> <?= htmlspecialchars($class['VenueName'] ?: ($class['VenueCity'] ?: 'TBD')) ?>
                                    <?php if (!empty($class['StartTime'])) : ?>
                                        | <i class="bi bi-clock" aria-hidden="true"></i> <?= htmlspecialchars($class['StartTime']) ?>
                                    <?php endif; ?>
                                </small>
                            </a>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="col-lg-4 col-md-6">
            <div class="card h-100">
                <div class="card-header">
                    <h3 class="h6 mb-0"><i class="bi bi-graph-up" aria-hidden="true"></i> Enrolment — Last 12 Months</h3>
                </div>
                <div class="card-body">
                    <?php if (array_sum($enrolmentValues) === 0) : ?>
                        <p class="text-body-secondary mb-0">No enrolment data available</p>
                    <?php else :
                        $cW = 400;
                        $cH = 180;
                        $mL = 40;
                        $mR = 5;
                        $mT = 16;
                        $mB = 34;
                        $svgW = $cW + $mL + $mR;
                        $svgH = $cH + $mT + $mB;
                        $barCount = count($enrolmentValues);
                        $barGroupW = $cW / $barCount;
                        $barW = $barGroupW * 0.6;
                        $barPad = ($barGroupW - $barW) / 2;
                        $totalEnrolment = array_sum($enrolmentValues);
                        ?>
                    <svg viewBox="0 0 <?= $svgW ?> <?= $svgH ?>" class="w-100"
                         role="img" aria-label="Bar chart of class enrolment over the past 12 months. Total: <?= number_format($totalEnrolment) ?> enrolments.">
                        <?php for ($g = 0; $g <= 4; $g++) :
                            $yVal = ($enrolmentNiceMax / 4) * $g;
                            $yPos = $mT + $cH - ($cH * ($yVal / $enrolmentNiceMax));
                            ?>
                            <line x1="<?= $mL ?>" y1="<?= $yPos ?>"
                                  x2="<?= $mL + $cW ?>" y2="<?= $yPos ?>"
                                  stroke="currentColor" stroke-opacity="0.1" />
                            <text x="<?= $mL - 4 ?>" y="<?= $yPos + 4 ?>"
                                  text-anchor="end" fill="currentColor" font-size="10" opacity="0.5">
                                <?= number_format($yVal) ?>
                            </text>
                        <?php endfor; ?>

                        <?php foreach ($enrolmentValues as $idx => $val) :
                            $barH = $enrolmentNiceMax > 0 ? ($val / $enrolmentNiceMax) * $cH : 0;
                            $x = $mL + $idx * $barGroupW + $barPad;
                            $y = $mT + $cH - $barH;
                            $monthLabel = date('M', strtotime($enrolmentMonths[$idx] . '-01'));
                            $isCurrentMonth = ($enrolmentMonths[$idx] === date('Y-m'));
                            ?>
                            <rect x="<?= $x ?>" y="<?= $y ?>"
                                  width="<?= $barW ?>" height="<?= max($barH, 0) ?>"
                                  fill="var(--bs-primary)" opacity="<?= $isCurrentMonth ? '0.9' : '0.6' ?>" rx="2" />
                            <?php if ($val > 0) : ?>
                            <text x="<?= $x + $barW / 2 ?>" y="<?= $y - 3 ?>"
                                  text-anchor="middle" fill="currentColor" font-size="9" opacity="0.7">
                                <?= number_format($val) ?>
                            </text>
                            <?php endif; ?>
                            <text x="<?= $x + $barW / 2 ?>" y="<?= $mT + $cH + 12 ?>"
                                  text-anchor="middle" fill="currentColor" font-size="9"
                                  opacity="<?= $isCurrentMonth ? '0.9' : '0.5' ?>"
                                  font-weight="<?= $isCurrentMonth ? 'bold' : 'normal' ?>">
                                <?= substr($monthLabel, 0, 1) ?>
                            </text>
                            <?php if ($idx === 0 || date('Y', strtotime($enrolmentMonths[$idx] . '-01')) !== date('Y', strtotime($enrolmentMonths[$idx - 1] . '-01'))) : ?>
                            <text x="<?= $x + $barW / 2 ?>" y="<?= $mT + $cH + 24 ?>"
                                  text-anchor="middle" fill="currentColor" font-size="9" opacity="0.4">
                                <?= date('Y', strtotime($enrolmentMonths[$idx] . '-01')) ?>
                            </text>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </svg>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <!-- Topics / Courses+Classes+Audiences+Delivery -->
    <h2>Courses</h2>
    <div class="row g-3 mb-4">
        <div class="col-lg-6 col-md-6">
            <!-- Courses & Classes stats -->
            <div class="row g-2 mb-4">
                <div class="col-4">
                    <a href="<?= $base ?>/courses.php" class="card text-decoration-none h-100">
                        <div class="card-body text-center py-3">
                            <p class="h2 mb-1"><?= number_format($activeCoursesCount) ?></p>
                            <p class="small text-body-secondary mb-0">Active Courses</p>
                            <p class="small text-body-secondary mb-0"><?= number_format($inactiveCoursesCount) ?> inactive</p>
                        </div>
                    </a>
                </div>
                <div class="col-4">
                    <a href="<?= $base ?>/courses.php?hub_include=yes" class="card text-decoration-none h-100">
                        <div class="card-body text-center py-3">
                            <p class="h2 mb-1"><?= number_format($hubCoursesCount) ?></p>
                            <p class="small text-body-secondary mb-0">In LearningHUB</p>
                        </div>
                    </a>
                </div>
                <div class="col-4">
                    <a href="<?= $base ?>/classes.php" class="card text-decoration-none h-100">
                        <div class="card-body text-center py-3">
                            <p class="h2 mb-1"><?= number_format($upcomingClassesTotal) ?></p>
                            <p class="small text-body-secondary mb-0">Upcoming Classes</p>
                            <p class="small text-body-secondary mb-0"><?= number_format($upcomingClasses30) ?> in 30 days</p>
                        </div>
                    </a>
                </div>
            </div>

            <!-- Delivery Methods -->
            <div class="card mb-3">
                <div class="card-header">
                    <h3 class="h6 mb-0"><i class="bi bi-laptop-fill" aria-hidden="true"></i> Delivery Methods</h3>
                    <div class="small text-body-secondary mt-1">How courses are delivered to learners.</div>
                </div>
                <div class="card-body">
                    <div class="row g-2">
                        <?php foreach ($deliveryMethodsList as $dm) : ?>
                        <div class="col">
                            <a href="<?= $base ?>/courses.php?delivery[]=<?= urlencode($dm['name']) ?>" class="card text-decoration-none h-100 border-0 bg-body-tertiary">
                                <div class="card-body py-3 px-3">
                                    <div class="d-flex justify-content-between align-items-start">
                                        <span class="fw-semibold text-body"><?= htmlspecialchars($dm['name']) ?></span>
                                        <span class="badge bg-secondary-subtle text-secondary-emphasis rounded-pill fs-5 ms-2"><?= $dm['course_count'] ?></span>
                                    </div>
                                    <?php if (!empty($dm['description'])) : ?>
                                        <p class="small text-body-secondary mb-0 mt-1 text-start"><?= htmlspecialchars($dm['description']) ?></p>
                                    <?php endif; ?>
                                </div>
                            </a>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

            <!-- Audiences -->
            <div class="card">
                <div class="card-header">
                    <h3 class="h6 mb-0"><i class="bi bi-people-fill" aria-hidden="true"></i> Audiences</h3>
                    <div class="small text-body-secondary mt-1">Who the courses are designed for.</div>
                </div>
                <div class="card-body">
                    <div class="row g-2">
                        <?php foreach ($audiencesList as $audience) : ?>
                        <div class="col">
                            <a href="<?= $base ?>/courses.php?audiences[]=<?= urlencode($audience['name']) ?>" class="card text-decoration-none h-100 border-0 bg-body-tertiary">
                                <div class="card-body py-3 px-3">
                                    <div class="d-flex justify-content-between align-items-start">
                                        <span class="fw-semibold text-body"><?= htmlspecialchars($audience['name']) ?></span>
                                        <span class="badge bg-secondary-subtle text-secondary-emphasis rounded-pill fs-5 ms-2"><?= $audience['course_count'] ?></span>
                                    </div>
                                    <?php if (!empty($audience['description'])) : ?>
                                        <p class="small text-body-secondary mb-0 mt-1 text-start"><?= htmlspecialchars($audience['description']) ?></p>
                                    <?php endif; ?>
                                </div>
                            </a>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </div>

        <?php
        // Compute font sizes for word clouds using log scale
        // log(1)=0, so add 1 to avoid zero. Range: 0.85rem (min) to 2.2rem (max)
        function wordCloudSize(int $count, int $maxCount): float
        {
            $logMax = log($maxCount + 1);
            $logVal = log($count + 1);
            $weight = $logMax > 0 ? $logVal / $logMax : 0;
            return 0.85 + $weight * 1.35;
        }
        $topicMax = max(1, max(array_column($topicsList, 'course_count')));
        $partnerMax = max(1, max(array_column($partnersList, 'course_count')));
        $platformMax = max(1, max(array_column($platformsList, 'course_count')));
        ?>

        <div class="col-lg-6 col-md-6">
            <div class="card h-100">
                <div class="card-header">
                    <h3 class="h6 mb-0"><i class="bi bi-diagram-3-fill" aria-hidden="true"></i> Topics</h3>
                    <div class="small text-body-secondary mt-1">Learning topics that courses are organized under.</div>
                </div>
                <div class="card-body d-flex flex-wrap gap-2 align-items-center justify-content-center" style="line-height: 1;">
                    <?php foreach ($topicsList as $topic) :
                        $fontSize = wordCloudSize((int)$topic['course_count'], $topicMax);
                        $tipParts = [(int)$topic['course_count'] . ' courses'];
                        if (!empty($topic['description'])) {
                            $tipParts[] = $topic['description'];
                        }
                        $tip = implode(' — ', $tipParts);
                        ?>
                    <a href="<?= $base ?>/courses.php?topics[]=<?= urlencode($topic['name']) ?>"
                       class="text-decoration-none text-body-secondary bg-body-tertiary rounded-pill px-3 py-1 d-inline-block"
                       style="font-size: <?= round($fontSize, 2) ?>rem;"
                       title="<?= (int)$topic['course_count'] ?> courses"><?= htmlspecialchars($topic['name']) ?> <span class="text-body-secondary" style="font-size: 0.7em;"><?= (int)$topic['course_count'] ?></span></a>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

    </div>

    <!-- Partners / Platforms word clouds -->
    <div class="row g-3 mb-4">
        <div class="col-lg-6 col-md-6">
            <div class="card h-100">
                <div class="card-header">
                    <h3 class="h6 mb-0"><i class="bi bi-building" aria-hidden="true"></i> Partners</h3>
                    <div class="small text-body-secondary mt-1">Organizations that develop or deliver learning content.</div>
                </div>
                <div class="card-body d-flex flex-wrap gap-2 align-items-center justify-content-center" style="line-height: 1;">
                    <?php foreach ($partnersList as $partner) :
                        $fontSize = wordCloudSize((int)$partner['course_count'], $partnerMax);
                        $tipParts = [(int)$partner['course_count'] . ' courses'];
                        if (!empty($partner['description'])) {
                            $tipParts[] = $partner['description'];
                        }
                        $tip = implode(' — ', $tipParts);
                        ?>
                    <a href="<?= $base ?>/partner_view.php?id=<?= (int)$partner['id'] ?>"
                       class="text-decoration-none text-body-secondary bg-body-tertiary rounded-pill px-3 py-1 d-inline-block"
                       style="font-size: <?= round($fontSize, 2) ?>rem;"
                       title="<?= (int)$partner['course_count'] ?> courses"><?= htmlspecialchars($partner['name']) ?> <span class="text-body-secondary" style="font-size: 0.7em;"><?= (int)$partner['course_count'] ?></span></a>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <div class="col-lg-6 col-md-6">
            <div class="card h-100">
                <div class="card-header">
                    <h3 class="h6 mb-0"><i class="bi bi-grid-3x3-gap-fill" aria-hidden="true"></i> Platforms</h3>
                    <div class="small text-body-secondary mt-1">Systems and tools where courses are hosted or delivered.</div>
                </div>
                <div class="card-body d-flex flex-wrap gap-2 align-items-center justify-content-center" style="line-height: 1;">
                    <?php foreach ($platformsList as $platform) :
                        $fontSize = wordCloudSize((int)$platform['course_count'], $platformMax);
                        $tipParts = [(int)$platform['course_count'] . ' courses'];
                        if (!empty($platform['description'])) {
                            $tipParts[] = $platform['description'];
                        }
                        $tip = implode(' — ', $tipParts);
                        ?>
                    <a href="<?= $base ?>/courses.php?platforms[]=<?= urlencode($platform['name']) ?>"
                       class="text-decoration-none text-body-secondary bg-body-tertiary rounded-pill px-3 py-1 d-inline-block"
                       style="font-size: <?= round($fontSize, 2) ?>rem;"
                       title="<?= (int)$platform['course_count'] ?> courses"><?= htmlspecialchars($platform['name']) ?> <span class="text-body-secondary" style="font-size: 0.7em;"><?= (int)$platform['course_count'] ?></span></a>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>

    <!-- Top Facilitators -->
    <?php
    $topFacilitators = $db->query("
        SELECT Facilitating, COUNT(*) as class_count
        FROM classes
        WHERE Facilitating IS NOT NULL AND Facilitating != ''
        AND Status IN ('Active', 'Closed')
        AND StartDate >= date('now', '-12 months')
        GROUP BY Facilitating
    ")->fetchAll(PDO::FETCH_ASSOC);

    // Expand space-separated IDIRs and aggregate
    $facilCounts = [];
    foreach ($topFacilitators as $row) {
        $idirs = preg_split('/[\s,]+/', trim($row['Facilitating']));
        foreach ($idirs as $idir) {
            if ($idir) {
                $facilCounts[$idir] = ($facilCounts[$idir] ?? 0) + (int)$row['class_count'];
            }
        }
    }
    arsort($facilCounts);
    $top5 = array_slice($facilCounts, 0, 3, true);

    // Load people data for top 5
    $topFacilPeople = [];
    if (!empty($top5)) {
        $idirList = array_keys($top5);
        $ph = implode(',', array_fill(0, count($idirList), '?'));
        $pfStmt = $db->prepare("SELECT IDIR, Name, preferred_name, last_name, Title, profile_image FROM people WHERE IDIR IN ($ph)");
        $pfStmt->execute($idirList);
        foreach ($pfStmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $topFacilPeople[$p['IDIR']] = $p;
        }
    }
    ?>
    <?php
    $topAdmins = $db->query("
        SELECT CompletedBy, COUNT(*) as request_count
        FROM classes_changes
        WHERE CompletedBy IS NOT NULL AND CompletedBy != ''
        AND DateRequested >= date('now', '-12 months')
        GROUP BY CompletedBy
        ORDER BY request_count DESC
        LIMIT 3
    ")->fetchAll(PDO::FETCH_ASSOC);

    $topAdminPeople = [];
    if (!empty($topAdmins)) {
        $adminIdirs = array_column($topAdmins, 'CompletedBy');
        $ph = implode(',', array_fill(0, count($adminIdirs), '?'));
        $paStmt = $db->prepare("SELECT IDIR, Name, preferred_name, last_name, Title, profile_image FROM people WHERE IDIR IN ($ph)");
        $paStmt->execute($adminIdirs);
        foreach ($paStmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $topAdminPeople[$p['IDIR']] = $p;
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
    <div class="row g-3 mb-4">
        <!-- Facilitators column -->
        <div class="col-lg-6">
            <?php if (!empty($top5)) : ?>
            <div class="card mb-3">
                <div class="card-header">
                    <h2 class="h6 mb-0">Top Facilitators <span class="text-body-secondary small fw-normal">(12 months)</span></h2>
                </div>
                <div class="card-body">
                    <div class="row g-3">
                    <?php $rank = 0; foreach ($top5 as $fIdir => $fCount) :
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
                    <h2 class="h6 mb-0"><i class="bi bi-graph-up me-1" aria-hidden="true"></i> Classes Facilitated <span class="text-body-secondary small fw-normal">(<?= number_format($fcTotal) ?>)</span></h2>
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
                    <h2 class="h6 mb-0">Top Administrators <span class="text-body-secondary small fw-normal">(12 months)</span></h2>
                </div>
                <div class="card-body">
                    <div class="row g-3">
                    <?php $rank = 0; foreach ($topAdmins as $admin) :
                        $rank++;
                        $aIdir = $admin['CompletedBy'];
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
                    <h2 class="h6 mb-0"><i class="bi bi-graph-up me-1" aria-hidden="true"></i> Service Requests <span class="text-body-secondary small fw-normal">(<?= number_format($srTotal) ?>)</span></h2>
                </div>
                <div class="card-body">
                    <?php renderLineChart($srMonths, $srValues, $srNiceMax, $srTotal, 'service requests', 'requests'); ?>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Top Contributors -->
    <?php if (!empty($topContributors)) : ?>
    <div class="row g-3 mb-4">
        <div class="col-lg-6">
            <div class="card">
                <div class="card-header">
                    <h2 class="h6 mb-0"><i class="bi bi-github me-1" aria-hidden="true"></i> Top Contributors <span class="text-body-secondary small fw-normal">(all time)</span></h2>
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
                        <a href="<?= $base ?>/person.php?id=<?= urlencode($contrib['IDIR']) ?>" class="card text-decoration-none h-100 border-0 bg-body-tertiary">
                            <div class="card-body text-center py-3 d-flex flex-column align-items-center justify-content-end">
                                <div class="rounded-circle bg-<?= $medalColor ?>-subtle text-<?= $medalColor ?>-emphasis d-inline-flex align-items-center justify-content-center fw-bold mb-1" style="width: 2rem; height: 2rem;"><?= $rank ?><sup class="ms-0" style="font-size: 0.55em;"><?= match ($rank) {
                                    1 => 'st', 2 => 'nd', 3 => 'rd', default => 'th'
                                                              } ?></sup></div>
                                <?php if (!empty($contrib['profile_image'])) : ?>
                                    <img src="<?= $base ?>/profile-image.php?id=<?= urlencode($contrib['IDIR']) ?>" alt="" class="rounded-circle mb-1" width="48" height="48" style="object-fit: cover;">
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
                    <h2 class="h6 mb-0"><i class="bi <?= $rm['icon'] ?> me-1" aria-hidden="true"></i> Top <?= htmlspecialchars($roleName) ?>s</h2>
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
                        <a href="<?= $base ?>/person.php?id=<?= urlencode($person['IDIR']) ?>" class="card text-decoration-none h-100 border-0 bg-body-tertiary">
                            <div class="card-body text-center py-3 d-flex flex-column align-items-center justify-content-end">
                                <div class="rounded-circle bg-<?= $medalColor ?>-subtle text-<?= $medalColor ?>-emphasis d-inline-flex align-items-center justify-content-center fw-bold mb-1" style="width: 2rem; height: 2rem;"><?= $rank ?><sup class="ms-0" style="font-size: 0.55em;"><?= match ($rank) {
                                    1 => 'st', 2 => 'nd', 3 => 'rd', default => 'th'
                                                              } ?></sup></div>
                                <?php if (!empty($person['profile_image'])) : ?>
                                    <img src="<?= $base ?>/profile-image.php?id=<?= urlencode($person['IDIR']) ?>" alt="" class="rounded-circle mb-1" width="48" height="48" style="object-fit: cover;">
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
