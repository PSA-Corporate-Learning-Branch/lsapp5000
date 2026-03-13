<?php
require_once __DIR__ . '/../includes/auth.php';

$hubBase = LEARNINGHUB_BASE_PATH;
$currentUser = hubGetCurrentUser();

// Require a partner ID
$partnerId = (int)($_GET['partnerid'] ?? 0);
if (!$partnerId) {
    header('Location: ' . $hubBase . '/');
    exit;
}

// Load the partner
$partner = hubGetPartner($partnerId);
if (!$partner) {
    http_response_code(404);
    $page_title = 'Partner Not Found';
    include __DIR__ . '/../includes/header.php';
    echo '<div class="container py-5"><div class="alert alert-danger">Partner not found.</div></div>';
    include __DIR__ . '/../includes/footer.php';
    exit;
}

// Check authorization
$canManage = hubCanManagePartner($partnerId);
$accessDenied = !$canManage;

// Get partner data
$contacts = hubGetPartnerContacts($partnerId);
$coursesByStatus = hubGetPartnerCourses($partnerId);
$userPartners = hubGetUserPartners();

// Check for flash messages
$message = '';
$messageType = '';
if (isset($_GET['message'])) {
    $message = match ($_GET['message']) {
        'CourseCreated' => 'Course has been created successfully.',
        'CourseUpdated' => 'Course has been updated successfully.',
        'ContactRetired' => 'Contact has been retired successfully.',
        default => '',
    };
    $messageType = 'success';
}

