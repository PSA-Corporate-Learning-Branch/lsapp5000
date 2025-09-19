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
                                <div class="card-header bg-primary text-white">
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