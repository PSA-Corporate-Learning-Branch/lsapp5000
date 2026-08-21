<?php
require_once __DIR__ . '/includes/auth.php';
$page_title = 'Person Profile';
require_once __DIR__ . '/includes/db_connection.php';
require_once __DIR__ . '/includes/github_client.php';
require_once __DIR__ . '/includes/vacation_service.php';
require_once __DIR__ . '/includes/documentation_bookmark_service.php';
require_once __DIR__ . '/includes/documentation_owner_service.php';
require_once __DIR__ . '/includes/partner_service.php';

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
    if (!isAdmin()) {
        showAccessDenied('Insufficient Privileges', 'Only admins can refresh profiles from the employee directory.');
        exit;
    }

    require_once __DIR__ . '/includes/demographic_client.php';

    $record = queryDemographicAPI($idir);

    if ($record === null) {
        $db->prepare("UPDATE people SET last_audited_at = datetime('now', 'localtime'), audit_flag = 'not_found' WHERE idir = ?")->execute([$idir]);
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

        // Look up current role for sub-team preservation, and account_type so a
        // partner administrator is never assigned a Corporate Learning team.
        $currentRow = $db->prepare("SELECT role, account_type FROM people WHERE idir = ?");
        $currentRow->execute([$idir]);
        $currentPersonRow = $currentRow->fetch(PDO::FETCH_ASSOC) ?: [];
        $existingRole = $currentPersonRow['role'] ?? false;
        $currentAccountType = $currentPersonRow['account_type'] ?? 'staff';

        // Partner administrators are refreshed from the directory but never filed
        // into a Corporate Learning team — they are not CLB staff (#453). This is
        // the third caller that writes a team from level3_branch; the others are
        // people.php's batch audit and tools/people-audit.php.
        $isPartnerAccount = $currentAccountType === 'partner';
        $resolvedRole = ($apiBranch && !$isPartnerAccount)
            ? resolveTeamFromBranch($apiBranch, $existingRole ?: null)
            : null;
        $emplStatus = resolveEmplStatus($record['EMPL_STATUS'] ?? 'A');

        $stmt = $db->prepare("
            UPDATE people
            SET name = COALESCE(NULLIF(:name, ''), name),
                first_name = COALESCE(NULLIF(:first_name, ''), first_name),
                last_name = COALESCE(NULLIF(:last_name, ''), last_name),
                email = COALESCE(NULLIF(:email, ''), email),
                title = COALESCE(NULLIF(:title, ''), title),
                status = :status,
                level1_program = COALESCE(NULLIF(:l1_program, ''), level1_program),
                level2_division = COALESCE(NULLIF(:l2_division, ''), level2_division),
                level3_branch = COALESCE(NULLIF(:branch, ''), level3_branch),
                jobcode_desc = COALESCE(NULLIF(:jobcode, ''), jobcode_desc),
                guid = COALESCE(NULLIF(:guid, ''), guid),
                role = COALESCE(:role, role),
                last_audited_at = datetime('now', 'localtime'),
                audit_flag = :flag
            WHERE idir = :idir
        ");
        $stmt->execute([
            ':idir' => $idir,
            ':name' => $apiName,
            ':first_name' => $apiFirstName,
            ':last_name' => $apiLastName,
            ':email' => $apiEmail,
            ':title' => $apiTitle,
            ':status' => $emplStatus['status'],
            ':l1_program' => $apiL1Program,
            ':l2_division' => $apiL2Division,
            ':branch' => $apiBranch,
            ':jobcode' => $apiJobcode,
            ':guid' => $apiGuid,
            ':role' => $resolvedRole,
            ':flag' => $emplStatus['flag'],
        ]);

        $auditMessage = 'Profile refreshed from employee directory.';
        $auditMessageType = 'success';

        // Also sync GitHub stats if handle is set
        $personRow = $db->prepare("SELECT github_handle FROM people WHERE idir = ?");
        $personRow->execute([$idir]);
        $ghHandle = $personRow->fetchColumn();
        if ($ghHandle) {
            $ghResult = syncGitHubUserStats($db, $idir, $ghHandle);
            if ($ghResult) {
                $auditMessage .= " GitHub: {$ghResult['commits']} commits, {$ghResult['pull_requests']} PRs, {$ghResult['issues']} issues.";
            }
        }
    }
}

// Get person details
$stmt = $db->prepare("SELECT * FROM people WHERE idir = ?");
$stmt->execute([$idir]);
$person = $stmt->fetch();

if (!$person) {
    header('Location: people.php');
    exit();
}

$page_title = htmlspecialchars($person['name']) . ' - Profile';

// Pick up flash message from edit
$editMessage = '';
$editMessageType = '';
$flash = getFlash();
if ($flash) {
    $editMessage = $flash['message'];
    $editMessageType = $flash['type'];
}

// Can this user edit this profile?
$canEdit = isAdmin() || getAuthenticatedUser() === $idir;

