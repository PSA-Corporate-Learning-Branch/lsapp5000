<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/course_service.php';

$hubBase = LEARNINGHUB_BASE_PATH;
$currentUser = hubGetAuthenticatedIdir();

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

// Use the shared DB connection (registers audit_actor/audit_ip for triggers)
require_once hubIncludesDir() . '/db_connection.php';

// Check if current user exists in the people table (LSApp user)
$isLsappUser = false;
if ($currentUser) {
    $pStmt = $db->prepare("SELECT 1 FROM people WHERE idir = ? LIMIT 1");
    $pStmt->execute([$currentUser]);
    $isLsappUser = (bool)$pStmt->fetchColumn();
}

$platforms = $db->query("SELECT id, name FROM platforms ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
$deliveryMethods = $db->query("SELECT name FROM delivery_methods ORDER BY display_order, name")->fetchAll(PDO::FETCH_COLUMN);
$topics = $db->query("SELECT name FROM topics ORDER BY display_order, name")->fetchAll(PDO::FETCH_COLUMN);
$audiences = $db->query("SELECT name FROM audiences ORDER BY display_order, name")->fetchAll(PDO::FETCH_COLUMN);
$deliveryMethodIds = $db->query("SELECT id, name FROM delivery_methods")->fetchAll(PDO::FETCH_KEY_PAIR);
$deliveryMethodIds = array_flip($deliveryMethodIds);
$audienceIds = $db->query("SELECT id, name FROM audiences")->fetchAll(PDO::FETCH_KEY_PAIR);
$audienceIds = array_flip($audienceIds);
$topicIds = $db->query("SELECT id, name FROM topics")->fetchAll(PDO::FETCH_KEY_PAIR);
$topicIds = array_flip($topicIds);

// Helper: generate a URL slug from a course name
function hubGenerateSlug(string $text): string
{
    $text = strtolower($text);
    $text = preg_replace('/[^a-z0-9-]+/', '-', $text);
    $text = preg_replace('/-+/', '-', $text);
    return trim($text, '-');
}

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$accessDenied) {
    hubRequireCSRF();

    $action = $_POST['action'] ?? '';

    if ($action === 'create') {
        $courseName = sanitizeText($_POST['CourseName'] ?? '');
        $newStatus = $_POST['Status'] ?? 'Draft';
        if (!in_array($newStatus, ['Draft', 'Requested'])) {
            $newStatus = 'Draft';
        }

        if (!empty($courseName)) {
            $courseId = date('YmdHis') . rand(100, 999);
            $slug = hubGenerateSlug($courseName);

            // Look up people.id for current user IDIR — requested_by_person_id
            // replaced the old RequestedBy TEXT column in #103.
            $personIdStmt = $db->prepare("SELECT id FROM people WHERE idir = ? COLLATE NOCASE");
            $personIdStmt->execute([$currentUser]);
            $requestedById = $personIdStmt->fetchColumn() ?: null;

            $insertStmt = $db->prepare("
                INSERT INTO courses (
                    course_id, status, course_name, course_description, delivery_method_id, platform,
                    registration_link, audience_id, topic_id, keywords, hub_expires_at,
                    course_name_slug, learninghub_partner_id, hub_published, requested, requested_by_person_id, modified_at
                ) VALUES (
                    :CourseID, :Status, :CourseName, :CourseDescription, :DeliveryMethodId, :Platform,
                    :RegistrationLink, :AudienceId, :TopicId, :Keywords, :hub_expires_at,
                    :CourseNameSlug, :PartnerId, 1, :Requested, :RequestedById, :Modified
                )
            ");

            $now = date('Y-m-d H:i:s');
            $insertStmt->execute([
                ':CourseID' => $courseId,
                ':Status' => $newStatus,
                ':CourseName' => $courseName,
                ':CourseDescription' => sanitizeText($_POST['CourseDescription'] ?? ''),
                ':DeliveryMethodId' => $deliveryMethodIds[$_POST['Method'] ?? ''] ?? null,
                ':Platform' => $_POST['Platform'] ?? '',
                ':RegistrationLink' => trim($_POST['RegistrationLink'] ?? ''),
                ':AudienceId' => $audienceIds[$_POST['Audience'] ?? ''] ?? null,
                ':TopicId' => $topicIds[$_POST['Topics'] ?? ''] ?? null,
                ':Keywords' => sanitizeText($_POST['Keywords'] ?? ''),
                ':hub_expires_at' => $_POST['HubExpirationDate'] ?? '',
                ':CourseNameSlug' => $slug,
                ':PartnerId' => $partnerId,
                ':Requested' => $now,
                ':RequestedById' => $requestedById,
                ':Modified' => $now,
            ]);

            // If submitting for review, send email notifications
            if ($newStatus === 'Requested') {
                require_once hubIncludesDir() . '/email_service.php';
                $submitterContact = null;
                foreach ($contacts as $c) {
                    if (!empty($c['idir']) && strtolower($c['idir']) === strtolower($currentUser ?? '')) {
                        $submitterContact = $c;
                        break;
                    }
                }
                triggerEmailEvent('partner.course_submitted', [
                    'course_name' => $courseName,
                    'partner_name' => $partner['name'],
                    'submitter_name' => $submitterContact['name'] ?? $currentUser,
                    'submitter_email' => $submitterContact['email'] ?? '',
                    'dashboard_url' => $hubBase . '/partners/dashboard.php?partnerid=' . $partnerId,
                    'admin_url' => absoluteUrl(APP_BASE_PATH . '/partners/?tab=courses'),
                ]);
            }

            if ($newStatus === 'Draft') {
                header('Location: ' . $hubBase . '/partners/dashboard.php?partnerid=' . $partnerId . '&edit=' . urlencode($courseId) . '&message=CourseCreated');
            } else {
                header('Location: ' . $hubBase . '/partners/dashboard.php?partnerid=' . $partnerId . '&message=CourseCreated');
            }
            exit;
        }
    } elseif ($action === 'update') {
        $courseId = $_POST['CourseID'] ?? '';
        if ($courseId) {
            // Verify course belongs to this partner
            $checkStmt = $db->prepare("SELECT course_id, status, platform FROM courses WHERE course_id = ? AND learninghub_partner_id = ?");
            $checkStmt->execute([$courseId, $partnerId]);
            $existingCourse = $checkStmt->fetch(PDO::FETCH_ASSOC);

            if ($existingCourse && $existingCourse['platform'] !== 'PSA Learning System') {
                $newStatus = hubResolveCourseStatus($existingCourse['status'], $_POST['Status'] ?? null);

                // Update slug if course name changed
                $newName = sanitizeText($_POST['CourseName'] ?? '');
                $slug = hubGenerateSlug($newName);

                $updateStmt = $db->prepare("
                    UPDATE courses SET
                        course_name = :CourseName,
                        course_description = :CourseDescription,
                        delivery_method_id = :DeliveryMethodId,
                        platform = :Platform,
                        registration_link = :RegistrationLink,
                        audience_id = :AudienceId,
                        topic_id = :TopicId,
                        keywords = :Keywords,
                        hub_expires_at = :hub_expires_at,
                        course_name_slug = :CourseNameSlug,
                        status = :Status,
                        modified_at = :Modified
                    WHERE course_id = :CourseID AND learninghub_partner_id = :PartnerId
                ");

                $updateStmt->execute([
                    ':CourseName' => $newName,
                    ':CourseDescription' => sanitizeText($_POST['CourseDescription'] ?? ''),
                    ':DeliveryMethodId' => $deliveryMethodIds[$_POST['Method'] ?? ''] ?? null,
                    ':Platform' => $_POST['Platform'] ?? '',
                    ':RegistrationLink' => trim($_POST['RegistrationLink'] ?? ''),
                    ':AudienceId' => $audienceIds[$_POST['Audience'] ?? ''] ?? null,
                    ':TopicId' => $topicIds[$_POST['Topics'] ?? ''] ?? null,
                    ':Keywords' => sanitizeText($_POST['Keywords'] ?? ''),
                    ':hub_expires_at' => $_POST['HubExpirationDate'] ?? '',
                    ':CourseNameSlug' => $slug,
                    ':Status' => $newStatus,
                    ':Modified' => date('Y-m-d H:i:s'),
                    ':CourseID' => $courseId,
                    ':PartnerId' => $partnerId,
                ]);

                // If status changed to Request, send email notifications
                $wasRequest = in_array($existingCourse['status'], ['Request', 'Requested']);
                if ($newStatus === 'Requested' && !$wasRequest) {
                    require_once hubIncludesDir() . '/email_service.php';
                    $submitterContact = null;
                    foreach ($contacts as $c) {
                        if (!empty($c['idir']) && strtolower($c['idir']) === strtolower($currentUser ?? '')) {
                            $submitterContact = $c;
                            break;
                        }
                    }
                    triggerEmailEvent('partner.course_submitted', [
                        'course_name' => $newName,
                        'partner_name' => $partner['name'],
                        'submitter_name' => $submitterContact['name'] ?? $currentUser,
                        'submitter_email' => $submitterContact['email'] ?? '',
                        'dashboard_url' => $hubBase . '/partners/dashboard.php?partnerid=' . $partnerId,
                        'admin_url' => absoluteUrl(APP_BASE_PATH . '/partners/?tab=courses'),
                    ]);
                }

                header('Location: ' . $hubBase . '/partners/dashboard.php?partnerid=' . $partnerId . '&message=CourseUpdated');
                exit;
            }
        }
    } elseif ($action === 'delete') {
        $courseId = $_POST['CourseID'] ?? '';
        if ($courseId) {
            // Only allow deleting Draft courses owned by this partner
            $checkStmt = $db->prepare("SELECT course_id FROM courses WHERE course_id = ? AND learninghub_partner_id = ? AND status = 'Draft'");
            $checkStmt->execute([$courseId, $partnerId]);
            if ($checkStmt->fetch()) {
                $db->prepare("DELETE FROM courses_people WHERE course_id = ?")->execute([$courseId]);
                $db->prepare("DELETE FROM courses_notes WHERE course_id = ?")->execute([$courseId]);
                $db->prepare("DELETE FROM courses_links WHERE course_id = ?")->execute([$courseId]);
                $db->prepare("DELETE FROM courses WHERE course_id = ?")->execute([$courseId]);
                header('Location: ' . $hubBase . '/partners/dashboard.php?partnerid=' . $partnerId . '&message=CourseDeleted');
                exit;
            }
        }
    }
}

// Check if creating a new course
$createMode = isset($_GET['new']) && !$accessDenied;

// Check if editing a specific course
$editCourseId = $_GET['edit'] ?? '';
$editCourse = null;
if ($editCourseId && !$accessDenied) {
    // Find the course in the grouped data
    foreach ($coursesByStatus as $courses) {
        foreach ($courses as $c) {
            if ($c['course_id'] === $editCourseId) {
                // PSALS courses are managed in ELM, not here
                if ($c['platform'] !== 'PSA Learning System') {
                    $editCourse = $c;
                }
                break 2;
            }
        }
    }
}

// Separate drafts from the rest, then group the rest by platform
$showInactive = isset($_GET['show_inactive']);
$draftCourses = [];
$nonDraftCourses = [];
$inactiveCount = 0;
foreach ($coursesByStatus as $courses) {
    foreach ($courses as $c) {
        if (in_array($c['status'], ['Draft', 'Request', 'Requested'])) {
            $draftCourses[] = $c;
        } elseif ($c['status'] === 'Inactive') {
            $inactiveCount++;
            if ($showInactive) {
                $nonDraftCourses[] = $c;
            }
        } else {
            $nonDraftCourses[] = $c;
        }
    }
}
$allCourses = array_merge($draftCourses, $nonDraftCourses);

$coursesByPlatform = [];
foreach ($nonDraftCourses as $course) {
    $platform = $course['platform'] ?: 'No Platform';
    $coursesByPlatform[$platform][] = $course;
}
ksort($coursesByPlatform);
// Move "No Platform" to the end
if (isset($coursesByPlatform['No Platform'])) {
    $noPlatform = $coursesByPlatform['No Platform'];
    unset($coursesByPlatform['No Platform']);
    $coursesByPlatform['No Platform'] = $noPlatform;
}

// Check for pending contact request (access request)
$pendingRequestExists = false;
$prefill = null; // null = needs API lookup; array = ready to show
$needsApiLookup = false;
if ($accessDenied) {
    // Pending request lookup (#453 phase 4 — was a scan of a JSON file).
    if ($currentUser) {
        $pendingStmt = $db->prepare(
            "SELECT 1 FROM access_requests
              WHERE kind = 'partner_contact' AND status = 'Pending'
                AND partner_id = ? AND idir = ? COLLATE NOCASE
              LIMIT 1"
        );
        $pendingStmt->execute([$partnerId, $currentUser]);
        $pendingRequestExists = (bool)$pendingStmt->fetchColumn();
    }

    // Pre-fill from existing contact record on another partner (fast DB lookup)
    if (!$pendingRequestExists && $currentUser) {
        require_once hubIncludesDir() . '/partner_service.php';
        $existing = partnerContactIdentityByIdir($db, (string)$currentUser);

        if ($existing) {
            $prefill = [
                'name' => $existing['name'] ?? '',
                'email' => $existing['email'] ?? '',
                'idir' => $currentUser,
                'title' => $existing['title'] ?? '',
            ];
        } else {
            // Check session for data from a previous lookup-contact.php redirect
            if (session_status() === PHP_SESSION_NONE) {
                session_start();
            }
            if (!empty($_SESSION['hub_contact_prefill']['name'])) {
                $prefill = $_SESSION['hub_contact_prefill'];
                unset($_SESSION['hub_contact_prefill']);
            } else {
                $needsApiLookup = true;
            }
        }
    }
}

// Check for flash messages
$message = '';
$messageType = '';
if (isset($_GET['message'])) {
    $message = match ($_GET['message']) {
        'CourseCreated' => 'Course has been created successfully.',
        'CourseUpdated' => 'Course has been updated successfully.',
        'CourseDeleted' => 'Draft course has been deleted.',
        'ContactRetired' => 'Contact has been retired successfully.',
        default => '',
    };
    $messageType = 'success';
}

$page_title = 'Manage Courses - ' . $partner['name'];
include __DIR__ . '/../includes/header.php';
?>

<div class="d-flex flex-column min-vh-100">

<div class="d-flex p-4 p-md-5 align-items-center bg-gov-green bg-gradient" style="height: 12vh; min-height: 100px;">
    <div class="container-lg py-4 py-md-5">
        <h1 class="text-white">Manage Courses for <?= htmlspecialchars($partner['name']) ?></h1>
    </div>
</div>
<?php if ($accessDenied) : ?>
<div class="container-lg px-lg-5 px-4 pt-4 pb-2 bg-body-secondary-subtle">
  <div class="row mb-4">
    <div class="col-md-12">
      <h2 class="h4">Access Restricted</h2>
      <p>You are not listed as a contact for this partner, so you are unable to manage their courses here.</p>
      <?php if ($pendingRequestExists) : ?>
          <div class="alert alert-info mt-4">Thank you, we've received your request and will contact you as soon as possible.</div>
            <?php if (!empty($userPartners)) : ?>
            <p class="mt-4">If you are looking to manage a course for a partner you are associated with, please select one of your partners below:</p>
            <ul>
                <?php foreach ($userPartners as $up) : ?>
                <li><a href="<?= $hubBase ?>/partners/dashboard.php?partnerid=<?= $up['id'] ?>"><?= htmlspecialchars($up['name']) ?></a></li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>
      <?php else : ?>
          <?php if (!empty($userPartners)) : ?>
          <p>If you are looking to manage a course for a partner you are associated with, please select one of your partners below:</p>
          <ul>
                <?php foreach ($userPartners as $up) : ?>
              <li><a href="<?= $hubBase ?>/partners/dashboard.php?partnerid=<?= $up['id'] ?>"><?= htmlspecialchars($up['name']) ?></a></li>
                <?php endforeach; ?>
          </ul>
          <?php endif; ?>

        <div class="card">
          <div class="card-header fw-semibold">Request access to this partner</div>
          <div class="card-body">
            <?php if ($prefill) : ?>
                <?php /* Data available (from DB or session) — show info + button */ ?>
              <div class="card bg-body-tertiary-subtle mb-3">
                  <div class="card-body">
                      <dl class="row mb-0">
                          <dt class="col-sm-3">Name</dt>
                          <dd class="col-sm-9"><?= htmlspecialchars($prefill['name']) ?></dd>
                          <dt class="col-sm-3">IDIR</dt>
                          <dd class="col-sm-9"><code><?= htmlspecialchars($prefill['idir']) ?></code></dd>
                          <?php if ($prefill['email']) : ?>
                          <dt class="col-sm-3">Email</dt>
                          <dd class="col-sm-9"><?= htmlspecialchars($prefill['email']) ?></dd>
                          <?php endif; ?>
                          <?php if ($prefill['title']) : ?>
                          <dt class="col-sm-3">Position</dt>
                          <dd class="col-sm-9"><?= htmlspecialchars($prefill['title']) ?></dd>
                          <?php endif; ?>
                      </dl>
                  </div>
              </div>
              <p class="text-body-secondary small">Not you? Contact <a href="mailto:clip@gov.bc.ca">clip@gov.bc.ca</a></p>
              <form action="<?= $hubBase ?>/partners/contact-request.php" method="POST">
                  <?= hubCSRFField() ?>
                  <input type="hidden" name="partner_id" value="<?= (int)$partnerId ?>">
                  <input type="hidden" name="partner_slug" value="<?= htmlspecialchars($partner['slug'] ?? '') ?>">
                  <input type="hidden" name="partner_name" value="<?= htmlspecialchars($partner['name']) ?>">
                  <input type="hidden" name="name" value="<?= htmlspecialchars($prefill['name']) ?>">
                  <input type="hidden" name="email" value="<?= htmlspecialchars($prefill['email']) ?>">
                  <input type="hidden" name="idir" value="<?= htmlspecialchars($prefill['idir']) ?>">
                  <input type="hidden" name="title" value="<?= htmlspecialchars($prefill['title']) ?>">
                  <button type="submit" class="btn btn-primary"><i class="bi bi-send me-1"></i> Request Access</button>
              </form>

            <?php elseif ($needsApiLookup) : ?>
                <?php /* No local data — need async API lookup */ ?>
                <?php $lookupUrl = $hubBase . '/partners/lookup-contact.php?partnerid=' . $partnerId; ?>
              <div id="contact-lookup"
                   hx-get="<?= $lookupUrl ?>"
                   hx-trigger="load"
                   hx-swap="innerHTML">
                  <meta http-equiv="refresh" content="3;url=<?= htmlspecialchars($lookupUrl) ?>">
                  <div class="d-flex align-items-center gap-3 py-3">
                      <div class="spinner-border spinner-border-sm text-primary" role="status">
                          <span class="visually-hidden">Loading...</span>
                      </div>
                      <span class="text-body-secondary">Looking up your information&hellip;</span>
                  </div>
                  <noscript>
                      <p class="text-body-secondary small">You will be redirected automatically. If not, <a href="<?= htmlspecialchars($lookupUrl) ?>">click here</a>.</p>
                  </noscript>
              </div>

            <?php else : ?>
                <?php /* No data and no user to look up */ ?>
              <div class="alert alert-warning mb-0">
                  <p class="mb-0">Please contact <a href="mailto:clip@gov.bc.ca">clip@gov.bc.ca</a> to request access to this partner.</p>
              </div>
            <?php endif; ?>
          </div>
        </div>
      <?php endif; ?>
    </div>
  </div>
</div>
</div><!-- .d-flex flex-column -->
    <?php include __DIR__ . '/../includes/footer.php';
    exit; ?>
<?php endif; ?>
<div class="container-lg px-lg-5 px-4 pt-4 pb-2 bg-body-secondary-subtle">

            <?php if ($message) : ?>
                <div class="alert alert-<?= htmlspecialchars($messageType) ?>"><?= htmlspecialchars($message) ?></div>
            <?php endif; ?>

            <div class="mb-4 float-end">
                <a href="<?= $hubBase ?>/partners/dashboard.php?partnerid=<?= $partnerId ?>&new" class="btn btn-success">+ New Course</a>
            </div>

                <!-- Dashboard Content -->
  <div class="row mb-4">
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
                                <p class="mt-3 mb-0"><a href="<?= $hubBase ?>/clp-admin-guide.php">CLP Admin Guide</a></p>
                            </div>
                        </div>
                    </div>

                    <!-- Main: Course Lists -->
                    <div class="col-md-8">

                        <?php if ($createMode) : ?>
                            <!-- New Course Form -->
                            <div class="card bg-body-tertiary-subtle mb-4">
                                <div class="card-header d-flex justify-content-between align-items-center">
                                    <h2 class="h5 mb-0">New Course</h2>
                                    <a href="<?= $hubBase ?>/partners/dashboard.php?partnerid=<?= $partnerId ?>" class="btn btn-sm btn-outline-secondary">Cancel</a>
                                </div>
                                <div class="card-body">
                                    <form method="post" action="<?= $hubBase ?>/partners/dashboard.php?partnerid=<?= $partnerId ?>">
                                        <?= hubCSRFField() ?>
                                        <input type="hidden" name="action" value="create">

                                        <div class="mb-3 p-3 bg-body-secondary-subtle rounded">
                                            <label class="form-label fw-semibold">Status</label>
                                            <div>
                                                <div class="form-check form-check-inline">
                                                    <input class="form-check-input" type="radio" name="Status" id="newStatusDraft" value="Draft" checked>
                                                    <label class="form-check-label" for="newStatusDraft">
                                                        <strong>Draft</strong>
                                                        <small class="d-block text-body-secondary">Save and keep working on this course</small>
                                                    </label>
                                                </div>
                                                <div class="form-check form-check-inline">
                                                    <input class="form-check-input" type="radio" name="Status" id="newStatusRequest" value="Requested">
                                                    <label class="form-check-label" for="newStatusRequest">
                                                        <strong>Request</strong>
                                                        <small class="d-block text-body-secondary">Submit for review and approval</small>
                                                    </label>
                                                </div>
                                            </div>
                                        </div>

                                        <div class="mb-3">
                                            <label for="newCourseName" class="form-label fw-semibold">Course Name <span class="text-danger">*</span></label>
                                            <input type="text" class="form-control" id="newCourseName" name="CourseName" required>
                                        </div>

                                        <div class="mb-3">
                                            <label for="newCourseDescription" class="form-label fw-semibold">Course Description <span class="text-danger">*</span></label>
                                            <p class="text-body-secondary small mb-2">Use <a href="https://www.markdownguide.org/" target="_blank" rel="noopener">Markdown</a> formatting for rich text.</p>
                                            <textarea class="form-control" id="newCourseDescription" name="CourseDescription" rows="6" data-easymde></textarea>
                                        </div>

                                        <div class="row">
                                            <div class="col-md-6 mb-3">
                                                <label for="newMethod" class="form-label fw-semibold">Delivery Method <span class="text-danger">*</span></label>
                                                <select class="form-select" id="newMethod" name="Method" required>
                                                    <option value="">-- Select --</option>
                                                    <?php foreach ($deliveryMethods as $dm) : ?>
                                                        <option value="<?= htmlspecialchars($dm) ?>"><?= htmlspecialchars($dm) ?></option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </div>
                                            <div class="col-md-6 mb-3">
                                                <label for="newPlatform" class="form-label fw-semibold">Platform <span class="text-danger">*</span></label>
                                                <select class="form-select" id="newPlatform" name="Platform" required>
                                                    <option value="">-- Select --</option>
                                                    <?php foreach ($platforms as $pl) : ?>
                                                        <option value="<?= htmlspecialchars($pl['name']) ?>"><?= htmlspecialchars($pl['name']) ?></option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </div>
                                        </div>

                                        <div class="mb-3">
                                            <label for="newRegistrationLink" class="form-label fw-semibold">Registration Link</label>
                                            <p class="text-body-secondary small mb-2">Where the "Launch" button goes to.</p>
                                            <input type="url" class="form-control" id="newRegistrationLink" name="RegistrationLink" placeholder="https://...">
                                        </div>

                                        <div class="row">
                                            <div class="col-md-6 mb-3">
                                                <label for="newAudience" class="form-label fw-semibold">Audience <span class="text-danger">*</span></label>
                                                <select class="form-select" id="newAudience" name="Audience" required>
                                                    <option value="">-- Select --</option>
                                                    <?php foreach ($audiences as $a) : ?>
                                                        <option value="<?= htmlspecialchars($a) ?>"><?= htmlspecialchars($a) ?></option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </div>
                                            <div class="col-md-6 mb-3">
                                                <label for="newTopics" class="form-label fw-semibold">Topic <span class="text-danger">*</span></label>
                                                <select class="form-select" id="newTopics" name="Topics" required>
                                                    <option value="">-- Select --</option>
                                                    <?php foreach ($topics as $t) : ?>
                                                        <option value="<?= htmlspecialchars($t) ?>"><?= htmlspecialchars($t) ?></option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </div>
                                        </div>

                                        <div class="mb-3">
                                            <label for="newKeywords" class="form-label fw-semibold">Keywords</label>
                                            <p class="text-body-secondary small mb-2">Comma-separated words learners might search for. Not displayed publicly.</p>
                                            <input type="text" class="form-control" id="newKeywords" name="Keywords" placeholder="keyword1, keyword2, ...">
                                        </div>

                                        <div class="mb-3">
                                            <label for="newHubExpirationDate" class="form-label fw-semibold">Expiration Date</label>
                                            <p class="text-body-secondary small mb-2">After this date, the course will be removed from search results and its page will no longer show a "Launch" button.</p>
                                            <input type="date" class="form-control" id="newHubExpirationDate" name="HubExpirationDate">
                                        </div>

                                        <div class="d-flex gap-2">
                                            <button type="submit" class="btn btn-primary">Create Course</button>
                                            <a href="<?= $hubBase ?>/partners/dashboard.php?partnerid=<?= $partnerId ?>" class="btn btn-outline-secondary">Cancel</a>
                                        </div>
                                    </form>
                                </div>
                            </div>

                        <?php elseif ($editCourse) : ?>
                            <!-- Edit Course Form -->
                            <?php
                            $isDraft = in_array($editCourse['status'], ['Draft', 'Request', 'Requested']);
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
                                        <input type="hidden" name="CourseID" value="<?= htmlspecialchars($editCourse['course_id']) ?>">

                                        <?php if ($isDraft) : ?>
                                            <div class="mb-3 p-3 bg-body-secondary-subtle rounded">
                                                <label class="form-label fw-semibold">Status</label>
                                                <div>
                                                    <div class="form-check form-check-inline">
                                                        <input class="form-check-input" type="radio" name="Status" id="statusDraft" value="Draft"
                                                            <?= $editCourse['status'] === 'Draft' ? 'checked' : '' ?>>
                                                        <label class="form-check-label" for="statusDraft">
                                                            <strong>Draft</strong>
                                                            <small class="d-block text-body-secondary">Keep working on this course</small>
                                                        </label>
                                                    </div>
                                                    <div class="form-check form-check-inline">
                                                        <input class="form-check-input" type="radio" name="Status" id="statusRequest" value="Requested"
                                                            <?= in_array($editCourse['status'], ['Request', 'Requested']) ? 'checked' : '' ?>>
                                                        <label class="form-check-label" for="statusRequest">
                                                            <strong>Request</strong>
                                                            <small class="d-block text-body-secondary">Submit for review and approval</small>
                                                        </label>
                                                    </div>
                                                </div>
                                            </div>
                                        <?php elseif (in_array($editCourse['status'], ['Active', 'Inactive'], true)) : ?>
                                            <fieldset class="mb-3 p-3 bg-body-secondary-subtle rounded" aria-describedby="courseStatusHelp">
                                                <legend class="form-label fw-semibold fs-6">Status</legend>
                                                <div class="form-check form-check-inline">
                                                    <input class="form-check-input" type="radio" name="Status" id="statusActive" value="Active"
                                                        <?= $editCourse['status'] === 'Active' ? 'checked' : '' ?>>
                                                    <label class="form-check-label" for="statusActive">Active</label>
                                                </div>
                                                <div class="form-check form-check-inline">
                                                    <input class="form-check-input" type="radio" name="Status" id="statusInactive" value="Inactive"
                                                        <?= $editCourse['status'] === 'Inactive' ? 'checked' : '' ?>>
                                                    <label class="form-check-label" for="statusInactive">Inactive</label>
                                                </div>
                                                <p id="courseStatusHelp" class="small text-body-secondary mt-2 mb-0">
                                                    Choose Inactive to remove this course from the LearningHUB after the next sync. No expiration date is required.
                                                    You can find it again using Show inactive courses and set it back to Active.
                                                    An expiration date still applies when a course is Active.
                                                </p>
                                            </fieldset>
                                        <?php else : ?>
                                            <input type="hidden" name="Status" value="<?= htmlspecialchars($editCourse['status']) ?>">
                                        <?php endif; ?>

                                        <div class="mb-3">
                                            <label for="CourseName" class="form-label fw-semibold">Course Name</label>
                                            <input type="text" class="form-control" id="CourseName" name="CourseName"
                                                   value="<?= htmlspecialchars($editCourse['course_name'] ?? '') ?>" required>
                                        </div>

                                        <div class="mb-3">
                                            <label for="CourseDescription" class="form-label fw-semibold">Course Description</label>
                                            <p class="text-body-secondary small mb-2">Use <a href="https://www.markdownguide.org/" target="_blank" rel="noopener">Markdown</a> formatting for rich text.</p>
                                            <textarea class="form-control" id="CourseDescription" name="CourseDescription"
                                                      rows="6" data-easymde><?= htmlspecialchars($editCourse['course_description'] ?? '') ?></textarea>
                                        </div>

                                        <div class="row">
                                            <div class="col-md-6 mb-3">
                                                <label for="Method" class="form-label fw-semibold">Delivery Method</label>
                                                <select class="form-select" id="Method" name="Method" required>
                                                    <option value="">-- Select --</option>
                                                    <?php foreach ($deliveryMethods as $dm) : ?>
                                                        <option value="<?= htmlspecialchars($dm) ?>"
                                                            <?= ($editCourse['method'] ?? '') === $dm ? 'selected' : '' ?>>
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
                                                            <?= ($editCourse['platform'] ?? '') === $pl['name'] ? 'selected' : '' ?>>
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
                                                   value="<?= htmlspecialchars($editCourse['registration_link'] ?? '') ?>">
                                        </div>

                                        <div class="row">
                                            <div class="col-md-6 mb-3">
                                                <label for="Audience" class="form-label fw-semibold">Audience</label>
                                                <select class="form-select" id="Audience" name="Audience" required>
                                                    <option value="">-- Select --</option>
                                                    <?php foreach ($audiences as $a) : ?>
                                                        <option value="<?= htmlspecialchars($a) ?>"
                                                            <?= ($editCourse['audience'] ?? '') === $a ? 'selected' : '' ?>>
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
                                                            <?= ($editCourse['topic'] ?? '') === $t ? 'selected' : '' ?>>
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
                                                   value="<?= htmlspecialchars($editCourse['keywords'] ?? '') ?>">
                                        </div>

                                        <div class="mb-3">
                                            <label for="HubExpirationDate" class="form-label fw-semibold">Expiration Date</label>
                                            <p class="text-body-secondary small mb-2">After this date, the course will be removed from search results and its page will no longer show a "Launch" button.</p>
                                            <input type="date" class="form-control" id="HubExpirationDate" name="HubExpirationDate"
                                                   value="<?= htmlspecialchars($editCourse['hub_expires_at'] ?? '') ?>">
                                        </div>

                                        <div class="d-flex gap-2">
                                            <button type="submit" class="btn btn-primary">Update Course</button>
                                            <a href="<?= $hubBase ?>/partners/dashboard.php?partnerid=<?= $partnerId ?>" class="btn btn-outline-secondary">Cancel</a>
                                        </div>
                                    </form>
                                    <?php if ($editCourse['status'] === 'Draft') : ?>
                                        <form method="post" action="<?= $hubBase ?>/partners/dashboard.php?partnerid=<?= $partnerId ?>" class="mt-3 text-end">
                                            <?= hubCSRFField() ?>
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="CourseID" value="<?= htmlspecialchars($editCourse['course_id']) ?>">
                                            <button type="submit" class="btn btn-outline-danger btn-sm">Delete Draft</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </div>

                        <?php else : ?>
                            <!-- Drafts & Pending -->
                            <?php if (!empty($draftCourses)) : ?>
                                <div class="card bg-body-tertiary-subtle mb-4">
                                    <div class="card-header d-flex justify-content-between align-items-center">
                                        <h2 class="h6 mb-0">Drafts &amp; Pending</h2>
                                        <span class="badge bg-secondary-subtle text-body-emphasis"><?= count($draftCourses) ?></span>
                                    </div>
                                    <div class="card-body p-0">
                                        <div class="table-responsive">
                                            <table class="table table-hover mb-0">
                                                <colgroup>
                                                    <col>
                                                    <col style="width: 120px;">
                                                    <col style="width: 240px;">
                                                </colgroup>
                                                <thead class="table-dark-subtle">
                                                    <tr>
                                                        <th scope="col">Course</th>
                                                        <th scope="col">Status</th>
                                                        <th scope="col">Actions</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    <?php foreach ($draftCourses as $course) : ?>
                                                        <?php
                                                        $statusBadge = match ($course['status']) {
                                                            'Draft' => 'bg-secondary-subtle text-body-emphasis',
                                                            'Request', 'Requested' => 'bg-warning-subtle text-warning-emphasis',
                                                            default => 'bg-secondary-subtle text-body-emphasis',
                                                        }; ?>
                                                        <tr>
                                                            <td><?= htmlspecialchars($course['course_name']) ?></td>
                                                            <td><span class="badge <?= $statusBadge ?>"><?= htmlspecialchars($course['status']) ?></span></td>
                                                            <td>
                                                                <div class="d-flex flex-wrap gap-1">
                                                                    <a href="<?= $hubBase ?>/partners/dashboard.php?partnerid=<?= $partnerId ?>&edit=<?= urlencode($course['course_id']) ?>"
                                                                       class="btn btn-sm btn-outline-primary">Edit</a>
                                                                    <a href="<?= $hubBase ?>/partners/course-stats.php?partnerid=<?= $partnerId ?>&amp;courseid=<?= urlencode($course['course_id']) ?>"
                                                                       class="btn btn-sm btn-outline-secondary" aria-label="Stats for <?= htmlspecialchars($course['course_name']) ?>">Stats</a>
                                                                    <?php if ($isLsappUser) : ?>
                                                                        <a href="<?= APP_BASE_PATH ?>/course.php?id=<?= urlencode($course['course_id']) ?>"
                                                                           class="btn btn-sm btn-outline-secondary">LSApp</a>
                                                                    <?php endif; ?>
                                                                </div>
                                                            </td>
                                                        </tr>
                                                    <?php endforeach; ?>
                                                </tbody>
                                            </table>
                                        </div>
                                    </div>
                                </div>
                            <?php endif; ?>

                            <?php if ($inactiveCount > 0) : ?>
                                <div class="mb-3 text-end">
                                    <?php if ($showInactive) : ?>
                                        <a href="<?= $hubBase ?>/partners/dashboard.php?partnerid=<?= $partnerId ?>" class="text-body-secondary small text-decoration-none d-inline-flex align-items-center gap-2">
                                            <input type="checkbox" class="form-check-input" checked disabled aria-label="Show inactive courses">
                                            <span>Show <?= $inactiveCount ?> inactive course<?= $inactiveCount !== 1 ? 's' : '' ?></span>
                                        </a>
                                    <?php else : ?>
                                        <a href="<?= $hubBase ?>/partners/dashboard.php?partnerid=<?= $partnerId ?>&show_inactive" class="text-body-secondary small text-decoration-none d-inline-flex align-items-center gap-2">
                                            <input type="checkbox" class="form-check-input" disabled aria-label="Show inactive courses">
                                            <span>Show <?= $inactiveCount ?> inactive course<?= $inactiveCount !== 1 ? 's' : '' ?></span>
                                        </a>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>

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
                                                    <colgroup>
                                                        <col>
                                                        <col style="width: 120px;">
                                                        <col style="width: 240px;">
                                                    </colgroup>
                                                    <thead class="table-dark-subtle">
                                                        <tr>
                                                            <th scope="col">Course</th>
                                                            <th scope="col">Status</th>
                                                            <th scope="col">Actions</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody>
                                                        <?php
                                                        $courseCount = count($courses);
                                                        $limit = 5;
                                                        foreach ($courses as $i => $course) : ?>
                                                            <?php
                                                            $statusBadge = match ($course['status']) {
                                                                'Draft' => 'bg-secondary-subtle text-body-emphasis',
                                                                'Request', 'Requested' => 'bg-warning-subtle text-warning-emphasis',
                                                                'Active' => 'bg-success-subtle text-success-emphasis',
                                                                default => 'bg-secondary-subtle text-body-emphasis',
                                                            };
                                                            if ($i === $limit && $courseCount > $limit) : ?>
                                                        </tbody>
                                                    </table>
                                                </div>
                                                <details>
                                                    <summary class="px-3 py-2 text-body-secondary small"><?= $courseCount - $limit ?> more course<?= ($courseCount - $limit) !== 1 ? 's' : '' ?></summary>
                                                    <div class="table-responsive">
                                                        <table class="table table-hover mb-0">
                                                            <colgroup>
                                                                <col>
                                                                <col style="width: 120px;">
                                                                <col style="width: 240px;">
                                                            </colgroup>
                                                            <tbody>
                                                            <?php endif; ?>
                                                            <tr>
                                                                <td>
                                                                    <?php if ($course['status'] === 'Active' && !empty($course['course_name_slug'])) : ?>
                                                                        <a href="https://corporatelearning.gww.gov.bc.ca/learninghub/course/<?= htmlspecialchars($course['course_name_slug']) ?>/" class="text-decoration-none">
                                                                            <?= htmlspecialchars($course['course_name']) ?>
                                                                        </a>
                                                                    <?php else : ?>
                                                                        <?= htmlspecialchars($course['course_name']) ?>
                                                                    <?php endif; ?>
                                                                    <?php if ((int)($course['hub_published'] ?? 0) === 1) : ?>
                                                                        <span class="badge bg-success-subtle text-success-emphasis ms-1">HUB</span>
                                                                    <?php endif; ?>
                                                                </td>
                                                                <td><span class="badge <?= $statusBadge ?>"><?= htmlspecialchars($course['status']) ?></span></td>
                                                                <td>
                                                                    <div class="d-flex flex-wrap gap-1">
                                                                        <?php if ($course['platform'] === 'PSA Learning System') : ?>
                                                                            <?php if (!empty($course['elm_course_id'])) : ?>
                                                                                <a href="https://learning.gov.bc.ca/psp/CHIPSPLM/EMPLOYEE/ELM/c/LM_COURSESTRUCTURE.LM_CI_LA_CMP.GBL?LM_CI_ID=<?= htmlspecialchars($course['elm_course_id']) ?>" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary">Edit in ELM</a>
                                                                            <?php else : ?>
                                                                                <span class="text-body-secondary small">Managed in ELM</span>
                                                                            <?php endif; ?>
                                                                        <?php else : ?>
                                                                            <a href="<?= $hubBase ?>/partners/dashboard.php?partnerid=<?= $partnerId ?>&edit=<?= urlencode($course['course_id']) ?>"
                                                                               class="btn btn-sm btn-outline-primary">Edit</a>
                                                                        <?php endif; ?>
                                                                        <a href="<?= $hubBase ?>/partners/course-stats.php?partnerid=<?= $partnerId ?>&amp;courseid=<?= urlencode($course['course_id']) ?>"
                                                                           class="btn btn-sm btn-outline-secondary" aria-label="Stats for <?= htmlspecialchars($course['course_name']) ?>">Stats</a>
                                                                        <?php if ($isLsappUser) : ?>
                                                                            <a href="<?= APP_BASE_PATH ?>/course.php?id=<?= urlencode($course['course_id']) ?>"
                                                                               class="btn btn-sm btn-outline-secondary">LSApp</a>
                                                                        <?php endif; ?>
                                                                    </div>
                                                                </td>
                                                            </tr>
                                                        <?php endforeach; ?>
                                                    </tbody>
                                                </table>
                                            </div>
                                            <?php if ($courseCount > $limit) : ?>
                                                </details>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>
                </div>
</div>

</div>

<?php include hubIncludesDir() . '/easymde.php'; ?>
<?php include __DIR__ . '/../includes/footer.php'; ?>
