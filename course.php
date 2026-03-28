<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';
require_once __DIR__ . '/includes/Parsedown.php';
require_once __DIR__ . '/includes/github_client.php';

requireAuth();

$base = APP_BASE_PATH;
$courseId = $_GET['id'] ?? 0;

if (!$courseId) {
    header("Location: $base/courses.php");
    exit;
}

// Handle note actions
$noteMessage = '';
$noteMessageType = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();
    $action = $_POST['action'] ?? '';
    $currentUser = getAuthenticatedUser();

    if ($action === 'add_note') {
        $noteText = sanitizeText($_POST['note'] ?? '');
        if ($noteText) {
            $stmt = $db->prepare("INSERT INTO courses_notes (CourseID, Note, created_by) VALUES (?, ?, ?)");
            $stmt->execute([$courseId, $noteText, $currentUser]);
            $_SESSION['course_flash'] = 'Note added.';
            $_SESSION['course_flash_type'] = 'success';
            header('Location: ' . $base . '/course.php?id=' . urlencode($courseId) . '#notes');
            exit;
        }
    } elseif ($action === 'edit_note') {
        $noteId = (int)($_POST['note_id'] ?? 0);
        $noteText = sanitizeText($_POST['note'] ?? '');
        if ($noteId && $noteText) {
            // Only the author or superadmin can edit
            $ownerStmt = $db->prepare("SELECT created_by FROM courses_notes WHERE id = ?");
            $ownerStmt->execute([$noteId]);
            $owner = $ownerStmt->fetchColumn();
            if ($owner === $currentUser || isSuperUser()) {
                $stmt = $db->prepare("UPDATE courses_notes SET Note = ?, updated_at = datetime('now') WHERE id = ?");
                $stmt->execute([$noteText, $noteId]);
                $_SESSION['course_flash'] = 'Note updated.';
                $_SESSION['course_flash_type'] = 'success';
            }
            header('Location: ' . $base . '/course.php?id=' . urlencode($courseId) . '#notes');
            exit;
        }
    } elseif ($action === 'add_link') {
        $linkUrl = trim($_POST['url'] ?? '');
        $linkTitle = sanitizeText($_POST['title'] ?? '');
        $linkDesc = sanitizeText($_POST['description'] ?? '');
        if ($linkUrl && $linkTitle) {
            $stmt = $db->prepare("INSERT INTO courses_links (CourseID, url, title, description, created_by) VALUES (?, ?, ?, ?, ?)");
            $stmt->execute([$courseId, $linkUrl, $linkTitle, $linkDesc ?: null, $currentUser]);
            $_SESSION['course_flash'] = 'Link added.';
            $_SESSION['course_flash_type'] = 'success';
            header('Location: ' . $base . '/course.php?id=' . urlencode($courseId) . '#links');
            exit;
        }
    } elseif ($action === 'edit_link') {
        $linkId = (int)($_POST['link_id'] ?? 0);
        $linkUrl = trim($_POST['url'] ?? '');
        $linkTitle = sanitizeText($_POST['title'] ?? '');
        $linkDesc = sanitizeText($_POST['description'] ?? '');
        if ($linkId && $linkUrl && $linkTitle) {
            $ownerStmt = $db->prepare("SELECT created_by FROM courses_links WHERE id = ?");
            $ownerStmt->execute([$linkId]);
            $owner = $ownerStmt->fetchColumn();
            if ($owner === $currentUser || isSuperUser()) {
                $stmt = $db->prepare("UPDATE courses_links SET url = ?, title = ?, description = ?, updated_at = datetime('now') WHERE id = ?");
                $stmt->execute([$linkUrl, $linkTitle, $linkDesc ?: null, $linkId]);
                $_SESSION['course_flash'] = 'Link updated.';
                $_SESSION['course_flash_type'] = 'success';
            }
            header('Location: ' . $base . '/course.php?id=' . urlencode($courseId) . '#links');
            exit;
        }
    } elseif ($action === 'add_team_member') {
        $memberIdir = trim($_POST['member_idir'] ?? '');
        $memberRole = sanitizeText($_POST['member_role'] ?? '');
        if ($memberIdir && $memberRole) {
            // Check person exists
            $personCheck = $db->prepare("SELECT IDIR FROM people WHERE IDIR = ?");
            $personCheck->execute([$memberIdir]);
            if ($personCheck->fetchColumn()) {
                $stmt = $db->prepare("INSERT OR IGNORE INTO courses_people (CourseID, IDIR, Role, Date) VALUES (?, ?, ?, date('now'))");
                $stmt->execute([$courseId, $memberIdir, $memberRole]);
                $_SESSION['course_flash'] = htmlspecialchars($memberRole) . ' added.';
                $_SESSION['course_flash_type'] = 'success';
            } else {
                $_SESSION['course_flash'] = 'Person not found.';
                $_SESSION['course_flash_type'] = 'danger';
            }
            header('Location: ' . $base . '/course.php?id=' . urlencode($courseId) . '#team');
            exit;
        }
    } elseif ($action === 'remove_team_member') {
        $memberIdir = trim($_POST['member_idir'] ?? '');
        $memberRole = trim($_POST['member_role'] ?? '');
        $memberDate = trim($_POST['member_date'] ?? '');
        if ($memberIdir && $memberRole) {
            $stmt = $db->prepare("DELETE FROM courses_people WHERE CourseID = ? AND IDIR = ? AND Role = ? AND Date = ?");
            $stmt->execute([$courseId, $memberIdir, $memberRole, $memberDate]);
            $_SESSION['course_flash'] = 'Team member removed.';
            $_SESSION['course_flash_type'] = 'warning';
            header('Location: ' . $base . '/course.php?id=' . urlencode($courseId) . '#team');
            exit;
        }
    } elseif ($action === 'delete_link') {
        $linkId = (int)($_POST['link_id'] ?? 0);
        if ($linkId) {
            $ownerStmt = $db->prepare("SELECT created_by FROM courses_links WHERE id = ?");
            $ownerStmt->execute([$linkId]);
            $owner = $ownerStmt->fetchColumn();
            if ($owner === $currentUser || isSuperUser()) {
                $stmt = $db->prepare("DELETE FROM courses_links WHERE id = ?");
                $stmt->execute([$linkId]);
                $_SESSION['course_flash'] = 'Link deleted.';
                $_SESSION['course_flash_type'] = 'warning';
            }
            header('Location: ' . $base . '/course.php?id=' . urlencode($courseId) . '#links');
            exit;
        }
    } elseif ($action === 'delete_note') {
        $noteId = (int)($_POST['note_id'] ?? 0);
        if ($noteId) {
            $ownerStmt = $db->prepare("SELECT created_by FROM courses_notes WHERE id = ?");
            $ownerStmt->execute([$noteId]);
            $owner = $ownerStmt->fetchColumn();
            if ($owner === $currentUser || isSuperUser()) {
                $stmt = $db->prepare("DELETE FROM courses_notes WHERE id = ?");
                $stmt->execute([$noteId]);
                $_SESSION['course_flash'] = 'Note deleted.';
                $_SESSION['course_flash_type'] = 'warning';
            }
            header('Location: ' . $base . '/course.php?id=' . urlencode($courseId) . '#notes');
            exit;
        }
    }
}

// Pick up flash message
if (isset($_SESSION['course_flash'])) {
    $noteMessage = $_SESSION['course_flash'];
    $noteMessageType = $_SESSION['course_flash_type'] ?? 'info';
    unset($_SESSION['course_flash'], $_SESSION['course_flash_type']);
}