// Get courses this person is currently a team member of (not retired)
$coursesStmt = $db->prepare("
    SELECT c.*, cp.role, cp.date
    FROM courses_people cp
    JOIN courses c ON c.course_id = cp.course_id
    JOIN people pp ON pp.id = cp.person_id
    WHERE pp.idir = ? COLLATE NOCASE AND c.status = 'Active'
    AND cp.ended_at IS NULL
    ORDER BY cp.role, c.course_name
");
$coursesStmt->execute([$idir]);
$courses = $coursesStmt->fetchAll();

// Get only CURRENT role assignments (ended_at IS NULL means still on the team)
$currentRolesStmt = $db->prepare("
    SELECT c.course_id, c.course_name, cp.role, cp.date
    FROM courses_people cp
    JOIN courses c ON c.course_id = cp.course_id
    JOIN people pp ON pp.id = cp.person_id
    WHERE pp.idir = ? COLLATE NOCASE AND c.status = 'Active'
    AND cp.ended_at IS NULL
    ORDER BY cp.role, c.course_name
");
$currentRolesStmt->execute([$idir]);
$currentRoles = $currentRolesStmt->fetchAll();

// Get classes this person is teaching/facilitating (via classes_people junction)
$classesStmt = $db->prepare("
    SELECT cl.*, c.course_name
    FROM classes cl
    JOIN classes_people cp ON cp.class_id = cl.class_id
    JOIN people p ON p.id = cp.person_id
    LEFT JOIN courses c ON cl.course_id = c.course_id
    WHERE p.idir = ? COLLATE NOCASE
      AND cp.role = 'Facilitator'
      AND cp.ended_at IS NULL
    ORDER BY cl.start_date DESC
");
$classesStmt->execute([$idir]);
$allFacilClasses = $classesStmt->fetchAll();

// Split into upcoming and past
$upcomingClasses = [];
$pastClasses = [];
$today = date('Y-m-d');
foreach ($allFacilClasses as $cls) {
    if (($cls['start_date'] ?? '9999') >= $today) {
        $upcomingClasses[] = $cls;
    } else {
        $pastClasses[] = $cls;
    }
}
// Upcoming sorted ascending, past sorted descending (already DESC from query)
usort($upcomingClasses, fn($a, $b) => ($a['start_date'] ?? '') <=> ($b['start_date'] ?? ''));
$classes = $allFacilClasses; // keep for count

// Calendar data for facilitated classes
$facilClassTab = $_GET['cl_tab'] ?? 'upcoming';
if (!in_array($facilClassTab, ['upcoming', 'past', 'calendar'])) {
    $facilClassTab = 'upcoming';
}
$facilCalYear = (int)($_GET['cl_year'] ?? date('Y'));
$facilCalMonth = (int)($_GET['cl_month'] ?? date('n'));
if ($facilCalMonth < 1) {
    $facilCalMonth = 12;
    $facilCalYear--;
}
if ($facilCalMonth > 12) {
    $facilCalMonth = 1;
    $facilCalYear++;
}
$facilCalClasses = [];
if ($facilClassTab === 'calendar') {
    foreach ($allFacilClasses as $cls) {
        if (empty($cls['start_date'])) {
            continue;
        }
        $clsMonth = (int)date('n', strtotime($cls['start_date']));
        $clsYear = (int)date('Y', strtotime($cls['start_date']));
        if ($clsMonth === $facilCalMonth && $clsYear === $facilCalYear) {
            $day = (int)date('j', strtotime($cls['start_date']));
            $facilCalClasses[$day][] = $cls;
        }
    }
}

// Get classes requested by this person
$requestedClassesStmt = $db->prepare("
    SELECT cl.*, c.course_name
    FROM classes cl
    LEFT JOIN courses c ON cl.course_id = c.course_id
    WHERE cl.requested_by_person_id = ?
    ORDER BY cl.start_date DESC
");
$requestedClassesStmt->execute([$person['id']]);
$requestedClasses = $requestedClassesStmt->fetchAll();

// Get courses requested by this person
$requestedCoursesStmt = $db->prepare("
    SELECT *
    FROM courses
    WHERE requested_by_person_id = ?
    ORDER BY course_name
");
$requestedCoursesStmt->execute([$person['id']]);
$requestedCourses = $requestedCoursesStmt->fetchAll();

// Get open course change requests assigned to this person (assign_to_id FK, #108)
$openChangesStmt = $db->prepare("
    SELECT cc.*, c.course_name
    FROM courses_changes cc
    LEFT JOIN courses c ON cc.courseid = c.course_id
    WHERE cc.assign_to_id = (SELECT id FROM people WHERE idir = ? COLLATE NOCASE)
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
    JOIN people p ON p.id = fp.person_id
    WHERE p.idir = ? COLLATE NOCASE
    ORDER BY f.category, f.name
");
$functionsStmt->execute([$idir]);
$personFunctions = $functionsStmt->fetchAll();

// Partner administrators hold people rows (#453), so without this a CLPA's
// profile is indistinguishable from a colleague's (#458).
$partnerAffiliations = personPartnerAffiliations($db, (int)$person['id']);

// GitHub stats from database (populated by people audit sync)
$githubStats = null;
if (!empty($person['github_handle']) && !empty($person['github_last_synced'])) {
    $githubStats = [
        'commits' => (int)$person['github_commits'],
        'pull_requests' => (int)$person['github_prs'],
        'issues' => (int)$person['github_issues'],
        'synced_at' => $person['github_last_synced'],
    ];
}

// Leave data for widget
$today = date('Y-m-d');
$leaveToday = null;
$todayEntries = getMyLeaveEntries($db, $idir);
foreach ($todayEntries as $entry) {
    if ($entry['start_date'] <= $today && $entry['end_date'] >= $today) {
        $leaveToday = $entry;
        break;
    }
}
// Check if today is their flex day
$isFlexToday = !isWeekend($today) && isFlexDay($today, $person['flex_schedule'] ?? null);
$isAwayToday = $leaveToday || $isFlexToday;

// Upcoming leave (next 60 days, excluding today's active entry)
$upcomingLeave = [];
$upcomingLimit = date('Y-m-d', strtotime('+60 days'));
$leaveTodayId = $leaveToday ? (int) $leaveToday['id'] : null;
foreach ($todayEntries as $entry) {
    if ($entry['end_date'] >= $today && $entry['start_date'] <= $upcomingLimit && (int) $entry['id'] !== $leaveTodayId) {
        $upcomingLeave[] = $entry;
    }
}
$upcomingLeave = array_slice($upcomingLeave, 0, 5);

// Leave *type* (and vacation progress) is visible only to the person themselves
// or a director/super. Everyone else just sees "out of office".
$canSeeLeaveType = (getAuthenticatedUser() === $idir) || isLeaveDirector($db, getAuthenticatedUser());
$vacationProgress = $canSeeLeaveType ? getPersonVacationProgress($db, $idir, (int) date('Y')) : null;
$oooColor = '#6c757d';

// Count statistics
$courseCount = count($courses);
$classCount = count($classes);
$requestedClassCount = count($requestedClasses);
$requestedCourseCount = count($requestedCourses);
$openChangesCount = count($openChanges);

// Main tab (teams/facilitating/requests)
$mainTab = $_GET['tab'] ?? 'teams';
if (!in_array($mainTab, ['teams', 'facilitating', 'requests'])) {
    $mainTab = 'teams';
}

$isHtmxRequest = !empty($_SERVER['HTTP_HX_REQUEST']) && isset($_GET['cl_tab']);
$isMainTabHtmx = !empty($_SERVER['HTTP_HX_REQUEST']) && isset($_GET['tab']);
if ($isHtmxRequest || $isMainTabHtmx) {
    ob_start();
} else {
    require_once 'includes/header.php';
}
?>

<?php
// Resolve team name once for use in both sidebar and card
$teamName = '';
if (!empty($person['role'])) {
    $teamStmt = $db->prepare("SELECT name FROM teams WHERE id = ?");
    $teamStmt->execute([$person['role']]);
    $teamName = $teamStmt->fetchColumn() ?: $person['role'];
}
?>

<div class="container-fluid">
    <div class="row">
        <!-- Sidebar -->
        <div class="col-md-3 bg-body-tertiary border-end p-4" style="min-height: 100vh;">
            <!-- Actions (top-of-sidebar, matching course.php — #60) -->
            <?php if ($canEdit) : ?>
            <div class="d-grid gap-2 mb-3" data-pf-anchor="person-actions">
                <a href="<?= APP_BASE_PATH ?>/person_edit.php?id=<?= urlencode($person['idir']) ?>" class="btn btn-outline-primary">
                    <i class="bi bi-pencil" aria-hidden="true"></i> Edit Profile
                </a>
            </div>
            <?php endif; ?>
            <?php if (!empty($personFunctions)) : ?>
            <div class="mb-3" data-pf-anchor="person-functions">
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
            </div>
            <?php endif; ?>

            <?php if (!empty($currentRoles)) :
                $roleGroups = [];
                foreach ($currentRoles as $c) {
                    $roleGroups[$c['role']][] = $c;
                }
                ?>
            <div data-pf-anchor="person-course-team-roles">
            <h2 class="h6 mb-2">Course Team Roles<?= docInfoIcon('docs/guides/course-team-roles.md', 'About Course Team Roles') ?></h2>
            <div class="d-flex flex-wrap gap-2 mb-3">
                <?php foreach ($roleGroups as $role => $roleCourses) :
                    $roleIcon = match ($role) {
                        'Course Steward' => 'bi-shield-check',
                        'Developer' => 'bi-code-slash',
                        'Facilitator' => 'bi-easel',
                        'Instructor' => 'bi-mortarboard',
                        'Subject Matter Expert' => 'bi-lightbulb',
                        'Program Lead' => 'bi-flag',
                        default => 'bi-person-badge',
                    };
                    $roleColor = match ($role) {
                        'Course Steward' => 'primary',
                        'Developer' => 'success',
                        'Facilitator' => 'info',
                        'Instructor' => 'warning',
                        'Subject Matter Expert' => 'danger',
                        'Program Lead' => 'secondary',
                        default => 'secondary',
                    };
    ?>
                <a href="<?= APP_BASE_PATH ?>/course_roles.php?role=<?= urlencode($role) ?>" class="text-decoration-none bg-<?= $roleColor ?>-subtle text-<?= $roleColor ?>-emphasis rounded-pill px-3 py-2 text-center">
                    <i class="bi <?= $roleIcon ?> me-1" aria-hidden="true"></i>
                    <span class="fw-semibold"><?= htmlspecialchars($role) ?></span>
                    <span class="badge bg-<?= $roleColor ?> rounded-pill ms-1"><?= count($roleCourses) ?></span>
                </a>
                <?php endforeach; ?>
            </div>
            </div><!-- /[data-pf-anchor="person-course-team-roles"] -->
            <?php endif; ?>

            <div data-pf-anchor="person-other-information">
            <h2 class="h6 mb-2">Other Information</h2>
            <table class="table table-sm table-borderless small mb-0">
                <tbody>
                    <?php if (!empty($person['jobcode_desc'])) : ?>
                    <tr>
                        <th class="text-body-secondary text-nowrap pe-3">Classification</th>
                        <td><?= htmlspecialchars($person['jobcode_desc']) ?></td>
                    </tr>
                    <?php endif; ?>
                    <tr>
                        <th class="text-body-secondary text-nowrap pe-3">IDIR</th>
                        <td><code><?= htmlspecialchars($person['idir']) ?></code></td>
                    </tr>
                    <?php if (isAdmin() && !empty($person['guid'])) : ?>
                    <tr>
                        <th class="text-body-secondary text-nowrap pe-3">GUID</th>
                        <td><code><?= htmlspecialchars($person['guid']) ?></code></td>
                    </tr>
                    <?php endif; ?>
                    <?php if (!empty($person['last_audited_at'])) : ?>
                    <tr>
                        <th class="text-body-secondary text-nowrap pe-3">Last Verified</th>
                        <td><?= date('M j, Y', strtotime($person['last_audited_at'])) ?></td>
                    </tr>
                    <?php endif; ?>
                    <tr>
                        <th class="text-body-secondary text-nowrap pe-3">Last Accessed</th>
                        <td>
                            <?php if (!empty($person['last_accessed_at'])) : ?>
                                <?= date('M j, Y', strtotime($person['last_accessed_at'])) ?>
                                <?php if (strtotime($person['last_accessed_at']) < strtotime('-6 months')) : ?>
                                    <span class="badge bg-secondary-subtle text-secondary-emphasis">inactive</span>
                                <?php endif; ?>
                            <?php else : ?>
                                <span class="text-body-secondary">Never</span>
                                <span class="badge bg-secondary-subtle text-secondary-emphasis">inactive</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                </tbody>
            </table>
            </div><!-- /[data-pf-anchor="person-other-information"] -->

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
                                <?php if ($person['status'] === 'Active') : ?>
                                    <span class="badge bg-success">Active</span>
                                <?php else : ?>
                                    <span class="badge bg-secondary"><?= htmlspecialchars($person['status']) ?></span>
                                <?php endif; ?>
                                <?php if ($person['super'] === 'Yes') : ?>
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
                            <?php if (!empty($person['pronouns']) && $person['pronouns'] !== 'Unspecified') : ?>
                                <p class="text-center text-body-secondary small mb-0"><?= htmlspecialchars($person['pronouns']) ?></p>
                            <?php endif; ?>
                            <h1 class="h5 text-center mb-0"><?= htmlspecialchars(displayName($person)) ?><?= docInfoIcon('docs/guides/people-and-teams.md', 'About People and Teams') ?></h1>
                            <?php if (!empty($person['title'])) : ?>
                                <p class="text-center text-body-secondary mb-0"><?= htmlspecialchars($person['title']) ?></p>
                            <?php endif; ?>

                            <hr>

                            <dl class="row mb-0">
                                <?php if (!empty($person['email'])) : ?>
                                <dt class="col-sm-4">Email</dt>
                                <dd class="col-sm-8"><a href="mailto:<?= htmlspecialchars($person['email']) ?>"><?= htmlspecialchars($person['email']) ?></a></dd>
                                <?php endif; ?>

                                <?php
                                $viewingOwnProfile = (getAuthenticatedUser() === $person['idir']);
                                $notifyMode = $person['email_notification_mode'] ?? 'instant';
                                if (($viewingOwnProfile || isAdmin()) && $notifyMode === 'daily_digest') :
                                    require_once __DIR__ . '/includes/app_settings.php';
                                    $digestSendTime = getAppSetting('digest_send_time') ?: '16:30';
                                    $digestSendDisplay = date('g:ia', strtotime($digestSendTime));
                                    ?>
                                <dt class="col-sm-4">Notifications</dt>
                                <dd class="col-sm-8">
                                    <span class="badge bg-info-subtle text-info-emphasis">Daily digest at <?= htmlspecialchars($digestSendDisplay) ?></span>
                                </dd>
                                <?php endif; ?>

                                <?php if (!empty($person['phone'])) : ?>
                                <dt class="col-sm-4">Phone</dt>
                                <dd class="col-sm-8"><a href="tel:<?= htmlspecialchars($person['phone']) ?>"><?= htmlspecialchars($person['phone']) ?></a></dd>
                                <?php endif; ?>

                                <?php
                                // account_type is the durable fact; the affiliation list is not.
                                // Retiring someone's last contact row must not turn their profile
                                // back into a staff-looking one (#458).
                                $isPartnerProfile = ($person['account_type'] ?? 'staff') === 'partner';
                                if (!empty($partnerAffiliations) || $isPartnerProfile) :
                                    ?>
                                <dt class="col-sm-4">Partner</dt>
                                <dd class="col-sm-8">
                                    <?php foreach ($partnerAffiliations as $aff) : ?>
                                        <div class="mb-1">
                                            <a href="<?= APP_BASE_PATH ?>/partner_view.php?id=<?= (int)$aff['partner_id'] ?>">
                                                <?= htmlspecialchars($aff['partner_name']) ?>
                                            </a>
                                            <?php if ($aff['role_label'] !== '') : ?>
                                                <span class="badge bg-info-subtle text-info-emphasis ms-1"><?= htmlspecialchars($aff['role_label']) ?></span>
                                            <?php endif; ?>
                                        </div>
                                    <?php endforeach; ?>
                                    <?php if (empty($partnerAffiliations)) : ?>
                                        <span class="text-body-secondary">No current partner assignment</span>
                                    <?php endif; ?>
                                    <?php if ($isPartnerProfile) : ?>
                                        <p class="small text-body-secondary mb-0">
                                            Manages partner courses in the LearningHUB. Not a Corporate Learning Branch employee.
                                        </p>
                                    <?php endif; ?>
                                </dd>
                                <?php endif; ?>

                                <?php if ($teamName) : ?>
                                <dt class="col-sm-4">Team</dt>
                                <dd class="col-sm-8">
                                    <a href="<?= APP_BASE_PATH ?>/teams.php?team[]=<?= urlencode($person['role']) ?>">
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

                                <?php if (!empty($person['director'])) : ?>
                                <dt class="col-sm-4">Director</dt>
                                <dd class="col-sm-8"><?= htmlspecialchars($person['director']) ?></dd>
                                <?php endif; ?>
                            </dl>

                            <!-- Leave Widget -->
                            <div class="bg-body-tertiary rounded p-3 mt-3">
                                <div class="d-flex justify-content-between align-items-center mb-2">
                                    <h2 class="h6 mb-0"><i class="bi bi-calendar-event me-1" aria-hidden="true"></i> Leave<?= docInfoIcon('docs/guides/leave-calendar.md', 'About the Leave Calendar') ?></h2>
                                    <a href="<?= APP_BASE_PATH ?>/timeoff/" class="text-decoration-none small">Calendar</a>
                                </div>
                                <?php if ($isAwayToday) : ?>
                                    <?php if ($leaveToday) : ?>
                                        <div class="d-flex align-items-center mb-2">
                                            <?php if ($canSeeLeaveType) : ?>
                                                <span class="badge rounded-pill me-2" style="background-color: <?= htmlspecialchars($leaveToday['leave_color']) ?>">
                                                    <?= htmlspecialchars($leaveToday['leave_code']) ?>
                                                </span>
                                            <?php else : ?>
                                                <span class="badge rounded-pill me-2" style="background-color: <?= htmlspecialchars($oooColor) ?>">OOO</span>
                                            <?php endif; ?>
                                            <span class="fw-semibold">Away today</span>
                                            <?php if ($leaveToday['start_date'] !== $leaveToday['end_date']) : ?>
                                                <span class="text-body-secondary small ms-2">
                                                    until <?= date('M j', strtotime($leaveToday['end_date'])) ?>
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                    <?php elseif ($isFlexToday) : ?>
                                        <div class="d-flex align-items-center mb-2">
                                            <span class="badge rounded-pill me-2" style="background-color: <?= htmlspecialchars($oooColor) ?>">OOO</span>
                                            <span class="fw-semibold">Away today</span>
                                        </div>
                                    <?php endif; ?>
                                <?php else : ?>
                                    <p class="text-body-secondary small mb-2">In the office today</p>
                                <?php endif; ?>
                                <?php if ($upcomingLeave) : ?>
                                    <div class="small">
                                        <?php foreach ($upcomingLeave as $ul) : ?>
                                            <div class="d-flex align-items-center mb-1">
                                                <span class="rounded me-1" style="display:inline-block;width:10px;height:10px;background-color:<?= htmlspecialchars($canSeeLeaveType ? $ul['leave_color'] : $oooColor) ?>"></span>
                                                <span class="text-body-secondary">
                                                    <?= date('M j', strtotime($ul['start_date'])) ?>
                                                    <?php if ($ul['start_date'] !== $ul['end_date']) : ?>
                                                        &ndash;<?= date('M j', strtotime($ul['end_date'])) ?>
                                                    <?php endif; ?>
                                                    <?= htmlspecialchars($canSeeLeaveType ? $ul['leave_name'] : 'Out of office') ?>
                                                </span>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                <?php elseif (!$isAwayToday) : ?>
                                    <p class="text-body-secondary small mb-0">No upcoming leave</p>
                                <?php endif; ?>

                                <?php if ($vacationProgress && $vacationProgress['allotment'] > 0) : ?>
                                    <div class="mt-3 pt-2 border-top">
                                        <div class="d-flex justify-content-between small text-body-secondary mb-1">
                                            <span>Vacation <?= (int) $vacationProgress['year'] ?></span>
                                            <span><?= rtrim(rtrim(number_format($vacationProgress['taken'], 1), '0'), '.') ?> of <?= (int) $vacationProgress['allotment'] ?> days</span>
                                        </div>
                                        <div class="progress" role="progressbar" aria-label="Vacation used"
                                             aria-valuenow="<?= (int) $vacationProgress['percent'] ?>" aria-valuemin="0" aria-valuemax="100"
                                             style="height: 0.5rem;">
                                            <div class="progress-bar" style="width: <?= min(100, (int) $vacationProgress['percent']) ?>%;"></div>
                                        </div>
                                    </div>
                                <?php endif; ?>
                            </div>

                            <?php if (!empty($person['github_handle'])) : ?>
                            <div class="bg-body-tertiary rounded p-3 mt-3">
                                <div class="d-flex justify-content-between align-items-center mb-2">
                                    <h2 class="h6 mb-0"><i class="bi bi-github me-1" aria-hidden="true"></i> GitHub</h2>
                                    <a href="https://github.com/<?= htmlspecialchars($person['github_handle']) ?>" class="text-decoration-none small" target="_blank" rel="noopener">@<?= htmlspecialchars($person['github_handle']) ?></a>
                                </div>
                                <?php if ($githubStats) : ?>
                                <div class="row g-2 text-center">
                                    <div class="col">
                                        <div class="bg-body-secondary rounded p-2">
                                            <div class="fs-5 fw-bold"><?= number_format($githubStats['commits']) ?></div>
                                            <div class="small text-body-secondary">Commits</div>
                                        </div>
                                    </div>
                                    <div class="col">
                                        <div class="bg-body-secondary rounded p-2">
                                            <div class="fs-5 fw-bold"><?= number_format($githubStats['pull_requests']) ?></div>
                                            <div class="small text-body-secondary">PRs</div>
                                        </div>
                                    </div>
                                    <div class="col">
                                        <div class="bg-body-secondary rounded p-2">
                                            <div class="fs-5 fw-bold"><?= number_format($githubStats['issues']) ?></div>
                                            <div class="small text-body-secondary">Issues</div>
                                        </div>
                                    </div>
                                </div>
                                <div class="text-body-secondary small mt-2">Org activity &middot; Synced <?= date('M j', strtotime($githubStats['synced_at'])) ?></div>
                                <?php endif; ?>
                            </div>
                            <?php endif; ?>

                        </div>
                        <?php if (isAdmin() && empty($person['contractor_org'])) : ?>
                        <div class="card-footer bg-body-tertiary">
                            <form method="post">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="audit_person">
                                <button type="submit" class="btn btn-sm btn-outline-secondary w-100">
                                    <i class="bi bi-arrow-repeat" aria-hidden="true"></i> Refresh from Directory
                                </button>
                            </form>
                        </div>
                        <?php endif; ?>
                    </div>

                    <?php if ($viewingOwnProfile) :
                        $myBookmarks = listDocumentationBookmarks($db, $person['idir']);
                        ?>
                    <div class="card mb-4">
                        <div class="card-header">
                            <i class="bi bi-bookmark-fill me-1" aria-hidden="true"></i>Bookmarked docs
                        </div>
                        <?php if (empty($myBookmarks)) : ?>
                            <div class="card-body text-body-secondary small">
                                No bookmarks yet. Open a <a href="<?= APP_BASE_PATH ?>/documentation/">documentation</a>
                                page and choose <strong>Bookmark</strong> to pin it here.
                            </div>
                        <?php else : ?>
                            <ul class="list-group list-group-flush">
                                <?php foreach ($myBookmarks as $bm) : ?>
                                    <li class="list-group-item">
                                        <?php if ($bm['exists']) : ?>
                                            <a href="<?= APP_BASE_PATH ?>/documentation/github-doc.php?path=<?= urlencode($bm['doc_path']) ?>">
                                                <i class="bi bi-file-earmark-text me-1" aria-hidden="true"></i><?= htmlspecialchars($bm['title']) ?>
                                            </a>
                                        <?php else : ?>
                                            <span class="text-body-secondary">
                                                <i class="bi bi-file-earmark-x me-1" aria-hidden="true"></i><?= htmlspecialchars($bm['title']) ?>
                                                <span class="badge bg-secondary-subtle text-secondary-emphasis border border-secondary-subtle ms-1">unavailable</span>
                                            </span>
                                        <?php endif; ?>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>

                    <?php // Ownership is public — shown on anyone's profile so people know who is responsible (bookmarks above stay private). ?>
                    <?php $ownedDocs = listDocumentationOwnedBy($db, $person['idir']); ?>
                    <?php if (!empty($ownedDocs)) : ?>
                    <div class="card mb-4">
                        <div class="card-header">
                            <i class="bi bi-person-check me-1" aria-hidden="true"></i><?= $viewingOwnProfile ? 'Documentation I own' : 'Documentation owned' ?>
                        </div>
                        <ul class="list-group list-group-flush">
                            <?php foreach ($ownedDocs as $od) : ?>
                                <li class="list-group-item">
                                    <?php if ($od['exists']) : ?>
                                        <a href="<?= APP_BASE_PATH ?>/documentation/github-doc.php?path=<?= urlencode($od['doc_path']) ?>">
                                            <i class="bi bi-file-earmark-text me-1" aria-hidden="true"></i><?= htmlspecialchars($od['title']) ?>
                                        </a>
                                    <?php else : ?>
                                        <span class="text-body-secondary">
                                            <i class="bi bi-file-earmark-x me-1" aria-hidden="true"></i><?= htmlspecialchars($od['title']) ?>
                                            <span class="badge bg-secondary-subtle text-secondary-emphasis ms-1">unavailable</span>
                                        </span>
                                    <?php endif; ?>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                    <?php endif; ?>
                </div>

                <!-- Tables Column -->
                <div class="col-md-8">
                    <?php if ($isMainTabHtmx) {
                        ob_end_clean();
                        $personTabAnnounce = [
                            'teams' => 'Showing the teams tab.',
                            'facilitating' => 'Showing the facilitating tab.',
                            'requests' => 'Showing the requests tab.',
                        ];
                        htmxAnnounce($personTabAnnounce[$mainTab] ?? 'Tab updated.');
                    } ?>
                    <div id="person-main-tabs">
                    <ul class="nav nav-tabs mb-3">
                        <li class="nav-item">
                            <a id="person-tab-teams" class="nav-link <?= $mainTab === 'teams' ? 'active' : '' ?>" <?= $mainTab === 'teams' ? 'aria-current="page"' : '' ?>
                               href="?id=<?= urlencode($idir) ?>&tab=teams"
                               hx-get="?id=<?= urlencode($idir) ?>&tab=teams" hx-target="#person-main-tabs" hx-swap="outerHTML" hx-push-url="true">
                                <i class="bi bi-book me-1" aria-hidden="true"></i>Teams
                                <?php if ($courseCount > 0) :
                                    ?><span class="badge bg-secondary-subtle text-secondary-emphasis ms-1"><?= $courseCount ?></span><?php
                                endif; ?>
                            </a>
                        </li>
                        <li class="nav-item">
                            <a id="person-tab-facilitating" class="nav-link <?= $mainTab === 'facilitating' ? 'active' : '' ?>" <?= $mainTab === 'facilitating' ? 'aria-current="page"' : '' ?>
                               href="?id=<?= urlencode($idir) ?>&tab=facilitating"
                               hx-get="?id=<?= urlencode($idir) ?>&tab=facilitating" hx-target="#person-main-tabs" hx-swap="outerHTML" hx-push-url="true">
                                <i class="bi bi-calendar-event me-1" aria-hidden="true"></i>Facilitating
                                <?php if ($classCount > 0) :
                                    ?><span class="badge bg-secondary-subtle text-secondary-emphasis ms-1"><?= $classCount ?></span><?php
                                endif; ?>
                            </a>
                        </li>
                        <li class="nav-item">
                            <a id="person-tab-requests" class="nav-link <?= $mainTab === 'requests' ? 'active' : '' ?>" <?= $mainTab === 'requests' ? 'aria-current="page"' : '' ?>
                               href="?id=<?= urlencode($idir) ?>&tab=requests"
                               hx-get="?id=<?= urlencode($idir) ?>&tab=requests" hx-target="#person-main-tabs" hx-swap="outerHTML" hx-push-url="true">
                                <i class="bi bi-pencil-square me-1" aria-hidden="true"></i>Requests
                                <?php if ($openChangesCount > 0) :
                                    ?><span class="badge bg-warning-subtle text-warning-emphasis ms-1"><?= $openChangesCount ?></span><?php
                                endif; ?>
                            </a>
                        </li>
                    </ul>

                    <?php if ($mainTab === 'teams') : ?>
                    <!-- Associated Courses by Role -->
                        <?php if (!empty($courses)) :
                            $coursesByRole = [];
                            foreach ($courses as $c) {
                                $coursesByRole[$c['role'] ?: 'Unassigned'][] = $c;
                            }
                            ?>
                            <?php foreach ($coursesByRole as $roleName => $roleCourses) :
                                $roleIcon = match ($roleName) {
                                    'Course Steward' => 'bi-shield-check',
                                    'Developer' => 'bi-code-slash',
                                    'Facilitator' => 'bi-easel',
                                    'Instructor' => 'bi-mortarboard',
                                    'Subject Matter Expert' => 'bi-lightbulb',
                                    'Program Lead' => 'bi-flag',
                                    default => 'bi-person-badge',
                                };
    ?>
                    <div class="card mb-3">
                        <div class="card-header">
                            <h2 class="h6 mb-0"><i class="bi <?= $roleIcon ?> me-1" aria-hidden="true"></i> <?= htmlspecialchars($roleName) ?> (<?= count($roleCourses) ?>)</h2>
                        </div>
                        <div class="card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-hover table-sm mb-0">
                                    <tbody>
                                        <?php foreach ($roleCourses as $course) : ?>
                                        <tr>
                                            <td>
                                                <a href="course.php?id=<?= urlencode($course['course_id']) ?>" class="text-decoration-none">
                                                    <?= htmlspecialchars($course['course_name']) ?>
                                                </a>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                            <?php endforeach; ?>
                        <?php else : ?>
                    <p class="text-body-secondary">No current course team assignments.</p>
                        <?php endif; ?>
                    <?php endif; ?>

                    <?php if ($mainTab === 'facilitating') : ?>
                    <!-- Classes Facilitating -->
                        <?php if ($isHtmxRequest) {
                            ob_end_clean();
                            $facilTabAnnounce = [
                                'upcoming' => 'Showing upcoming classes.',
                                'past' => 'Showing past classes.',
                                'calendar' => 'Showing the classes calendar.',
                            ];
                            htmxAnnounce($facilTabAnnounce[$facilClassTab] ?? 'Classes updated.');
                        } ?>
                    <div id="person-classes-tabs">
                        <?php if (!empty($allFacilClasses)) : ?>
                <ul class="nav nav-tabs nav-tabs mb-3">
                    <li class="nav-item">
                        <a id="fac-tab-upcoming" class="nav-link <?= $facilClassTab === 'upcoming' ? 'active' : '' ?>" href="?id=<?= urlencode($idir) ?>&tab=facilitating&cl_tab=upcoming" hx-get="?id=<?= urlencode($idir) ?>&tab=facilitating&cl_tab=upcoming" hx-target="#person-classes-tabs" hx-swap="outerHTML" hx-push-url="true">Upcoming (<?= count($upcomingClasses) ?>)</a>
                    </li>
                    <li class="nav-item">
                        <a id="fac-tab-past" class="nav-link <?= $facilClassTab === 'past' ? 'active' : '' ?>" href="?id=<?= urlencode($idir) ?>&tab=facilitating&cl_tab=past" hx-get="?id=<?= urlencode($idir) ?>&tab=facilitating&cl_tab=past" hx-target="#person-classes-tabs" hx-swap="outerHTML" hx-push-url="true">Past (<?= count($pastClasses) ?>)</a>
                    </li>
                    <li class="nav-item">
                        <a id="fac-tab-calendar" class="nav-link <?= $facilClassTab === 'calendar' ? 'active' : '' ?>" href="?id=<?= urlencode($idir) ?>&tab=facilitating&cl_tab=calendar" hx-get="?id=<?= urlencode($idir) ?>&tab=facilitating&cl_tab=calendar" hx-target="#person-classes-tabs" hx-swap="outerHTML" hx-push-url="true">Calendar</a>
                    </li>
                </ul>

                            <?php if ($facilClassTab === 'calendar') :
                                $prevM = $facilCalMonth - 1;
                                $prevY = $facilCalYear;
                                if ($prevM < 1) {
                                    $prevM = 12;
                                    $prevY--;
                                }
                                $nextM = $facilCalMonth + 1;
                                $nextY = $facilCalYear;
                                if ($nextM > 12) {
                                    $nextM = 1;
                                    $nextY++;
                                }
                                $firstDow = (int)date('w', mktime(0, 0, 0, $facilCalMonth, 1, $facilCalYear));
                                $daysInMonth = (int)date('t', mktime(0, 0, 0, $facilCalMonth, 1, $facilCalYear));
                                $todayDay = (date('n') == $facilCalMonth && date('Y') == $facilCalYear) ? (int)date('j') : 0;
                                ?>
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <a href="?id=<?= urlencode($idir) ?>&tab=facilitating&cl_tab=calendar&cl_month=<?= $prevM ?>&cl_year=<?= $prevY ?>" class="btn btn-sm btn-outline-secondary" aria-label="Previous month" hx-get="?id=<?= urlencode($idir) ?>&tab=facilitating&cl_tab=calendar&cl_month=<?= $prevM ?>&cl_year=<?= $prevY ?>" hx-target="#person-classes-tabs" hx-swap="outerHTML" hx-push-url="true"><i class="bi bi-chevron-left" aria-hidden="true"></i></a>
                    <h3 class="h5 mb-0"><?= date('F Y', mktime(0, 0, 0, $facilCalMonth, 1, $facilCalYear)) ?></h3>
                    <a href="?id=<?= urlencode($idir) ?>&tab=facilitating&cl_tab=calendar&cl_month=<?= $nextM ?>&cl_year=<?= $nextY ?>" class="btn btn-sm btn-outline-secondary" aria-label="Next month" hx-get="?id=<?= urlencode($idir) ?>&tab=facilitating&cl_tab=calendar&cl_month=<?= $nextM ?>&cl_year=<?= $nextY ?>" hx-target="#person-classes-tabs" hx-swap="outerHTML" hx-push-url="true"><i class="bi bi-chevron-right" aria-hidden="true"></i></a>
                </div>
                <div class="table-responsive">
                    <table class="table table-bordered mb-0" style="table-layout: fixed;">
                        <thead>
                            <tr>
                                <?php foreach (['Sun','Mon','Tue','Wed','Thu','Fri','Sat'] as $dn) : ?>
                                <th class="text-center small text-body-secondary p-2"><?= $dn ?></th>
                                <?php endforeach; ?>
                            </tr>
                        </thead>
                        <tbody>
                                <?php $day = 1;
                                $started = false;
                                for ($week = 0; $week < 6 && $day <= $daysInMonth; $week++) : ?>
                            <tr>
                                    <?php for ($dow = 0; $dow < 7; $dow++) :
                                        if (!$started && $dow < $firstDow) : ?>
                                <td class="bg-body-tertiary p-1" style="height: 80px;"></td>
                                            <?php continue;
                                        endif;
                                        $started = true;
                                        if ($day > $daysInMonth) : ?>
                                <td class="bg-body-tertiary p-1"></td>
                                            <?php continue;
                                        endif;
                                        $isToday = $day === $todayDay;
                                        $dayCls = $facilCalClasses[$day] ?? []; ?>
                                <td class="p-1 align-top <?= $isToday ? 'bg-primary-subtle' : '' ?>" style="height: 80px;">
                                    <div class="d-flex justify-content-between">
                                        <span class="small fw-semibold <?= $isToday ? 'text-primary' : 'text-body-secondary' ?>"><?= $day ?></span>
                                        <?php if (count($dayCls) > 0) :
                                            ?><span class="badge bg-secondary-subtle text-secondary-emphasis rounded-pill" style="font-size: 0.6rem;"><?= count($dayCls) ?></span><?php
                                        endif; ?>
                                    </div>
                                        <?php foreach (array_slice($dayCls, 0, 2) as $c) :
                                            $sc = match ($c['status'] ?? '') {
                                                'Active' => 'success', 'Cancelled','Inactive' => 'danger', 'Closed' => 'secondary', default => 'warning'
                                            }; ?>
                                    <a href="class.php?id=<?= urlencode($c['class_id']) ?>" class="d-block text-decoration-none mb-1 rounded px-1 bg-<?= $sc ?>-subtle text-<?= $sc ?>-emphasis" style="font-size: 0.65rem; overflow: hidden; white-space: nowrap; text-overflow: ellipsis;" title="<?= htmlspecialchars($c['course_name'] ?? '') ?>"><?= htmlspecialchars(mb_strimwidth($c['course_name'] ?? '', 0, 20, '...')) ?></a>
                                        <?php endforeach; ?>
                                        <?php if (count($dayCls) > 2) :
                                            ?><span class="small text-body-secondary" style="font-size: 0.6rem;">+<?= count($dayCls) - 2 ?></span><?php
                                        endif; ?>
                                </td>
                                        <?php $day++; ?>
                                    <?php endfor; ?>
                            </tr>
                                <?php endfor; ?>
                        </tbody>
                    </table>
                </div>

                            <?php else :
                                $displayClasses = $facilClassTab === 'past' ? $pastClasses : $upcomingClasses;
                                ?>
                                <?php if (!empty($displayClasses)) : ?>
                <div class="card">
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-hover mb-0">
                                <thead>
                                    <tr>
                                        <th>Date</th>
                                        <th>Course</th>
                                        <th>Location</th>
                                        <th>Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($displayClasses as $class) :
                                        $statusBg = match ($class['status'] ?? '') {
                                            'Active' => 'success',
                                            'Cancelled', 'Inactive' => 'danger',
                                            'Closed' => 'secondary',
                                            default => 'warning',
                                        };
    ?>
                                    <tr>
                                        <td class="text-nowrap">
                                            <?php if (!empty($class['start_date'])) : ?>
                                            <a href="class.php?id=<?= urlencode($class['class_id']) ?>" class="text-decoration-none"><?= date('M j, Y', strtotime($class['start_date'])) ?></a>
                                            <?php else : ?>
                                            <a href="class.php?id=<?= urlencode($class['class_id']) ?>" class="text-decoration-none text-warning">TBD</a>
                                            <?php endif; ?>
                                        </td>
                                        <td><?= htmlspecialchars($class['course_name'] ?? 'Unknown') ?></td>
                                        <td><?= htmlspecialchars(classLocation($class)) ?></td>
                                        <td><span class="badge bg-<?= $statusBg ?>-subtle text-<?= $statusBg ?>-emphasis"><?= htmlspecialchars($class['status'] ?? 'Unknown') ?></span></td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
                                <?php else : ?>
                <p class="text-body-secondary">No <?= $facilClassTab ?> classes.</p>
                                <?php endif; ?>
                            <?php endif; ?>
            </div>
                        <?php else : ?>
                    <p class="text-body-secondary">No classes to show.</p>
                        <?php endif; ?>
            </div><!-- /#person-classes-tabs -->
                        <?php if ($isHtmxRequest) {
                            exit;
                        } ?>
                    <?php endif; ?>

                    <?php if ($mainTab === 'requests') : ?>
                    <!-- Open Change Requests -->
                        <?php if (!empty($openChanges)) : ?>
                    <div class="card mb-3 border-warning-subtle">
                        <div class="card-header bg-warning-subtle">
                            <h2 class="h6 mb-0"><i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i> Open Change Requests (<?= $openChangesCount ?>)<?= docInfoIcon('docs/guides/change-requests.md', 'About Change Requests') ?></h2>
                        </div>
                        <div class="card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-hover table-sm mb-0">
                                    <thead>
                                        <tr>
                                            <th>Course</th>
                                            <th>Progress</th>
                                            <th>Created</th>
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
                                                    <?= htmlspecialchars($change['course_name'] ?? $change['courseid']) ?>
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
                                            <td><?= $change['date_created'] ? date('M j, Y', (int)$change['date_created']) : '' ?></td>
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
                    <div class="card mb-3">
                        <div class="card-header">
                            <h2 class="h6 mb-0"><i class="bi bi-calendar-plus me-1" aria-hidden="true"></i> Classes Requested (<?= $requestedClassCount ?>)</h2>
                        </div>
                        <div class="card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-hover table-sm mb-0">
                                    <thead>
                                        <tr>
                                            <th>Course</th>
                                            <th>Start Date</th>
                                            <th>Status</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($requestedClasses as $class) : ?>
                                        <tr>
                                            <td>
                                                <a href="class.php?id=<?= urlencode($class['class_id']) ?>" class="text-decoration-none">
                                                    <?= htmlspecialchars($class['course_name'] ?? 'Unknown') ?>
                                                </a>
                                            </td>
                                            <td>
                                                <?php if (!empty($class['start_date'])) : ?>
                                                    <?= date('M j, Y', strtotime($class['start_date'])) ?>
                                                <?php else : ?>
                                                    <span class="text-body-secondary">TBD</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php
                                                $statusBg = match ($class['status'] ?? '') {
                                                    'Confirmed' => 'success',
                                                    'Tentative' => 'warning',
                                                    default => 'secondary',
                                                };
    ?>
                                                <span class="badge bg-<?= $statusBg ?>-subtle text-<?= $statusBg ?>-emphasis"><?= htmlspecialchars($class['status'] ?? 'Unknown') ?></span>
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
                    <div class="card mb-3">
                        <div class="card-header">
                            <h2 class="h6 mb-0"><i class="bi bi-book-half me-1" aria-hidden="true"></i> Courses Requested (<?= $requestedCourseCount ?>)</h2>
                        </div>
                        <div class="card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-hover table-sm mb-0">
                                    <thead>
                                        <tr>
                                            <th>Course Name</th>
                                            <th>Requested</th>
                                            <th>Status</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($requestedCourses as $course) : ?>
                                        <tr>
                                            <td>
                                                <a href="course.php?id=<?= urlencode($course['course_id']) ?>" class="text-decoration-none">
                                                    <?= htmlspecialchars($course['course_name']) ?>
                                                </a>
                                            </td>
                                            <td>
                                                <?php if (!empty($course['requested'])) : ?>
                                                    <?= date('M j, Y', strtotime($course['requested'])) ?>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php
                                                $statusBg = $course['status'] === 'Active' ? 'success' : 'secondary';
                                                ?>
                                                <span class="badge bg-<?= $statusBg ?>-subtle text-<?= $statusBg ?>-emphasis"><?= htmlspecialchars($course['status'] ?? 'Unknown') ?></span>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                        <?php endif; ?>

                        <?php if (empty($openChanges) && empty($requestedClasses) && empty($requestedCourses)) : ?>
                    <p class="text-body-secondary">No requests to show.</p>
                        <?php endif; ?>
                    <?php endif; ?>

                    </div><!-- /#person-main-tabs -->
                    <?php if ($isMainTabHtmx) {
                        exit;
                    } ?>
                </div>
            </div>
        </div>
    </div>
</div>

<?php require_once 'includes/footer.php'; ?>
