<?php
require_once __DIR__ . '/includes/auth.php';
$page_title = 'Person Profile';
require_once __DIR__ . '/includes/db_connection.php';

// Require authentication to view person details
requireAuth();

// Get person IDIR from URL
$idir = $_GET['id'] ?? '';

if (empty($idir)) {
    header('Location: people.php');
    exit();
}

// Handle audit refresh
$auditMessage = '';
$auditMessageType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'audit_person') {
    requireCSRFToken();

    require_once __DIR__ . '/includes/demographic_client.php';

    $record = queryDemographicAPI($idir);

    if ($record === null) {
        $db->prepare("UPDATE people SET last_audited_at = datetime('now'), audit_flag = 'not_found' WHERE IDIR = ?")->execute([$idir]);
        $auditMessage = 'No record found in the employee directory for this IDIR.';
        $auditMessageType = 'warning';
    } else {
        $apiName = extractDisplayName($record);
        $apiFirstName = extractFirstName($record);
        $apiLastName = extractLastName($record);
        $apiEmail = extractEmail($record);
        $apiTitle = $record['position_title'] ?? '';
        $apiL1Program = $record['level1_program'] ?? '';
        $apiL2Division = $record['level2_division'] ?? '';
        $apiBranch = $record['level3_branch'] ?? '';
        $apiJobcode = $record['jobcode_desc'] ?? '';
        $apiGuid = $record['GUID'] ?? '';

        // Look up current Role for sub-team preservation
        $currentRole = $db->prepare("SELECT Role FROM people WHERE IDIR = ?");
        $currentRole->execute([$idir]);
        $existingRole = $currentRole->fetchColumn();

        $resolvedRole = $apiBranch ? resolveTeamFromBranch($apiBranch, $existingRole ?: null) : null;

        $stmt = $db->prepare("
            UPDATE people
            SET Name = COALESCE(NULLIF(:name, ''), Name),
                first_name = COALESCE(NULLIF(:first_name, ''), first_name),
                last_name = COALESCE(NULLIF(:last_name, ''), last_name),
                Email = COALESCE(NULLIF(:email, ''), Email),
                Title = COALESCE(NULLIF(:title, ''), Title),
                level1_program = COALESCE(NULLIF(:l1_program, ''), level1_program),
                level2_division = COALESCE(NULLIF(:l2_division, ''), level2_division),
                level3_branch = COALESCE(NULLIF(:branch, ''), level3_branch),
                jobcode_desc = COALESCE(NULLIF(:jobcode, ''), jobcode_desc),
                GUID = COALESCE(NULLIF(:guid, ''), GUID),
                Role = COALESCE(:role, Role),
                last_audited_at = datetime('now'),
                audit_flag = NULL
            WHERE IDIR = :idir
        ");
        $stmt->execute([
            ':idir' => $idir,
            ':name' => $apiName,
            ':first_name' => $apiFirstName,
            ':last_name' => $apiLastName,
            ':email' => $apiEmail,
            ':title' => $apiTitle,
            ':l1_program' => $apiL1Program,
            ':l2_division' => $apiL2Division,
            ':branch' => $apiBranch,
            ':jobcode' => $apiJobcode,
            ':guid' => $apiGuid,
            ':role' => $resolvedRole,
        ]);

        $auditMessage = 'Profile refreshed from employee directory.';
        $auditMessageType = 'success';
    }
}

// Get person details
$stmt = $db->prepare("SELECT * FROM people WHERE IDIR = ?");
$stmt->execute([$idir]);
$person = $stmt->fetch();

if (!$person) {
    header('Location: people.php');
    exit();
}

$page_title = htmlspecialchars($person['Name']) . ' - Profile';

// Pick up flash message from edit
$editMessage = '';
$editMessageType = '';
if (isset($_SESSION['settings_message'])) {
    $editMessage = $_SESSION['settings_message'];
    $editMessageType = $_SESSION['settings_message_type'] ?? 'info';
    unset($_SESSION['settings_message'], $_SESSION['settings_message_type']);
}

// Can this user edit this profile?
$canEdit = isSuperUser() || getAuthenticatedUser() === $idir;

// Get courses this person is associated with
$coursesStmt = $db->prepare("
    SELECT c.*, cp.Role, cp.Date
    FROM courses_people cp
    JOIN courses c ON c.CourseID = cp.CourseID
    WHERE cp.IDIR = ?
    ORDER BY c.CourseName
");
$coursesStmt->execute([$idir]);
$courses = $coursesStmt->fetchAll();

// Get classes this person is teaching/facilitating
$classesStmt = $db->prepare("
    SELECT cl.*, c.CourseName, v.VenueName
    FROM classes cl
    LEFT JOIN courses c ON cl.CourseID = c.CourseID
    LEFT JOIN venues v ON cl.VenueID = v.VenueID
    WHERE cl.Facilitating LIKE ? OR cl.Facilitating LIKE ?
    ORDER BY cl.StartDate DESC
");
$searchPattern = '%' . $person['Name'] . '%';
$classesStmt->execute([$searchPattern, $searchPattern]);
$classes = $classesStmt->fetchAll();

// Get classes requested by this person
$requestedClassesStmt = $db->prepare("
    SELECT cl.*, c.CourseName, v.VenueName
    FROM classes cl
    LEFT JOIN courses c ON cl.CourseID = c.CourseID
    LEFT JOIN venues v ON cl.VenueID = v.VenueID
    WHERE cl.RequestedBy = ?
    ORDER BY cl.StartDate DESC
");
$requestedClassesStmt->execute([$person['Name']]);
$requestedClasses = $requestedClassesStmt->fetchAll();

// Get courses requested by this person
$requestedCoursesStmt = $db->prepare("
    SELECT *
    FROM courses
    WHERE RequestedBy = ?
    ORDER BY CourseName
");
$requestedCoursesStmt->execute([$person['Name']]);
$requestedCourses = $requestedCoursesStmt->fetchAll();

// Get open course change requests assigned to this person
$openChangesStmt = $db->prepare("
    SELECT cc.*, c.CourseName
    FROM courses_changes cc
    LEFT JOIN courses c ON cc.courseid = c.CourseID
    WHERE cc.assign_to = ?
    AND cc.progress != 'Closed'
    ORDER BY cc.urgent DESC, cc.date_created DESC
");
$openChangesStmt->execute([$idir]);
$openChanges = $openChangesStmt->fetchAll();

// Count statistics
$courseCount = count($courses);
$classCount = count($classes);
$requestedClassCount = count($requestedClasses);
$requestedCourseCount = count($requestedCourses);
$openChangesCount = count($openChanges);

require_once 'includes/header.php';
?>

<div class="container-fluid mt-4">
    <nav aria-label="breadcrumb">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="index.php">Dashboard</a></li>
            <li class="breadcrumb-item"><a href="people.php">People</a></li>
            <li class="breadcrumb-item active"><?= htmlspecialchars(displayName($person)) ?></li>
        </ol>
    </nav>

    <?php if ($editMessage) : ?>
        <div class="alert alert-<?= htmlspecialchars($editMessageType) ?> alert-dismissible" role="alert">
            <?= htmlspecialchars($editMessage) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <div class="row">
        <div class="col-md-4">
            <!-- Person Details Card -->
            <div class="card mb-4">
                <div class="card-body">
                    <div class="text-center mb-3">
                        <?php if (!empty($person['profile_image'])) : ?>
                            <img src="<?= APP_BASE_PATH ?>/profile-image.php?id=<?= urlencode($idir) ?>"
                                 alt="<?= htmlspecialchars(displayName($person)) ?>"
                                 class="rounded-circle" width="120" height="120"
                                 style="object-fit: cover;">
                        <?php else : ?>
                            <?= profilePlaceholder(displayName($person), 120) ?>
                        <?php endif; ?>
                    </div>
                    <h2 class="card-title text-center"><?= htmlspecialchars(displayName($person)) ?></h2>
                    <?php if (!empty($person['preferred_name']) && $person['preferred_name'] !== $person['Name']) : ?>
                        <p class="text-center text-body-secondary small mb-0"><?= htmlspecialchars($person['Name']) ?></p>
                    <?php endif; ?>
                    <?php if (!empty($person['Pronouns'])) : ?>
                        <p class="text-center text-body-secondary"><?php echo htmlspecialchars($person['Pronouns']); ?></p>
                    <?php endif; ?>

                    <hr>

                    <dl class="row">
                        <?php if (!empty($person['Title'])) : ?>
                        <dt class="col-sm-4">Title</dt>
                        <dd class="col-sm-8"><?php echo htmlspecialchars($person['Title']); ?></dd>
                        <?php endif; ?>

                        <?php if (!empty($person['jobcode_desc'])) : ?>
                        <dt class="col-sm-4">Classification</dt>
                        <dd class="col-sm-8"><?php echo htmlspecialchars($person['jobcode_desc']); ?></dd>
                        <?php endif; ?>

                        <?php if (!empty($person['Role'])) :
                            $teamStmt = $db->prepare("SELECT name FROM teams WHERE id = ?");
                            $teamStmt->execute([$person['Role']]);
                            $teamName = $teamStmt->fetchColumn();
                            ?>
                        <dt class="col-sm-4">Team</dt>
                        <dd class="col-sm-8">
                            <a href="<?= APP_BASE_PATH ?>/teams.php?team[]=<?= urlencode($person['Role']) ?>">
                                <?= htmlspecialchars($teamName ?: $person['Role']) ?>
                            </a>
                        </dd>
                        <?php endif; ?>

                        <?php if (!empty($person['level1_program']) || !empty($person['level2_division']) || !empty($person['level3_branch'])) : ?>
                        <dt class="col-sm-4">Organization</dt>
                        <dd class="col-sm-8">
                            <?php if (!empty($person['level3_branch'])) : ?>
                                <?= htmlspecialchars($person['level3_branch']) ?>
                            <?php endif; ?>
                            <?php if (!empty($person['level2_division'])) : ?>
                                <br><small class="text-body-secondary"><?= htmlspecialchars($person['level2_division']) ?></small>
                            <?php endif; ?>
                            <?php if (!empty($person['level1_program'])) : ?>
                                <br><small class="text-body-secondary"><?= htmlspecialchars($person['level1_program']) ?></small>
                            <?php endif; ?>
                        </dd>
                        <?php endif; ?>

                        <dt class="col-sm-4">IDIR</dt>
                        <dd class="col-sm-8"><code><?php echo htmlspecialchars($person['IDIR']); ?></code></dd>

                        <?php if (!empty($person['Email'])) : ?>
                        <dt class="col-sm-4">Email</dt>
                        <dd class="col-sm-8">
                            <a href="mailto:<?php echo htmlspecialchars($person['Email']); ?>">
                                <?php echo htmlspecialchars($person['Email']); ?>
                            </a>
                        </dd>
                        <?php endif; ?>

                        <?php if (!empty($person['Phone'])) : ?>
                        <dt class="col-sm-4">Phone</dt>
                        <dd class="col-sm-8">
                            <a href="tel:<?php echo htmlspecialchars($person['Phone']); ?>">
                                <?php echo htmlspecialchars($person['Phone']); ?>
                            </a>
                        </dd>
                        <?php endif; ?>

                        <?php if (!empty($person['github_handle'])) : ?>
                        <dt class="col-sm-4">GitHub</dt>
                        <dd class="col-sm-8">
                            <a href="https://github.com/<?= htmlspecialchars($person['github_handle']) ?>" target="_blank" rel="noopener">
                                <i class="bi bi-github me-1" aria-hidden="true"></i>@<?= htmlspecialchars($person['github_handle']) ?>
                            </a>
                        </dd>
                        <?php endif; ?>

                        <?php if (!empty($person['Status'])) : ?>
                        <dt class="col-sm-4">Status</dt>
                        <dd class="col-sm-8">
                            <?php if ($person['Status'] === 'Active') : ?>
                                <span class="badge bg-success">Active</span>
                            <?php else : ?>
                                <span class="badge bg-secondary"><?php echo htmlspecialchars($person['Status']); ?></span>
                            <?php endif; ?>
                        </dd>
                        <?php endif; ?>

                        <?php if (!empty($person['Director'])) : ?>
                        <dt class="col-sm-4">Director</dt>
                        <dd class="col-sm-8"><?php echo htmlspecialchars($person['Director']); ?></dd>
                        <?php endif; ?>

                        <?php if ($person['Super'] === 'Yes') : ?>
                        <dt class="col-sm-4">Admin</dt>
                        <dd class="col-sm-8"><span class="badge bg-warning">Super User</span></dd>
                        <?php endif; ?>

                        <?php if (isSuperUser() && !empty($person['GUID'])) : ?>
                        <dt class="col-sm-4">GUID</dt>
                        <dd class="col-sm-8"><code><?= htmlspecialchars($person['GUID']) ?></code></dd>
                        <?php endif; ?>

                        <?php if (!empty($person['last_audited_at'])) : ?>
                        <dt class="col-sm-4">Last Verified</dt>
                        <dd class="col-sm-8">
                            <?= date('M j, Y', strtotime($person['last_audited_at'])) ?>
                            <?php if (!empty($person['audit_flag'])) : ?>
                                <br><span class="badge bg-warning text-dark"><?= htmlspecialchars($person['audit_flag']) ?></span>
                            <?php endif; ?>
                        </dd>
                        <?php endif; ?>
                    </dl>

                    <?php if ($auditMessage) : ?>
                        <div class="alert alert-<?= htmlspecialchars($auditMessageType) ?> py-2 mb-2" role="alert">
                            <?= htmlspecialchars($auditMessage) ?>
                        </div>
                    <?php endif; ?>

                    <div class="d-flex gap-2">
                        <?php if ($canEdit) : ?>
                            <a href="<?= APP_BASE_PATH ?>/person_edit.php?id=<?= urlencode($person['IDIR']) ?>" class="btn btn-sm btn-outline-primary flex-fill">
                                <i class="bi bi-pencil"></i> Edit Profile
                            </a>
                        <?php endif; ?>
                        <form method="post" class="flex-fill">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="audit_person">
                            <button type="submit" class="btn btn-sm btn-outline-secondary w-100">
                                <i class="bi bi-arrow-repeat"></i> Refresh from Directory
                            </button>
                        </form>
                    </div>
                </div>
            </div>

            <!-- Statistics Card -->
            <div class="card">
                <div class="card-body">
                    <h2 class="h5 card-title">Statistics</h2>
                    <ul class="list-group list-group-flush">
                        <li class="list-group-item d-flex justify-content-between align-items-center">
                            Courses Associated
                            <span class="badge bg-primary rounded-pill"><?php echo $courseCount; ?></span>
                        </li>
                        <li class="list-group-item d-flex justify-content-between align-items-center">
                            Classes Facilitating
                            <span class="badge bg-success rounded-pill"><?php echo $classCount; ?></span>
                        </li>
                        <li class="list-group-item d-flex justify-content-between align-items-center">
                            Classes Requested
                            <span class="badge bg-info rounded-pill"><?php echo $requestedClassCount; ?></span>
                        </li>
                        <li class="list-group-item d-flex justify-content-between align-items-center">
                            Courses Requested
                            <span class="badge bg-warning rounded-pill"><?php echo $requestedCourseCount; ?></span>
                        </li>
                    </ul>
                </div>
            </div>
        </div>

        <div class="col-md-8">
            <!-- Open Change Requests -->
            <?php if (!empty($openChanges)) : ?>
            <div class="card mb-4 border-warning-subtle">
                <div class="card-header bg-warning-subtle">
                    <h2 class="h5 mb-0"><i class="bi bi-exclamation-triangle"></i> Open Change Requests (<?= $openChangesCount ?>)</h2>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover mb-0">
                            <thead>
                                <tr>
                                    <th scope="col">Course</th>
                                    <th scope="col">Category</th>
                                    <th scope="col">Progress</th>
                                    <th scope="col">Created</th>
                                    <th scope="col">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($openChanges as $change) :
                                    $progressBg = match ($change['progress']) {
                                        'In Progress' => 'primary',
                                        'Under Review' => 'info',
                                        default => 'secondary',
                                    };
    ?>
                                <tr>
                                    <td><?= htmlspecialchars($change['CourseName'] ?? $change['courseid']) ?></td>
                                    <td>
                                        <?php if ($change['category']) : ?>
                                            <span class="badge bg-secondary-subtle text-secondary-emphasis"><?= htmlspecialchars($change['category']) ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span class="badge bg-<?= $progressBg ?>-subtle text-<?= $progressBg ?>-emphasis"><?= htmlspecialchars($change['progress']) ?></span>
                                        <?php if ($change['urgent']) : ?>
                                            <span class="badge bg-danger">Urgent</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?= $change['date_created'] ? date('M j, Y', strtotime($change['date_created'])) : '' ?>
                                    </td>
                                    <td>
                                        <a href="<?= APP_BASE_PATH ?>/course-changes/view.php?id=<?= urlencode($change['changeid']) ?>"
                                           class="btn btn-sm btn-outline-primary">View</a>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <!-- Associated Courses -->
            <?php if (!empty($courses)) : ?>
            <div class="card mb-4">
                <div class="card-header">
                    <h2 class="h5 mb-0"><i class="bi bi-book"></i> Associated Courses (<?php echo $courseCount; ?>)</h2>
                </div>
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table table-hover">
                            <thead>
                                <tr>
                                    <th>Course Name</th>
                                    <th>Course ID</th>
                                    <th>Role</th>
                                    <th>Date</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($courses as $course) : ?>
                                <tr>
                                    <td>
                                        <a href="course.php?id=<?php echo urlencode($course['CourseID']); ?>">
                                            <?php echo htmlspecialchars($course['CourseName']); ?>
                                        </a>
                                        <?php if ($course['Featured'] === 'Yes' || $course['Featured'] === '1') : ?>
                                            <i class="bi bi-star-fill text-warning ms-1"></i>
                                        <?php endif; ?>
                                    </td>
                                    <td><code><?php echo htmlspecialchars($course['CourseID']); ?></code></td>
                                    <td>
                                        <?php if ($course['Role']) : ?>
                                            <span class="badge bg-secondary"><?php echo htmlspecialchars($course['Role']); ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if (!empty($course['Date'])) : ?>
                                            <?php echo date('M j, Y', strtotime($course['Date'])); ?>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <a href="course.php?id=<?php echo urlencode($course['CourseID']); ?>"
                                           class="btn btn-sm btn-outline-primary">View</a>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <!-- Classes Facilitating -->
            <?php if (!empty($classes)) : ?>
            <div class="card mb-4">
                <div class="card-header">
                    <h2 class="h5 mb-0"><i class="bi bi-calendar-event"></i> Classes Facilitating (<?php echo $classCount; ?>)</h2>
                </div>
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table table-hover">
                            <thead>
                                <tr>
                                    <th>Class ID</th>
                                    <th>Course</th>
                                    <th>Start Date</th>
                                    <th>Venue</th>
                                    <th>Status</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($classes as $class) : ?>
                                <tr>
                                    <td><code><?php echo htmlspecialchars($class['ClassID']); ?></code></td>
                                    <td><?php echo htmlspecialchars($class['CourseName'] ?? $class['CourseName'] ?? 'Unknown'); ?></td>
                                    <td>
                                        <?php if (!empty($class['StartDate'])) : ?>
                                            <?php
                                            $startDate = strtotime($class['StartDate']);
                                            $isPast = $startDate < time();
                                            ?>
                                            <span class="<?php echo $isPast ? 'text-body-secondary' : ''; ?>">
                                                <?php echo date('M j, Y', $startDate); ?>
                                            </span>
                                        <?php else : ?>
                                            <span class="text-body-secondary">TBD</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?php echo htmlspecialchars($class['VenueName'] ?? 'TBD'); ?></td>
                                    <td>
                                        <?php if ($class['Status'] === 'Confirmed') : ?>
                                            <span class="badge bg-success">Confirmed</span>
                                        <?php elseif ($class['Status'] === 'Tentative') : ?>
                                            <span class="badge bg-warning">Tentative</span>
                                        <?php elseif ($class['Status'] === 'Cancelled') : ?>
                                            <span class="badge bg-danger">Cancelled</span>
                                        <?php else : ?>
                                            <span class="badge bg-secondary"><?php echo htmlspecialchars($class['Status'] ?? 'Unknown'); ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <a href="class.php?id=<?php echo urlencode($class['ClassID']); ?>"
                                           class="btn btn-sm btn-outline-primary">View</a>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <!-- Classes Requested -->
            <?php if (!empty($requestedClasses)) : ?>
            <div class="card mb-4">
                <div class="card-header">
                    <h2 class="h5 mb-0"><i class="bi bi-calendar-plus"></i> Classes Requested (<?php echo $requestedClassCount; ?>)</h2>
                </div>
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table table-hover">
                            <thead>
                                <tr>
                                    <th>Class ID</th>
                                    <th>Course</th>
                                    <th>Requested Date</th>
                                    <th>Start Date</th>
                                    <th>Status</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($requestedClasses as $class) : ?>
                                <tr>
                                    <td><code><?php echo htmlspecialchars($class['ClassID']); ?></code></td>
                                    <td><?php echo htmlspecialchars($class['CourseName'] ?? 'Unknown'); ?></td>
                                    <td>
                                        <?php if (!empty($class['Requested'])) : ?>
                                            <?php echo date('M j, Y', strtotime($class['Requested'])); ?>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if (!empty($class['StartDate'])) : ?>
                                            <?php echo date('M j, Y', strtotime($class['StartDate'])); ?>
                                        <?php else : ?>
                                            <span class="text-body-secondary">TBD</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($class['Status'] === 'Confirmed') : ?>
                                            <span class="badge bg-success">Confirmed</span>
                                        <?php elseif ($class['Status'] === 'Tentative') : ?>
                                            <span class="badge bg-warning">Tentative</span>
                                        <?php else : ?>
                                            <span class="badge bg-secondary"><?php echo htmlspecialchars($class['Status'] ?? 'Unknown'); ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <a href="class.php?id=<?php echo urlencode($class['ClassID']); ?>"
                                           class="btn btn-sm btn-outline-primary">View</a>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <!-- Courses Requested -->
            <?php if (!empty($requestedCourses)) : ?>
            <div class="card mb-4">
                <div class="card-header">
                    <h2 class="h5 mb-0"><i class="bi bi-book-half"></i> Courses Requested (<?php echo $requestedCourseCount; ?>)</h2>
                </div>
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table table-hover">
                            <thead>
                                <tr>
                                    <th>Course Name</th>
                                    <th>Course ID</th>
                                    <th>Requested Date</th>
                                    <th>Status</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($requestedCourses as $course) : ?>
                                <tr>
                                    <td>
                                        <?php echo htmlspecialchars($course['CourseName']); ?>
                                        <?php if ($course['Featured'] === 'Yes' || $course['Featured'] === '1') : ?>
                                            <i class="bi bi-star-fill text-warning ms-1"></i>
                                        <?php endif; ?>
                                    </td>
                                    <td><code><?php echo htmlspecialchars($course['CourseID']); ?></code></td>
                                    <td>
                                        <?php if (!empty($course['Requested'])) : ?>
                                            <?php echo date('M j, Y', strtotime($course['Requested'])); ?>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($course['Status'] === 'Active') : ?>
                                            <span class="badge bg-success">Active</span>
                                        <?php else : ?>
                                            <span class="badge bg-secondary"><?php echo htmlspecialchars($course['Status'] ?? 'Unknown'); ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <a href="course.php?id=<?php echo urlencode($course['CourseID']); ?>"
                                           class="btn btn-sm btn-outline-primary">View</a>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <!-- No associations message -->
            <?php if (empty($courses) && empty($classes) && empty($requestedClasses) && empty($requestedCourses)) : ?>
            <div class="alert alert-info">
                <i class="bi bi-info-circle"></i> This person has no course or class associations yet.
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php require_once 'includes/footer.php'; ?>