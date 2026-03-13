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
$peopleCount = $db->query("SELECT COUNT(*) FROM people")->fetchColumn();
$instructorsCount = $db->query("SELECT COUNT(DISTINCT IDIR) FROM courses_people")->fetchColumn();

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
    GROUP BY p.id, p.name
    ORDER BY course_count DESC, p.name
")->fetchAll();

// Platforms with active course counts (courses.Platform stores name, not id)
$platformsList = $db->query("
    SELECT p.id, p.name, p.link, COUNT(c.CourseID) as course_count
    FROM platforms p
    LEFT JOIN courses c ON c.Platform = p.name AND c.Status = 'Active'
    GROUP BY p.id, p.name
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
    <h1 class="mb-4">Dashboard</h1>

    <!-- Top Stats Row -->
    <div class="row g-3 mb-4">
        <div class="col-md-4 col-sm-6">
            <a href="<?= $base ?>/courses.php" class="card text-decoration-none">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <p class="card-subtitle mb-2 text-body-secondary">Active Courses</p>
                            <p class="h2 card-title mb-0"><?= number_format($activeCoursesCount) ?></p>
                        </div>
                        <i class="bi bi-book-fill fs-1 text-body-secondary" aria-hidden="true"></i>
                    </div>
                    <div class="mt-2">
                        <small class="text-body-secondary">
                            <?= number_format($inactiveCoursesCount) ?> inactive
                        </small>
                    </div>
                </div>
            </a>
        </div>

        <div class="col-md-4 col-sm-6">
            <a href="<?= $base ?>/upcoming_classes.php" class="card text-decoration-none">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <p class="card-subtitle mb-2 text-body-secondary">Upcoming Classes</p>
                            <p class="h2 card-title mb-0"><?= number_format($upcomingClassesTotal) ?></p>
                        </div>
                        <i class="bi bi-calendar-event-fill fs-1 text-body-secondary" aria-hidden="true"></i>
                    </div>
                    <div class="mt-2">
                        <small class="text-body-secondary">
                            <?= number_format($upcomingClasses30) ?> in the next 30 days
                        </small>
                    </div>
                </div>
            </a>
        </div>

        <div class="col-md-4 col-sm-6">
            <a href="<?= $base ?>/people.php" class="card text-decoration-none">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <p class="card-subtitle mb-2 text-body-secondary">People</p>
                            <p class="h2 card-title mb-0"><?= number_format($peopleCount) ?></p>
                        </div>
                        <i class="bi bi-people-fill fs-1 text-body-secondary" aria-hidden="true"></i>
                    </div>
                    <div class="mt-2">
                        <small class="text-body-secondary">
                            <?= $instructorsCount ?> assigned to courses
                        </small>
                    </div>
                </div>
            </a>
        </div>
    </div>

    <!-- Expanded Category Cards -->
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
            <div class="card h-100">
                <div class="card-header">
                    <h2 class="h6 mb-0"><i class="bi bi-people-fill" aria-hidden="true"></i> Audiences</h2>
                </div>
                <div class="list-group list-group-flush">
                    <?php foreach ($audiencesList as $audience) : ?>
                    <a href="<?= $base ?>/courses.php?audiences[]=<?= urlencode($audience['name']) ?>"
                       class="list-group-item list-group-item-action d-flex justify-content-between align-items-center py-1">
                        <span class="small"><?= htmlspecialchars($audience['name']) ?></span>
                        <span class="badge bg-secondary-subtle text-secondary-emphasis rounded-pill"><?= $audience['course_count'] ?></span>
                    </a>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <div class="col-lg-4 col-md-6">
            <div class="card h-100">
                <div class="card-header">
                    <h2 class="h6 mb-0"><i class="bi bi-laptop-fill" aria-hidden="true"></i> Delivery Methods</h2>
                </div>
                <div class="list-group list-group-flush">
                    <?php foreach ($deliveryMethodsList as $dm) : ?>
                    <a href="<?= $base ?>/courses.php?delivery[]=<?= urlencode($dm['name']) ?>"
                       class="list-group-item list-group-item-action d-flex justify-content-between align-items-center py-1">
                        <span class="small"><?= htmlspecialchars($dm['name']) ?></span>
                        <span class="badge bg-secondary-subtle text-secondary-emphasis rounded-pill"><?= $dm['course_count'] ?></span>
                    </a>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>

    <div class="row g-3 mb-4">
        <div class="col-md-6">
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

        <div class="col-md-6">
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
    </div>

    <!-- Upcoming / Recent Classes -->
    <div class="row g-3">
        <div class="col-md-6">
            <div class="card h-100">
                <div class="card-header bg-success-subtle">
                    <h2 class="h5 mb-0"><i class="bi bi-calendar-plus" aria-hidden="true"></i> Upcoming Classes</h2>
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

        <div class="col-md-6">
            <div class="card h-100">
                <div class="card-header bg-info-subtle">
                    <h2 class="h5 mb-0"><i class="bi bi-clock-history" aria-hidden="true"></i> Recent Classes (Last 7 Days)</h2>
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
