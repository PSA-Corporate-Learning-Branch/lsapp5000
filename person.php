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

        // Look up current Role and Status for sub-team and on-hold preservation
        $currentRow = $db->prepare("SELECT Role, Status FROM people WHERE IDIR = ?");
        $currentRow->execute([$idir]);
        $existing = $currentRow->fetch(PDO::FETCH_ASSOC);

        $resolvedRole = $apiBranch ? resolveTeamFromBranch($apiBranch, $existing['Role'] ?? null) : null;
        $resolvedStatus = resolveStatusFromTitle($apiTitle, $existing['Status'] ?? 'Active');

        $stmt = $db->prepare("
            UPDATE people
            SET Name = COALESCE(NULLIF(:name, ''), Name),
                first_name = COALESCE(NULLIF(:first_name, ''), first_name),
                last_name = COALESCE(NULLIF(:last_name, ''), last_name),
                Email = COALESCE(NULLIF(:email, ''), Email),
                Title = COALESCE(NULLIF(:title, ''), Title),
                Status = :status,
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
            ':status' => $resolvedStatus,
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

// Get functions this person is assigned to
$functionsStmt = $db->prepare("
    SELECT f.id, f.name, f.category
    FROM functions_people fp
    JOIN functions f ON fp.function_id = f.id
    WHERE fp.person_id = ?
    ORDER BY f.category, f.name
");
$functionsStmt->execute([$idir]);
$personFunctions = $functionsStmt->fetchAll();

// Count statistics
$courseCount = count($courses);
$classCount = count($classes);
$requestedClassCount = count($requestedClasses);
$requestedCourseCount = count($requestedCourses);
$openChangesCount = count($openChanges);

require_once 'includes/header.php';
?>

<?php
// Resolve team name once for use in both sidebar and card
$teamName = '';
if (!empty($person['Role'])) {
    $teamStmt = $db->prepare("SELECT name FROM teams WHERE id = ?");
    $teamStmt->execute([$person['Role']]);
    $teamName = $teamStmt->fetchColumn() ?: $person['Role'];
}
?>

<div class="container-fluid">
    <div class="row">
        <!-- Sidebar -->
        <div class="col-md-3 bg-body-tertiary border-end p-4" style="min-height: 100vh;">
            <?php if (!empty($personFunctions)) : ?>
            <h2 class="h6 mb-2">Functions</h2>
            <?php
            $fnsByCategory = [];
            foreach ($personFunctions as $fn) {
                $fnsByCategory[$fn['category']][] = $fn;
            }
            ?>
            <?php foreach ($fnsByCategory as $cat => $fns) : ?>
            <div class="mb-2">
                <div class="small fw-semibold text-body-secondary mb-1"><?= htmlspecialchars($cat) ?></div>
                <div class="list-group list-group-flush small">
                    <?php foreach ($fns as $fn) : ?>
                    <a href="<?= APP_BASE_PATH ?>/function-map.php?id=<?= urlencode($fn['id']) ?>" class="list-group-item list-group-item-action px-2 py-1">
                        <?= htmlspecialchars($fn['name']) ?>
                    </a>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endforeach; ?>
            <hr>
            <?php endif; ?>

            <dl class="small mb-0">
                <?php if (!empty($person['jobcode_desc'])) : ?>
                <dt>Classification</dt>
                <dd><?= htmlspecialchars($person['jobcode_desc']) ?></dd>
                <?php endif; ?>

                <dt>IDIR</dt>
                <dd><code><?= htmlspecialchars($person['IDIR']) ?></code></dd>

                <?php if (isSuperUser() && !empty($person['GUID'])) : ?>
                <dt>GUID</dt>
                <dd><code><?= htmlspecialchars($person['GUID']) ?></code></dd>
                <?php endif; ?>

                <?php if (!empty($person['last_audited_at'])) : ?>
                <dt>Last Verified</dt>
                <dd>
                    <?= date('M j, Y', strtotime($person['last_audited_at'])) ?>
                </dd>
                <?php endif; ?>
            </dl>

            <hr>

            <h2 class="h6 mb-3">Statistics</h2>
            <ul class="list-unstyled small">
                <li class="d-flex justify-content-between mb-1">Courses Associated <span class="badge bg-primary-subtle text-primary-emphasis rounded-pill"><?= $courseCount ?></span></li>
                <li class="d-flex justify-content-between mb-1">Classes Facilitating <span class="badge bg-success-subtle text-success-emphasis rounded-pill"><?= $classCount ?></span></li>
                <li class="d-flex justify-content-between mb-1">Classes Requested <span class="badge bg-info-subtle text-info-emphasis rounded-pill"><?= $requestedClassCount ?></span></li>
                <li class="d-flex justify-content-between mb-1">Courses Requested <span class="badge bg-warning-subtle text-warning-emphasis rounded-pill"><?= $requestedCourseCount ?></span></li>
                <?php if ($openChangesCount > 0) : ?>
                <li class="d-flex justify-content-between mb-1">Open Change Requests <span class="badge bg-danger-subtle text-danger-emphasis rounded-pill"><?= $openChangesCount ?></span></li>
                <?php endif; ?>
            </ul>
        </div>

        <!-- Main Content -->
        <div class="col p-4">
            <nav aria-label="breadcrumb" class="mb-3">
                <ol class="breadcrumb mb-0">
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

            <?php if ($auditMessage) : ?>
                <div class="alert alert-<?= htmlspecialchars($auditMessageType) ?> alert-dismissible" role="alert">
                    <?= htmlspecialchars($auditMessage) ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
            <?php endif; ?>

            <div class="row g-4">
                <!-- Profile Card -->
                <div class="col-md-4">
                    <div class="card mb-4">
                        <div class="card-body">
                            <div class="mb-3">
                                <?php if ($person['Status'] === 'Active') : ?>
                                    <span class="badge bg-success">Active</span>
                                <?php else : ?>
                                    <span class="badge bg-secondary"><?= htmlspecialchars($person['Status']) ?></span>
                                <?php endif; ?>
                                <?php if ($person['Super'] === 'Yes') : ?>
                                    <span class="badge bg-warning-subtle text-warning-emphasis">Super User</span>
                                <?php endif; ?>
                                <?php if (!empty($person['contractor_org'])) : ?>
                                    <span class="badge bg-info-subtle text-info-emphasis"><?= htmlspecialchars($person['contractor_org']) ?></span>
                                <?php endif; ?>
                                <?php if (!empty($person['audit_flag'])) : ?>
                                    <span class="badge bg-warning text-dark"><?= htmlspecialchars($person['audit_flag']) ?></span>
                                <?php endif; ?>
                            </div>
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
                            <?php if (!empty($person['Pronouns']) && $person['Pronouns'] !== 'Unspecified') : ?>
                                <p class="text-center text-body-secondary small mb-0"><?= htmlspecialchars($person['Pronouns']) ?></p>
                            <?php endif; ?>
                            <h2 class="h5 text-center mb-0"><?= htmlspecialchars(displayName($person)) ?></h2>
                            <?php if (!empty($person['Title'])) : ?>
                                <p class="text-center text-body-secondary mb-0"><?= htmlspecialchars($person['Title']) ?></p>
                            <?php endif; ?>

                            <hr>

                            <dl class="row mb-0">
                                <?php if (!empty($person['Email'])) : ?>
                                <dt class="col-sm-4">Email</dt>
                                <dd class="col-sm-8"><a href="mailto:<?= htmlspecialchars($person['Email']) ?>"><?= htmlspecialchars($person['Email']) ?></a></dd>
                                <?php endif; ?>

                                <?php if (!empty($person['Phone'])) : ?>
                                <dt class="col-sm-4">Phone</dt>
                                <dd class="col-sm-8"><a href="tel:<?= htmlspecialchars($person['Phone']) ?>"><?= htmlspecialchars($person['Phone']) ?></a></dd>
                                <?php endif; ?>

                                <?php if ($teamName) : ?>
                                <dt class="col-sm-4">Team</dt>
                                <dd class="col-sm-8">
                                    <a href="<?= APP_BASE_PATH ?>/teams.php?team[]=<?= urlencode($person['Role']) ?>">
                                        <?= htmlspecialchars($teamName) ?>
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
                                        <br><span class="text-body-secondary"><?= htmlspecialchars($person['level2_division']) ?></span>
                                    <?php endif; ?>
                                    <?php if (!empty($person['level1_program'])) : ?>
                                        <br><span class="text-body-secondary"><?= htmlspecialchars($person['level1_program']) ?></span>
                                    <?php endif; ?>
                                </dd>
                                <?php endif; ?>

                                <?php if (!empty($person['Director'])) : ?>
                                <dt class="col-sm-4">Director</dt>
                                <dd class="col-sm-8"><?= htmlspecialchars($person['Director']) ?></dd>
                                <?php endif; ?>

                                <?php if (!empty($person['github_handle'])) : ?>
                                <dt class="col-sm-4">GitHub</dt>
                                <dd class="col-sm-8">
                                    <a href="https://github.com/<?= htmlspecialchars($person['github_handle']) ?>" target="_blank" rel="noopener">
                                        <i class="bi bi-github me-1" aria-hidden="true"></i>@<?= htmlspecialchars($person['github_handle']) ?>
                                    </a>
                                </dd>
                                <?php endif; ?>
                            </dl>

                        </div>
                        <div class="card-footer bg-body-tertiary">
                            <div class="d-flex gap-2">
                                <?php if ($canEdit) : ?>
                                    <a href="<?= APP_BASE_PATH ?>/person_edit.php?id=<?= urlencode($person['IDIR']) ?>" class="btn btn-sm btn-outline-primary flex-fill">
                                        <i class="bi bi-pencil" aria-hidden="true"></i> Edit Profile
                                    </a>
                                <?php endif; ?>
                                <?php if (empty($person['contractor_org'])) : ?>
                                <form method="post" class="flex-fill">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="audit_person">
                                    <button type="submit" class="btn btn-sm btn-outline-secondary w-100">
                                        <i class="bi bi-arrow-repeat" aria-hidden="true"></i> Refresh from Directory
                                    </button>
                                </form>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Tables Column -->
                <div class="col-md-8">
                    <!-- Open Change Requests -->
                    <?php if (!empty($openChanges)) : ?>
                    <div class="card mb-4 border-warning-subtle">
                        <div class="card-header bg-warning-subtle">
                            <h2 class="h5 mb-0"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> Open Change Requests (<?= $openChangesCount ?>)</h2>
                        </div>
                        <div class="card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-hover mb-0">
                                    <thead>
                                        <tr>
                                            <th scope="col">Course</th>
                                            <th scope="col">Progress</th>
                                            <th scope="col">Created</th>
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
                                            <td>
                                                <a href="<?= APP_BASE_PATH ?>/course-changes/view.php?id=<?= urlencode($change['changeid']) ?>" class="text-decoration-none">
                                                    <?= htmlspecialchars($change['CourseName'] ?? $change['courseid']) ?>
                                                </a>
                                                <?php if ($change['category']) : ?>
                                                    <br><span class="badge bg-secondary-subtle text-secondary-emphasis"><?= htmlspecialchars($change['category']) ?></span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <span class="badge bg-<?= $progressBg ?>-subtle text-<?= $progressBg ?>-emphasis"><?= htmlspecialchars($change['progress']) ?></span>
                                                <?php if ($change['urgent']) : ?>
                                                    <span class="badge bg-danger">Urgent</span>
                                                <?php endif; ?>
                                            </td>
                                            <td><?= $change['date_created'] ? date('M j, Y', strtotime($change['date_created'])) : '' ?></td>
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
                            <h2 class="h5 mb-0"><i class="bi bi-book" aria-hidden="true"></i> Associated Courses (<?= $courseCount ?>)</h2>
                        </div>
                        <div class="card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-hover mb-0">
                                    <thead>
                                        <tr>
                                            <th>Course</th>
                                            <th>Role</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($courses as $course) : ?>
                                        <tr>
                                            <td>
                                                <a href="course.php?id=<?= urlencode($course['CourseID']) ?>" class="text-decoration-none">
                                                    <?= htmlspecialchars($course['CourseName']) ?>
                                                </a>
                                                <?php if ($course['Featured'] === 'Yes' || $course['Featured'] === '1') : ?>
                                                    <i class="bi bi-star-fill text-warning ms-1" aria-hidden="true"></i>
                                                <?php endif; ?>
                                                <br><code class="small"><?= htmlspecialchars($course['CourseID']) ?></code>
                                            </td>
                                            <td>
                                                <?php if ($course['Role']) : ?>
                                                    <span class="badge bg-secondary-subtle text-secondary-emphasis"><?= htmlspecialchars($course['Role']) ?></span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Full-width tables below the 50/50 split -->

            <!-- Classes Facilitating -->
            <?php if (!empty($classes)) : ?>
            <div class="card mb-4">
                <div class="card-header">
                    <h2 class="h5 mb-0"><i class="bi bi-calendar-event" aria-hidden="true"></i> Classes Facilitating (<?= $classCount ?>)</h2>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover mb-0">
                            <thead>
                                <tr>
                                    <th>Class ID</th>
                                    <th>Course</th>
                                    <th>Start Date</th>
                                    <th>Venue</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($classes as $class) : ?>
                                <tr>
                                    <td>
                                        <a href="class.php?id=<?= urlencode($class['ClassID']) ?>" class="text-decoration-none">
                                            <code><?= htmlspecialchars($class['ClassID']) ?></code>
                                        </a>
                                    </td>
                                    <td><?= htmlspecialchars($class['CourseName'] ?? 'Unknown') ?></td>
                                    <td>
                                        <?php if (!empty($class['StartDate'])) : ?>
                                            <?php
                                            $startDate = strtotime($class['StartDate']);
                                            $isPast = $startDate < time();
                                            ?>
                                            <span class="<?= $isPast ? 'text-body-secondary' : '' ?>">
                                                <?= date('M j, Y', $startDate) ?>
                                            </span>
                                        <?php else : ?>
                                            <span class="text-body-secondary">TBD</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= htmlspecialchars($class['VenueName'] ?? 'TBD') ?></td>
                                    <td>
                                        <?php
                                        $statusBg = match ($class['Status'] ?? '') {
                                            'Confirmed' => 'success',
                                            'Tentative' => 'warning',
                                            'Cancelled' => 'danger',
                                            default => 'secondary',
                                        };
                                        ?>
                                        <span class="badge bg-<?= $statusBg ?>-subtle text-<?= $statusBg ?>-emphasis"><?= htmlspecialchars($class['Status'] ?? 'Unknown') ?></span>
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
                    <h2 class="h5 mb-0"><i class="bi bi-calendar-plus" aria-hidden="true"></i> Classes Requested (<?= $requestedClassCount ?>)</h2>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover mb-0">
                            <thead>
                                <tr>
                                    <th>Class ID</th>
                                    <th>Course</th>
                                    <th>Requested</th>
                                    <th>Start Date</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($requestedClasses as $class) : ?>
                                <tr>
                                    <td>
                                        <a href="class.php?id=<?= urlencode($class['ClassID']) ?>" class="text-decoration-none">
                                            <code><?= htmlspecialchars($class['ClassID']) ?></code>
                                        </a>
                                    </td>
                                    <td><?= htmlspecialchars($class['CourseName'] ?? 'Unknown') ?></td>
                                    <td>
                                        <?php if (!empty($class['Requested'])) : ?>
                                            <?= date('M j, Y', strtotime($class['Requested'])) ?>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if (!empty($class['StartDate'])) : ?>
                                            <?= date('M j, Y', strtotime($class['StartDate'])) ?>
                                        <?php else : ?>
                                            <span class="text-body-secondary">TBD</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php
                                        $statusBg = match ($class['Status'] ?? '') {
                                            'Confirmed' => 'success',
                                            'Tentative' => 'warning',
                                            default => 'secondary',
                                        };
                                        ?>
                                        <span class="badge bg-<?= $statusBg ?>-subtle text-<?= $statusBg ?>-emphasis"><?= htmlspecialchars($class['Status'] ?? 'Unknown') ?></span>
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
                    <h2 class="h5 mb-0"><i class="bi bi-book-half" aria-hidden="true"></i> Courses Requested (<?= $requestedCourseCount ?>)</h2>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover mb-0">
                            <thead>
                                <tr>
                                    <th>Course Name</th>
                                    <th>Course ID</th>
                                    <th>Requested</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($requestedCourses as $course) : ?>
                                <tr>
                                    <td>
                                        <a href="course.php?id=<?= urlencode($course['CourseID']) ?>" class="text-decoration-none">
                                            <?= htmlspecialchars($course['CourseName']) ?>
                                        </a>
                                        <?php if ($course['Featured'] === 'Yes' || $course['Featured'] === '1') : ?>
                                            <i class="bi bi-star-fill text-warning ms-1" aria-hidden="true"></i>
                                        <?php endif; ?>
                                    </td>
                                    <td><code><?= htmlspecialchars($course['CourseID']) ?></code></td>
                                    <td>
                                        <?php if (!empty($course['Requested'])) : ?>
                                            <?= date('M j, Y', strtotime($course['Requested'])) ?>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php
                                        $statusBg = $course['Status'] === 'Active' ? 'success' : 'secondary';
                                        ?>
                                        <span class="badge bg-<?= $statusBg ?>-subtle text-<?= $statusBg ?>-emphasis"><?= htmlspecialchars($course['Status'] ?? 'Unknown') ?></span>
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
                <i class="bi bi-info-circle" aria-hidden="true"></i> This person has no course or class associations yet.
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php require_once 'includes/footer.php'; ?>