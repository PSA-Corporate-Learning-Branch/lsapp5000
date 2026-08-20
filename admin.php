<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';

requireAuth(1);

$base = APP_BASE_PATH;
$authUser = getCurrentUser();
$userIdir = $authUser['idir'] ?? '';

// Handle claim action
if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCSRFToken($_POST['csrf_token'] ?? '')) {
    $action = $_POST['action'] ?? '';

    if ($action === 'claim' && $userIdir) {
        $classId = $_POST['ClassID'] ?? '';
        if ($classId) {
            $stmt = $db->prepare("
                UPDATE classes
                   SET assigned_person_id = (SELECT id FROM people WHERE idir = ? COLLATE NOCASE)
                 WHERE class_id = ?
            ");
            $stmt->execute([$userIdir, $classId]);
        }
    }

    header('Location: ' . $base . '/admin.php');
    exit;
}

$isHtmxRequest = !empty($_SERVER['HTTP_HX_REQUEST']);
$htmxTarget = $_SERVER['HTTP_HX_TARGET'] ?? '';
if ($isHtmxRequest) {
    ob_start();
}

$today = new DateTime();

// Get our sort options if provided
$courseSort = $_GET['course'] ?? 'requested';
$courseChangeSort = $_GET['course_change'] ?? 'requested';
$classSort = $_GET['class'] ?? 'requested';
$classChangeSort = $_GET['class_change'] ?? 'requested';

$courseOptions = [
    'requested' => ['column' => 'requested', 'label' => 'Date Requested'],
    'course' => ['column' => 'course_name', 'label' => 'Course Name'],
    'effective' => ['column' => 'effective_date', 'label' => 'Effective Date']
];

$courseChangeOptions = [
    'requested' => ['column' => 'cc.date_created', 'label' => 'Date Requested'],
    'category' => ['column' => 'cc.category', 'label' => 'Category'],
    'scope' => ['column' => "CASE cc.scope WHEN 'Minor' THEN 2 WHEN 'Moderate' THEN 1 WHEN 'Major' THEN 0 END", 'label' => 'Scope'],
    'progress' => ['column' => "CASE cc.progress WHEN 'Not Started' THEN 0 WHEN 'In Progress' THEN 1 WHEN 'In Review' THEN 2 WHEN 'Ready to Publish' THEN 3 WHEN 'Closed' THEN 4 END",
        'label' => 'Progress'],
    'assigned' => ['column' => 'assigned.name', 'label' => 'Assigned To']
];

$classOptions = [
    'requested' => ['column' => 'cl.requested', 'label' => 'Date Requested'],
    'course' => ['column' => 'cl.course_name', 'label' => 'Course Name'],
    'start' => ['column' => 'cl.start_date', 'label' => 'Start Date'],
    'assigned' => ['column' => 'ap.name', 'label' => 'Assigned To']
];

$classChangeOptions = [
    'requested' => ['column' => 'cc.date_requested', 'label' => 'Date Requested'],
    'start' => ['column' => 'cc.start_date', 'label' => 'Start Date'],
    'course' => ['column' => 'cc.course_name', 'label' => 'Course Name'],
    'action' => ['column' => "CASE WHEN cc.scheduled = '' OR cc.scheduled IS NULL THEN 1 ELSE 0 END ASC, cc.scheduled", 'label' => 'Action On']
];

// confirm valid sort options, else fallback to default
if (!array_key_exists($courseSort, $courseOptions)) {
    $courseSort = 'requested';
}
if (!array_key_exists($courseChangeSort, $courseChangeOptions)) {
    $courseChangeSort = 'requested';
}
if (!array_key_exists($classSort, $classOptions)) {
    $classSort = 'requested';
}
if (!array_key_exists($classChangeSort, $classChangeOptions)) {
    $classChangeSort = 'requested';
}

if ($isHtmxRequest) {
    header('HX-Push-Url: ?' . http_build_query([
        'course'        => $courseSort,
        'course_change' => $courseChangeSort,
        'class'         => $classSort,
        'class_change'  => $classChangeSort,
    ]));
}

// New Course Service Requests — Courses with status = 'Requested'
$requestedCoursesQuery = "
    SELECT 
        courses.course_id,
        courses.status,
        courses.course_name,
        courses.requested,
        courses.effective_date,
        courses.platform,
        people.name,
        people.preferred_name,
        people.last_name,
        people.idir
    FROM courses
    JOIN people ON courses.requested_by_person_id = people.id
    WHERE courses.status = 'Requested'
    ORDER BY {$courseOptions[$courseSort]['column']} ASC
";
$requestedCoursesStmt = $db->prepare($requestedCoursesQuery);
$requestedCoursesStmt->execute();
$requestedCourses = $requestedCoursesStmt->fetchAll();

// Admin Ids from Function
$adminTeamIds = $db->query("
    SELECT id
    FROM people 
    WHERE status = 'Active'
    AND id IN (
        SELECT person_id FROM functions_people
        WHERE function_id IN (
            SELECT id FROM functions
            WHERE description LIKE 'Learner Support Team%'
        )
    )
    ORDER BY name
")->fetchAll(PDO::FETCH_COLUMN);

if (!empty($adminTeamIds)) {
    $adminTeamPlaceholders = implode(',', array_fill(0, count($adminTeamIds), '?'));

    // Admin Team details for sidebar
    $adminsQuery = "
        SELECT idir, name, preferred_name, last_name, title, role_level, profile_image
        FROM people 
        WHERE status = 'Active'
        AND id IN ($adminTeamPlaceholders)
        ORDER BY name
    ";
    $adminsStmt = $db->prepare($adminsQuery);
    $adminsStmt->execute($adminTeamIds);
    $admins = $adminsStmt->fetchAll();

    // Pending Course Changes
    $courseChangesQuery = "
        SELECT cc.changeid, 
            courses.course_name, 
            cc.date_created, 
            cc.category, 
            cc.scope, 
            cc.progress,
            cc.urgent,
            assigned.name AS assigned_name,
            assigned.preferred_name AS assigned_preferred_name,
            assigned.last_name AS assigned_last_name,
            assigned.idir AS assigned_idir,
            requester.name AS requester_name,
            requester.preferred_name AS requester_preferred_name,
            requester.last_name AS requester_last_name,
            requester.idir AS requester_idir
        FROM courses_changes AS cc
        JOIN courses ON cc.courseid = courses.course_id
        JOIN people AS assigned ON cc.assign_to_id = assigned.id
        JOIN people AS requester ON cc.created_by_id = requester.id
        WHERE cc.approval_status IN ('Approved', 'Not Required')
        AND cc.progress != 'Closed'
        AND assigned.id IN ($adminTeamPlaceholders)
        ORDER BY {$courseChangeOptions[$courseChangeSort]['column']}
    ";
    $courseChangesStmt = $db->prepare($courseChangesQuery);
    $courseChangesStmt->execute($adminTeamIds);
    $courseChanges = $courseChangesStmt->fetchAll();
} else {
    $courseChanges = [];
    $admins = [];
}

// New Class Service Requests — classes with status = 'Requested'
$requestedClassesQuery = "
    SELECT cl.class_id, cl.course_name, cl.course_id, cl.start_date,
           ap.idir, ap.name, ap.preferred_name, ap.last_name
    FROM classes cl
    LEFT JOIN people ap ON ap.id = cl.assigned_person_id
    WHERE cl.status = 'Requested'
    ORDER BY {$classOptions[$classSort]['column']} ASC
";
$requestedClassesStmt = $db->prepare($requestedClassesQuery);
$requestedClassesStmt->execute();
$requestedClasses = $requestedClassesStmt->fetchAll();

// Pending Class Changes — service requests with status = 'Pending'
$upcomingDays = 7;
$classChangesQuery = "
    SELECT cc.id, cc.class_id, cc.course_name, cc.start_date, cc.city,
           cc.date_requested, cc.request, cc.request_type, cc.scheduled,
           rb.idir, rb.name, rb.preferred_name, rb.last_name
    FROM classes_changes cc
    LEFT JOIN people rb ON rb.id = cc.requested_by_person_id
    WHERE cc.status = 'Pending'
    ORDER BY {$classChangeOptions[$classChangeSort]['column']} ASC
";
$classChangesStmt = $db->prepare($classChangesQuery);
$classChangesStmt->execute();
$classChanges = $classChangesStmt->fetchAll();

$pendingChanges = [];
$upcomingChanges = [];

foreach ($classChanges as $change) {
    if (!empty($change['scheduled'])) {
        $daysAway = (int)((strtotime($change['scheduled']) - time()) / 86400);
        if ($daysAway > $upcomingDays) {
            $upcomingChanges[] = $change;
            continue;
        }
    }
    $pendingChanges[] = $change;
}

$page_title = 'LST Dashboard';
if (!$isHtmxRequest) {
    require_once 'includes/header.php';
}
if (!$isHtmxRequest) {
    require_once 'includes/header.php';
}
?>

<div id="dashboard-content" class="container-fluid">
    <div class="row">
        <!-- Sidebar -->
        <div class="col-md-3 bg-body-tertiary border-end p-4" style="min-height: 100vh;">
            <h2 class="h5 mb-3">LST Dashboard</h2>
            <p class="text-body-secondary small mb-3">Manage incoming class service requests and pending class changes.</p>

            <div class="mb-4">
                <p class="text-body-secondary text-uppercase small fw-semibold mb-2">Summary</p>
                <ul class="list-unstyled small">
                    <li class="d-flex justify-content-between mb-1">
                        <span>New Course Requests</span>
                        <span class="badge bg-secondary-subtle text-secondary-emphasis rounded-pill"><?= count($requestedCourses) ?></span>
                    </li>
                    <li class="d-flex justify-content-between mb-1">
                        <span>Pending Course Changes</span>
                        <span class="badge bg-secondary-subtle text-secondary-emphasis rounded-pill"><?= count($courseChanges) ?></span>
                    </li>
                    <li class="d-flex justify-content-between mb-1">
                        <span>New Class Requests</span>
                        <span class="badge bg-secondary-subtle text-secondary-emphasis rounded-pill"><?= count($requestedClasses) ?></span>
                    </li>
                    <li class="d-flex justify-content-between mb-1">
                        <span>Pending Class Changes</span>
                        <span class="badge bg-secondary-subtle text-secondary-emphasis rounded-pill"><?= count($pendingChanges) ?></span>
                    </li>
                    <li class="d-flex justify-content-between mb-1">
                        <span>Upcoming Class Changes</span>
                        <span class="badge bg-secondary-subtle text-secondary-emphasis rounded-pill"><?= count($upcomingChanges) ?></span>
                    </li>
                </ul>
            </div>

            <?php if (!empty($admins)) : ?>
            <details class="bg-light-subtle text-light-emphasis rounded border border-dark-subtle my-1 p-2">
                <summary>
                    <h3 class="h6 d-inline mb-2">Admin Team <span class="badge bg-secondary-subtle text-secondary-emphasis rounded-pill"><?= count($admins) ?></span></h3>
                </summary>
                <div class="list-group list-group-flush small mt-2">
                    <?php foreach ($admins as $a) : ?>
                    <a href="<?= $base ?>/person.php?id=<?= urlencode($a['idir']) ?>" class="list-group-item list-group-item-action rounded px-2 py-2 d-flex align-items-center gap-2">
                        <?php if (!empty($a['profile_image'])) : ?>
                            <img src="<?= $base ?>/profile-image.php?id=<?= urlencode($a['idir']) ?>" alt="" class="rounded-circle" width="28" height="28" style="object-fit: cover;">
                        <?php else : ?>
                            <?= profilePlaceholder(displayName($a), 28) ?>
                        <?php endif; ?>
                        <div class="flex-grow-1 min-width-0" style="min-width: 0;">
                            <div class="fw-semibold"><?= htmlspecialchars(displayName($a)) ?></div>
                            <?php if ($a['title']) : ?>
                                <div class="text-body-secondary small text-truncate"><?= htmlspecialchars($a['title']) ?></div>
                            <?php endif; ?>
                        </div>
                        <div class="d-flex flex-column align-items-end gap-1">
                            <?php if ((int)$a['role_level'] >= 2) : ?>
                                <span class="badge bg-danger-subtle text-danger-emphasis">Super</span>
                            <?php elseif ((int)$a['role_level'] >= 1) : ?>
                                <span class="badge bg-warning-subtle text-warning-emphasis">Admin</span>
                            <?php endif; ?>
                        </div>
                    </a>
                    <?php endforeach; ?>
                </div>
            </details>
            <?php else : ?>
            <details class="bg-light-subtle text-light-emphasis rounded border border-dark-subtle my-1 p-2">
                <summary>
                    <h3 class="h6 d-inline mb-2">Admin Team <span class="badge bg-danger-subtle text-danger-emphasis rounded-pill">!</span></h3>
                </summary>
                <div class="list-group small mt-2">
                    <div class="list-group-item rounded px-2 py-2 d-flex align-items-center gap-2">
                        <div class="flex-grow-1">
                            <div class="fw-semibold">Warning</div>
                            <div class="text-body-secondary small text-truncate">No admin users found. Please verify configuration</div>
                        </div>
                    </div>
                </div>
            </details>
            <?php endif; ?>
        </div>

        <!-- Main Content -->
        <div class="col p-4">
            <h1 class="h3 mb-4">LST Dashboard <?= docInfoIcon('docs/guides/admin/dashboard.md', 'About the admin dashboard') ?></h1>

            <div class="row g-4">

                <!-- New Course Service Requests -->
                <?php
                if ($isHtmxRequest && $htmxTarget === 'course-requests') {
                    ob_end_clean();
                }
                ?>
                <div id="course-requests" class="col-lg-6 col-md-12">
                    <div class="card h-100">
                        <div class="card-header">
                            <div class="d-flex justify-content-between">
                                <h2 class="h6 mb-0">
                                    New Course Service Requests
                                    <span class="badge bg-secondary-subtle text-secondary-emphasis rounded-pill"><?= count($requestedCourses) ?></span>
                                    <div class="text-body-secondary small">by <?= $courseOptions[$courseSort]['label'] ?></div>
                                </h2>
                                <div class="btn-group">
                                    <button class="btn btn-secondary btn-sm dropdown-toggle align-self-center" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                                        Sort
                                    </button>
                                    <ul class="dropdown-menu">
                                        <?php foreach ($courseOptions as $key => $option) : ?>
                                        <li>
                                            <a class="dropdown-item <?= $courseSort == $key ? 'active' : '' ?>" 
                                            <?= $courseSort == $key ? 'aria-current="page"' : '' ?>
                                            href="?<?= htmlspecialchars(updateQueryString('course', $key)) ?>"
                                            hx-get="?<?= htmlspecialchars(updateQueryString('course', $key)) ?>"
                                            hx-target="#course-requests" hx-swap="outerHTML"><?= $option['label'] ?></a>
                                        </li>
                                        <?php endforeach; ?>
                                    </ul>
                                </div>
                            </div>
                        </div>
                        <?php if (empty($requestedCourses)) : ?>
                            <div class="card-body">
                                <p class="text-body-secondary mb-0">No new course requests.</p>
                            </div>
                        <?php else : ?>
                            <div class="list-group list-group-flush">
                            <?php foreach ($requestedCourses as $course) : ?>
                                <?php $requestedDate = new DateTime($course['requested'] ?? ''); ?>
                                <?php $effectiveDate = $course['effective_date'] ? new DateTime($course['effective_date']) : ''; ?>
                                <a class="list-group-item list-group-item-action" href="course.php?id=<?= urlencode($course['course_id']) ?>">
                                    <div class="d-flex justify-content-between align-items-start mb-1 px-1">
                                        <small class="text-secondary"><?= $today->diff($requestedDate)->days ?> days ago</small>
                                        <div class="badge text-secondary-emphasis float-end bg-secondary-subtle mb-1"><?= htmlspecialchars($course['platform']) ?></div>
                                    </div>
                                    <div class="d-flex mb-1 ps-3">
                                        <h3 class="h5 text-primary-emphasis"><?= htmlspecialchars($course['course_name']) ?></h3>
                                    </div>
                                    <div class="d-flex justify-content-between align-items-start mb-1">
                                        <small class="text-secondary">Requested <?= $requestedDate->format('M j') ?> by <?= htmlspecialchars(displayName($course, 'short')) ?></small>
                                        <?php if ($effectiveDate) : ?>
                                            <small class="text-secondary">Effective date: <?= $effectiveDate->format('M j') ?></small>
                                        <?php endif; ?>
                                    </div>
                                </a>
                            <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
                <?php
                if ($isHtmxRequest && $htmxTarget === 'course-requests') {
                    exit;
                }
                ?>

                <!-- Pending Course Changes -->
                <?php
                if ($isHtmxRequest && $htmxTarget === 'course-changes') {
                    ob_end_clean();
                }
                ?>
                <div id="course-changes" class="col-lg-6 col-md-12">
                    <div class="card h-100">
                        <div class="card-header">
                            <div class="d-flex justify-content-between">
                                <h2 class="h6 mb-0">
                                    Pending Course Changes<?= docInfoIcon('docs/guides/change-requests.md', 'About Change Requests') ?>
                                    <span class="badge bg-secondary-subtle text-secondary-emphasis rounded-pill"><?= count($courseChanges) ?></span>
                                    <div class="text-body-secondary small">by <?= $courseChangeOptions[$courseChangeSort]['label'] ?></div>
                                </h2>
                                <div class="btn-group">
                                    <button class="btn btn-secondary btn-sm dropdown-toggle align-self-center" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                                        Sort
                                    </button>
                                    <ul class="dropdown-menu">
                                        <?php foreach ($courseChangeOptions as $key => $option) : ?>
                                        <li>
                                            <a class="dropdown-item <?= $courseChangeSort == $key ? 'active' : '' ?>"
                                            <?= $courseChangeSort == $key ? 'aria-current="page"' : '' ?>
                                            href="?<?= htmlspecialchars(updateQueryString('course_change', $key)) ?>"
                                            hx-get="?<?= htmlspecialchars(updateQueryString('course_change', $key)) ?>"
                                            hx-target="#course-changes" hx-swap="outerHTML"><?= $option['label'] ?></a>
                                        </li>
                                        <?php endforeach; ?>
                                    </ul>
                                </div>
                            </div>
                        </div>
                        <?php if (empty($courseChanges)) : ?>
                            <div class="card-body">
                                <?php if (!empty($admins)) : ?>
                                    <p class="text-body-secondary mb-0">No pending course changes.</p>
                                <?php else : ?>
                                    <p class="alert text-warning-emphasis bg-warning-subtle mb-0">No admin users found. Please verify configuration.</p>
                                <?php endif; ?>
                            </div>
                        <?php else : ?>
                            <div class="list-group list-group-flush">
                                <?php foreach ($courseChanges as $change) : ?>
                                    <?php $changeRequestedDate = new DateTime(); ?>
                                    <?php $changeRequestedDate->setTimestamp($change['date_created']); ?>
                                    <a class="list-group-item list-group-item-action" href="./course-changes/view.php?id=<?= urlencode($change['changeid']) ?>">
                                        <div class="d-flex mb-1 px-1">
                                            <small class="text-secondary"><?= $today->diff($changeRequestedDate)->days ?> days ago</small>
                                            <span class="badge text-secondary-emphasis bg-secondary-subtle ms-auto mx-1 mb-1"><?= htmlspecialchars($change['progress']) ?></span>
                                            <span class="badge text-secondary-emphasis bg-secondary-subtle mx-1 mb-1"><?= htmlspecialchars($change['scope']) ?></span>
                                            <?php if ($change['urgent']) : ?>
                                                <span class="badge text-danger-emphasis bg-danger-subtle mx-1 mb-1">Urgent</span>
                                            <?php endif; ?>
                                        </div>
                                        <div class="mb-1 ps-3">
                                            <div class="h6 m-0 p-0"> <?= htmlspecialchars($change['category']) ?></div>
                                            <h3 class="h5 text-primary-emphasis m-0 py-1"><?= htmlspecialchars($change['course_name']) ?></h3>
                                        </div>
                                        <div class="d-flex justify-content-between align-items-start mb-1">
                                            <small class="text-secondary">Requested
                                                <?= $changeRequestedDate->format('M j') ?>
                                               by <?= htmlspecialchars(displayName(personFromPrefix($change, 'requester_'), 'short')) ?>
                                            </small>
                                            <small class="text-secondary">Assigned to <?= htmlspecialchars(displayName(personFromPrefix($change, 'assigned_'), 'short')) ?></small>
                                        </div>
                                    </a>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
                <?php
                if ($isHtmxRequest && $htmxTarget === 'course-changes') {
                    exit;
                }
                ?>

                <!-- New Class Service Requests -->
                <?php
                if ($isHtmxRequest && $htmxTarget === 'class-requests') {
                    ob_end_clean();
                }
                ?>
                <div id="class-requests" class="col-lg-6 col-md-12">
                    <div class="card h-100">
                        <div class="card-header">
                            <div class="d-flex justify-content-between">
                                <h2 class="h6 mb-0">
                                    New Class Service Requests<?= docInfoIcon('docs/guides/classes.md', 'About class service requests') ?>
                                    <span class="badge bg-secondary-subtle text-secondary-emphasis rounded-pill"><?= count($requestedClasses) ?></span>
                                    <div class="text-body-secondary small">by <?= $classOptions[$classSort]['label'] ?></div>
                                </h2>
                                <div class="btn-group">
                                    <button class="btn btn-secondary btn-sm dropdown-toggle align-self-center" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                                        Sort
                                    </button>
                                    <ul class="dropdown-menu">
                                        <?php foreach ($classOptions as $key => $option) : ?>
                                        <li>
                                            <a class="dropdown-item <?= $classSort == $key ? 'active' : '' ?>"
                                            <?= $classSort == $key ? 'aria-current="page"' : '' ?>
                                            href="?<?= htmlspecialchars(updateQueryString('class', $key)) ?>"
                                            hx-get="?<?= htmlspecialchars(updateQueryString('class', $key)) ?>"
                                            hx-target="#class-requests" hx-swap="outerHTML"><?= $option['label'] ?></a>
                                        </li>
                                        <?php endforeach; ?>
                                    </ul>
                                </div>
                            </div>
                        </div>
                        <?php if (empty($requestedClasses)) : ?>
                            <div class="card-body">
                                <p class="text-body-secondary mb-0">No new class service requests.</p>
                            </div>
                        <?php else : ?>
                            <div class="table-responsive">
                                <table class="table table-hover align-middle mb-0">
                                    <thead>
                                        <tr>
                                            <th>Claimed</th>
                                            <th>Date</th>
                                            <th>Course</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($requestedClasses as $class) : ?>
                                            <tr>
                                                <td>
                                                    <?php if (empty($class['idir'])) : ?>
                                                        <form method="post" action="<?= $base ?>/admin.php">
                                                            <?= csrfField() ?>
                                                            <input type="hidden" name="action" value="claim">
                                                            <input type="hidden" name="ClassID" value="<?= htmlspecialchars($class['class_id']) ?>">
                                                            <button type="submit" class="btn btn-sm btn-outline-secondary">Claim</button>
                                                        </form>
                                                    <?php else : ?>
                                                        <a href="<?= $base ?>/person.php?id=<?= urlencode($class['idir']) ?>"><?= htmlspecialchars(displayName($class, 'short')) ?></a>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="text-nowrap">
                                                    <a href="<?= $base ?>/class.php?id=<?= urlencode($class['class_id']) ?>">
                                                        <?= !empty($class['start_date']) ? date('M j, Y', strtotime($class['start_date'])) : 'TBD' ?>
                                                    </a>
                                                </td>
                                                <td>
                                                    <a href="<?= $base ?>/course.php?id=<?= urlencode($class['course_id']) ?>">
                                                        <?= htmlspecialchars($class['course_name'] ?: 'Unknown') ?>
                                                    </a>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
                <?php
                if ($isHtmxRequest && $htmxTarget === 'class-requests') {
                    exit;
                }
                ?>

                <!-- Pending Class Changes -->
                <?php
                if ($isHtmxRequest && $htmxTarget === 'class-changes') {
                    ob_end_clean();
                }
                ?>
                <div id="class-changes" class="col-lg-6 col-md-12">
                    <div class="card h-100">
                        <div class="card-header">
                            <div class="d-flex justify-content-between">
                                <h2 class="h6 mb-0">
                                    Pending Class Changes
                                    <span class="badge bg-secondary-subtle text-secondary-emphasis rounded-pill"><?= count($pendingChanges) ?></span>
                                    <div class="text-body-secondary small">by <?= $classChangeOptions[$classChangeSort]['label'] ?></div>
                                </h2>
                                <div class="btn-group">
                                    <button class="btn btn-secondary btn-sm dropdown-toggle align-self-center" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                                        Sort
                                    </button>
                                    <ul class="dropdown-menu">
                                        <?php foreach ($classChangeOptions as $key => $option) : ?>
                                        <li>
                                            <a class="dropdown-item <?= $classChangeSort == $key ? 'active' : '' ?>"
                                            <?= $classChangeSort == $key ? 'aria-current="page"' : '' ?>
                                            href="?<?= htmlspecialchars(updateQueryString('class_change', $key)) ?>"
                                            hx-get="?<?= htmlspecialchars(updateQueryString('class_change', $key)) ?>"
                                            hx-target="#class-changes" hx-swap="outerHTML"><?= $option['label'] ?></a>
                                        </li>
                                        <?php endforeach; ?>
                                    </ul>
                                </div>
                            </div>
                        </div>
                        <?php if (empty($pendingChanges)) : ?>
                            <div class="card-body">
                                <p class="text-body-secondary mb-0">No pending class changes.</p>
                            </div>
                        <?php else : ?>
                            <div class="list-group list-group-flush">
                                <?php foreach ($pendingChanges as $change) :
                                    $urgency = 'secondary';
                                    $actionLabel = '';
                                    if (!empty($change['scheduled'])) {
                                        $daysAway = (int)((strtotime($change['scheduled']) - time()) / 86400);
                                        $actionLabel = date('M j', strtotime($change['scheduled']));
                                        if ($daysAway <= 0) {
                                            $urgency = 'danger';
                                        } elseif ($daysAway <= $upcomingDays) {
                                            $urgency = 'warning';
                                        }
                                    }
                                    if ($change['request_type'] === 'Cancel') {
                                        $urgency = 'danger';
                                    }
                                    ?>
                                    <div class="list-group-item list-group-item-action">
                                        <div class="d-flex justify-content-between align-items-start mb-1">
                                            <a href="<?= $base ?>/class.php?id=<?= urlencode($change['class_id']) ?>">
                                                <?= !empty($change['start_date']) ? date('M j', strtotime($change['start_date'])) : '' ?>
                                                <?= htmlspecialchars($change['course_name'] ?: '') ?>
                                                <?= !empty($change['city']) ? 'in ' . htmlspecialchars($change['city']) : '' ?>
                                            </a>
                                            <?php if ($actionLabel) : ?>
                                                <small class="text-<?= $urgency ?>-emphasis fw-semibold text-nowrap ms-2">Action: <?= $actionLabel ?></small>
                                            <?php endif; ?>
                                        </div>
                                        <div class="alert alert-<?= $urgency ?> mb-1 p-2">
                                            <?php if ($change['request_type']) : ?>
                                                <strong><?= htmlspecialchars($change['request_type']) ?></strong>
                                            <?php endif; ?>
                                            <?= htmlspecialchars($change['request'] ?: '') ?>
                                        </div>
                                        <small class="text-body-secondary">
                                            Requested <?= !empty($change['date_requested']) ? date('M j', strtotime($change['date_requested'])) : '' ?>
                                            by <a href="<?= $base ?>/person.php?id=<?= urlencode($change['idir'] ?? '') ?>"><?= htmlspecialchars(displayName($change, 'short')) ?></a>
                                        </small>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    

                    <?php if (!empty($upcomingChanges)) : ?>
                    <details class="mt-3">
                        <summary class="h6 mb-2 ms-2">
                            Upcoming Class Changes
                            <span class="badge bg-secondary-subtle text-secondary-emphasis rounded-pill"><?= count($upcomingChanges) ?></span>
                        </summary>
                        <div class="list-group list-group-flush">
                            <?php foreach ($upcomingChanges as $change) :
                                $alertClass = 'secondary';
                                if ($change['request_type'] === 'Cancel') {
                                    $alertClass = 'danger';
                                }
                                ?>
                                <div class="list-group-item">
                                    <div class="d-flex justify-content-between align-items-start mb-1">
                                        <a href="<?= $base ?>/class.php?id=<?= urlencode($change['class_id']) ?>">
                                            <?= !empty($change['start_date']) ? date('M j', strtotime($change['start_date'])) : '' ?>
                                            <?= htmlspecialchars($change['course_name'] ?: '') ?>
                                            <?= !empty($change['city']) ? 'in ' . htmlspecialchars($change['city']) : '' ?>
                                        </a>
                                        <small class="text-body-secondary text-nowrap ms-2">
                                            Action: <?= date('M j', strtotime($change['scheduled'])) ?>
                                        </small>
                                    </div>
                                    <div class="alert alert-<?= $alertClass ?> mb-1 p-2">
                                        <?php if ($change['request_type']) : ?>
                                            <strong><?= htmlspecialchars($change['request_type']) ?></strong>
                                        <?php endif; ?>
                                        <?= htmlspecialchars($change['request'] ?: '') ?>
                                    </div>
                                    <small class="text-body-secondary">
                                        Requested <?= !empty($change['date_requested']) ? date('M j', strtotime($change['date_requested'])) : '' ?>
                                        by <a href="<?= $base ?>/person.php?id=<?= urlencode($change['idir'] ?? '') ?>"><?= htmlspecialchars(displayName($change, 'short')) ?></a>
                                    </small>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </details>
                    <?php endif; ?>
                    </div>
                </div>
                <?php
                if ($isHtmxRequest && $htmxTarget === 'class-changes') {
                    exit;
                }
                ?>

            </div>
        </div>
    </div>
</div>

<?php require_once 'includes/footer.php'; ?>
