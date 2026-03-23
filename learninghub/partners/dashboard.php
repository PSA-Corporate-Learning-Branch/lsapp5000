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

// Load lookup data for the edit form
$db = new PDO('sqlite:' . DATABASE_PATH);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$platforms = $db->query("SELECT id, name FROM platforms ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
$deliveryMethods = $db->query("SELECT DISTINCT Method FROM courses WHERE Method IS NOT NULL AND Method != '' ORDER BY Method")->fetchAll(PDO::FETCH_COLUMN);
$topics = $db->query("SELECT DISTINCT Topics FROM courses WHERE Topics IS NOT NULL AND Topics != '' ORDER BY Topics")->fetchAll(PDO::FETCH_COLUMN);
$audiences = $db->query("SELECT DISTINCT Audience FROM courses WHERE Audience IS NOT NULL AND Audience != '' ORDER BY Audience")->fetchAll(PDO::FETCH_COLUMN);

// Handle edit form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$accessDenied) {
    hubRequireCSRF();

    $action = $_POST['action'] ?? '';
    $courseId = $_POST['CourseID'] ?? '';

    if ($action === 'update' && $courseId) {
        // Verify course belongs to this partner
        $checkStmt = $db->prepare("SELECT CourseID, Status FROM courses WHERE CourseID = ? AND LearningHubPartner = ?");
        $checkStmt->execute([$courseId, $partnerId]);
        $existingCourse = $checkStmt->fetch(PDO::FETCH_ASSOC);

        if ($existingCourse) {
            $updateStmt = $db->prepare("
                UPDATE courses SET
                    CourseName = :CourseName,
                    CourseDescription = :CourseDescription,
                    Method = :Method,
                    Platform = :Platform,
                    RegistrationLink = :RegistrationLink,
                    Audience = :Audience,
                    Topics = :Topics,
                    Keywords = :Keywords,
                    HubExpirationDate = :HubExpirationDate,
                    Status = :Status,
                    Modified = :Modified
                WHERE CourseID = :CourseID AND LearningHubPartner = :PartnerId
            ");

            // Determine allowed status changes
            $newStatus = $_POST['Status'] ?? $existingCourse['Status'];
            // Partners can only set Draft or Request (not Active)
            if (!in_array($newStatus, ['Draft', 'Request', 'Requested'])) {
                $newStatus = $existingCourse['Status'];
            }

            $updateStmt->execute([
                ':CourseName' => sanitizeText($_POST['CourseName'] ?? ''),
                ':CourseDescription' => sanitizeText($_POST['CourseDescription'] ?? ''),
                ':Method' => $_POST['Method'] ?? '',
                ':Platform' => $_POST['Platform'] ?? '',
                ':RegistrationLink' => trim($_POST['RegistrationLink'] ?? ''),
                ':Audience' => $_POST['Audience'] ?? '',
                ':Topics' => $_POST['Topics'] ?? '',
                ':Keywords' => sanitizeText($_POST['Keywords'] ?? ''),
                ':HubExpirationDate' => $_POST['HubExpirationDate'] ?? '',
                ':Status' => $newStatus,
                ':Modified' => date('Y-m-d H:i:s'),
                ':CourseID' => $courseId,
                ':PartnerId' => $partnerId,
            ]);

            header('Location: ' . $hubBase . '/partners/dashboard.php?partnerid=' . $partnerId . '&message=CourseUpdated');
            exit;
        }
    }
}

// Check if editing a specific course
$editCourseId = $_GET['edit'] ?? '';
$editCourse = null;
if ($editCourseId && !$accessDenied) {
    // Find the course in the grouped data
    foreach ($coursesByStatus as $courses) {
        foreach ($courses as $c) {
            if ($c['CourseID'] === $editCourseId) {
                $editCourse = $c;
                break 2;
            }
        }
    }
}

// Build courses grouped by platform for display
$allCourses = [];
foreach ($coursesByStatus as $courses) {
    foreach ($courses as $c) {
        $allCourses[] = $c;
    }
}

$coursesByPlatform = [];
foreach ($allCourses as $course) {
    $platform = $course['Platform'] ?: 'No Platform';
    $coursesByPlatform[$platform][] = $course;
}
ksort($coursesByPlatform);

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
                            $totalCourses = count($allCourses);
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

                        <?php if ($editCourse) : ?>
                            <!-- Edit Course Form -->
                            <?php
                            $isDraft = in_array($editCourse['Status'], ['Draft', 'Request', 'Requested']);
                            ?>
                            <div class="card bg-body-tertiary-subtle mb-4">
                                <div class="card-header d-flex justify-content-between align-items-center">
                                    <h2 class="h5 mb-0">Edit Course</h2>
                                    <a href="<?= $hubBase ?>/partners/dashboard.php?partnerid=<?= $partnerId ?>" class="btn btn-sm btn-outline-secondary">Cancel</a>
                                </div>
                                <div class="card-body">
                                    <form method="post" action="<?= $hubBase ?>/partners/dashboard.php?partnerid=<?= $partnerId ?>">
                                        <?= hubCSRFField() ?>
                                        <input type="hidden" name="action" value="update">
                                        <input type="hidden" name="CourseID" value="<?= htmlspecialchars($editCourse['CourseID']) ?>">

                                        <?php if ($isDraft) : ?>
                                            <div class="mb-3 p-3 bg-body-secondary-subtle rounded">
                                                <label class="form-label fw-semibold">Status</label>
                                                <div>
                                                    <div class="form-check form-check-inline">
                                                        <input class="form-check-input" type="radio" name="Status" id="statusDraft" value="Draft"
                                                            <?= $editCourse['Status'] === 'Draft' ? 'checked' : '' ?>>
                                                        <label class="form-check-label" for="statusDraft">
                                                            <strong>Draft</strong>
                                                            <small class="d-block text-body-secondary">Keep working on this course</small>
                                                        </label>
                                                    </div>
                                                    <div class="form-check form-check-inline">
                                                        <input class="form-check-input" type="radio" name="Status" id="statusRequest" value="Request"
                                                            <?= in_array($editCourse['Status'], ['Request', 'Requested']) ? 'checked' : '' ?>>
                                                        <label class="form-check-label" for="statusRequest">
                                                            <strong>Request</strong>
                                                            <small class="d-block text-body-secondary">Submit for review and approval</small>
                                                        </label>
                                                    </div>
                                                </div>
                                            </div>
                                        <?php else : ?>
                                            <input type="hidden" name="Status" value="<?= htmlspecialchars($editCourse['Status']) ?>">
                                        <?php endif; ?>

                                        <div class="mb-3">
                                            <label for="CourseName" class="form-label fw-semibold">Course Name</label>
                                            <input type="text" class="form-control" id="CourseName" name="CourseName"
                                                   value="<?= htmlspecialchars($editCourse['CourseName'] ?? '') ?>" required>
                                        </div>

                                        <div class="mb-3">
                                            <label for="CourseDescription" class="form-label fw-semibold">Course Description</label>
                                            <p class="text-body-secondary small mb-2">Use <a href="https://www.markdownguide.org/" target="_blank" rel="noopener">Markdown</a> formatting for rich text.</p>
                                            <textarea class="form-control" id="CourseDescription" name="CourseDescription"
                                                      rows="6" required><?= htmlspecialchars($editCourse['CourseDescription'] ?? '') ?></textarea>
                                        </div>

                                        <div class="row">
                                            <div class="col-md-6 mb-3">
                                                <label for="Method" class="form-label fw-semibold">Delivery Method</label>
                                                <select class="form-select" id="Method" name="Method" required>
                                                    <option value="">-- Select --</option>
                                                    <?php foreach ($deliveryMethods as $dm) : ?>
                                                        <option value="<?= htmlspecialchars($dm) ?>"
                                                            <?= ($editCourse['Method'] ?? '') === $dm ? 'selected' : '' ?>>
                                                            <?= htmlspecialchars($dm) ?>
                                                        </option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </div>
                                            <div class="col-md-6 mb-3">
                                                <label for="Platform" class="form-label fw-semibold">Platform</label>
                                                <select class="form-select" id="Platform" name="Platform" required>
                                                    <option value="">-- Select --</option>
                                                    <?php foreach ($platforms as $pl) : ?>
                                                        <option value="<?= htmlspecialchars($pl['name']) ?>"
                                                            <?= ($editCourse['Platform'] ?? '') === $pl['name'] ? 'selected' : '' ?>>
                                                            <?= htmlspecialchars($pl['name']) ?>
                                                        </option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </div>
                                        </div>

                                        <div class="mb-3">
                                            <label for="RegistrationLink" class="form-label fw-semibold">Registration Link</label>
                                            <p class="text-body-secondary small mb-2">Where the "Launch" button goes to.</p>
                                            <input type="url" class="form-control" id="RegistrationLink" name="RegistrationLink"
                                                   placeholder="https://..."
                                                   value="<?= htmlspecialchars($editCourse['RegistrationLink'] ?? '') ?>">
                                        </div>

                                        <div class="row">
                                            <div class="col-md-6 mb-3">
                                                <label for="Audience" class="form-label fw-semibold">Audience</label>
                                                <select class="form-select" id="Audience" name="Audience" required>
                                                    <option value="">-- Select --</option>
                                                    <?php foreach ($audiences as $a) : ?>
                                                        <option value="<?= htmlspecialchars($a) ?>"
                                                            <?= ($editCourse['Audience'] ?? '') === $a ? 'selected' : '' ?>>
                                                            <?= htmlspecialchars($a) ?>
                                                        </option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </div>
                                            <div class="col-md-6 mb-3">
                                                <label for="Topics" class="form-label fw-semibold">Topic</label>
                                                <select class="form-select" id="Topics" name="Topics" required>
                                                    <option value="">-- Select --</option>
                                                    <?php foreach ($topics as $t) : ?>
                                                        <option value="<?= htmlspecialchars($t) ?>"
                                                            <?= ($editCourse['Topics'] ?? '') === $t ? 'selected' : '' ?>>
                                                            <?= htmlspecialchars($t) ?>
                                                        </option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </div>
                                        </div>

                                        <div class="mb-3">
                                            <label for="Keywords" class="form-label fw-semibold">Keywords</label>
                                            <p class="text-body-secondary small mb-2">Comma-separated words learners might search for. Not displayed publicly.</p>
                                            <input type="text" class="form-control" id="Keywords" name="Keywords"
                                                   placeholder="keyword1, keyword2, ..."
                                                   value="<?= htmlspecialchars($editCourse['Keywords'] ?? '') ?>">
                                        </div>

                                        <div class="mb-3">
                                            <label for="HubExpirationDate" class="form-label fw-semibold">Expiration Date</label>
                                            <p class="text-body-secondary small mb-2">After this date, the course will be removed from search results and its page will no longer show a "Launch" button.</p>
                                            <input type="date" class="form-control" id="HubExpirationDate" name="HubExpirationDate"
                                                   value="<?= htmlspecialchars($editCourse['HubExpirationDate'] ?? '') ?>">
                                        </div>

                                        <div class="d-flex gap-2">
                                            <button type="submit" class="btn btn-primary">Update Course</button>
                                            <a href="<?= $hubBase ?>/partners/dashboard.php?partnerid=<?= $partnerId ?>" class="btn btn-outline-secondary">Cancel</a>
                                        </div>
                                    </form>
                                </div>
                            </div>

                        <?php else : ?>
                            <!-- Course List Grouped by Platform -->
                            <?php if (empty($allCourses)) : ?>
                                <div class="card bg-body-tertiary-subtle mb-4">
                                    <div class="card-body">
                                        <p class="text-body-secondary mb-0">No courses for this partner yet.</p>
                                    </div>
                                </div>
                            <?php else : ?>
                                <?php foreach ($coursesByPlatform as $platform => $courses) : ?>
                                    <div class="card bg-body-tertiary-subtle mb-4">
                                        <div class="card-header d-flex justify-content-between align-items-center">
                                            <h2 class="h6 mb-0"><?= htmlspecialchars($platform) ?></h2>
                                            <span class="badge bg-secondary-subtle text-body-emphasis"><?= count($courses) ?></span>
                                        </div>
                                        <div class="card-body p-0">
                                            <div class="table-responsive">
                                                <table class="table table-hover mb-0">
                                                    <thead class="table-dark-subtle">
                                                        <tr>
                                                            <th scope="col">Course</th>
                                                            <th scope="col">Status</th>
                                                            <th scope="col">Actions</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody>
                                                        <?php foreach ($courses as $course) : ?>
                                                            <?php
                                                            $statusBadge = match ($course['Status']) {
                                                                'Draft' => 'bg-secondary-subtle text-body-emphasis',
                                                                'Request', 'Requested' => 'bg-warning-subtle text-warning-emphasis',
                                                                'Active' => 'bg-success-subtle text-success-emphasis',
                                                                default => 'bg-secondary-subtle text-body-emphasis',
                                                            }; ?>
                                                            <tr>
                                                                <td>
                                                                    <?= htmlspecialchars($course['CourseName']) ?>
                                                                    <?php if ($course['HUBInclude'] === 'Yes' || $course['HUBInclude'] === '1') : ?>
                                                                        <span class="badge bg-success-subtle text-success-emphasis ms-1">HUB</span>
                                                                    <?php endif; ?>
                                                                </td>
                                                                <td><span class="badge <?= $statusBadge ?>"><?= htmlspecialchars($course['Status']) ?></span></td>
                                                                <td>
                                                                    <div class="d-flex gap-1">
                                                                        <a href="<?= $hubBase ?>/partners/dashboard.php?partnerid=<?= $partnerId ?>&edit=<?= urlencode($course['CourseID']) ?>"
                                                                           class="btn btn-sm btn-outline-primary">Edit</a>
                                                                        <a href="<?= APP_BASE_PATH ?>/course.php?id=<?= urlencode($course['CourseID']) ?>"
                                                                           class="btn btn-sm btn-outline-secondary">View</a>
                                                                    </div>
                                                                </td>
                                                            </tr>
                                                        <?php endforeach; ?>
                                                    </tbody>
                                                </table>
                                            </div>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
