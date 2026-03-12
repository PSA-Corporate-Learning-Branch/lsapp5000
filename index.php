<?php
require_once __DIR__ . '/includes/auth.php';
$page_title = 'Dashboard';
require_once __DIR__ . '/includes/db_connection.php';

// Require authentication to view dashboard
requireAuth();
require_once 'includes/header.php';

// Get counts for main entities
$coursesCount = $db->query("SELECT COUNT(*) FROM courses")->fetchColumn();
$classesCount = $db->query("SELECT COUNT(*) FROM classes")->fetchColumn();
$peopleCount = $db->query("SELECT COUNT(*) FROM people")->fetchColumn();
$venuesCount = $db->query("SELECT COUNT(*) FROM venues")->fetchColumn();
$partnersCount = $db->query("SELECT COUNT(*) FROM partners")->fetchColumn();
$platformsCount = $db->query("SELECT COUNT(*) FROM platforms")->fetchColumn();

// Get upcoming classes count (next 30 days)
$upcomingClassesCount = $db->query("
    SELECT COUNT(*) FROM classes
    WHERE StartDate >= date('now')
    AND StartDate <= date('now', '+30 days')
")->fetchColumn();

// Get past classes count
$pastClassesCount = $db->query("
    SELECT COUNT(*) FROM classes
    WHERE StartDate < date('now')
")->fetchColumn();

// Get featured courses count
$featuredCoursesCount = $db->query("
    SELECT COUNT(*) FROM courses
    WHERE Featured = 'Yes' OR Featured = '1'
")->fetchColumn();

// Get active courses count (courses with upcoming classes)
$activeCoursesCount = $db->query("
    SELECT COUNT(DISTINCT c.CourseID)
    FROM courses c
    INNER JOIN classes cl ON c.CourseID = cl.CourseID
    WHERE cl.StartDate >= date('now')
")->fetchColumn();

// Get courses without classes
$coursesWithoutClassesCount = $db->query("
    SELECT COUNT(*)
    FROM courses c
    WHERE NOT EXISTS (
        SELECT 1 FROM classes cl WHERE cl.CourseID = c.CourseID
    )
")->fetchColumn();

// Get change requests count
$changeRequestsCount = $db->query("SELECT COUNT(*) FROM classes_changes")->fetchColumn();

// Get notes count
$notesCount = $db->query("SELECT COUNT(*) FROM classes_notes")->fetchColumn();

// Get topics count
$topicsCount = $db->query("SELECT COUNT(*) FROM topics")->fetchColumn();

// Get audiences count
$audiencesCount = $db->query("SELECT COUNT(*) FROM audiences")->fetchColumn();

// Get delivery methods count
$deliveryMethodsCount = $db->query("SELECT COUNT(*) FROM delivery_methods")->fetchColumn();

// Get instructors count (people linked to courses)
$instructorsCount = $db->query("
    SELECT COUNT(DISTINCT IDIR) FROM courses_people
")->fetchColumn();

// Get venues with classes count
$venuesWithClassesCount = $db->query("
    SELECT COUNT(DISTINCT VenueID)
    FROM classes
    WHERE VenueID IS NOT NULL
")->fetchColumn();

// Get recent classes (last 7 days)
$recentClasses = $db->query("
    SELECT cl.*, c.CourseName as course_title, v.VenueName as venue_name
    FROM classes cl
    LEFT JOIN courses c ON cl.CourseID = c.CourseID
    LEFT JOIN venues v ON cl.VenueID = v.VenueID
    WHERE cl.StartDate >= date('now', '-7 days')
    AND cl.StartDate <= date('now')
    ORDER BY cl.StartDate DESC
    LIMIT 5
")->fetchAll();

// Get upcoming classes (next 2 days, including next week if weekend)
$dayOfWeek = date('w'); // 0 = Sunday, 6 = Saturday
$daysToAdd = 2;

// If today is Thursday (4) or later, include next Monday/Tuesday
if ($dayOfWeek >= 4) {
    $daysToAdd = 2 + (7 - $dayOfWeek + 1); // Days to next Monday + 1 more day
}

$upcomingClasses = $db->query("
    SELECT cl.*, c.CourseName as course_title, v.VenueName as venue_name
    FROM classes cl
    LEFT JOIN courses c ON cl.CourseID = c.CourseID
    LEFT JOIN venues v ON cl.VenueID = v.VenueID
    WHERE cl.StartDate > date('now')
    AND cl.StartDate <= date('now', '+" . $daysToAdd . " days')
    ORDER BY cl.StartDate ASC
    LIMIT 10
")->fetchAll();

// Get popular courses (by number of classes)
$popularCourses = $db->query("
    SELECT c.*, COUNT(cl.ClassID) as class_count
    FROM courses c
    LEFT JOIN classes cl ON c.CourseID = cl.CourseID
    GROUP BY c.CourseID
    HAVING class_count > 0
    ORDER BY class_count DESC
    LIMIT 5
")->fetchAll();

// Get most active venues
$activeVenues = $db->query("
    SELECT v.*, COUNT(cl.ClassID) as class_count
    FROM venues v
    LEFT JOIN classes cl ON v.VenueID = cl.VenueID
    WHERE cl.ClassID IS NOT NULL
    GROUP BY v.VenueID
    ORDER BY class_count DESC
    LIMIT 5
")->fetchAll();
?>

<div class="container-fluid mt-4">
        <h1 class="mb-4">Dashboard</h1>

        <!-- Main Stats Row -->
        <div class="row g-3 mb-4">
            <div class="col-md-3 col-sm-6">
                <div class="card">
                    <div class="card-body">
                        <div class="d-flex justify-content-between align-items-center">
                            <div>
                                <p class="card-subtitle mb-2 text-body-secondary">Total Courses</p>
                                <p class="h2 card-title mb-0"><?php echo number_format($coursesCount); ?></p>
                            </div>
                            <i class="bi bi-book-fill fs-1 text-body-secondary"></i>
                        </div>
                        <div class="mt-2">
                            <small class="text-body-secondary">
                                <i class="bi bi-star-fill"></i> <?php echo $featuredCoursesCount; ?> featured
                                | <i class="bi bi-check-circle"></i> <?php echo $activeCoursesCount; ?> active
                            </small>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-md-3 col-sm-6">
                <div class="card">
                    <div class="card-body">
                        <div class="d-flex justify-content-between align-items-center">
                            <div>
                                <p class="card-subtitle mb-2 text-body-secondary">Total Classes</p>
                                <p class="h2 card-title mb-0"><?php echo number_format($classesCount); ?></p>
                            </div>
                            <i class="bi bi-calendar-event-fill fs-1 text-body-secondary"></i>
                        </div>
                        <div class="mt-2">
                            <small class="text-body-secondary">
                                <i class="bi bi-arrow-up-circle"></i> <?php echo $upcomingClassesCount; ?> upcoming
                                | <i class="bi bi-clock-history"></i> <?php echo $pastClassesCount; ?> past
                            </small>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-md-3 col-sm-6">
                <div class="card">
                    <div class="card-body">
                        <div class="d-flex justify-content-between align-items-center">
                            <div>
                                <p class="card-subtitle mb-2 text-body-secondary">Total People</p>
                                <p class="h2 card-title mb-0"><?php echo number_format($peopleCount); ?></p>
                            </div>
                            <i class="bi bi-people-fill fs-1 text-body-secondary"></i>
                        </div>
                        <div class="mt-2">
                            <small class="text-body-secondary">
                                <i class="bi bi-person-badge"></i> <?php echo $instructorsCount; ?> instructors
                            </small>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-md-3 col-sm-6">
                <div class="card ">
                    <div class="card-body">
                        <div class="d-flex justify-content-between align-items-center">
                            <div>
                                <p class="card-subtitle mb-2 text-body-secondary">Total Venues</p>
                                <p class="h2 card-title mb-0"><?php echo number_format($venuesCount); ?></p>
                            </div>
                            <i class="bi bi-geo-alt-fill fs-1 text-body-secondary"></i>
                        </div>
                        <div class="mt-2">
                            <small class="text-body-secondary">
                                <i class="bi bi-building"></i> <?php echo $venuesWithClassesCount; ?> with classes
                            </small>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Secondary Stats Row -->
        <div class="row g-3 mb-4">
            <div class="col-md-2 col-sm-4">
                <div class="card">
                    <div class="card-body text-center">
                        <i class="bi bi-diagram-3-fill fs-3"></i>
                        <p class="h5 mt-2 mb-1"><?php echo number_format($topicsCount); ?></p>
                        <small class="text-body-secondary">Topics</small>
                    </div>
                </div>
            </div>

            <div class="col-md-2 col-sm-4">
                <div class="card">
                    <div class="card-body text-center">
                        <i class="bi bi-people-fill fs-3"></i>
                        <p class="h5 mt-2 mb-1"><?php echo number_format($audiencesCount); ?></p>
                        <small class="text-body-secondary">Audiences</small>
                    </div>
                </div>
            </div>

            <div class="col-md-2 col-sm-4">
                <div class="card">
                    <div class="card-body text-center">
                        <i class="bi bi-laptop-fill fs-3"></i>
                        <p class="h5 mt-2 mb-1"><?php echo number_format($deliveryMethodsCount); ?></p>
                        <small class="text-body-secondary">Delivery Methods</small>
                    </div>
                </div>
            </div>

            <div class="col-md-2 col-sm-4">
                <div class="card">
                    <div class="card-body text-center">
                        <i class="bi bi-building fs-3"></i>
                        <p class="h5 mt-2 mb-1"><?php echo number_format($partnersCount); ?></p>
                        <small class="text-body-secondary">Partners</small>
                    </div>
                </div>
            </div>

            <div class="col-md-2 col-sm-4">
                <div class="card">
                    <div class="card-body text-center">
                        <i class="bi bi-grid-3x3-gap-fill fs-3"></i>
                        <p class="h5 mt-2 mb-1"><?php echo number_format($platformsCount); ?></p>
                        <small class="text-body-secondary">Platforms</small>
                    </div>
                </div>
            </div>

            <div class="col-md-2 col-sm-4">
                <div class="card">
                    <div class="card-body text-center">
                        <i class="bi bi-sticky-fill fs-3"></i>
                        <p class="h5 mt-2 mb-1"><?php echo number_format($notesCount); ?></p>
                        <small class="text-body-secondary">Notes</small>
                    </div>
                </div>
            </div>
        </div>

        <!-- Alert Stats -->
        <?php if ($changeRequestsCount > 0) : ?>
        <div class="alert alert-warning-subtle d-flex align-items-center mb-4" role="alert">
            <i class="bi bi-exclamation-triangle-fill me-2"></i>
            <div>
                <strong><?php echo $changeRequestsCount; ?> Change Requests</strong> pending review
            </div>
        </div>
        <?php endif; ?>

        <?php if ($coursesWithoutClassesCount > 0) : ?>
        <div class="alert alert-info-subtle d-flex align-items-center mb-4" role="alert">
            <i class="bi bi-info-circle-fill me-2"></i>
            <div>
                <strong><?php echo $coursesWithoutClassesCount; ?> Courses</strong> have no scheduled classes
            </div>
        </div>
        <?php endif; ?>

        <div class="row g-3">
            <!-- Upcoming Classes -->
            <div class="col-md-6">
                <div class="card h-100">
                    <div class="card-header bg-success-subtle">
                        <h2 class="h5 mb-0"><i class="bi bi-calendar-plus" aria-hidden="true"></i> Upcoming Classes (Next 7 Days)</h2>
                    </div>
                    <div class="card-body">
                        <?php if (empty($upcomingClasses)) : ?>
                            <p class="text-body-secondary">No upcoming classes in the next 2 days</p>
                        <?php else : ?>
                            <div class="list-group list-group-flush">
                                <?php foreach ($upcomingClasses as $class) : ?>
                                <a href="class_detail.php?id=<?php echo $class['ClassID']; ?>" class="list-group-item list-group-item-action">
                                    <div class="d-flex w-100 justify-content-between">
                                        <h3 class="h6 mb-1"><?php echo htmlspecialchars($class['course_title'] ?? $class['CourseName'] ?? 'Unknown Course'); ?></h3>
                                        <small class="text-body-secondary"><?php echo !empty($class['StartDate']) ? date('M j, D', strtotime($class['StartDate'])) : 'TBD'; ?></small>
                                    </div>
                                    <small class="text-body-secondary">
                                        <i class="bi bi-geo-alt"></i> <?php echo htmlspecialchars($class['venue_name'] ?? $class['VenueName'] ?? 'TBD'); ?>
                                        <?php if (!empty($class['StartTime'])) : ?>
                                            | <i class="bi bi-clock"></i> <?php echo htmlspecialchars($class['StartTime']); ?>
                                        <?php endif; ?>
                                    </small>
                                </a>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Recent Classes -->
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
                                <a href="class_detail.php?id=<?php echo $class['ClassID']; ?>" class="list-group-item list-group-item-action">
                                    <div class="d-flex w-100 justify-content-between">
                                        <h3 class="h6 mb-1"><?php echo htmlspecialchars($class['course_title'] ?? $class['CourseName'] ?? 'Unknown Course'); ?></h3>
                                        <small class="text-body-secondary"><?php echo !empty($class['StartDate']) ? date('M j, D', strtotime($class['StartDate'])) : 'TBD'; ?></small>
                                    </div>
                                    <small class="text-body-secondary">
                                        <i class="bi bi-geo-alt"></i> <?php echo htmlspecialchars($class['venue_name'] ?? $class['VenueName'] ?? 'TBD'); ?>
                                        <?php if (!empty($class['StartTime'])) : ?>
                                            | <i class="bi bi-clock"></i> <?php echo htmlspecialchars($class['StartTime']); ?>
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

        <div class="row g-3 mt-3">
            <!-- Popular Courses -->
            <div class="col-md-6">
                <div class="card h-100">
                    <div class="card-header bg-primary-subtle">
                        <h2 class="h5 mb-0"><i class="bi bi-trophy" aria-hidden="true"></i> Most Popular Courses</h2>
                    </div>
                    <div class="card-body">
                        <?php if (empty($popularCourses)) : ?>
                            <p class="text-body-secondary">No courses with classes yet</p>
                        <?php else : ?>
                            <div class="list-group list-group-flush">
                                <?php foreach ($popularCourses as $course) : ?>
                                <a href="course_view.php?id=<?php echo $course['CourseID']; ?>" class="list-group-item list-group-item-action">
                                    <div class="d-flex w-100 justify-content-between align-items-center">
                                        <div>
                                            <h3 class="h6 mb-1"><?php echo htmlspecialchars($course['CourseName']); ?></h3>
                                            <small class="text-body-secondary">Course ID: <?php echo htmlspecialchars($course['CourseID']); ?></small>
                                        </div>
                                        <span class="badge bg-primary rounded-pill"><?php echo $course['class_count']; ?> classes</span>
                                    </div>
                                </a>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Most Active Venues -->
            <div class="col-md-6">
                <div class="card h-100">
                    <div class="card-header bg-warning-subtle">
                        <h2 class="h5 mb-0"><i class="bi bi-building-check" aria-hidden="true"></i> Most Active Venues</h2>
                    </div>
                    <div class="card-body">
                        <?php if (empty($activeVenues)) : ?>
                            <p class="text-body-secondary">No venues with classes yet</p>
                        <?php else : ?>
                            <div class="list-group list-group-flush">
                                <?php foreach ($activeVenues as $venue) : ?>
                                <div class="list-group-item">
                                    <div class="d-flex w-100 justify-content-between align-items-center">
                                        <div>
                                            <h3 class="h6 mb-1"><?php echo htmlspecialchars($venue['VenueName']); ?></h3>
                                            <small class="text-body-secondary">
                                                <i class="bi bi-geo-alt"></i> <?php echo htmlspecialchars($venue['City'] ?? ''); ?>
                                                <?php if ($venue['StateProvince']) :
                                                    ?>, <?php echo htmlspecialchars($venue['StateProvince']); ?><?php
                                                endif; ?>
                                            </small>
                                        </div>
                                        <span class="badge bg-warning text-dark rounded-pill"><?php echo $venue['class_count']; ?> classes</span>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>

        <!-- Quick Actions -->
        <div class="card mt-4">
            <div class="card-header bg-secondary-subtle">
                <h2 class="h5 mb-0"><i class="bi bi-lightning-charge" aria-hidden="true"></i> Quick Actions</h2>
            </div>
            <div class="card-body">
                <div class="d-flex gap-2 flex-wrap">
                    <a href="courses.php" class="btn btn-outline-primary">
                        <i class="bi bi-book"></i> Browse Courses
                    </a>
                    <a href="upcoming_classes.php" class="btn btn-outline-success">
                        <i class="bi bi-calendar-check"></i> View Upcoming Classes
                    </a>
                    <a href="course_edit.php" class="btn btn-outline-info">
                        <i class="bi bi-pencil-square"></i> Edit Course
                    </a>
                    <a href="courses.php?featured=1" class="btn btn-outline-warning">
                        <i class="bi bi-star"></i> Featured Courses
                    </a>
                </div>
            </div>
        </div>
</div>

<?php require_once 'includes/footer.php'; ?>