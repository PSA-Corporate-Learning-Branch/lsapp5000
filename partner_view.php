<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';
require_once __DIR__ . '/includes/Parsedown.php';

requireAuth();

$base = APP_BASE_PATH;
$partner_id = $_GET['id'] ?? null;

if (!$partner_id) {
    header('Location: ' . $base . '/partners/');
    exit;
}

$stmt = $db->prepare("SELECT * FROM partners WHERE id = ?");
$stmt->execute([$partner_id]);
$partner = $stmt->fetch();

if (!$partner) {
    header('Location: ' . $base . '/partners/');
    exit;
}

if (!isSuperUser() && ($partner['status'] ?? '') !== 'active') {
    http_response_code(404);
    exit('Partner not found');
}

// Get partner contacts
$contactStmt = $db->prepare("SELECT * FROM partner_contacts WHERE partner_id = ? ORDER BY name");
$contactStmt->execute([$partner_id]);
$contacts = $contactStmt->fetchAll();

// Get associated courses
$courseStmt = $db->prepare("
    SELECT CourseID, CourseName, CourseShort, Status, Method, RegistrationLink, Featured
    FROM courses
    WHERE LearningHubPartner = ?
    ORDER BY CASE WHEN Status = 'Active' THEN 0 ELSE 1 END, CourseName
");
$courseStmt->execute([$partner_id]);
$courses = $courseStmt->fetchAll();

$activeCourses = array_filter($courses, fn($c) => $c['Status'] === 'Active');
$inactiveCourses = array_filter($courses, fn($c) => $c['Status'] !== 'Active');

$parsedown = new Parsedown();
$parsedown->setSafeMode(true);

$page_title = htmlspecialchars($partner['name']);
include 'includes/header.php';
?>
    <div class="container-fluid">
        <div class="row">
            <!-- Sidebar -->
            <div class="col-md-3 bg-body-tertiary border-end p-4" style="min-height: 100vh;">
                <div class="text-center mb-3">
                    <i class="bi bi-building fs-1"></i>
                </div>
                <h1 class="h5 text-center mb-1"><?= htmlspecialchars($partner['name']) ?></h1>
                <p class="text-center">
                    <span class="badge bg-<?= $partner['status'] === 'active' ? 'success' : 'secondary' ?>">
                        <?= htmlspecialchars(ucfirst($partner['status'] ?? '')) ?>
                    </span>
                </p>

                <hr>

                <!-- Stats -->
                <ul class="list-group list-group-flush mb-3">
                    <li class="list-group-item d-flex justify-content-between align-items-center px-0">
                        Active Courses <span class="badge bg-success rounded-pill"><?= count($activeCourses) ?></span>
                    </li>
                    <?php if (count($inactiveCourses) > 0) : ?>
                    <li class="list-group-item d-flex justify-content-between align-items-center px-0">
                        Inactive <span class="badge bg-secondary rounded-pill"><?= count($inactiveCourses) ?></span>
                    </li>
                    <?php endif; ?>
                    <li class="list-group-item d-flex justify-content-between align-items-center px-0">
                        Total <span class="badge bg-primary rounded-pill"><?= count($courses) ?></span>
                    </li>
                </ul>

                <?php if ($partner['employee_facing_contact']) : ?>
                <h2 class="h6 text-body-secondary text-uppercase mb-2">Employee Contact</h2>
                <p class="small">
                    <?php if (filter_var($partner['employee_facing_contact'], FILTER_VALIDATE_EMAIL)) : ?>
                        <a href="mailto:<?= htmlspecialchars($partner['employee_facing_contact']) ?>">
                            <?= htmlspecialchars($partner['employee_facing_contact']) ?>
                        </a>
                    <?php else : ?>
                        <?= htmlspecialchars($partner['employee_facing_contact']) ?>
                    <?php endif; ?>
                </p>
                <?php endif; ?>

                <?php if (!empty($contacts)) : ?>
                <hr>
                <h2 class="h6 text-body-secondary text-uppercase mb-2">Partner Contacts</h2>
                    <?php foreach ($contacts as $contact) : ?>
                    <div class="mb-3">
                        <strong><?= htmlspecialchars($contact['name']) ?></strong>
                        <?php if ($contact['title'] && $contact['title'] !== 'Unknown') : ?>
                            <br><small class="text-body-secondary"><?= htmlspecialchars($contact['title']) ?></small>
                        <?php endif; ?>
                        <?php if ($contact['role'] && $contact['role'] !== 'Unknown') : ?>
                            <br><span class="badge bg-secondary-subtle text-body-emphasis"><?= htmlspecialchars($contact['role']) ?></span>
                        <?php endif; ?>
                        <?php if ($contact['email'] && $contact['email'] !== 'unknown@gov.bc.ca') : ?>
                            <br><small><a href="mailto:<?= htmlspecialchars($contact['email']) ?>"><?= htmlspecialchars($contact['email']) ?></a></small>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                <?php endif; ?>

                <hr>
                <?php if ($partner['link']) : ?>
                    <a href="<?= htmlspecialchars($partner['link']) ?>" target="_blank" rel="noopener" class="btn btn-primary btn-sm w-100 mb-2">
                        <i class="bi bi-box-arrow-up-right"></i> Visit Learning Hub
                    </a>
                <?php endif; ?>
                <a href="<?= $base ?>/partners/" class="btn btn-outline-secondary btn-sm w-100">
                    <i class="bi bi-arrow-left"></i> All Partners
                </a>
            </div>

            <!-- Main Content -->
            <div class="col-md-9 p-4">
                <div class="bg-body-secondary-subtle p-4 mb-4 rounded">
                    <nav aria-label="breadcrumb" class="mb-1">
                        <ol class="breadcrumb mb-0 small">
                            <li class="breadcrumb-item"><a href="<?= $base ?>/partners/">Partners</a></li>
                            <li class="breadcrumb-item active"><?= htmlspecialchars($partner['name']) ?></li>
                        </ol>
                    </nav>
                    <h2 class="h4 mb-1"><?= htmlspecialchars($partner['name']) ?></h2>
                    <p class="text-body-secondary mb-0"><?= count($activeCourses) ?> active courses</p>
                </div>

                <?php if ($partner['description']) : ?>
                <div class="card mb-4">
                    <div class="card-body">
                        <?= $parsedown->text($partner['description']) ?>
                    </div>
                </div>
                <?php endif; ?>

                <!-- Courses Table -->
                <div class="card bg-body-tertiary-subtle">
                    <div class="card-header">
                        <h2 class="h5 mb-0"><i class="bi bi-book"></i> Courses <span class="text-body-secondary fw-normal">(<?= count($courses) ?>)</span></h2>
                    </div>
                    <?php if (!empty($courses)) : ?>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-hover mb-0">
                                <thead>
                                    <tr>
                                        <th scope="col">Course Name</th>
                                        <th scope="col">Status</th>
                                        <th scope="col">Delivery</th>
                                        <th scope="col">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($courses as $course) : ?>
                                    <tr>
                                        <td>
                                            <a href="<?= $base ?>/course.php?id=<?= urlencode($course['CourseID']) ?>" class="text-decoration-none">
                                                <strong><?= htmlspecialchars($course['CourseName']) ?></strong>
                                            </a>
                                            <?php if ($course['CourseShort']) : ?>
                                                <br><small class="text-body-secondary"><?= htmlspecialchars($course['CourseShort']) ?></small>
                                            <?php endif; ?>
                                            <?php if ($course['Featured']) : ?>
                                                <span class="badge bg-warning-subtle text-warning-emphasis ms-1">Featured</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <span class="badge bg-<?= $course['Status'] === 'Active' ? 'success' : 'secondary' ?>">
                                                <?= htmlspecialchars($course['Status']) ?>
                                            </span>
                                        </td>
                                        <td><?= htmlspecialchars($course['Method'] ?: '—') ?></td>
                                        <td>
                                            <a href="<?= $base ?>/course.php?id=<?= urlencode($course['CourseID']) ?>" class="btn btn-sm btn-outline-primary">View</a>
                                            <?php if ($course['RegistrationLink']) : ?>
                                                <a href="<?= htmlspecialchars($course['RegistrationLink']) ?>" target="_blank" rel="noopener" class="btn btn-sm btn-primary ms-1">Register</a>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                    <?php else : ?>
                    <div class="card-body">
                        <p class="text-body-secondary mb-0">No courses associated with this partner.</p>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
<?php include 'includes/footer.php'; ?>
