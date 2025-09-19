<?php
require_once 'auth.php';
require_once 'db_connection.php';
require_once 'Parsedown.php';

// Require authentication to view courses
requireAuth();

$courseId = $_GET['id'] ?? 0;

if (!$courseId) {
    header('Location: courses.php');
    exit;
}

// Get course details
$courseStmt = $db->prepare("SELECT * FROM courses WHERE CourseID = :id");
$courseStmt->execute([':id' => $courseId]);
$course = $courseStmt->fetch();

if (!$course) {
    header('Location: courses.php');
    exit;
}

// Get recent and upcoming classes (from last 30 days forward)
$classesStmt = $db->prepare("
    SELECT c.*, v.VenueName, v.City, v.Address
    FROM classes c
    LEFT JOIN venues v ON c.VenueID = v.VenueID
    WHERE c.CourseID = :courseId 
    AND (c.StartDate >= date('now', '-30 days') OR c.StartDate IS NULL)
    ORDER BY 
        CASE WHEN c.StartDate IS NULL THEN 1 ELSE 0 END,
        c.StartDate ASC
");
$classesStmt->execute([':courseId' => $courseId]);
$classes = $classesStmt->fetchAll();

// Get course instructors/facilitators with most recent first per role
$peopleStmt = $db->prepare("
    SELECT cp.*, p.Name, p.Email, p.Title
    FROM courses_people cp
    JOIN people p ON cp.IDIR = p.IDIR
    WHERE cp.CourseID = :courseId
    ORDER BY cp.Role, cp.Date DESC, p.Name
");
$peopleStmt->execute([':courseId' => $courseId]);
$allPeople = $peopleStmt->fetchAll();

// Organize people by role and identify current vs previous
$peopleByRole = [];
$currentPeople = [];
$previousPeople = [];

foreach ($allPeople as $person) {
    $role = $person['Role'];
    
    if (!isset($peopleByRole[$role])) {
        $peopleByRole[$role] = [];
    }
    
    $peopleByRole[$role][] = $person;
}

// For each role, first person is current (most recent), rest are previous
foreach ($peopleByRole as $role => $rolePeople) {
    if (count($rolePeople) > 0) {
        $currentPeople[$role] = $rolePeople[0]; // Most recent
        
        if (count($rolePeople) > 1) {
            for ($i = 1; $i < count($rolePeople); $i++) {
                if (!isset($previousPeople[$role])) {
                    $previousPeople[$role] = [];
                }
                $previousPeople[$role][] = $rolePeople[$i];
            }
        }
    }
}

// Get active change requests for this course
$activeChangesStmt = $db->prepare("
    SELECT changeid, category, description, scope, urgent, progress,
           date_created, created_by, assign_to
    FROM courses_changes
    WHERE courseid = :courseId
    AND progress != 'Closed'
    ORDER BY urgent DESC, date_created DESC
");
$activeChangesStmt->execute([':courseId' => $courseId]);
$activeChanges = $activeChangesStmt->fetchAll();

// Get completed change requests for this course
$completedChangesStmt = $db->prepare("
    SELECT changeid, category, description, scope, urgent, progress,
           date_created, date_modified, created_by, assign_to
    FROM courses_changes
    WHERE courseid = :courseId
    AND progress = 'Closed'
    ORDER BY date_modified DESC
    LIMIT 20
");
$completedChangesStmt->execute([':courseId' => $courseId]);
$completedChanges = $completedChangesStmt->fetchAll();

// Load change request categories from database
$categoriesStmt = $db->prepare("
    SELECT category, guidance
    FROM courses_changes_categories
    WHERE active = 1
    ORDER BY sort_order, category
");
$categoriesStmt->execute();
$categoriesData = $categoriesStmt->fetchAll();
$categories = array_column($categoriesData, 'category');

// Initialize Parsedown for markdown conversion
$parsedown = new Parsedown();

$page_title = htmlspecialchars($course['CourseName']) . ' - Course Details';
include 'includes/header.php'; 
?>
    
    <div class="container-fluid">
        <div class="row">
            <!-- Main Content -->
            <div class="col-12">
                <!-- Header -->
                <div class="p-4 mb-4">
                    <nav aria-label="breadcrumb">
                        <ol class="breadcrumb mb-3">
                            <li class="breadcrumb-item"><a href="courses.php">Courses</a></li>
                            <li class="breadcrumb-item active" aria-current="page"><?= htmlspecialchars($course['CourseShort'] ?? $course['CourseName']) ?></li>
                        </ol>
                    </nav>
                    
                    <div class="d-flex justify-content-between align-items-start">
                        <div>
                            <h1 class="mb-3"><?= htmlspecialchars($course['CourseName']) ?></h1>
                            <?php 
                            $launchUrl = null;
                            if ($course['Platform'] === 'PSA Learning System' && $course['ELMCourseID']) {
                                // For PSA Learning System courses, always use the constructed URL
                                $launchUrl = 'https://learning.gov.bc.ca/psc/CHIPSPLM/EMPLOYEE/ELM/c/LM_OD_EMPLOYEE_FL.LM_CRS_DTL_FL.GBL?Page=LM_CRS_DTL_FL&Action=U&ForceSearch=Y&LM_CI_ID=' . $course['ELMCourseID'];
                            } elseif ($course['RegistrationLink']) {
                                $launchUrl = $course['RegistrationLink'];
                            } elseif ($course['eLearning']) {
                                $launchUrl = $course['eLearning'];
                            } elseif ($course['PathLive']) {
                                $launchUrl = $course['PathLive'];
                            }
                            ?>
                            <?php if ($launchUrl): ?>
                                <div class="mb-3">
                                    <a href="<?= htmlspecialchars($launchUrl) ?>" target="_blank" class="btn btn-primary btn-lg">Launch Course</a>
                                </div>
                            <?php endif; ?>
                            <div class="d-flex flex-wrap gap-2">
                                <span class="badge bg-<?= $course['Status'] === 'Active' ? 'success' : ($course['Status'] === 'Inactive' ? 'secondary' : 'warning') ?>">
                                    <?= htmlspecialchars($course['Status'] ?? 'N/A') ?>
                                </span>
                                <?php if ($course['Method']): ?>
                                    <span class="badge bg-primary"><?= htmlspecialchars($course['Method']) ?></span>
                                <?php endif; ?>
                                <?php if ($course['Topics']): ?>
                                    <span class="badge bg-info text-dark"><?= htmlspecialchars($course['Topics']) ?></span>
                                <?php endif; ?>
                                <?php if ($course['Audience']): ?>
                                    <span class="badge bg-success"><?= htmlspecialchars($course['Audience']) ?></span>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="d-flex gap-2">
                            <?php if (!empty($categories)): ?>
                                <div class="dropdown">
                                    <button class="btn btn-success dropdown-toggle" type="button" id="changeRequestDropdown" data-bs-toggle="dropdown" aria-expanded="false">
                                        Request Change
                                    </button>
                                    <ul class="dropdown-menu" aria-labelledby="changeRequestDropdown">
                                        <?php foreach ($categories as $category): ?>
                                            <li>
                                                <a class="dropdown-item" href="course-changes/create.php?courseid=<?= urlencode($courseId) ?>&category=<?= urlencode($category) ?>">
                                                    <?= htmlspecialchars($category) ?>
                                                </a>
                                            </li>
                                        <?php endforeach; ?>
                                        <li><hr class="dropdown-divider"></li>
                                        <li>
                                            <a class="dropdown-item" href="course-changes/create.php?courseid=<?= urlencode($courseId) ?>">
                                                <em>Other / General Request</em>
                                            </a>
                                        </li>
                                    </ul>
                                </div>
                            <?php else: ?>
                                <a href="course-changes/create.php?courseid=<?= urlencode($courseId) ?>" class="btn btn-success">
                                    Request Change
                                </a>
                            <?php endif; ?>
                            <a href="course_edit.php?id=<?= $courseId ?>" class="btn btn-outline-warning">Edit Course</a>
                        </div>
                    </div>
                </div>
                
                <div class="container-fluid">
                    <div class="row">
                        <!-- Left Column -->
                        <div class="col-lg-4">
                            <!-- Additional Details Card -->
                            <div class="card bg-body-tertiary mb-4">
                                <div class="card-header">
                                    <h5 class="mb-0">Additional Details</h5>
                                </div>
                                <div class="card-body">
                                    <dl class="mb-0">
                                        <?php if ($course['ItemCode']): ?>
                                            <dt>Item Code</dt>
                                            <dd class="mb-3"><?= htmlspecialchars($course['ItemCode']) ?></dd>
                                        <?php endif; ?>

                                        <?php if ($course['ServiceLine']): ?>
                                            <dt>Service Line</dt>
                                            <dd class="mb-3"><?= htmlspecialchars($course['ServiceLine']) ?></dd>
                                        <?php endif; ?>

                                        <?php if ($course['Keywords']): ?>
                                            <dt>Keywords</dt>
                                            <dd class="mb-3"><?= htmlspecialchars($course['Keywords']) ?></dd>
                                        <?php endif; ?>

                                        <?php if ($course['Developer']): ?>
                                            <dt>Developer</dt>
                                            <dd class="mb-3"><?= htmlspecialchars($course['Developer']) ?></dd>
                                        <?php endif; ?>

                                        <?php if ($course['Requested']): ?>
                                            <dt>Date Created</dt>
                                            <dd class="<?= $course['RequestedBy'] ? 'mb-2' : 'mb-3' ?>"><?= htmlspecialchars($course['Requested']) ?></dd>
                                        <?php endif; ?>

                                        <?php if ($course['RequestedBy']): ?>
                                            <dt>Requested By</dt>
                                            <dd class="mb-3"><?= htmlspecialchars($course['RequestedBy']) ?></dd>
                                        <?php endif; ?>

                                        <?php if ($course['Modified']): ?>
                                            <dt>Last Modified</dt>
                                            <dd class="mb-0"><?= htmlspecialchars($course['Modified']) ?></dd>
                                        <?php endif; ?>
                                    </dl>
                                </div>
                            </div>

                            <?php if (count($currentPeople) > 0): ?>
                            <div class="card bg-body-tertiary mb-4">
                                <div class="card-header">
                                    <h5 class="mb-0">Course Team</h5>
                                </div>
                                <div class="card-body">
                                    <?php foreach ($currentPeople as $role => $person): ?>
                                        <h6 class="text-info <?= $role === array_key_first($currentPeople) ? '' : 'mt-3' ?>"><?= htmlspecialchars($role) ?></h6>
                                        <div class="mb-2">
                                            <strong><?= htmlspecialchars($person['Name']) ?></strong>
                                            <?php if ($person['Date']): ?>
                                                <small class="text-success ms-2">(Since <?= htmlspecialchars($person['Date']) ?>)</small>
                                            <?php endif; ?>
                                            <?php if ($person['Title']): ?>
                                                <br><small class="text-body-secondary"><?= htmlspecialchars($person['Title']) ?></small>
                                            <?php endif; ?>
                                            <?php if ($person['Email']): ?>
                                                <br><a href="mailto:<?= htmlspecialchars($person['Email']) ?>" class="small"><?= htmlspecialchars($person['Email']) ?></a>
                                            <?php endif; ?>
                                        </div>
                                    <?php endforeach; ?>

                                    <?php if (count($previousPeople) > 0): ?>
                                        <details class="mt-4">
                                            <summary class="text-body-secondary small" style="cursor: pointer;">
                                                Previous Team Members
                                            </summary>
                                            <div class="mt-2">
                                                <?php foreach ($previousPeople as $role => $rolePeople): ?>
                                                    <h6 class="text-info mt-3 small"><?= htmlspecialchars($role) ?></h6>
                                                    <?php foreach ($rolePeople as $person): ?>
                                                        <div class="mb-2 small">
                                                            <strong><?= htmlspecialchars($person['Name']) ?></strong>
                                                            <?php if ($person['Date']): ?>
                                                                <span class="text-body-secondary ms-2">(<?= htmlspecialchars($person['Date']) ?>)</span>
                                                            <?php endif; ?>
                                                            <?php if ($person['Title']): ?>
                                                                <br><small class="text-body-secondary"><?= htmlspecialchars($person['Title']) ?></small>
                                                            <?php endif; ?>
                                                        </div>
                                                    <?php endforeach; ?>
                                                <?php endforeach; ?>
                                            </div>
                                        </details>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <?php endif; ?>
                        </div>

                        <!-- Right Column -->
                        <div class="col-lg-8">
                            <!-- Recent & Upcoming Classes - Moved to top right -->
                            <div class="card bg-body-tertiary mb-4">
                                <div class="card-header text-white">
                                    <h5 class="mb-0">Recent & Upcoming Classes</h5>
                                </div>
                                <div class="card-body">
                                    <?php if (count($classes) > 0): ?>
                                        <div class="table-responsive">
                                            <table class="table table-hover">
                                                <thead>
                                                    <tr>
                                                        <th>Start Date</th>
                                                        <th>End Date</th>
                                                        <th>Location</th>
                                                        <th>Status</th>
                                                        <th>Enrollment</th>
                                                        <th>Delivery</th>
                                                        <th>Actions</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    <?php foreach ($classes as $class): ?>
                                                    <tr>
                                                        <td><?= $class['StartDate'] ? date('M j, Y', strtotime($class['StartDate'])) : 'TBD' ?></td>
                                                        <td><?= $class['EndDate'] ? date('M j, Y', strtotime($class['EndDate'])) : 'TBD' ?></td>
                                                        <td>
                                                            <?php if ($class['VenueName']): ?>
                                                                <strong><?= htmlspecialchars($class['VenueName']) ?></strong><br>
                                                                <small class="text-body-secondary"><?= htmlspecialchars($class['City'] ?? '') ?></small>
                                                            <?php else: ?>
                                                                <span class="text-body-secondary">TBD</span>
                                                            <?php endif; ?>
                                                        </td>
                                                        <td>
                                                            <span class="badge bg-<?= $class['Status'] === 'Active' ? 'success' : ($class['Status'] === 'Cancelled' ? 'danger' : 'warning') ?>">
                                                                <?= htmlspecialchars($class['Status'] ?? 'N/A') ?>
                                                            </span>
                                                        </td>
                                                        <td>
                                                            <?= $class['Enrolled'] ?? 0 ?> / <?= $class['MaxEnroll'] ?? 'N/A' ?>
                                                            <?php if ($class['Waitlisted'] > 0): ?>
                                                                <br><small class="text-warning">(<?= $class['Waitlisted'] ?> waitlisted)</small>
                                                            <?php endif; ?>
                                                        </td>
                                                        <td><?= htmlspecialchars($class['DeliveryMethod'] ?? 'N/A') ?></td>
                                                        <td>
                                                            <div class="btn-group btn-group-sm" role="group">
                                                                <a href="class_detail.php?id=<?= $class['ClassID'] ?>" class="btn btn-outline-info">View</a>
                                                                <?php if ($class['WebinarLink']): ?>
                                                                    <a href="<?= htmlspecialchars($class['WebinarLink']) ?>" target="_blank" class="btn btn-outline-primary">Join</a>
                                                                <?php endif; ?>
                                                            </div>
                                                        </td>
                                                    </tr>
                                                    <?php endforeach; ?>
                                                </tbody>
                                            </table>
                                        </div>
                                    <?php else: ?>
                                        <p class="text-center text-body-secondary mb-0">No upcoming classes scheduled for this course.</p>
                                    <?php endif; ?>
                                </div>
                            </div>

                            <!-- Active Change Requests -->
                            <?php if (!empty($activeChanges)): ?>
                            <div class="card bg-body-tertiary mb-4">
                                <div class="card-header bg-body-secondary">
                                    <div class="d-flex justify-content-between align-items-center">
                                        <h5 class="mb-0">Active Change Requests</h5>
                                        <a href="course-changes/create.php?courseid=<?= urlencode($courseId) ?>" class="btn btn-sm btn-outline-secondary">
                                            New Request
                                        </a>
                                    </div>
                                </div>
                                <div class="card-body">
                                    <?php foreach ($activeChanges as $change): ?>
                                        <div class="border rounded p-3 mb-3 <?= $change['urgent'] ? 'border-danger' : 'border-secondary' ?>">
                                            <div class="d-flex justify-content-between align-items-start mb-2">
                                                <div class="d-flex align-items-center gap-2">
                                                    <a href="course-changes/view.php?id=<?= htmlspecialchars($change['changeid']) ?>" class="text-decoration-none">
                                                        <strong><?= htmlspecialchars($change['category']) ?> Request</strong>
                                                    </a>
                                                    <?php if ($change['urgent']): ?>
                                                        <span class="badge bg-danger">Urgent</span>
                                                    <?php endif; ?>
                                                    <?php
                                                    $scopeClass = match($change['scope']) {
                                                        'Minor' => 'bg-success',
                                                        'Moderate' => 'bg-warning',
                                                        'Major' => 'bg-danger',
                                                        default => 'bg-secondary'
                                                    };
                                                    ?>
                                                    <span class="badge <?= $scopeClass ?>"><?= htmlspecialchars($change['scope']) ?></span>
                                                </div>
                                                <div>
                                                    <small class="text-body-secondary">
                                                        ID: <code><?= htmlspecialchars($change['changeid']) ?></code>
                                                    </small>
                                                </div>
                                            </div>

                                            <div class="mb-2">
                                                <?php
                                                $shortDesc = strip_tags($parsedown->text($change['description']));
                                                $maxLength = 200;
                                                if (strlen($shortDesc) > $maxLength) {
                                                    $shortDesc = substr($shortDesc, 0, $maxLength) . '...';
                                                }
                                                ?>
                                                <p class="mb-0"><?= htmlspecialchars($shortDesc) ?></p>
                                            </div>

                                            <div class="d-flex justify-content-between align-items-center">
                                                <div class="d-flex gap-2">
                                                    <?php
                                                    $statusClass = match($change['progress']) {
                                                        'In Progress' => 'bg-warning',
                                                        'In Review' => 'bg-info',
                                                        'Ready to Publish' => 'bg-primary',
                                                        default => 'bg-secondary'
                                                    };
                                                    ?>
                                                    <span class="badge <?= $statusClass ?>">
                                                        <?= htmlspecialchars($change['progress'] ?: 'Not Started') ?>
                                                    </span>
                                                    <?php if ($change['assign_to']): ?>
                                                        <span class="badge bg-outline-primary">
                                                            Assigned to: <?= htmlspecialchars($change['assign_to']) ?>
                                                        </span>
                                                    <?php endif; ?>
                                                </div>
                                                <div class="text-end">
                                                    <small class="text-body-secondary">
                                                        Created <?= date('M j, Y', $change['date_created']) ?>
                                                        <?php if ($change['created_by']): ?>
                                                            by <?= htmlspecialchars($change['created_by']) ?>
                                                        <?php endif; ?>
                                                    </small>
                                                </div>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                            <?php endif; ?>

                            <!-- Completed Change Requests -->
                            <details class="mb-4">
                                <summary class="btn btn-outline-secondary w-100 text-start">
                                    Completed Changes History (<?= count($completedChanges) ?> recent)
                                </summary>
                                <div class="card bg-body-tertiary mt-2">
                                    <div class="card-body">
                                        <?php if (!empty($completedChanges)): ?>
                                            <?php foreach ($completedChanges as $change): ?>
                                                <div class="border rounded p-3 mb-2 border-success-subtle bg-success-subtle">
                                                    <div class="d-flex justify-content-between align-items-start mb-2">
                                                        <div class="d-flex align-items-center gap-2">
                                                            <a href="course-changes/view.php?id=<?= htmlspecialchars($change['changeid']) ?>" class="text-decoration-none">
                                                                <strong><?= htmlspecialchars($change['category']) ?> Request</strong>
                                                            </a>
                                                            <span class="badge bg-success">Completed</span>
                                                            <?php if ($change['urgent']): ?>
                                                                <span class="badge bg-danger">Was Urgent</span>
                                                            <?php endif; ?>
                                                        </div>
                                                        <small class="text-body-secondary">
                                                            ID: <code><?= htmlspecialchars($change['changeid']) ?></code>
                                                        </small>
                                                    </div>

                                                    <div class="mb-2">
                                                        <?php
                                                        $shortDesc = strip_tags($parsedown->text($change['description']));
                                                        $maxLength = 150;
                                                        if (strlen($shortDesc) > $maxLength) {
                                                            $shortDesc = substr($shortDesc, 0, $maxLength) . '...';
                                                        }
                                                        ?>
                                                        <p class="mb-0 small"><?= htmlspecialchars($shortDesc) ?></p>
                                                    </div>

                                                    <div class="d-flex justify-content-between align-items-center">
                                                        <div>
                                                            <span class="badge bg-secondary"><?= htmlspecialchars($change['scope']) ?></span>
                                                            <?php if ($change['assign_to']): ?>
                                                                <span class="badge bg-outline-secondary">
                                                                    By: <?= htmlspecialchars($change['assign_to']) ?>
                                                                </span>
                                                            <?php endif; ?>
                                                        </div>
                                                        <small class="text-body-secondary">
                                                            Completed <?= date('M j, Y', $change['date_modified']) ?>
                                                        </small>
                                                    </div>
                                                </div>
                                            <?php endforeach; ?>
                                        <?php else: ?>
                                            <p class="text-center text-body-secondary mb-0">No completed changes for this course.</p>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </details>

                            <!-- Course Information Card -->
                            <div class="card bg-body-tertiary mb-4">
                                <div class="card-header">
                                    <h5 class="mb-0">Course Information</h5>
                                </div>
                                <div class="card-body">
                                    <div class="row">
                                        <div class="col-md-6">
                                            <dl class="row">
                                                <dt class="col-sm-5">Short Name:</dt>
                                                <dd class="col-sm-7"><?= htmlspecialchars($course['CourseShort'] ?? 'N/A') ?></dd>

                                                <dt class="col-sm-5">Category:</dt>
                                                <dd class="col-sm-7"><?= htmlspecialchars($course['Category'] ?? 'N/A') ?></dd>

                                                <dt class="col-sm-5">Platform:</dt>
                                                <dd class="col-sm-7"><?= htmlspecialchars($course['Platform'] ?? 'N/A') ?></dd>

                                                <dt class="col-sm-5">Duration:</dt>
                                                <dd class="col-sm-7"><?= htmlspecialchars($course['ClassDays'] ?? 'N/A') ?> days</dd>
                                            </dl>
                                        </div>
                                        <div class="col-md-6">
                                            <dl class="row">
                                                <dt class="col-sm-5">Class Times:</dt>
                                                <dd class="col-sm-7"><?= htmlspecialchars($course['StartTime'] ?? '') ?> - <?= htmlspecialchars($course['EndTime'] ?? '') ?></dd>

                                                <dt class="col-sm-5">Min Enrollment:</dt>
                                                <dd class="col-sm-7"><?= $course['MinEnroll'] ?? 'N/A' ?></dd>

                                                <dt class="col-sm-5">Max Enrollment:</dt>
                                                <dd class="col-sm-7"><?= $course['MaxEnroll'] ?? 'N/A' ?></dd>

                                                <dt class="col-sm-5">Course Steward:</dt>
                                                <dd class="col-sm-7"><?= htmlspecialchars($course['CourseOwner'] ?? 'N/A') ?></dd>
                                            </dl>
                                        </div>
                                    </div>

                                    <?php if ($course['Prerequisites']): ?>
                                        <hr>
                                        <h6 class="text-warning">Prerequisites</h6>
                                        <p class="mb-0"><?= htmlspecialchars($course['Prerequisites']) ?></p>
                                    <?php endif; ?>
                                </div>
                            </div>

                            <?php if ($course['CourseDescription']): ?>
                            <div class="card bg-body-tertiary mb-4">
                                <div class="card-header">
                                    <h5 class="mb-0">Description</h5>
                                </div>
                                <div class="card-body">
                                    <div><?= $parsedown->text($course['CourseDescription']) ?></div>
                                </div>
                            </div>
                            <?php endif; ?>

                            <?php if ($course['CourseAbstract']): ?>
                            <div class="card bg-body-tertiary mb-4">
                                <div class="card-header">
                                    <h5 class="mb-0">Abstract</h5>
                                </div>
                                <div class="card-body">
                                    <div><?= $parsedown->text($course['CourseAbstract']) ?></div>
                                </div>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
<?php include 'includes/footer.php'; ?>