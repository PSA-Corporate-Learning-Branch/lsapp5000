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

// Teams with member counts
$teamsList = $db->query("
    SELECT t.id, t.name, t.parent_team_id, COUNT(p.IDIR) as member_count
    FROM teams t
    LEFT JOIN people p ON p.Role = t.id AND p.Status = 'Active'
    WHERE t.is_branch = 1
    GROUP BY t.id
    ORDER BY t.sort_order
")->fetchAll();

// Topics with active course counts
$topicsList = $db->query("
    SELECT t.name, COUNT(c.CourseID) as course_count
    FROM topics t
    LEFT JOIN courses c ON c.topic_id = t.id AND c.Status = 'Active'
    GROUP BY t.id, t.name
    ORDER BY t.display_order, t.name
")->fetchAll();

// Audiences with active course counts
$audiencesList = $db->query("
    SELECT a.name, COUNT(c.CourseID) as course_count
    FROM audiences a
    LEFT JOIN courses c ON c.audience_id = a.id AND c.Status = 'Active'
    GROUP BY a.id, a.name
    ORDER BY a.display_order, a.name
")->fetchAll();

// Delivery methods with active course counts
$deliveryMethodsList = $db->query("
    SELECT dm.name, COUNT(c.CourseID) as course_count
    FROM delivery_methods dm
    LEFT JOIN courses c ON c.delivery_method_id = dm.id AND c.Status = 'Active'
    GROUP BY dm.id, dm.name
    ORDER BY dm.display_order, dm.name
")->fetchAll();

// Partners with active course counts (include id for linking)
$partnersList = $db->query("
    SELECT p.id, p.name, COUNT(c.CourseID) as course_count
    FROM partners p
    LEFT JOIN courses c ON c.LearningHubPartner = p.id AND c.Status = 'Active'
    WHERE p.status = 'active' AND p.name != 'Unknown'
    GROUP BY p.id, p.name
    ORDER BY course_count DESC, p.name
")->fetchAll();

// Platforms with active course counts (courses.Platform stores name, not id)
$platformsList = $db->query("
    SELECT p.id, p.name, p.link, COUNT(c.CourseID) as course_count
    FROM platforms p
    INNER JOIN courses c ON c.Platform = p.name AND c.Status = 'Active'
    GROUP BY p.id, p.name
    HAVING course_count > 0
    ORDER BY course_count DESC, p.name
")->fetchAll();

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
    <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-2 mb-4">
        <h1 class="mb-0">Corporate Learning</h1>
        <form method="get" action="<?= $base ?>/search.php" role="search" class="flex-shrink-0" style="width: min(100%, 360px);">
            <div class="input-group">
                <input type="search" name="q" class="form-control" placeholder="Search everything&hellip;" aria-label="Search">
                <button class="btn btn-outline-secondary" type="submit" aria-label="Search">
                    <i class="bi bi-search" aria-hidden="true"></i>
                </button>
            </div>
        </form>
    </div>

    <!-- People & Teams — full width -->
    <div class="card mb-4">
        <div class="card-body">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <div class="d-flex align-items-center gap-2">
                    <a href="<?= $base ?>/people.php" class="card text-decoration-none" style="min-width: 120px;">
                        <div class="card-body text-center py-2 px-3">
                            <p class="h4 mb-0"><?= number_format($peopleCount) ?></p>
                            <p class="small text-body-secondary mb-0">People</p>
                        </div>
                    </a>
                    <a href="<?= $base ?>/teams.php" class="card text-decoration-none" style="min-width: 120px;">
                        <div class="card-body text-center py-2 px-3">
                            <p class="h4 mb-0"><?= count($teamsList) - 1 ?></p>
                            <p class="small text-body-secondary mb-0">Teams</p>
                        </div>
                    </a>
                </div>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <?php foreach ($teamsList as $team) : ?>
                    <?php if ($team['id'] === 'ExecutiveDirector') {
                        continue;
                    } ?>
                    <a href="<?= $base ?>/teams.php?team[]=<?= urlencode($team['id']) ?>"
                       class="card text-decoration-none" style="min-width: 120px;">
                        <div class="card-body text-center py-2 px-3">
                            <p class="h4 mb-0"><?= $team['member_count'] ?></p>
                            <p class="small text-body-secondary mb-0"><?= htmlspecialchars($team['name']) ?></p>
                        </div>
                    </a>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

    <!-- Topics / Courses+Classes+Audiences+Delivery / Upcoming Classes -->
    <div class="row g-3 mb-4">
        <div class="col-lg-4 col-md-6">
            <div class="card h-100">
                <div class="card-header">
                    <h2 class="h6 mb-0"><i class="bi bi-diagram-3-fill" aria-hidden="true"></i> Topics</h2>
                </div>
                <div class="list-group list-group-flush">
                    <?php foreach ($topicsList as $topic) : ?>
                    <a href="<?= $base ?>/courses.php?topics[]=<?= urlencode($topic['name']) ?>"
                       class="list-group-item list-group-item-action d-flex justify-content-between align-items-center py-1">
                        <span class="small"><?= htmlspecialchars($topic['name']) ?></span>
                        <span class="badge bg-secondary-subtle text-secondary-emphasis rounded-pill"><?= $topic['course_count'] ?></span>
                    </a>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <div class="col-lg-4 col-md-6">
            <!-- Courses & Classes stats -->
            <div class="row g-2 mb-4">
                <div class="col-6">
                    <a href="<?= $base ?>/courses.php" class="card text-decoration-none h-100">
                        <div class="card-body text-center py-3">
                            <p class="h2 mb-1"><?= number_format($activeCoursesCount) ?></p>
                            <p class="small text-body-secondary mb-0">Active Courses</p>
                            <p class="small text-body-secondary mb-0"><?= number_format($inactiveCoursesCount) ?> inactive</p>
                        </div>
                    </a>
                </div>
                <div class="col-6">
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
            <h2 class="h6 mb-3"><i class="bi bi-laptop-fill" aria-hidden="true"></i> Delivery Methods</h2>
            <div class="row g-2">
                <?php foreach ($deliveryMethodsList as $dm) : ?>
                    <div class="col-4">
                        <a href="<?= $base ?>/courses.php?delivery[]=<?= urlencode($dm['name']) ?>" class="card text-decoration-none h-100">
                            <div class="card-body text-center py-3 px-1">
                                <p class="h3 mb-1"><?= $dm['course_count'] ?></p>
                                <p class="small text-body-secondary mb-0"><?= htmlspecialchars($dm['name']) ?></p>
                            </div>
                        </a>
                    </div>
                <?php endforeach; ?>
            </div>

            <!-- Audiences -->
            <h2 class="h6 mb-3 mt-4"><i class="bi bi-people-fill" aria-hidden="true"></i> Audiences</h2>
            <div class="row g-2">
                <?php foreach ($audiencesList as $audience) : ?>
                    <div class="col-3">
                        <a href="<?= $base ?>/courses.php?audiences[]=<?= urlencode($audience['name']) ?>" class="card text-decoration-none h-100">
                            <div class="card-body text-center py-3 px-1">
                                <p class="h3 mb-1"><?= $audience['course_count'] ?></p>
                                <p class="small text-body-secondary mb-0"><?= htmlspecialchars($audience['name']) ?></p>
                            </div>
                        </a>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="col-lg-4 col-md-6">
            <div class="card h-100">
                <div class="card-header bg-success-subtle">
                    <h2 class="h6 mb-0"><i class="bi bi-calendar-plus" aria-hidden="true"></i> Upcoming Classes</h2>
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
    </div>

    <!-- Partners / Platforms / Recent Classes — three-up -->
    <div class="row g-3">
        <div class="col-lg-4 col-md-6">
            <div class="card h-100">
                <div class="card-header">
                    <h2 class="h6 mb-0"><i class="bi bi-building" aria-hidden="true"></i> Partners <span class="text-body-secondary fw-normal">(<?= count($partnersList) ?>)</span></h2>
                </div>
                <div class="list-group list-group-flush">
                    <?php foreach ($partnersList as $partner) : ?>
                    <a href="<?= $base ?>/partner_view.php?id=<?= (int)$partner['id'] ?>"
                       class="list-group-item list-group-item-action d-flex justify-content-between align-items-center py-1">
                        <span class="small"><?= htmlspecialchars($partner['name']) ?></span>
                        <?php if ($partner['course_count'] > 0) : ?>
                        <span class="badge bg-secondary-subtle text-secondary-emphasis rounded-pill"><?= $partner['course_count'] ?></span>
                        <?php endif; ?>
                    </a>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <div class="col-lg-4 col-md-6">
            <div class="card h-100">
                <div class="card-header">
                    <h2 class="h6 mb-0"><i class="bi bi-grid-3x3-gap-fill" aria-hidden="true"></i> Platforms <span class="text-body-secondary fw-normal">(<?= count($platformsList) ?>)</span></h2>
                </div>
                <div class="list-group list-group-flush">
                    <?php foreach ($platformsList as $platform) : ?>
                    <a href="<?= $base ?>/courses.php?platforms[]=<?= urlencode($platform['name']) ?>"
                       class="list-group-item list-group-item-action d-flex justify-content-between align-items-center py-1">
                        <span class="small"><?= htmlspecialchars($platform['name']) ?></span>
                        <?php if ($platform['course_count'] > 0) : ?>
                        <span class="badge bg-secondary-subtle text-secondary-emphasis rounded-pill"><?= $platform['course_count'] ?></span>
                        <?php endif; ?>
                    </a>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <div class="col-lg-4 col-md-6">
            <div class="card h-100">
                <div class="card-header bg-info-subtle">
                    <h2 class="h6 mb-0"><i class="bi bi-clock-history" aria-hidden="true"></i> Recent Classes (Last 7 Days)</h2>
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
    </div>
</div>

<?php require_once 'includes/footer.php'; ?>