// Get course details with partner name
$courseStmt = $db->prepare("
    SELECT c.*, p.name AS partner_name, p.slug AS partner_slug,
           plat.name AS platform_name
    FROM courses c
    LEFT JOIN partners p ON c.LearningHubPartner = p.id
    LEFT JOIN platforms plat ON c.Platform = plat.id
    WHERE c.CourseID = :id
");
$courseStmt->execute([':id' => $courseId]);
$course = $courseStmt->fetch();

if (!$course) {
    header("Location: $base/courses.php");
    exit;
}

// Get development partners
$devPartnersStmt = $db->prepare("
    SELECT dp.*
    FROM development_partners dp
    INNER JOIN courses_development_partners cdp ON dp.id = cdp.development_partner_id
    WHERE cdp.course_id = :courseId
    ORDER BY dp.name
");
$devPartnersStmt->execute([':courseId' => $courseId]);
$devPartners = $devPartnersStmt->fetchAll();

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

// Total class count (all time)
$totalClassesStmt = $db->prepare("SELECT COUNT(*) FROM classes WHERE CourseID = :courseId");
$totalClassesStmt->execute([':courseId' => $courseId]);
$totalClasses = $totalClassesStmt->fetchColumn();

// Get course instructors/facilitators with most recent first per role
$peopleStmt = $db->prepare("
    SELECT cp.*, p.Name, p.Email, p.Title, p.IDIR
    FROM courses_people cp
    JOIN people p ON cp.IDIR = p.IDIR
    WHERE cp.CourseID = :courseId
    ORDER BY cp.Role, cp.Date DESC, p.Name
");
$peopleStmt->execute([':courseId' => $courseId]);
$allPeople = $peopleStmt->fetchAll();

// Organize people by role
$peopleByRole = [];
$currentPeople = [];
$previousPeople = [];

foreach ($allPeople as $person) {
    $role = $person['Role'];
    $peopleByRole[$role][] = $person;
}

foreach ($peopleByRole as $role => $rolePeople) {
    $currentPeople[$role] = $rolePeople[0];
    for ($i = 1; $i < count($rolePeople); $i++) {
        $previousPeople[$role][] = $rolePeople[$i];
    }
}

// Get active change requests
$activeChangesStmt = $db->prepare("
    SELECT changeid, category, description, scope, urgent, progress,
           date_created, created_by, assign_to
    FROM courses_changes
    WHERE courseid = :courseId AND progress != 'Closed'
    ORDER BY urgent DESC, date_created DESC
");
$activeChangesStmt->execute([':courseId' => $courseId]);
$activeChanges = $activeChangesStmt->fetchAll();

// Get completed change requests
$completedChangesStmt = $db->prepare("
    SELECT changeid, category, description, scope, urgent, progress,
           date_created, date_modified, created_by, assign_to
    FROM courses_changes
    WHERE courseid = :courseId AND progress = 'Closed'
    ORDER BY date_modified DESC
    LIMIT 20
");
$completedChangesStmt->execute([':courseId' => $courseId]);
$completedChanges = $completedChangesStmt->fetchAll();

// Course activity timeline — aggregates change request comments, class notes, and audit entries
$activityStmt = $db->prepare("
    SELECT 'comment' AS type, ct.changed_at AS timestamp, ct.changed_by AS actor,
           ct.new_value AS detail, cc.changeid AS ref_id, cc.category AS ref_label
    FROM courses_changes_timeline ct
    JOIN courses_changes cc ON ct.changeid = cc.changeid
    WHERE cc.courseid = :cid1 AND ct.field = 'comment'
    UNION ALL
    SELECT 'class_note' AS type, cn.creqID AS timestamp, '' AS actor,
           cn.Note AS detail, cn.ClassID AS ref_id, 'Class Note' AS ref_label
    FROM classes_notes cn
    JOIN classes cl ON cn.ClassID = cl.ClassID
    WHERE cl.CourseID = :cid2
    UNION ALL
    SELECT 'audit' AS type, al.created_at AS timestamp, al.actor AS actor,
           COALESCE(al.changes_json, al.context_json) AS detail,
           al.entity_id AS ref_id, al.action AS ref_label
    FROM audit_log al
    WHERE al.entity_type = 'courses' AND al.entity_id = :cid3
    ORDER BY timestamp DESC
    LIMIT 50
");
$activityStmt->execute([':cid1' => $courseId, ':cid2' => $courseId, ':cid3' => $courseId]);
$activityTimeline = $activityStmt->fetchAll();

// Get course links
$linksStmt = $db->prepare("SELECT * FROM courses_links WHERE CourseID = ? ORDER BY sort_order, title");
$linksStmt->execute([$courseId]);
$courseLinks = $linksStmt->fetchAll();

// Get course notes
$notesStmt = $db->prepare("
    SELECT cn.*, p.Name AS author_name, p.preferred_name, p.last_name
    FROM courses_notes cn
    LEFT JOIN people p ON cn.created_by = p.IDIR
    WHERE cn.CourseID = ?
    ORDER BY cn.created_at DESC
");
$notesStmt->execute([$courseId]);
$courseNotes = $notesStmt->fetchAll();

// Sync history for this course
$syncStmt = $db->prepare("
    SELECT cc.*, sr.started_at as sync_date
    FROM course_changes cc
    JOIN sync_runs sr ON cc.sync_id = sr.sync_id
    WHERE cc.course_id = :courseId
    ORDER BY cc.created_at DESC
    LIMIT 10
");
$syncStmt->execute([':courseId' => $courseId]);
$syncChanges = $syncStmt->fetchAll();

$parsedown = new Parsedown();
$parsedown->setSafeMode(true);

// Build launch URL
$launchUrl = null;
if ($course['Platform'] === 'PSA Learning System' && $course['ELMCourseID']) {
    $launchUrl = 'https://learning.gov.bc.ca/psc/CHIPSPLM/EMPLOYEE/ELM/c/LM_OD_EMPLOYEE_FL.LM_CRS_DTL_FL.GBL?Page=LM_CRS_DTL_FL&Action=U&ForceSearch=Y&LM_CI_ID=' . $course['ELMCourseID'];
} elseif ($course['RegistrationLink']) {
    $launchUrl = $course['RegistrationLink'];
} elseif ($course['elearning']) {
    $launchUrl = $course['elearning'];
} elseif ($course['PathLive']) {
    $launchUrl = $course['PathLive'];
}

// Determine the display platform name
$platformDisplay = $course['platform_name'] ?? $course['Platform'] ?? null;

// Fetch GitHub repo stats if repository_url is set
$repoStats = null;
if (!empty($course['repository_url'])) {
    $repoParts = parseGitHubRepoUrl($course['repository_url']);
    if ($repoParts) {
        $repoStats = getCachedRepoStats($repoParts['owner'], $repoParts['repo']);
    }
}

$page_title = $course['CourseName'];
include 'includes/header.php';
?>

<div class="container-fluid">
    <div class="row">
        <!-- Sidebar -->
        <div class="col-md-3 bg-body-tertiary border-end p-4" style="min-height: 100vh;">

            <!-- Course Identity -->
            <h2 class="h6 text-body-secondary text-uppercase mb-2">Course Identity</h2>
            <table class="table table-sm table-borderless mb-0">
                <tbody>
                    <tr><th scope="row" class="text-body-secondary ps-0" style="width:40%">Course ID</th><td class="small"><code><?= htmlspecialchars($courseId) ?></code></td></tr>
                    <?php if ($course['ItemCode']) : ?>
                        <tr><th scope="row" class="text-body-secondary ps-0">Item Code</th><td class="small"><?= htmlspecialchars($course['ItemCode']) ?></td></tr>
                    <?php endif; ?>
                    <?php if ($course['ELMCourseID']) : ?>
                        <tr><th scope="row" class="text-body-secondary ps-0">ELM Course ID</th><td class="small"><code><?= htmlspecialchars($course['ELMCourseID']) ?></code></td></tr>
                    <?php endif; ?>
                    <?php if ($course['CourseNameSlug']) : ?>
                        <tr><th scope="row" class="text-body-secondary ps-0">Slug</th><td class="small"><code><?= htmlspecialchars($course['CourseNameSlug']) ?></code></td></tr>
                    <?php endif; ?>
                    <?php if ($course['Category']) : ?>
                        <tr><th scope="row" class="text-body-secondary ps-0">Category</th><td class="small"><?= htmlspecialchars($course['Category']) ?></td></tr>
                    <?php endif; ?>
                    <?php if ($course['Levels']) : ?>
                        <tr><th scope="row" class="text-body-secondary ps-0">Level</th><td class="small"><?= htmlspecialchars($course['Levels']) ?></td></tr>
                    <?php endif; ?>
                </tbody>
            </table>

            <!-- Scheduling -->
            <?php if ($course['ClassDays'] || $course['StartTime'] || $course['EndTime'] || $course['MinEnroll'] || $course['MaxEnroll']) : ?>
            <h2 class="h6 text-body-secondary text-uppercase mt-4 mb-2">Scheduling</h2>
            <table class="table table-sm table-borderless mb-0">
                <tbody>
                    <?php if ($course['ClassDays']) : ?>
                        <tr><th scope="row" class="text-body-secondary ps-0" style="width:40%">Duration</th><td class="small"><?= htmlspecialchars($course['ClassDays']) ?> day(s)</td></tr>
                    <?php endif; ?>
                    <?php if ($course['StartTime'] || $course['EndTime']) : ?>
                        <tr><th scope="row" class="text-body-secondary ps-0">Times</th><td class="small"><?= htmlspecialchars($course['StartTime'] ?? '') ?> &ndash; <?= htmlspecialchars($course['EndTime'] ?? '') ?></td></tr>
                    <?php endif; ?>
                    <?php if ($course['ClassTimes'] && $course['ClassTimes'] !== ($course['StartTime'] . ' - ' . $course['EndTime'])) : ?>
                        <tr><th scope="row" class="text-body-secondary ps-0">Class Times</th><td class="small"><?= htmlspecialchars($course['ClassTimes']) ?></td></tr>
                    <?php endif; ?>
                    <?php if ($course['MinEnroll'] || $course['MaxEnroll']) : ?>
                        <tr><th scope="row" class="text-body-secondary ps-0">Enrollment</th><td class="small"><?= (int)($course['MinEnroll'] ?? 0) ?: '?' ?> &ndash; <?= (int)($course['MaxEnroll'] ?? 0) ?: '?' ?></td></tr>
                    <?php endif; ?>
                    <?php if ($course['MinMax'] && $course['MinMax'] !== ($course['MinEnroll'] . '/' . $course['MaxEnroll'])) : ?>
                        <tr><th scope="row" class="text-body-secondary ps-0">Min/Max</th><td class="small"><?= htmlspecialchars($course['MinMax']) ?></td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
            <?php endif; ?>

            <!-- Course Team -->
            <h2 class="h6 text-body-secondary text-uppercase mt-4 mb-2" id="team">Course Team</h2>
            <?php
            // Get ALL people for this course (current and historical)
            $allTeamStmt = $db->prepare("
                SELECT cp.Role, cp.IDIR, cp.Date, p.Name, p.Email, p.preferred_name, p.last_name
                FROM courses_people cp
                JOIN people p ON cp.IDIR = p.IDIR
                WHERE cp.CourseID = ?
                ORDER BY cp.Role, cp.Date DESC
            ");
            $allTeamStmt->execute([$courseId]);
            $allTeamMembers = $allTeamStmt->fetchAll();

            // Group by role, first entry per role is "current"
            $teamByRole = [];
            foreach ($allTeamMembers as $m) {
                $teamByRole[$m['Role']][] = $m;
            }
            ?>

            <?php if (!empty($teamByRole)) : ?>
                <?php foreach ($teamByRole as $role => $members) :
                    $current = $members[0];
                    $previous = array_slice($members, 1);
                    ?>
                    <div class="mb-2 pb-2 border-bottom">
                        <div class="d-flex justify-content-between align-items-start">
                            <div>
                                <span class="badge bg-secondary-subtle text-secondary-emphasis"><?= htmlspecialchars($role) ?></span>
                                <a href="<?= $base ?>/person_view.php?id=<?= urlencode($current['IDIR']) ?>" class="text-decoration-none fw-semibold ms-1"><?= htmlspecialchars(displayName($current)) ?></a>
                                <div class="small text-body-secondary">
                                    Since <?= htmlspecialchars($current['Date']) ?>
                                    <?php if ($current['Email']) : ?>
                                        &middot; <a href="mailto:<?= htmlspecialchars($current['Email']) ?>" class="text-decoration-none"><?= htmlspecialchars($current['Email']) ?></a>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <?php if (isSuperUser()) : ?>
                                <form method="post" action="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>" class="d-inline">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="remove_team_member">
                                    <input type="hidden" name="member_idir" value="<?= htmlspecialchars($current['IDIR']) ?>">
                                    <input type="hidden" name="member_role" value="<?= htmlspecialchars($current['Role']) ?>">
                                    <input type="hidden" name="member_date" value="<?= htmlspecialchars($current['Date']) ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-1 border-0" aria-label="Remove"><i class="bi bi-x-lg"></i></button>
                                </form>
                            <?php endif; ?>
                        </div>
                        <?php if (!empty($previous)) : ?>
                            <details class="mt-1">
                                <summary class="text-body-tertiary small">Previous (<?= count($previous) ?>)</summary>
                                <?php foreach ($previous as $prev) : ?>
                                    <div class="small text-body-secondary ms-3">
                                        <a href="<?= $base ?>/person_view.php?id=<?= urlencode($prev['IDIR']) ?>" class="text-decoration-none"><?= htmlspecialchars(displayName($prev)) ?></a>
                                        <span class="text-body-tertiary"><?= htmlspecialchars($prev['Date']) ?></span>
                                    </div>
                                <?php endforeach; ?>
                            </details>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            <?php else : ?>
                <p class="text-body-secondary small">No team members assigned.</p>
            <?php endif; ?>

            <details class="mb-3">
                <summary class="btn btn-sm btn-outline-success w-100">Add team member</summary>
                <div class="p-2 mt-2 border rounded">
                    <form method="post" action="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="add_team_member">
                        <div class="mb-2">
                            <input type="text" name="member_idir" class="form-control form-control-sm" placeholder="IDIR" required
                                   list="people-list">
                            <datalist id="people-list">
                                <?php
                                $pplList = $db->query("SELECT IDIR, Name FROM people WHERE Status = 'Active' ORDER BY Name")->fetchAll();
                                foreach ($pplList as $p) : ?>
                                    <option value="<?= htmlspecialchars($p['IDIR']) ?>"><?= htmlspecialchars($p['Name']) ?></option>
                                <?php endforeach; ?>
                            </datalist>
                        </div>
                        <div class="mb-2">
                            <input type="text" name="member_role" class="form-control form-control-sm" placeholder="Role (e.g. Course Steward, Developer, Facilitator)" required
                                   list="role-list">
                            <datalist id="role-list">
                                <option value="Course Steward">
                                <option value="Developer">
                                <option value="Facilitator">
                                <option value="Instructor">
                                <option value="Subject Matter Expert">
                                <option value="Program Lead">
                            </datalist>
                        </div>
                        <button type="submit" class="btn btn-sm btn-success w-100">Add</button>
                    </form>
                </div>
            </details>

            <!-- History & Metadata -->
            <?php if ($course['Responsibility'] || $course['ServiceLine'] || $course['Requested'] || $course['RequestedBy'] || $course['EffectiveDate'] || $course['Modified']) : ?>
            <h2 class="h6 text-body-secondary text-uppercase mt-4 mb-2">History</h2>
            <table class="table table-sm table-borderless mb-0">
                <tbody>
                    <?php if ($course['Responsibility']) : ?>
                        <tr><th scope="row" class="text-body-secondary ps-0" style="width:40%">Responsibility</th><td class="small"><?= htmlspecialchars($course['Responsibility']) ?></td></tr>
                    <?php endif; ?>
                    <?php if ($course['ServiceLine']) : ?>
                        <tr><th scope="row" class="text-body-secondary ps-0">Service Line</th><td class="small"><?= htmlspecialchars($course['ServiceLine']) ?></td></tr>
                    <?php endif; ?>
                    <?php if ($course['Requested']) : ?>
                        <tr><th scope="row" class="text-body-secondary ps-0">Created</th><td class="small"><?= htmlspecialchars($course['Requested']) ?></td></tr>
                    <?php endif; ?>
                    <?php if ($course['RequestedBy']) : ?>
                        <tr><th scope="row" class="text-body-secondary ps-0">Requested By</th><td class="small"><?= htmlspecialchars($course['RequestedBy']) ?></td></tr>
                    <?php endif; ?>
                    <?php if ($course['EffectiveDate']) : ?>
                        <tr><th scope="row" class="text-body-secondary ps-0">Effective</th><td class="small"><?= htmlspecialchars($course['EffectiveDate']) ?></td></tr>
                    <?php endif; ?>
                    <?php if ($course['Modified']) : ?>
                        <tr><th scope="row" class="text-body-secondary ps-0">Modified</th><td class="small"><?= htmlspecialchars($course['Modified']) ?></td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
            <?php endif; ?>

            <!-- Financial -->
            <?php if ($course['ProjectNumber'] || $course['STOB'] || $course['Reporting']) : ?>
            <h2 class="h6 text-body-secondary text-uppercase mt-4 mb-2">Evaluation</h2>
            <table class="table table-sm table-borderless mb-0">
                <tbody>
                    <?php if ($course['ProjectNumber']) : ?>
                        <tr><th scope="row" class="text-body-secondary ps-0" style="width:40%">Project #</th><td class="small"><?= htmlspecialchars($course['ProjectNumber']) ?></td></tr>
                    <?php endif; ?>
                    <?php if ($course['STOB']) : ?>
                        <tr><th scope="row" class="text-body-secondary ps-0">STOB</th><td class="small"><?= htmlspecialchars($course['STOB']) ?></td></tr>
                    <?php endif; ?>
                    <?php if ($course['Reporting']) : ?>
                        <tr><th scope="row" class="text-body-secondary ps-0">Reporting</th><td class="small"><?= htmlspecialchars($course['Reporting']) ?></td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
            <?php endif; ?>

            <!-- Partners -->
            <?php if ($course['partner_name'] || !empty($devPartners)) : ?>
            <h2 class="h6 text-body-secondary text-uppercase mt-4 mb-2">Partners</h2>
                <?php if ($course['partner_name']) : ?>
                <div class="text-body-secondary fw-semibold">LearningHUB Partner</div>
                <div class="small mb-1">
                    <a href="<?= $base ?>/partners/" class="text-decoration-none"><?= htmlspecialchars($course['partner_name']) ?></a>
                </div>
                <?php endif; ?>
                <?php if (!empty($devPartners)) : ?>
                <div class="<?= $course['partner_name'] ? 'mt-2 pt-2 border-top' : '' ?>">
                    <div class="text-body-secondary fw-semibold">Development Partners</div>
                    <?php foreach ($devPartners as $dp) : ?>
                        <div class="small">
                            <a href="<?= $base ?>/partners-development/view.php?id=<?= urlencode($dp['id']) ?>" class="text-decoration-none"><?= htmlspecialchars($dp['name']) ?></a>
                            <span class="badge bg-<?= $dp['status'] === 'active' ? 'success' : 'secondary' ?>-subtle text-<?= $dp['status'] === 'active' ? 'success' : 'secondary' ?>-emphasis"><?= htmlspecialchars(ucfirst($dp['status'])) ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            <?php endif; ?>

            <!-- Materials -->
            <?php if ($course['WeShip'] || $course['PreWork'] || $course['PostWork']) : ?>
            <h2 class="h6 text-body-secondary text-uppercase mt-4 mb-2">Materials</h2>
            <table class="table table-sm table-borderless mb-0">
                <tbody>
                    <?php if ($course['WeShip']) : ?>
                        <tr><th scope="row" class="text-body-secondary ps-0" style="width:40%">We Ship?</th><td class="small"><?= htmlspecialchars($course['WeShip']) ?></td></tr>
                    <?php endif; ?>
                    <?php if ($course['PreWork']) : ?>
                        <tr><th scope="row" class="text-body-secondary ps-0">Pre-Work</th><td class="small"><?= htmlspecialchars($course['PreWork']) ?></td></tr>
                    <?php endif; ?>
                    <?php if ($course['PostWork']) : ?>
                        <tr><th scope="row" class="text-body-secondary ps-0">Post-Work</th><td class="small"><?= htmlspecialchars($course['PostWork']) ?></td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
            <?php endif; ?>

            <!-- LearningHUB Settings (admin) -->
            <?php if (isSuperUser()) : ?>
            <h2 class="h6 text-body-secondary text-uppercase mt-4 mb-2">LearningHUB</h2>
            <table class="table table-sm table-borderless mb-0">
                <tbody>
                    <tr><th scope="row" class="text-body-secondary ps-0" style="width:45%">HUB Include</th><td class="small"><?= htmlspecialchars($course['HUBInclude'] ?? 'No') ?></td></tr>
                    <tr><th scope="row" class="text-body-secondary ps-0">HUB Sync</th><td class="small"><?= htmlspecialchars($course['HubIncludeSync'] ?? '-') ?></td></tr>
                    <tr><th scope="row" class="text-body-secondary ps-0">HUB Persist</th><td class="small"><?= htmlspecialchars($course['HubIncludePersist'] ?? '-') ?></td></tr>
                    <?php if ($course['HubPersistMessage']) : ?>
                        <tr><th scope="row" class="text-body-secondary ps-0">Persist Msg</th><td class="small"><?= htmlspecialchars($course['HubPersistMessage']) ?></td></tr>
                    <?php endif; ?>
                    <?php if ($course['HubIncludePersistState']) : ?>
                        <tr><th scope="row" class="text-body-secondary ps-0">Persist State</th><td class="small"><?= htmlspecialchars($course['HubIncludePersistState']) ?></td></tr>
                    <?php endif; ?>
                    <?php if ($course['HubExpirationDate']) : ?>
                        <tr><th scope="row" class="text-body-secondary ps-0">Expiration</th><td class="small"><?= htmlspecialchars($course['HubExpirationDate']) ?></td></tr>
                    <?php endif; ?>
                    <?php if ($course['OpenAccessOptin']) : ?>
                        <tr><th scope="row" class="text-body-secondary ps-0">Open Access</th><td class="small"><?= htmlspecialchars($course['OpenAccessOptin']) ?></td></tr>
                    <?php endif; ?>
                    <?php if ($course['TaxProcessed']) : ?>
                        <tr><th scope="row" class="text-body-secondary ps-0">Tax Processed</th><td class="small"><?= htmlspecialchars($course['TaxProcessed']) ?><?= $course['TaxProcessedBy'] ? ' by ' . htmlspecialchars($course['TaxProcessedBy']) : '' ?></td></tr>
                    <?php endif; ?>
                </tbody>
            </table>

            <!-- Links & Paths (admin) -->
                <?php
                $hasLinks = $course['ELM'] || $course['elearning'] || $course['RegistrationLink'] ||
                        $course['PathLAN'] || $course['PathStaging'] || $course['PathLive'] ||
                        $course['PathNIK'] || $course['PathTeams'] || $course['EvaluationsLink'] || $course['Alchemer'];
                ?>
                <?php if ($hasLinks) : ?>
            <h2 class="h6 text-body-secondary text-uppercase mt-4 mb-2">Links & Paths</h2>
            <dl class="mb-0">
                    <?php if ($course['ELM']) : ?>
                    <dt class="text-body-secondary">ELM</dt>
                    <dd class="text-truncate mb-1"><a href="<?= htmlspecialchars($course['ELM']) ?>" target="_blank" rel="noopener"><?= htmlspecialchars($course['ELM']) ?></a></dd>
                    <?php endif; ?>
                    <?php if ($course['elearning']) : ?>
                    <dt class="text-body-secondary">eLearning</dt>
                    <dd class="text-truncate mb-1"><a href="<?= htmlspecialchars($course['elearning']) ?>" target="_blank" rel="noopener"><?= htmlspecialchars($course['elearning']) ?></a></dd>
                    <?php endif; ?>
                    <?php if ($course['RegistrationLink']) : ?>
                    <dt class="text-body-secondary">Registration</dt>
                    <dd class="text-truncate mb-1"><a href="<?= htmlspecialchars($course['RegistrationLink']) ?>" target="_blank" rel="noopener"><?= htmlspecialchars($course['RegistrationLink']) ?></a></dd>
                    <?php endif; ?>
                    <?php if ($course['EvaluationsLink']) : ?>
                    <dt class="text-body-secondary">Evaluations</dt>
                    <dd class="text-truncate mb-1"><a href="<?= htmlspecialchars($course['EvaluationsLink']) ?>" target="_blank" rel="noopener"><?= htmlspecialchars($course['EvaluationsLink']) ?></a></dd>
                    <?php endif; ?>
                    <?php if ($course['Alchemer']) : ?>
                    <dt class="text-body-secondary">Alchemer</dt>
                    <dd class="text-truncate mb-1"><?= htmlspecialchars($course['Alchemer']) ?></dd>
                    <?php endif; ?>
                    <?php if ($course['PathLAN']) : ?>
                    <dt class="text-body-secondary">Path LAN</dt>
                    <dd class="text-truncate mb-1"><code><?= htmlspecialchars($course['PathLAN']) ?></code></dd>
                    <?php endif; ?>
                    <?php if ($course['PathStaging']) : ?>
                    <dt class="text-body-secondary">Path Staging</dt>
                    <dd class="text-truncate mb-1"><code><?= htmlspecialchars($course['PathStaging']) ?></code></dd>
                    <?php endif; ?>
                    <?php if ($course['PathLive']) : ?>
                    <dt class="text-body-secondary">Path Live</dt>
                    <dd class="text-truncate mb-1"><a href="<?= htmlspecialchars($course['PathLive']) ?>" target="_blank" rel="noopener"><?= htmlspecialchars($course['PathLive']) ?></a></dd>
                    <?php endif; ?>
                    <?php if ($course['PathNIK']) : ?>
                    <dt class="text-body-secondary">Path NIK</dt>
                    <dd class="text-truncate mb-1"><code><?= htmlspecialchars($course['PathNIK']) ?></code></dd>
                    <?php endif; ?>
                    <?php if ($course['PathTeams']) : ?>
                    <dt class="text-body-secondary">Path Teams</dt>
                    <dd class="text-truncate mb-1"><code><?= htmlspecialchars($course['PathTeams']) ?></code></dd>
                    <?php endif; ?>
            </dl>
                <?php endif; ?>
            <?php endif; ?>

        </div>

        <!-- Main Content -->
        <div class="col p-4">
            <nav aria-label="breadcrumb" class="mb-3">
                <ol class="breadcrumb mb-0">
                    <li class="breadcrumb-item"><a href="<?= $base ?>/courses.php" class="text-decoration-none">Courses</a></li>
                    <li class="breadcrumb-item active" aria-current="page"><?= htmlspecialchars($course['CourseShort'] ?? $course['CourseName']) ?></li>
                </ol>
            </nav>
            <div class="mb-2">
                <?= htmlspecialchars($course['Status'] ?? 'Unknown') ?>
                <?php if ($platformDisplay) : ?>
                Platform: <?= htmlspecialchars($platformDisplay) ?>
                <?php endif; ?>
            </div>
            <h1 class="h4 mb-2"><?= htmlspecialchars($course['CourseName']) ?></h1>
            <?php if ($course['CourseShort'] && $course['CourseShort'] !== $course['CourseName']) : ?>
                <p class="text-body-secondary mb-2"><?= htmlspecialchars($course['CourseShort']) ?></p>
            <?php endif; ?>

            <div class="d-flex flex-wrap gap-2 mb-3">
                <?php if ($course['Method']) : ?>
                    Delivery Method: <a href="#" class=""><?= htmlspecialchars($course['Method']) ?></a>
                <?php endif; ?>
                <?php if ($course['Topics']) : ?>
                    Topic: <a href="#" class=""><?= htmlspecialchars($course['Topics']) ?></a>
                <?php endif; ?>
                <?php if ($course['Audience']) : ?>
                    Audience:  <a href="#" class=""><?= htmlspecialchars($course['Audience']) ?></a>
                <?php endif; ?>
                <?php if ($course['Featured']) : ?>
                    <!-- <a href="#" class=""><i class="bi bi-star-fill me-1" aria-hidden="true"></i>Featured</a> -->
                <?php endif; ?>
                <?php if ($course['isMoodle']) : ?>
                    <!-- <a href="#" class="">Moodle</a> -->
                <?php endif; ?>
            </div>

            <div class="d-flex flex-wrap gap-2 mb-4">
                <?php if ($launchUrl) : ?>
                    <a href="<?= htmlspecialchars($launchUrl) ?>" target="_blank" rel="noopener" class="btn btn-primary">
                        <i class="bi bi-box-arrow-up-right me-1" aria-hidden="true"></i>Launch Course
                    </a>
                <?php endif; ?>
                <a href="<?= $base ?>/course-changes/create.php?courseid=<?= urlencode($courseId) ?>" class="btn btn-success">Request Change</a>
                <a href="<?= $base ?>/course_edit.php?id=<?= urlencode($courseId) ?>" class="btn btn-outline-primary">Edit Course</a>
            </div>

            <!-- Repository -->
            <?php if (!empty($course['repository_url'])) : ?>
            <div class="card mb-3">
                <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-github" aria-hidden="true"></i> Repository</h2></div>
                <div class="card-body">
                    <?php if ($repoStats) : ?>
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <div>
                                <a href="<?= htmlspecialchars($repoStats['html_url']) ?>" target="_blank" rel="noopener" class="fw-semibold text-decoration-none">
                                    <?= htmlspecialchars($repoStats['full_name']) ?>
                                </a>
                                <?php if ($repoStats['visibility'] !== 'public') : ?>
                                    <span class="badge bg-secondary-subtle text-secondary-emphasis ms-1"><?= htmlspecialchars($repoStats['visibility']) ?></span>
                                <?php endif; ?>
                                <?php if ($repoStats['description']) : ?>
                                    <div class="text-body-secondary small mt-1"><?= htmlspecialchars($repoStats['description']) ?></div>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="d-flex gap-3 small text-body-secondary">
                            <?php if ($repoStats['language']) : ?>
                                <span><i class="bi bi-circle-fill" style="font-size: 0.5rem;" aria-hidden="true"></i> <?= htmlspecialchars($repoStats['language']) ?></span>
                            <?php endif; ?>
                            <span><i class="bi bi-star" aria-hidden="true"></i> <?= number_format($repoStats['stargazers_count']) ?></span>
                            <span><i class="bi bi-diagram-2" aria-hidden="true"></i> <?= number_format($repoStats['forks_count']) ?></span>
                            <?php if ($repoStats['open_issues_count']) : ?>
                                <span><i class="bi bi-circle-half" aria-hidden="true"></i> <?= number_format($repoStats['open_issues_count']) ?> issues</span>
                            <?php endif; ?>
                            <?php if ($repoStats['pushed_at']) : ?>
                                <span>Updated <?= date('M j, Y', strtotime($repoStats['pushed_at'])) ?></span>
                            <?php endif; ?>
                        </div>
                    <?php else : ?>
                        <a href="<?= htmlspecialchars($course['repository_url']) ?>" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary">
                            <i class="bi bi-github" aria-hidden="true"></i> View Repository
                        </a>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>

            <!-- Description -->
            <?php if ($course['CourseDescription']) : ?>
            <div class="card mb-3">
                <div class="card-header"><h2 class="h6 mb-0">Description</h2></div>
                <div class="card-body"><?= $parsedown->text($course['CourseDescription']) ?></div>
            </div>
            <?php endif; ?>

            <!-- Abstract -->
            <?php if ($course['CourseAbstract'] && $course['CourseAbstract'] !== $course['CourseDescription']) : ?>
            <div class="card mb-3">
                <div class="card-header"><h2 class="h6 mb-0">Abstract</h2></div>
                <div class="card-body"><?= $parsedown->text($course['CourseAbstract']) ?></div>
            </div>
            <?php endif; ?>

            <!-- Prerequisites -->
            <?php if ($course['Prerequisites']) : ?>
            <div class="card mb-3 border-warning-subtle">
                <div class="card-header bg-warning-subtle"><h2 class="h6 mb-0"><i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>Prerequisites</h2></div>
                <div class="card-body"><?= htmlspecialchars($course['Prerequisites']) ?></div>
            </div>
            <?php endif; ?>

            <!-- Keywords -->
            <?php if ($course['Keywords']) : ?>
            <div class="card mb-3">
                <div class="card-header"><h2 class="h6 mb-0">Keywords</h2></div>
                <div class="card-body">
                    <?php foreach (preg_split('/[,;]+/', $course['Keywords']) as $keyword) : ?>
                        <?php
                        $keyword = trim($keyword);
                        if (!$keyword) {
                            continue;
                        }
                        ?>
                        <span class="badge bg-secondary-subtle text-secondary-emphasis me-1 mb-1"><?= htmlspecialchars($keyword) ?></span>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>

            <!-- Course Notes -->
            <?php if ($course['CourseNotes']) : ?>
            <div class="card mb-3">
                <div class="card-header"><h2 class="h6 mb-0">Course Notes</h2></div>
                <div class="card-body"><?= $parsedown->text($course['CourseNotes']) ?></div>
            </div>
            <?php endif; ?>

            <!-- Links -->
            <div class="card mb-3" id="links">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h2 class="h6 mb-0">Links
                        <?php if (count($courseLinks) > 0) : ?>
                            <span class="badge bg-secondary-subtle text-secondary-emphasis"><?= count($courseLinks) ?></span>
                        <?php endif; ?>
                    </h2>
                </div>
                <div class="card-body">
                    <details class="mb-3">
                        <summary class="btn btn-sm btn-outline-success">Add a link</summary>
                        <div class="p-2 mt-2 border rounded">
                            <form method="post" action="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="add_link">
                                <div class="row g-2 mb-2">
                                    <div class="col-md-6">
                                        <input type="text" name="title" class="form-control form-control-sm" placeholder="Title" required>
                                    </div>
                                    <div class="col-md-6">
                                        <input type="url" name="url" class="form-control form-control-sm" placeholder="https://..." required>
                                    </div>
                                </div>
                                <div class="mb-2">
                                    <input type="text" name="description" class="form-control form-control-sm" placeholder="Description (optional)">
                                </div>
                                <button type="submit" class="btn btn-sm btn-success">Add Link</button>
                            </form>
                        </div>
                    </details>

                    <?php if (!empty($courseLinks)) : ?>
                        <div class="list-group list-group-flush">
                            <?php foreach ($courseLinks as $link) :
                                $isLinkOwner = ($link['created_by'] === getAuthenticatedUser());
                                $editLinkId = 'edit-link-' . $link['id'];
                                ?>
                                <div class="list-group-item px-0 py-2">
                                    <div class="d-flex justify-content-between align-items-start">
                                        <div>
                                            <a href="<?= htmlspecialchars($link['url']) ?>" target="_blank" rel="noopener" class="fw-semibold text-decoration-none">
                                                <?= htmlspecialchars($link['title']) ?>
                                            </a>
                                            <?php if ($link['description']) : ?>
                                                <div class="text-body-secondary small"><?= htmlspecialchars($link['description']) ?></div>
                                            <?php endif; ?>
                                            <div class="text-body-tertiary" style="font-size: 0.7rem;"><?= htmlspecialchars($link['url']) ?></div>
                                        </div>
                                        <?php if ($isLinkOwner || isSuperUser()) : ?>
                                            <div class="d-flex gap-1 flex-shrink-0 ms-2">
                                                <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-1 border-0"
                                                        onclick="document.getElementById('<?= $editLinkId ?>').classList.toggle('d-none')"
                                                        aria-label="Edit link"><i class="bi bi-pencil"></i></button>
                                                <form method="post" action="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>" class="d-inline">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="action" value="delete_link">
                                                    <input type="hidden" name="link_id" value="<?= $link['id'] ?>">
                                                    <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-1 border-0"
                                                            aria-label="Delete link"><i class="bi bi-trash"></i></button>
                                                </form>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                    <?php if ($isLinkOwner || isSuperUser()) : ?>
                                        <div id="<?= $editLinkId ?>" class="d-none mt-2">
                                            <form method="post" action="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="action" value="edit_link">
                                                <input type="hidden" name="link_id" value="<?= $link['id'] ?>">
                                                <div class="row g-2 mb-1">
                                                    <div class="col-md-6">
                                                        <input type="text" name="title" class="form-control form-control-sm" value="<?= htmlspecialchars($link['title']) ?>" required>
                                                    </div>
                                                    <div class="col-md-6">
                                                        <input type="url" name="url" class="form-control form-control-sm" value="<?= htmlspecialchars($link['url']) ?>" required>
                                                    </div>
                                                </div>
                                                <div class="mb-1">
                                                    <input type="text" name="description" class="form-control form-control-sm" value="<?= htmlspecialchars($link['description'] ?? '') ?>" placeholder="Description (optional)">
                                                </div>
                                                <button type="submit" class="btn btn-sm btn-primary">Save</button>
                                            </form>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php else : ?>
                        <p class="text-body-secondary small mb-0">No links yet.</p>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Notes -->
            <div class="card mb-3" id="notes">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h2 class="h6 mb-0">Notes
                        <?php if (count($courseNotes) > 0) : ?>
                            <span class="badge bg-secondary-subtle text-secondary-emphasis"><?= count($courseNotes) ?></span>
                        <?php endif; ?>
                    </h2>
                </div>
                <div class="card-body">
                    <?php if ($noteMessage) : ?>
                        <div class="alert alert-<?= htmlspecialchars($noteMessageType) ?> py-2 small" role="alert">
                            <?= htmlspecialchars($noteMessage) ?>
                        </div>
                    <?php endif; ?>

                    <details class="mb-3">
                        <summary class="btn btn-sm btn-outline-success">Add a note</summary>
                        <div class="p-2 mt-2 border rounded">
                            <form method="post" action="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="add_note">
                                <div class="mb-2">
                                    <textarea name="note" class="form-control form-control-sm" rows="3" required placeholder="Write a note..."></textarea>
                                </div>
                                <button type="submit" class="btn btn-sm btn-success">Add Note</button>
                            </form>
                        </div>
                    </details>

                    <?php foreach ($courseNotes as $note) :
                        $authorDisplay = '';
                        if ($note['preferred_name'] && $note['last_name']) {
                            $authorDisplay = $note['preferred_name'] . ' ' . $note['last_name'];
                        } elseif ($note['author_name']) {
                            $authorDisplay = $note['author_name'];
                        } else {
                            $authorDisplay = $note['created_by'] ?: 'Unknown';
                        }
                        $isOwner = ($note['created_by'] === getAuthenticatedUser());
                        $editId = 'edit-note-' . $note['id'];
                        ?>
                        <div class="mb-2 p-2 bg-body-secondary rounded small">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <strong><?= htmlspecialchars($authorDisplay) ?></strong>
                                <div class="d-flex gap-1">
                                    <span class="text-body-tertiary" style="font-size: 0.75rem;">
                                        <?= date('M j, Y g:ia', strtotime($note['created_at'])) ?>
                                        <?= $note['updated_at'] ? ' (edited)' : '' ?>
                                    </span>
                                    <?php if ($isOwner || isSuperUser()) : ?>
                                        <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-1 border-0"
                                                onclick="document.getElementById('<?= $editId ?>').classList.toggle('d-none')"
                                                aria-label="Edit note"><i class="bi bi-pencil"></i></button>
                                        <form method="post" action="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>" class="d-inline">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="delete_note">
                                            <input type="hidden" name="note_id" value="<?= $note['id'] ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-1 border-0"
                                                    aria-label="Delete note"><i class="bi bi-trash"></i></button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div class="text-body-secondary"><?= nl2br(htmlspecialchars($note['Note'])) ?></div>

                            <?php if ($isOwner || isSuperUser()) : ?>
                                <div id="<?= $editId ?>" class="d-none mt-2">
                                    <form method="post" action="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="edit_note">
                                        <input type="hidden" name="note_id" value="<?= $note['id'] ?>">
                                        <textarea name="note" class="form-control form-control-sm mb-1" rows="2" required><?= htmlspecialchars($note['Note']) ?></textarea>
                                        <button type="submit" class="btn btn-sm btn-primary">Save</button>
                                    </form>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>

                    <?php if (empty($courseNotes)) : ?>
                        <p class="text-body-secondary small mb-0">No notes yet.</p>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Recent & Upcoming Classes -->
            <div class="card mb-3">
                <div class="card-header">
                    <div class="d-flex justify-content-between align-items-center">
                        <h2 class="h6 mb-0">Recent & Upcoming Classes</h2>
                        <span class="text-body-secondary"><?= count($classes) ?> shown / <?= $totalClasses ?> total</span>
                    </div>
                </div>
                <?php if (count($classes) > 0) : ?>
                    <div class="table-responsive">
                        <table class="table table-sm table-hover mb-0">
                            <thead>
                                <tr>
                                    <th scope="col">Date</th>
                                    <th scope="col">Location</th>
                                    <th scope="col">Status</th>
                                    <th scope="col">Enrolled</th>
                                    <th scope="col">Delivery</th>
                                    <th scope="col"><span class="visually-hidden">Actions</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($classes as $class) : ?>
                                <tr>
                                    <td class="text-nowrap">
                                        <?php if ($class['StartDate']) : ?>
                                            <?= date('M j, Y', strtotime($class['StartDate'])) ?>
                                            <?php if ($class['EndDate'] && $class['EndDate'] !== $class['StartDate']) : ?>
                                                <br><small class="text-body-secondary">&ndash; <?= date('M j, Y', strtotime($class['EndDate'])) ?></small>
                                            <?php endif; ?>
                                        <?php else : ?>
                                            <span class="text-body-secondary">TBD</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($class['VenueName']) : ?>
                                            <?= htmlspecialchars($class['VenueName']) ?>
                                            <?php if ($class['City']) : ?>
                                                <br><small class="text-body-secondary"><?= htmlspecialchars($class['City']) ?></small>
                                            <?php endif; ?>
                                        <?php else : ?>
                                            <span class="text-body-secondary">&mdash;</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php
                                        $classStatusBg = match ($class['Status']) {
                                            'Active' => 'success',
                                            'Cancelled' => 'danger',
                                            'Completed' => 'secondary',
                                            default => 'warning'
                                        };
    ?>
                                        <span class="badge bg-<?= $classStatusBg ?>-subtle text-<?= $classStatusBg ?>-emphasis"><?= htmlspecialchars($class['Status'] ?? 'N/A') ?></span>
                                    </td>
                                    <td>
                                        <?= (int)($class['Enrolled'] ?? 0) ?>/<?= (int)($class['MaxEnroll'] ?? 0) ?: '?' ?>
                                        <?php if (($class['Waitlisted'] ?? 0) > 0) : ?>
                                            <br><small class="text-warning"><?= (int)$class['Waitlisted'] ?> waitlisted</small>
                                        <?php endif; ?>
                                        <?php if (($class['PendingApproval'] ?? 0) > 0) : ?>
                                            <br><small class="text-info"><?= (int)$class['PendingApproval'] ?> pending</small>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= htmlspecialchars($class['DeliveryMethod'] ?? '') ?></td>
                                    <td>
                                        <a href="<?= $base ?>/class.php?id=<?= urlencode($class['ClassID']) ?>" class="btn btn-sm btn-outline-primary">View</a>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else : ?>
                    <div class="card-body">
                        <p class="text-body-secondary mb-0">No recent or upcoming classes.</p>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Active Change Requests -->
            <?php if (!empty($activeChanges)) : ?>
            <div class="card mb-3 border-warning-subtle">
                <div class="card-header bg-warning-subtle">
                    <div class="d-flex justify-content-between align-items-center">
                        <h2 class="h6 mb-0">Active Change Requests <span class="badge text-bg-warning"><?= count($activeChanges) ?></span></h2>
                    </div>
                </div>
                <div class="card-body">
                    <?php foreach ($activeChanges as $change) : ?>
                        <div class="border rounded p-3 mb-2 <?= $change['urgent'] ? 'border-danger' : '' ?>">
                            <div class="d-flex justify-content-between align-items-start mb-1">
                                <div class="d-flex align-items-center gap-2">
                                    <a href="<?= $base ?>/course-changes/view.php?id=<?= htmlspecialchars($change['changeid']) ?>" class="text-decoration-none fw-semibold"><?= htmlspecialchars($change['category']) ?></a>
                                    <?php if ($change['urgent']) : ?>
                                        <span class="badge bg-danger">Urgent</span>
                                    <?php endif; ?>
                                    <span class="badge bg-<?= match ($change['scope']) {
                                        'Minor' => 'success', 'Moderate' => 'warning', 'Major' => 'danger', default => 'secondary'
                                                          } ?>-subtle text-<?= match ($change['scope']) {
                                                          'Minor' => 'success', 'Moderate' => 'warning', 'Major' => 'danger', default => 'secondary'
                                                          } ?>-emphasis"><?= htmlspecialchars($change['scope'] ?? '') ?></span>
                                    <span class="badge bg-<?= match ($change['progress']) {
                                        'In Progress' => 'warning', 'In Review' => 'info', 'Ready to Publish' => 'primary', default => 'secondary'
                                                          } ?>-subtle text-<?= match ($change['progress']) {
                                                          'In Progress' => 'warning', 'In Review' => 'info', 'Ready to Publish' => 'primary', default => 'secondary'
                                                          } ?>-emphasis"><?= htmlspecialchars($change['progress'] ?: 'Not Started') ?></span>
                                </div>
                                <small class="text-body-secondary"><?= date('M j, Y', $change['date_created']) ?></small>
                            </div>
                            <?php
                            $shortDesc = strip_tags($parsedown->text($change['description'] ?? ''));
                            if (strlen($shortDesc) > 200) {
                                $shortDesc = substr($shortDesc, 0, 197) . '...';
                            }
                            ?>
                            <p class="mb-0 text-body-secondary"><?= htmlspecialchars($shortDesc) ?></p>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>

            <!-- Completed Change Requests -->
            <?php if (!empty($completedChanges)) : ?>
            <details class="mb-3">
                <summary class="btn btn-outline-secondary btn-sm">
                    Completed Changes (<?= count($completedChanges) ?> recent)
                </summary>
                <div class="card mt-2">
                    <div class="card-body">
                        <?php foreach ($completedChanges as $change) : ?>
                            <div class="border rounded p-2 mb-2 bg-success-subtle border-success-subtle">
                                <div class="d-flex justify-content-between align-items-center">
                                    <div class="d-flex align-items-center gap-2">
                                        <a href="<?= $base ?>/course-changes/view.php?id=<?= htmlspecialchars($change['changeid']) ?>" class="text-decoration-none fw-semibold"><?= htmlspecialchars($change['category']) ?></a>
                                        <span class="badge bg-success-subtle text-success-emphasis"><?= htmlspecialchars($change['scope'] ?? '') ?></span>
                                    </div>
                                    <small class="text-body-secondary">Closed <?= date('M j, Y', $change['date_modified']) ?></small>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </details>
            <?php endif; ?>

            <!-- Sync History -->
            <?php if (!empty($syncChanges)) : ?>
            <details class="mb-3">
                <summary class="btn btn-outline-secondary btn-sm">
                    Sync History (<?= count($syncChanges) ?> recent)
                </summary>
                <div class="card mt-2">
                    <div class="table-responsive">
                        <table class="table table-sm mb-0">
                            <thead>
                                <tr>
                                    <th scope="col">Date</th>
                                    <th scope="col">Change</th>
                                    <th scope="col">Field</th>
                                    <th scope="col">Old</th>
                                    <th scope="col">New</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($syncChanges as $sc) : ?>
                                <tr>
                                    <td class="text-nowrap"><?= date('M j, Y', strtotime($sc['created_at'])) ?></td>
                                    <td>
                                        <span class="badge bg-<?= match ($sc['change_type']) {
                                            'new' => 'success', 'updated' => 'primary', 'reactivated' => 'info', 'removed_from_hub' => 'warning', default => 'secondary'
                                                              } ?>-subtle text-<?= match ($sc['change_type']) {
                                                              'new' => 'success', 'updated' => 'primary', 'reactivated' => 'info', 'removed_from_hub' => 'warning', default => 'secondary'
                                                              } ?>-emphasis">
                                            <?= htmlspecialchars(ucfirst(str_replace('_', ' ', $sc['change_type']))) ?>
                                        </span>
                                    </td>
                                    <td class="small"><code><?= htmlspecialchars($sc['field_name'] ?? '') ?></code></td>
                                    <td class="small text-body-secondary" title="<?= htmlspecialchars($sc['old_value'] ?? '') ?>"><?= htmlspecialchars(mb_strimwidth($sc['old_value'] ?? '', 0, 40, '...')) ?></td>
                                    <td class="small" title="<?= htmlspecialchars($sc['new_value'] ?? '') ?>"><?= htmlspecialchars(mb_strimwidth($sc['new_value'] ?? '', 0, 40, '...')) ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <div class="card-footer text-end">
                        <a href="<?= $base ?>/sync/history.php?course_id=<?= urlencode($courseId) ?>" class="small">View full sync history</a>
                    </div>
                </div>
            </details>
            <?php endif; ?>

            <!-- Course Activity Timeline -->
            <?php if (!empty($activityTimeline)) : ?>
            <details class="mb-3">
                <summary class="btn btn-outline-secondary btn-sm">
                    Activity Timeline (<?= count($activityTimeline) ?> recent)
                </summary>
                <div class="card mt-2">
                    <div class="card-body p-0">
                        <div class="list-group list-group-flush">
                            <?php foreach ($activityTimeline as $event) :
                                $icon = match ($event['type']) {
                                    'comment' => 'bi-chat-text',
                                    'class_note' => 'bi-journal-text',
                                    'audit' => 'bi-shield-check',
                                    default => 'bi-circle',
                                };
                                $label = match ($event['type']) {
                                    'comment' => 'Comment on ' . htmlspecialchars($event['ref_label'] ?? ''),
                                    'class_note' => 'Class note',
                                    'audit' => ucfirst($event['ref_label'] ?? 'change'),
                                    default => $event['type'],
                                };
                                // Parse timestamp — could be unix int or datetime string
                                $ts = is_numeric($event['timestamp'])
                                    ? (int)$event['timestamp']
                                    : strtotime($event['timestamp']);
                                $detail = $event['detail'] ?? '';
                                // For audit entries, show a simplified version
    if ($event['type'] === 'audit' && $detail && $detail[0] === '{') {
        $changes = json_decode($detail, true);
        if ($changes) {
            $fields = array_keys($changes);
            $detail = 'Changed: ' . implode(', ', array_slice($fields, 0, 5));
            if (count($fields) > 5) {
                $detail .= ' +' . (count($fields) - 5) . ' more';
            }
        }
    }
    ?>
                                <div class="list-group-item px-3 py-2">
                                    <div class="d-flex justify-content-between align-items-start">
                                        <div>
                                            <i class="bi <?= $icon ?> text-body-secondary me-1" aria-hidden="true"></i>
                                            <strong class="small"><?= $label ?></strong>
                                            <?php if ($event['actor']) : ?>
                                                <span class="text-body-secondary small">by <?= htmlspecialchars($event['actor']) ?></span>
                                            <?php endif; ?>
                                        </div>
                                        <small class="text-body-secondary text-nowrap"><?= $ts ? date('M j, Y g:ia', $ts) : '' ?></small>
                                    </div>
                                    <?php if ($detail && $event['type'] !== 'audit') : ?>
                                        <div class="small text-body-secondary mt-1"><?= htmlspecialchars(mb_strimwidth($detail, 0, 200, '...')) ?></div>
                                    <?php elseif ($detail && $event['type'] === 'audit') : ?>
                                        <div class="small text-body-secondary mt-1"><?= htmlspecialchars($detail) ?></div>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            </details>
            <?php endif; ?>

        </div>
    </div>
</div>

<?php include 'includes/footer.php'; ?>
