<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';
require_once __DIR__ . '/includes/Parsedown.php';

requireAuth();

$base = APP_BASE_PATH;
$courseId = $_GET['id'] ?? 0;

if (!$courseId) {
    header("Location: $base/courses.php");
    exit;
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

// Load change request categories
$categoriesStmt = $db->query("
    SELECT category FROM courses_changes_categories WHERE active = 1 ORDER BY sort_order, category
");
$categories = $categoriesStmt->fetchAll(PDO::FETCH_COLUMN);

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
} elseif ($course['eLearning']) {
    $launchUrl = $course['eLearning'];
} elseif ($course['PathLive']) {
    $launchUrl = $course['PathLive'];
}

// Determine the display platform name
$platformDisplay = $course['platform_name'] ?? $course['Platform'] ?? null;

$page_title = $course['CourseName'];
include 'includes/header.php';
?>

<div class="container-fluid px-4">
    <!-- Breadcrumb -->
    <nav aria-label="breadcrumb" class="mt-3">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= $base ?>/courses.php">Courses</a></li>
            <li class="breadcrumb-item active" aria-current="page"><?= htmlspecialchars($course['CourseShort'] ?? $course['CourseName']) ?></li>
        </ol>
    </nav>

    <!-- Header -->
    <div class="d-flex justify-content-between align-items-start mb-4">
        <div>
            <h1 class="mb-2"><?= htmlspecialchars($course['CourseName']) ?></h1>
            <?php if ($course['CourseShort'] && $course['CourseShort'] !== $course['CourseName']) : ?>
                <p class="text-body-secondary mb-2"><?= htmlspecialchars($course['CourseShort']) ?></p>
            <?php endif; ?>

            <div class="d-flex flex-wrap gap-2 mb-3">
                <span class="badge bg-<?= $course['Status'] === 'Active' ? 'success' : ($course['Status'] === 'Inactive' ? 'secondary' : 'warning') ?> fs-6">
                    <?= htmlspecialchars($course['Status'] ?? 'Unknown') ?>
                </span>
                <?php if ($course['Method']) : ?>
                    <span class="badge bg-primary-subtle text-primary-emphasis"><?= htmlspecialchars($course['Method']) ?></span>
                <?php endif; ?>
                <?php if ($course['Topics']) : ?>
                    <span class="badge bg-info-subtle text-info-emphasis"><?= htmlspecialchars($course['Topics']) ?></span>
                <?php endif; ?>
                <?php if ($course['Audience']) : ?>
                    <span class="badge bg-warning-subtle text-warning-emphasis"><?= htmlspecialchars($course['Audience']) ?></span>
                <?php endif; ?>
                <?php if ($course['Featured']) : ?>
                    <span class="badge bg-danger-subtle text-danger-emphasis"><i class="bi bi-star-fill me-1"></i>Featured</span>
                <?php endif; ?>
                <?php if ($course['HUBInclude'] === 'Yes') : ?>
                    <span class="badge bg-success-subtle text-success-emphasis"><i class="bi bi-globe me-1"></i>LearningHUB</span>
                <?php endif; ?>
                <?php if ($course['isMoodle']) : ?>
                    <span class="badge bg-secondary-subtle text-secondary-emphasis">Moodle</span>
                <?php endif; ?>
            </div>

            <?php if ($launchUrl) : ?>
                <a href="<?= htmlspecialchars($launchUrl) ?>" target="_blank" rel="noopener" class="btn btn-primary">
                    <i class="bi bi-box-arrow-up-right me-1"></i>Launch Course
                </a>
            <?php endif; ?>
        </div>
        <div class="d-flex gap-2 flex-shrink-0">
            <?php if (!empty($categories)) : ?>
                <div class="dropdown">
                    <button class="btn btn-success dropdown-toggle" type="button" data-bs-toggle="dropdown">Request Change</button>
                    <ul class="dropdown-menu">
                        <?php foreach ($categories as $category) : ?>
                            <li><a class="dropdown-item" href="<?= $base ?>/course-changes/create.php?courseid=<?= urlencode($courseId) ?>&category=<?= urlencode($category) ?>"><?= htmlspecialchars($category) ?></a></li>
                        <?php endforeach; ?>
                        <li><hr class="dropdown-divider"></li>
                        <li><a class="dropdown-item" href="<?= $base ?>/course-changes/create.php?courseid=<?= urlencode($courseId) ?>"><em>Other / General Request</em></a></li>
                    </ul>
                </div>
            <?php else : ?>
                <a href="<?= $base ?>/course-changes/create.php?courseid=<?= urlencode($courseId) ?>" class="btn btn-success">Request Change</a>
            <?php endif; ?>
            <a href="<?= $base ?>/course_edit.php?id=<?= urlencode($courseId) ?>" class="btn btn-outline-primary">Edit Course</a>
        </div>
    </div>

    <div class="row g-4">
        <!-- Left Column - Sidebar -->
        <div class="col-lg-4 col-xl-3">

            <!-- Course Identity -->
            <div class="card mb-3">
                <div class="card-header"><h2 class="h6 mb-0">Course Identity</h2></div>
                <table class="table table-sm mb-0">
                    <tbody>
                        <tr><th scope="row" class="ps-3" style="width:40%">Course ID</th><td><code><?= htmlspecialchars($courseId) ?></code></td></tr>
                        <?php if ($course['ItemCode']) : ?>
                            <tr><th scope="row" class="ps-3">Item Code</th><td><?= htmlspecialchars($course['ItemCode']) ?></td></tr>
                        <?php endif; ?>
                        <?php if ($course['ELMCourseID']) : ?>
                            <tr><th scope="row" class="ps-3">ELM Course ID</th><td><code><?= htmlspecialchars($course['ELMCourseID']) ?></code></td></tr>
                        <?php endif; ?>
                        <?php if ($course['CourseNameSlug']) : ?>
                            <tr><th scope="row" class="ps-3">Slug</th><td><code><?= htmlspecialchars($course['CourseNameSlug']) ?></code></td></tr>
                        <?php endif; ?>
                        <?php if ($course['Category']) : ?>
                            <tr><th scope="row" class="ps-3">Category</th><td><?= htmlspecialchars($course['Category']) ?></td></tr>
                        <?php endif; ?>
                        <?php if ($platformDisplay) : ?>
                            <tr><th scope="row" class="ps-3">Platform</th><td><?= htmlspecialchars($platformDisplay) ?></td></tr>
                        <?php endif; ?>
                        <?php if ($course['Levels']) : ?>
                            <tr><th scope="row" class="ps-3">Level</th><td><?= htmlspecialchars($course['Levels']) ?></td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <!-- Scheduling -->
            <div class="card mb-3">
                <div class="card-header"><h2 class="h6 mb-0">Scheduling</h2></div>
                <table class="table table-sm mb-0">
                    <tbody>
                        <?php if ($course['ClassDays']) : ?>
                            <tr><th scope="row" class="ps-3" style="width:40%">Duration</th><td><?= htmlspecialchars($course['ClassDays']) ?> day(s)</td></tr>
                        <?php endif; ?>
                        <?php if ($course['StartTime'] || $course['EndTime']) : ?>
                            <tr><th scope="row" class="ps-3">Times</th><td><?= htmlspecialchars($course['StartTime'] ?? '') ?> &ndash; <?= htmlspecialchars($course['EndTime'] ?? '') ?></td></tr>
                        <?php endif; ?>
                        <?php if ($course['ClassTimes'] && $course['ClassTimes'] !== ($course['StartTime'] . ' - ' . $course['EndTime'])) : ?>
                            <tr><th scope="row" class="ps-3">Class Times</th><td><?= htmlspecialchars($course['ClassTimes']) ?></td></tr>
                        <?php endif; ?>
                        <?php if ($course['MinEnroll'] || $course['MaxEnroll']) : ?>
                            <tr><th scope="row" class="ps-3">Enrollment</th><td><?= (int)($course['MinEnroll'] ?? 0) ?: '?' ?> &ndash; <?= (int)($course['MaxEnroll'] ?? 0) ?: '?' ?></td></tr>
                        <?php endif; ?>
                        <?php if ($course['MinMax'] && $course['MinMax'] !== ($course['MinEnroll'] . '/' . $course['MaxEnroll'])) : ?>
                            <tr><th scope="row" class="ps-3">Min/Max</th><td><?= htmlspecialchars($course['MinMax']) ?></td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <!-- Ownership & History -->
            <div class="card mb-3">
                <div class="card-header"><h2 class="h6 mb-0">Ownership & History</h2></div>
                <table class="table table-sm mb-0">
                    <tbody>
                        <?php if ($course['CourseOwner']) : ?>
                            <tr><th scope="row" class="ps-3" style="width:40%">Steward</th><td><?= htmlspecialchars($course['CourseOwner']) ?></td></tr>
                        <?php endif; ?>
                        <?php if ($course['Responsibility']) : ?>
                            <tr><th scope="row" class="ps-3">Responsibility</th><td><?= htmlspecialchars($course['Responsibility']) ?></td></tr>
                        <?php endif; ?>
                        <?php if ($course['Developer']) : ?>
                            <tr><th scope="row" class="ps-3">Developer</th><td><?= htmlspecialchars($course['Developer']) ?></td></tr>
                        <?php endif; ?>
                        <?php if ($course['ServiceLine']) : ?>
                            <tr><th scope="row" class="ps-3">Service Line</th><td><?= htmlspecialchars($course['ServiceLine']) ?></td></tr>
                        <?php endif; ?>
                        <?php if ($course['Requested']) : ?>
                            <tr><th scope="row" class="ps-3">Created</th><td><?= htmlspecialchars($course['Requested']) ?></td></tr>
                        <?php endif; ?>
                        <?php if ($course['RequestedBy']) : ?>
                            <tr><th scope="row" class="ps-3">Requested By</th><td><?= htmlspecialchars($course['RequestedBy']) ?></td></tr>
                        <?php endif; ?>
                        <?php if ($course['EffectiveDate']) : ?>
                            <tr><th scope="row" class="ps-3">Effective Date</th><td><?= htmlspecialchars($course['EffectiveDate']) ?></td></tr>
                        <?php endif; ?>
                        <?php if ($course['Modified']) : ?>
                            <tr><th scope="row" class="ps-3">Last Modified</th><td><?= htmlspecialchars($course['Modified']) ?></td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <!-- Financial -->
            <?php if ($course['ProjectNumber'] || $course['STOB'] || $course['Reporting']) : ?>
            <div class="card mb-3">
                <div class="card-header"><h2 class="h6 mb-0">Financial & Reporting</h2></div>
                <table class="table table-sm mb-0">
                    <tbody>
                        <?php if ($course['ProjectNumber']) : ?>
                            <tr><th scope="row" class="ps-3" style="width:40%">Project #</th><td><?= htmlspecialchars($course['ProjectNumber']) ?></td></tr>
                        <?php endif; ?>
                        <?php if ($course['STOB']) : ?>
                            <tr><th scope="row" class="ps-3">STOB</th><td><?= htmlspecialchars($course['STOB']) ?></td></tr>
                        <?php endif; ?>
                        <?php if ($course['Reporting']) : ?>
                            <tr><th scope="row" class="ps-3">Reporting</th><td><?= htmlspecialchars($course['Reporting']) ?></td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>

            <!-- Course Team -->
            <?php if (count($currentPeople) > 0) : ?>
            <div class="card mb-3">
                <div class="card-header"><h2 class="h6 mb-0">Course Team</h2></div>
                <div class="card-body">
                    <?php foreach ($currentPeople as $role => $person) : ?>
                        <div class="<?= $role !== array_key_first($currentPeople) ? 'mt-3 pt-3 border-top' : '' ?>">
                            <div class="text-body-secondary small fw-semibold text-uppercase mb-1"><?= htmlspecialchars($role) ?></div>
                            <div>
                                <a href="<?= $base ?>/person_view.php?id=<?= urlencode($person['IDIR']) ?>" class="text-decoration-none fw-semibold"><?= htmlspecialchars($person['Name']) ?></a>
                                <?php if ($person['Date']) : ?>
                                    <small class="text-body-secondary ms-1">(since <?= htmlspecialchars($person['Date']) ?>)</small>
                                <?php endif; ?>
                            </div>
                            <?php if ($person['Title']) : ?>
                                <div class="text-body-secondary small"><?= htmlspecialchars($person['Title']) ?></div>
                            <?php endif; ?>
                            <?php if ($person['Email']) : ?>
                                <div><a href="mailto:<?= htmlspecialchars($person['Email']) ?>" class="small"><?= htmlspecialchars($person['Email']) ?></a></div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>

                    <?php if (!empty($previousPeople)) : ?>
                        <details class="mt-3 pt-3 border-top">
                            <summary class="text-body-secondary small">Previous Team Members</summary>
                            <div class="mt-2">
                                <?php foreach ($previousPeople as $role => $rolePeople) : ?>
                                    <div class="text-body-secondary small fw-semibold text-uppercase mt-2"><?= htmlspecialchars($role) ?></div>
                                    <?php foreach ($rolePeople as $person) : ?>
                                        <div class="small">
                                            <a href="<?= $base ?>/person_view.php?id=<?= urlencode($person['IDIR']) ?>" class="text-decoration-none"><?= htmlspecialchars($person['Name']) ?></a>
                                            <?php if ($person['Date']) : ?>
                                                <span class="text-body-secondary">(<?= htmlspecialchars($person['Date']) ?>)</span>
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

            <!-- Partners -->
            <?php if ($course['partner_name'] || !empty($devPartners)) : ?>
            <div class="card mb-3">
                <div class="card-header"><h2 class="h6 mb-0">Partners</h2></div>
                <div class="card-body">
                    <?php if ($course['partner_name']) : ?>
                        <div class="text-body-secondary small fw-semibold text-uppercase mb-1">LearningHUB Partner</div>
                        <div class="mb-2">
                            <a href="<?= $base ?>/partners.php" class="text-decoration-none"><?= htmlspecialchars($course['partner_name']) ?></a>
                        </div>
                    <?php endif; ?>
                    <?php if (!empty($devPartners)) : ?>
                        <div class="<?= $course['partner_name'] ? 'mt-3 pt-3 border-top' : '' ?>">
                            <div class="text-body-secondary small fw-semibold text-uppercase mb-1">Development Partners</div>
                            <?php foreach ($devPartners as $dp) : ?>
                                <div>
                                    <a href="<?= $base ?>/partners-development/view.php?id=<?= urlencode($dp['id']) ?>" class="text-decoration-none"><?= htmlspecialchars($dp['name']) ?></a>
                                    <span class="badge bg-<?= $dp['status'] === 'active' ? 'success' : 'secondary' ?>-subtle text-<?= $dp['status'] === 'active' ? 'success' : 'secondary' ?>-emphasis ms-1"><?= htmlspecialchars(ucfirst($dp['status'])) ?></span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>

            <!-- Shipping & Materials -->
            <?php if ($course['WeShip'] || $course['PreWork'] || $course['PostWork']) : ?>
            <div class="card mb-3">
                <div class="card-header"><h2 class="h6 mb-0">Materials</h2></div>
                <table class="table table-sm mb-0">
                    <tbody>
                        <?php if ($course['WeShip']) : ?>
                            <tr><th scope="row" class="ps-3" style="width:40%">We Ship?</th><td><?= htmlspecialchars($course['WeShip']) ?></td></tr>
                        <?php endif; ?>
                        <?php if ($course['PreWork']) : ?>
                            <tr><th scope="row" class="ps-3">Pre-Work</th><td><?= htmlspecialchars($course['PreWork']) ?></td></tr>
                        <?php endif; ?>
                        <?php if ($course['PostWork']) : ?>
                            <tr><th scope="row" class="ps-3">Post-Work</th><td><?= htmlspecialchars($course['PostWork']) ?></td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>

            <!-- LearningHUB Settings (admin) -->
            <?php if (isSuperUser()) : ?>
            <div class="card mb-3">
                <div class="card-header"><h2 class="h6 mb-0">LearningHUB Settings</h2></div>
                <table class="table table-sm mb-0">
                    <tbody>
                        <tr><th scope="row" class="ps-3" style="width:45%">HUB Include</th><td><?= htmlspecialchars($course['HUBInclude'] ?? 'No') ?></td></tr>
                        <tr><th scope="row" class="ps-3">HUB Sync</th><td><?= htmlspecialchars($course['HubIncludeSync'] ?? '-') ?></td></tr>
                        <tr><th scope="row" class="ps-3">HUB Persist</th><td><?= htmlspecialchars($course['HubIncludePersist'] ?? '-') ?></td></tr>
                        <?php if ($course['HubPersistMessage']) : ?>
                            <tr><th scope="row" class="ps-3">Persist Message</th><td class="small"><?= htmlspecialchars($course['HubPersistMessage']) ?></td></tr>
                        <?php endif; ?>
                        <?php if ($course['HubIncludePersistState']) : ?>
                            <tr><th scope="row" class="ps-3">Persist State</th><td><?= htmlspecialchars($course['HubIncludePersistState']) ?></td></tr>
                        <?php endif; ?>
                        <?php if ($course['HubExpirationDate']) : ?>
                            <tr><th scope="row" class="ps-3">Expiration</th><td><?= htmlspecialchars($course['HubExpirationDate']) ?></td></tr>
                        <?php endif; ?>
                        <?php if ($course['OpenAccessOptin']) : ?>
                            <tr><th scope="row" class="ps-3">Open Access</th><td><?= htmlspecialchars($course['OpenAccessOptin']) ?></td></tr>
                        <?php endif; ?>
                        <?php if ($course['TaxProcessed']) : ?>
                            <tr><th scope="row" class="ps-3">Tax Processed</th><td><?= htmlspecialchars($course['TaxProcessed']) ?><?= $course['TaxProcessedBy'] ? ' by ' . htmlspecialchars($course['TaxProcessedBy']) : '' ?></td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <!-- Links & Paths (admin) -->
                <?php
                $hasLinks = $course['ELM'] || $course['eLearning'] || $course['RegistrationLink'] ||
                            $course['PathLAN'] || $course['PathStaging'] || $course['PathLive'] ||
                            $course['PathNIK'] || $course['PathTeams'] || $course['EvaluationsLink'] || $course['Alchemer'];
                ?>
                <?php if ($hasLinks) : ?>
            <div class="card mb-3">
                <div class="card-header"><h2 class="h6 mb-0">Links & Paths</h2></div>
                <div class="card-body small">
                    <dl class="mb-0">
                        <?php if ($course['ELM']) : ?>
                            <dt>ELM</dt>
                            <dd class="text-truncate mb-2"><a href="<?= htmlspecialchars($course['ELM']) ?>" target="_blank" rel="noopener"><?= htmlspecialchars($course['ELM']) ?></a></dd>
                        <?php endif; ?>
                        <?php if ($course['eLearning']) : ?>
                            <dt>eLearning</dt>
                            <dd class="text-truncate mb-2"><a href="<?= htmlspecialchars($course['eLearning']) ?>" target="_blank" rel="noopener"><?= htmlspecialchars($course['eLearning']) ?></a></dd>
                        <?php endif; ?>
                        <?php if ($course['RegistrationLink']) : ?>
                            <dt>Registration</dt>
                            <dd class="text-truncate mb-2"><a href="<?= htmlspecialchars($course['RegistrationLink']) ?>" target="_blank" rel="noopener"><?= htmlspecialchars($course['RegistrationLink']) ?></a></dd>
                        <?php endif; ?>
                        <?php if ($course['EvaluationsLink']) : ?>
                            <dt>Evaluations</dt>
                            <dd class="text-truncate mb-2"><a href="<?= htmlspecialchars($course['EvaluationsLink']) ?>" target="_blank" rel="noopener"><?= htmlspecialchars($course['EvaluationsLink']) ?></a></dd>
                        <?php endif; ?>
                        <?php if ($course['Alchemer']) : ?>
                            <dt>Alchemer</dt>
                            <dd class="text-truncate mb-2"><?= htmlspecialchars($course['Alchemer']) ?></dd>
                        <?php endif; ?>
                        <?php if ($course['PathLAN']) : ?>
                            <dt>Path LAN</dt>
                            <dd class="text-truncate mb-2"><code><?= htmlspecialchars($course['PathLAN']) ?></code></dd>
                        <?php endif; ?>
                        <?php if ($course['PathStaging']) : ?>
                            <dt>Path Staging</dt>
                            <dd class="text-truncate mb-2"><code><?= htmlspecialchars($course['PathStaging']) ?></code></dd>
                        <?php endif; ?>
                        <?php if ($course['PathLive']) : ?>
                            <dt>Path Live</dt>
                            <dd class="text-truncate mb-2"><a href="<?= htmlspecialchars($course['PathLive']) ?>" target="_blank" rel="noopener"><?= htmlspecialchars($course['PathLive']) ?></a></dd>
                        <?php endif; ?>
                        <?php if ($course['PathNIK']) : ?>
                            <dt>Path NIK</dt>
                            <dd class="text-truncate mb-2"><code><?= htmlspecialchars($course['PathNIK']) ?></code></dd>
                        <?php endif; ?>
                        <?php if ($course['PathTeams']) : ?>
                            <dt>Path Teams</dt>
                            <dd class="text-truncate mb-2"><code><?= htmlspecialchars($course['PathTeams']) ?></code></dd>
                        <?php endif; ?>
                    </dl>
                </div>
            </div>
                <?php endif; ?>
            <?php endif; ?>

        </div>

        <!-- Right Column - Main Content -->
        <div class="col-lg-8 col-xl-9">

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
                <div class="card-header bg-warning-subtle"><h2 class="h6 mb-0"><i class="bi bi-exclamation-triangle me-1"></i>Prerequisites</h2></div>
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

            <!-- Recent & Upcoming Classes -->
            <div class="card mb-3">
                <div class="card-header">
                    <div class="d-flex justify-content-between align-items-center">
                        <h2 class="h6 mb-0">Recent & Upcoming Classes</h2>
                        <span class="text-body-secondary small"><?= count($classes) ?> shown / <?= $totalClasses ?> total</span>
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
                                        <a href="<?= $base ?>/class_detail.php?id=<?= urlencode($class['ClassID']) ?>" class="btn btn-sm btn-outline-primary">View</a>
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
                            <p class="mb-0 small text-body-secondary"><?= htmlspecialchars($shortDesc) ?></p>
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
                                        <a href="<?= $base ?>/course-changes/view.php?id=<?= htmlspecialchars($change['changeid']) ?>" class="text-decoration-none small fw-semibold"><?= htmlspecialchars($change['category']) ?></a>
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
                                    <td class="text-nowrap small"><?= date('M j, Y', strtotime($sc['created_at'])) ?></td>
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

        </div>
    </div>
</div>

<?php include 'includes/footer.php'; ?>