$page_title = 'Manage Courses - ' . $partner['name'];
include __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid">
    <div class="row">
        <div class="col p-4">
            <!-- Header -->
            <div class="bg-body-secondary-subtle p-4 mb-4 rounded">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <h1 class="mb-2">Manage Courses for <?= htmlspecialchars($partner['name']) ?></h1>
                        <p class="text-body-secondary mb-0">Partner course management dashboard</p>
                    </div>
                    <?php if (!$accessDenied) : ?>
                    <div class="d-flex align-items-center gap-3">
                        <?php
                        $totalCourses = array_sum(array_map('count', $coursesByStatus));
                        ?>
                        <span class="text-body-emphasis"><strong><?= $totalCourses ?></strong> course<?= $totalCourses !== 1 ? 's' : '' ?></span>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ($message) : ?>
                <div class="alert alert-<?= htmlspecialchars($messageType) ?>"><?= htmlspecialchars($message) ?></div>
            <?php endif; ?>

            <?php if ($accessDenied) : ?>
            <!-- Access Denied -->
            <div class="card bg-body-tertiary-subtle mb-4">
                <div class="card-body">
                    <h2 class="h4">Access Restricted</h2>
                    <p>You are not listed as a contact for this partner, so you are unable to manage their courses here.</p>

                    <?php if (!empty($userPartners)) : ?>
                        <p class="mt-4">If you are looking to manage a course for a partner you are associated with, please select one of your partners below:</p>
                        <ul class="list-group">
                            <?php foreach ($userPartners as $up) : ?>
                                <a href="<?= $hubBase ?>/partners/dashboard.php?partnerid=<?= $up['id'] ?>"
                                   class="list-group-item list-group-item-action">
                                    <?= htmlspecialchars($up['name']) ?>
                                </a>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </div>
            </div>

            <?php else : ?>
            <!-- Dashboard Content -->
            <div class="row">
                <!-- Sidebar: Contacts & Info -->
                <div class="col-md-4 mb-4">
                    <?php if (count($userPartners) > 1) : ?>
                    <div class="card bg-body-tertiary-subtle mb-3">
                        <div class="card-header">
                            <h2 class="h6 mb-0">Your Other Partners</h2>
                        </div>
                        <div class="list-group list-group-flush">
                            <?php foreach ($userPartners as $up) : ?>
                                <?php if ($up['id'] === $partner['id']) {
                                    continue;
                                } ?>
                                <a href="<?= $hubBase ?>/partners/dashboard.php?partnerid=<?= $up['id'] ?>"
                                   class="list-group-item list-group-item-action">
                                    <?= htmlspecialchars($up['name']) ?>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php endif; ?>

                    <div class="card bg-body-tertiary-subtle mb-3">
                        <div class="card-header">
                            <h2 class="h6 mb-0">Partner Contacts</h2>
                        </div>
                        <?php if (!empty($contacts)) : ?>
                        <ul class="list-group list-group-flush">
                            <?php foreach ($contacts as $contact) : ?>
                            <li class="list-group-item">
                                <div class="fw-semibold">
                                    <?php if (!empty($contact['email'])) : ?>
                                        <a href="mailto:<?= htmlspecialchars($contact['email']) ?>" class="text-decoration-none">
                                            <?= htmlspecialchars($contact['name']) ?>
                                        </a>
                                    <?php else : ?>
                                        <?= htmlspecialchars($contact['name']) ?>
                                    <?php endif; ?>
                                    <?php if (!empty($contact['idir']) && strtolower($contact['idir']) === strtolower($currentUser ?? '')) : ?>
                                        <span class="badge bg-secondary-subtle text-body-emphasis">You</span>
                                    <?php endif; ?>
                                </div>
                                <?php if (!empty($contact['title'])) : ?>
                                    <small class="text-body-secondary"><?= htmlspecialchars($contact['title']) ?></small>
                                <?php endif; ?>
                            </li>
                            <?php endforeach; ?>
                        </ul>
                        <?php else : ?>
                        <div class="card-body">
                            <p class="text-body-secondary mb-0">No active contacts for this partner.</p>
                        </div>
                        <?php endif; ?>
                    </div>

                    <div class="card bg-body-tertiary-subtle">
                        <div class="card-header">
                            <h2 class="h6 mb-0">Welcome</h2>
                        </div>
                        <div class="card-body">
                            <p class="text-body-secondary mb-0">
                                As a contact for <?= htmlspecialchars($partner['name']) ?>, you can manage your courses here.
                                Use the course list to edit existing courses. By default, new courses need to be reviewed
                                before being published.
                            </p>
                            <details class="mt-3">
                                <summary class="fw-semibold">Read more</summary>
                                <p class="mt-2 text-body-secondary">You can create a course as a draft and update it until you have your details right.
                                    When you are ready, you can request the course be reviewed. Our reviewers will strive to
                                    process new course requests as soon as possible.</p>
                                <p class="text-body-secondary">Once your new course has been reviewed and made active, it will then be published
                                    to the LearningHUB during the next sync process. While new courses usually sync within
                                    a few hours, it may take 24-48 hours before the course will appear in the catalog.</p>
                                <p class="text-body-secondary mb-0">At this point, you can make subsequent updates to your course without needing a review.</p>
                            </details>
                        </div>
                    </div>
                </div>

                <!-- Main: Course Lists -->
                <div class="col-md-8">
                    <?php if (!empty($coursesByStatus['Draft'])) : ?>
                    <div class="card bg-body-tertiary-subtle mb-4">
                        <div class="card-header d-flex justify-content-between align-items-center">
                            <h2 class="h6 mb-0">Draft Courses</h2>
                            <span class="badge bg-secondary"><?= count($coursesByStatus['Draft']) ?></span>
                        </div>
                        <ul class="list-group list-group-flush">
                            <?php foreach ($coursesByStatus['Draft'] as $course) : ?>
                            <li class="list-group-item d-flex justify-content-between align-items-center">
                                <span><?= htmlspecialchars($course['CourseName']) ?></span>
                                <a href="<?= APP_BASE_PATH ?>/course_view.php?id=<?= urlencode($course['CourseID']) ?>"
                                   class="btn btn-sm btn-outline-primary">View</a>
                            </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                    <?php endif; ?>

                    <?php if (!empty($coursesByStatus['Requested'])) : ?>
                    <div class="card bg-body-tertiary-subtle mb-4">
                        <div class="card-header d-flex justify-content-between align-items-center">
                            <h2 class="h6 mb-0">Requested Courses</h2>
                            <span class="badge bg-warning-subtle text-warning-emphasis"><?= count($coursesByStatus['Requested']) ?></span>
                        </div>
                        <ul class="list-group list-group-flush">
                            <?php foreach ($coursesByStatus['Requested'] as $course) : ?>
                            <li class="list-group-item d-flex justify-content-between align-items-center">
                                <span><?= htmlspecialchars($course['CourseName']) ?></span>
                                <a href="<?= APP_BASE_PATH ?>/course_view.php?id=<?= urlencode($course['CourseID']) ?>"
                                   class="btn btn-sm btn-outline-primary">View</a>
                            </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                    <?php endif; ?>

                    <div class="card bg-body-tertiary-subtle mb-4">
                        <div class="card-header d-flex justify-content-between align-items-center">
                            <h2 class="h6 mb-0">Active Courses</h2>
                            <span class="badge bg-success"><?= count($coursesByStatus['Active']) ?></span>
                        </div>
                        <?php if (!empty($coursesByStatus['Active'])) : ?>
                        <ul class="list-group list-group-flush">
                            <?php foreach ($coursesByStatus['Active'] as $course) : ?>
                            <li class="list-group-item d-flex justify-content-between align-items-center">
                                <div>
                                    <span><?= htmlspecialchars($course['CourseName']) ?></span>
                                    <?php if ($course['HUBInclude'] === 'Yes') : ?>
                                        <span class="badge bg-success-subtle text-success-emphasis ms-1">HUB</span>
                                    <?php endif; ?>
                                    <?php if (!empty($course['Platform'])) : ?>
                                        <small class="text-body-secondary ms-1"><?= htmlspecialchars($course['Platform']) ?></small>
                                    <?php endif; ?>
                                </div>
                                <a href="<?= APP_BASE_PATH ?>/course_view.php?id=<?= urlencode($course['CourseID']) ?>"
                                   class="btn btn-sm btn-outline-primary">View</a>
                            </li>
                            <?php endforeach; ?>
                        </ul>
                        <?php else : ?>
                        <div class="card-body">
                            <p class="text-body-secondary mb-0">No active courses for this partner.</p>
                        </div>
                        <?php endif; ?>
                    </div>

                    <?php if (!empty($coursesByStatus['Inactive'])) : ?>
                    <div class="card bg-body-tertiary-subtle">
                        <div class="card-header d-flex justify-content-between align-items-center">
                            <h2 class="h6 mb-0">Inactive Courses</h2>
                            <span class="badge bg-secondary-subtle text-body-emphasis"><?= count($coursesByStatus['Inactive']) ?></span>
                        </div>
                        <ul class="list-group list-group-flush">
                            <?php foreach ($coursesByStatus['Inactive'] as $course) : ?>
                            <li class="list-group-item d-flex justify-content-between align-items-center">
                                <span class="text-body-secondary"><?= htmlspecialchars($course['CourseName']) ?></span>
                                <a href="<?= APP_BASE_PATH ?>/course_view.php?id=<?= urlencode($course['CourseID']) ?>"
                                   class="btn btn-sm btn-outline-secondary">View</a>
                            </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
