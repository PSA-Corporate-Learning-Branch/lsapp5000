<?php
require_once __DIR__ . '/includes/db_connection.php';
require_once __DIR__ . '/includes/Parsedown.php';

// Get partner ID from URL
$partner_id = $_GET['id'] ?? null;

if (!$partner_id) {
    header('Location: partners.php');
    exit;
}

// Get partner details
$stmt = $db->prepare("SELECT * FROM partners WHERE id = ?");
$stmt->execute([$partner_id]);
$partner = $stmt->fetch();

if (!$partner) {
    header('Location: partners.php');
    exit;
}

// Get partner contacts
$contactStmt = $db->prepare("
    SELECT * FROM partner_contacts
    WHERE partner_id = ?
    ORDER BY name
");
$contactStmt->execute([$partner_id]);
$contacts = $contactStmt->fetchAll();

// Get associated courses
$courseStmt = $db->prepare("
    SELECT
        CourseID,
        CourseName,
        CourseShort,
        CourseDescription,
        Status,
        Method,
        RegistrationLink,
        LearningHubPartner,
        Featured
    FROM courses
    WHERE LearningHubPartner = ?
    ORDER BY
        CASE WHEN Status = 'Active' THEN 0 ELSE 1 END,
        CourseName
");
$courseStmt->execute([$partner_id]);
$courses = $courseStmt->fetchAll();

// Count courses by status
$activeCourses = array_filter($courses, function ($course) {
    return $course['Status'] === 'Active';
});
$inactiveCourses = array_filter($courses, function ($course) {
    return $course['Status'] !== 'Active';
});

// Initialize Parsedown for description markdown
$parsedown = new Parsedown();

$page_title = htmlspecialchars($partner['name']);
include 'includes/header.php';
?>
    <div class="container-fluid">
        <nav aria-label="breadcrumb" class="mb-3">
            <ol class="breadcrumb">
                <li class="breadcrumb-item"><a href="partners.php" class="text-decoration-none">Learning Partners</a></li>
                <li class="breadcrumb-item active" aria-current="page"><?= htmlspecialchars($partner['name']) ?></li>
            </ol>
        </nav>

        <div class="row">
            <div class="col-lg-8">
                <!-- Partner Header -->
                <div class="card mb-4">
                    <div class="card-body">
                        <div class="d-flex justify-content-between align-items-start mb-3">
                            <h1 class="mb-0"><?= htmlspecialchars($partner['name']) ?></h1>
                            <?php if ($partner['link']) : ?>
                                <a href="<?= htmlspecialchars($partner['link']) ?>" target="_blank" class="btn btn-primary">
                                    Visit Learning Hub
                                </a>
                            <?php endif; ?>
                        </div>

                        <?php if ($partner['description']) : ?>
                            <div class="partner-description">
                                <?= $parsedown->text($partner['description']) ?>
                            </div>
                        <?php endif; ?>

                        <div class="row mt-4">
                            <div class="col-md-6">
                                <?php if ($partner['employee_facing_contact']) : ?>
                                    <div class="mb-3">
                                        <strong class="text-body-secondary">Employee Contact:</strong><br>
                                        <?php if (filter_var($partner['employee_facing_contact'], FILTER_VALIDATE_EMAIL)) : ?>
                                            <a href="mailto:<?= htmlspecialchars($partner['employee_facing_contact']) ?>" class="text-decoration-none">
                                                <?= htmlspecialchars($partner['employee_facing_contact']) ?>
                                            </a>
                                        <?php else : ?>
                                            <?= htmlspecialchars($partner['employee_facing_contact']) ?>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <strong class="text-body-secondary">Statistics:</strong><br>
                                    <span class="badge bg-primary me-1"><?= count($courses) ?> total courses</span>
                                    <span class="badge bg-success me-1"><?= count($activeCourses) ?> active</span>
                                    <?php if (count($inactiveCourses) > 0) : ?>
                                        <span class="badge bg-secondary-subtle text-body-emphasis"><?= count($inactiveCourses) ?> inactive</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Associated Courses -->
                <div class="card">
                    <div class="card-header">
                        <h2 class="h3 mb-0">Associated Courses</h2>
                    </div>
                    <div class="card-body">
                        <?php if (!empty($courses)) : ?>
                            <div class="table-responsive">
                                <table class="table table-hover">
                                    <thead>
                                        <tr>
                                            <th>Course Name</th>
                                            <th>Status</th>
                                            <th>Delivery</th>
                                            <th>Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($courses as $course) : ?>
                                        <tr>
                                            <td>
                                                <a href="course_view.php?id=<?= $course['CourseID'] ?>" class="text-decoration-none">
                                                    <strong><?= htmlspecialchars($course['CourseName']) ?></strong>
                                                </a>
                                                <?php if ($course['CourseShort']) : ?>
                                                    <br>
                                                    <small class="text-body-secondary"><?= htmlspecialchars($course['CourseShort']) ?></small>
                                                <?php endif; ?>
                                                <?php if ($course['Featured']) : ?>
                                                    <span class="badge bg-warning-subtle text-warning-emphasis ms-1">Featured</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <span class="badge <?= $course['Status'] === 'Active' ? 'bg-success' : 'bg-secondary-subtle text-body-emphasis' ?>">
                                                    <?= htmlspecialchars($course['Status']) ?>
                                                </span>
                                            </td>
                                            <td>
                                                <?= htmlspecialchars($course['Method'] ?: '—') ?>
                                            </td>
                                            <td>
                                                <a href="course_view.php?id=<?= $course['CourseID'] ?>" class="btn btn-outline-primary btn-sm">
                                                    View
                                                </a>
                                                <?php if ($course['RegistrationLink']) : ?>
                                                    <a href="<?= htmlspecialchars($course['RegistrationLink']) ?>" target="_blank" class="btn btn-primary btn-sm ms-1">
                                                        Register
                                                    </a>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php else : ?>
                            <p class="text-body-secondary mb-0">No courses associated with this partner.</p>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Sidebar -->
            <div class="col-lg-4">
                <!-- Partner Contacts -->
                <?php if (!empty($contacts)) : ?>
                <div class="card">
                    <div class="card-header">
                        <h2 class="h5 mb-0">Partner Contacts</h2>
                    </div>
                    <div class="card-body">
                        <?php foreach ($contacts as $contact) : ?>
                            <div class="border-bottom pb-3 mb-3">
                                <strong><?= htmlspecialchars($contact['name']) ?></strong>
                                <?php if ($contact['title'] && $contact['title'] !== 'Unknown') : ?>
                                    <br><small class="text-body-secondary"><?= htmlspecialchars($contact['title']) ?></small>
                                <?php endif; ?>
                                <?php if ($contact['role'] && $contact['role'] !== 'Unknown') : ?>
                                    <br><span class="badge bg-secondary-subtle text-body-emphasis"><?= htmlspecialchars($contact['role']) ?></span>
                                <?php endif; ?>
                                <?php if ($contact['email'] && $contact['email'] !== 'unknown@gov.bc.ca') : ?>
                                    <br><a href="mailto:<?= htmlspecialchars($contact['email']) ?>" class="text-decoration-none small">
                                        <?= htmlspecialchars($contact['email']) ?>
                                    </a>
                                <?php endif; ?>
                                <?php if ($contact['idir'] && $contact['idir'] !== 'unknown') : ?>
                                    <br><small class="text-body-secondary">IDIR: <?= htmlspecialchars($contact['idir']) ?></small>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>

                <!-- Quick Actions -->
                <div class="card mt-3">
                    <div class="card-header">
                        <h2 class="h5 mb-0">Quick Actions</h2>
                    </div>
                    <div class="card-body">
                        <div class="d-grid gap-2">
                            <a href="partners.php" class="btn btn-outline-secondary">
                                Back to Partners List
                            </a>
                            <?php if ($partner['link']) : ?>
                                <a href="<?= htmlspecialchars($partner['link']) ?>" target="_blank" class="btn btn-primary">
                                    Visit Learning Hub
                                </a>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
<?php include 'includes/footer.php'; ?>