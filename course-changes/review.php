<?php

/**
 * DEPRECATED: This page's functionality has been merged into create.php step 8.
 *
 * The wizard-based create flow now handles review and notification
 * selection as its final step. This file is kept for backward
 * compatibility but is no longer linked from the application.
 *
 * Original purpose:
 * Pre-Send Review Screen for Course Change Requests — review the
 * request summary, see who will be notified, add/remove notification
 * recipients, skip notifications entirely, and confirm submission.
 */

require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/email_service.php';

requireAuth();
repairDefaultEmailTemplates($db);

$base = APP_BASE_PATH;

// This page only works via POST from create.php
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: create.php');
    exit;
}

requireCSRFToken();

// Collect all form data
$formData = [
    'courseid' => $_POST['courseid'] ?? '',
    'category' => $_POST['category'] ?? '',
    'description' => $_POST['description'] ?? '',
    'scope' => $_POST['scope'] ?? '',
    'urgent' => isset($_POST['urgent']) ? 1 : 0,
    'assign_to' => $_POST['assign_to'] ?? '',
    'crm_ticket_reference' => $_POST['crm_ticket_reference'] ?? '',
    'approval_status' => $_POST['approval_status'] ?? '',
    'initial_comment' => $_POST['initial_comment'] ?? '',
    'changed_by' => $_POST['changed_by'] ?? '',
];

// Preserve hyperlinks and descriptions arrays
$formData['hyperlinks'] = $_POST['hyperlinks'] ?? [];
$formData['descriptions'] = $_POST['descriptions'] ?? [];

// Validation — same as controller
if (empty($formData['courseid']) || empty($formData['category']) || empty($formData['description']) || empty($formData['scope'])) {
    $_SESSION['error'] = 'All required fields must be filled out.';
    header('Location: create.php?courseid=' . urlencode($formData['courseid']) . '&category=' . urlencode($formData['category'])); // nosemgrep: php.lang.security.injection.tainted-sql-string.tainted-sql-string
    exit;
}

// Store form data in session for the confirm step
$_SESSION['pending_change_request'] = $formData;

// Store uploaded files info in session (we'll process them on confirm)
// Files can't be stored in session, so save them to a temp location
$tempFiles = [];
if (!empty($_FILES['uploaded_files']['name'][0])) {
    $tempDir = sys_get_temp_dir() . '/lsapp_change_uploads_' . session_id();
    if (!is_dir($tempDir)) {
        mkdir($tempDir, 0700, true);
    }
    foreach ($_FILES['uploaded_files']['name'] as $i => $name) {
        if ($_FILES['uploaded_files']['error'][$i] === UPLOAD_ERR_OK) {
            $tempPath = $tempDir . '/' . basename($name);
            move_uploaded_file($_FILES['uploaded_files']['tmp_name'][$i], $tempPath);
            $tempFiles[] = [
                'name' => $name,
                'tmp_name' => $tempPath,
                'size' => $_FILES['uploaded_files']['size'][$i],
                'type' => $_FILES['uploaded_files']['type'][$i],
            ];
        }
    }
}
$_SESSION['pending_change_files'] = $tempFiles;

// Look up course name
$courseStmt = $db->prepare("SELECT course_name FROM courses WHERE course_id = ?");
$courseStmt->execute([$formData['courseid']]);
$courseName = $courseStmt->fetchColumn() ?: $formData['courseid'];

// Look up assignee name. assign_to carries a people.id from the picker
// (resolvePersonId also accepts a legacy idir). (#108)
$assigneeId = resolvePersonId($db, (string)$formData['assign_to']);
$assigneeName = '';
$assigneeEmail = '';
if ($assigneeId) {
    $aStmt = $db->prepare("SELECT name, email FROM people WHERE id = ?");
    $aStmt->execute([$assigneeId]);
    $assigneeRow = $aStmt->fetch();
    if ($assigneeRow) {
        $assigneeName = $assigneeRow['name'];
        $assigneeEmail = $assigneeRow['email'];
    }
}

// Get creator info
$authenticatedUser = getAuthenticatedUser();
$creatorData = getUserData($authenticatedUser);
$creatorEmail = $creatorData['email'] ?? '';
$creatorName = $creatorData ? displayName($creatorData) : ($authenticatedUser ?: 'System');

// Resolve who would be notified
$emailContext = [
    'changeid' => '(pending)',
    'course_name' => $courseName,
    'category' => $formData['category'],
    'description_preview' => mb_substr(strip_tags($formData['description']), 0, 200),
    'scope' => $formData['scope'],
    'creator_name' => $creatorName,
    'assignee_name' => $assigneeName ?: 'Unassigned',
    'assignment_status' => $assigneeName ? ('assigned to ' . $assigneeName) : 'currently unassigned',
    'submitter_email' => $creatorEmail,
];
$notificationRecipients = $assigneeEmail ? [$assigneeEmail] : [];

// Auto-include Course Stewards for this course
$stewardStmt = $db->prepare("
    SELECT p.email FROM courses_people cp
    JOIN people p ON p.id = cp.person_id
    WHERE cp.course_id = ? AND cp.role IN ('Course Steward', 'steward')
      AND cp.ended_at IS NULL
      AND p.email IS NOT NULL AND p.email != '' AND p.status = 'Active'
");
$stewardStmt->execute([$formData['courseid']]);
$stewardEmails = array_column($stewardStmt->fetchAll(), 'email');
$notificationRecipients = array_unique(array_merge($notificationRecipients, $stewardEmails));

$assigneeRecipients = $assigneeEmail ? [$assigneeEmail] : [];
$stakeholderRecipients = array_values(array_diff($notificationRecipients, $assigneeRecipients));

// Get all active templates for the create event and resolve recipients
$notificationPreview = [];
foreach ([
    'course.change.created' => $assigneeRecipients,
    'course.change.created.stakeholder' => $stakeholderRecipients,
] as $eventTrigger => $dynamicRecipients) {
    $templates = $db->prepare("SELECT * FROM email_templates WHERE event_trigger = ? AND is_active = 1");
    $templates->execute([$eventTrigger]);
    foreach ($templates->fetchAll() as $tpl) {
        $recipients = resolveRecipients($tpl, $emailContext, $dynamicRecipients);
        if (!empty($recipients)) {
            $notificationPreview[] = [
                'slug' => $tpl['slug'],
                'name' => $tpl['name'],
                'recipients' => $recipients,
                'recipient_type' => $tpl['recipient_type'],
            ];
        }
    }
}

// Collect all unique recipient emails for the checklist
$allRecipients = [];
foreach ($notificationPreview as $np) {
    foreach ($np['recipients'] as $email) {
        $allRecipients[$email] = true;
    }
}
$allRecipients = array_keys($allRecipients);

// Look up names for emails
$recipientNames = [];
if ($allRecipients) {
    $placeholders = implode(',', array_fill(0, count($allRecipients), '?'));
    $nameStmt = $db->prepare("SELECT email, name, preferred_name, last_name FROM people WHERE email IN ($placeholders)");
    $nameStmt->execute($allRecipients);
    foreach ($nameStmt->fetchAll() as $p) {
        $recipientNames[$p['email']] = displayName($p);
    }
}

$page_title = 'Review Change Request';
include __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid mt-4">
    <nav aria-label="breadcrumb" class="mb-3">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="index.php">Change Requests</a></li>
            <li class="breadcrumb-item">Create</li>
            <li class="breadcrumb-item active" aria-current="page">Review</li>
        </ol>
    </nav>

    <div class="row justify-content-center">
        <div class="col-lg-8">
            <h1 class="mb-3">Review Before Submitting</h1>

            <!-- Request Summary -->
            <div class="card mb-4">
                <div class="card-header">
                    <h2 class="h5 mb-0">Request Summary</h2>
                </div>
                <div class="card-body">
                    <dl class="row mb-0">
                        <dt class="col-sm-3">Course</dt>
                        <dd class="col-sm-9"><?= htmlspecialchars($courseName) ?></dd>

                        <dt class="col-sm-3">Category</dt>
                        <dd class="col-sm-9"><span class="badge text-bg-primary"><?= htmlspecialchars($formData['category']) ?></span></dd>

                        <dt class="col-sm-3">Scope</dt>
                        <dd class="col-sm-9"><?= htmlspecialchars($formData['scope']) ?>
                            <?php if ($formData['urgent']) : ?>
                                <span class="badge text-bg-danger ms-1">Urgent</span>
                            <?php endif; ?>
                        </dd>

                        <dt class="col-sm-3">Description</dt>
                        <dd class="col-sm-9"><?= nl2br(htmlspecialchars(mb_substr($formData['description'], 0, 500))) ?>
                            <?= mb_strlen($formData['description']) > 500 ? '...' : '' ?>
                        </dd>

                        <?php if ($assigneeName) : ?>
                            <dt class="col-sm-3">Assigned To</dt>
                            <dd class="col-sm-9"><?= htmlspecialchars($assigneeName) ?></dd>
                        <?php endif; ?>

                        <dt class="col-sm-3">Approval</dt>
                        <dd class="col-sm-9"><?= htmlspecialchars($formData['approval_status'] ?: 'Not set') ?></dd>

                        <?php if (!empty($tempFiles)) : ?>
                            <dt class="col-sm-3">Files</dt>
                            <dd class="col-sm-9"><?= count($tempFiles) ?> file(s) attached</dd>
                        <?php endif; ?>
                    </dl>
                </div>
            </div>

            <!-- Notification Preview -->
            <div class="card mb-4">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h2 class="h5 mb-0">Email Notifications</h2>
                </div>
                <div class="card-body">
                    <form action="controller.php" method="post" enctype="multipart/form-data">
                        <input type="hidden" name="action" value="create">
                        <input type="hidden" name="from_review" value="1">
                        <?= csrfField() ?>

                        <!-- Re-post all form data as hidden fields -->
                        <?php foreach (['courseid', 'category', 'description', 'scope', 'assign_to', 'crm_ticket_reference', 'approval_status', 'initial_comment', 'changed_by'] as $field) : ?>
                            <input type="hidden" name="<?= $field ?>" value="<?= htmlspecialchars((string)($formData[$field])) ?>">
                        <?php endforeach; ?>
                        <?php if ($formData['urgent']) : ?>
                            <input type="hidden" name="urgent" value="1">
                        <?php endif; ?>

                        <!-- Re-post links -->
                        <?php foreach ($formData['hyperlinks'] as $i => $link) : ?>
                            <input type="hidden" name="hyperlinks[]" value="<?= htmlspecialchars($link) ?>">
                            <input type="hidden" name="descriptions[]" value="<?= htmlspecialchars($formData['descriptions'][$i] ?? '') ?>">
                        <?php endforeach; ?>

                        <?php if (empty($allRecipients)) : ?>
                            <p class="text-body-secondary">No email notifications will be sent (no recipients resolved).</p>
                            <input type="hidden" name="skip_notifications" value="1">
                        <?php else : ?>
                            <p class="text-body-secondary mb-3">The following people will be notified. Uncheck anyone you don't want to notify, or skip notifications entirely.</p>

                            <div class="mb-3">
                                <?php foreach ($allRecipients as $email) : ?>
                                    <div class="form-check">
                                        <input class="form-check-input notification-recipient" type="checkbox"
                                               name="notify_emails[]" value="<?= htmlspecialchars($email) ?>"
                                               id="notify_<?= md5($email) ?>" checked>
                                        <label class="form-check-label" for="notify_<?= md5($email) ?>">
                                            <?php if (isset($recipientNames[$email])) : ?>
                                                <strong><?= htmlspecialchars($recipientNames[$email]) ?></strong>
                                                <span class="text-body-secondary">(<?= htmlspecialchars($email) ?>)</span>
                                            <?php else : ?>
                                                <?= htmlspecialchars($email) ?>
                                            <?php endif; ?>
                                            <?php
                                            // Show which template(s) target this email
                                            $sources = [];
                                            foreach ($notificationPreview as $np) {
                                                if (in_array($email, $np['recipients'])) {
                                                    $sources[] = $np['recipient_type'];
                                                }
                                            }
                                            $sources = array_unique($sources);
                                            ?>
                                            <?php foreach ($sources as $src) : ?>
                                                <span class="badge bg-secondary-subtle text-secondary-emphasis ms-1"><?= htmlspecialchars($src) ?></span>
                                            <?php endforeach; ?>
                                        </label>
                                    </div>
                                <?php endforeach; ?>
                            </div>

                            <div class="form-check mb-3">
                                <input class="form-check-input" type="checkbox" name="skip_notifications" value="1" id="skip_all">
                                <label class="form-check-label" for="skip_all">
                                    <strong>Skip all notifications</strong> — create the request without sending any emails
                                </label>
                            </div>
                        <?php endif; ?>

                        <hr>

                        <div class="d-flex gap-2">
                            <button type="submit" class="btn btn-primary">Submit Request</button>
                            <a href="create.php?courseid=<?= htmlspecialchars(urlencode($formData['courseid'])) ?>&amp;category=<?= htmlspecialchars(urlencode($formData['category'])) ?>"
                               class="btn btn-outline-secondary">Back to Form</a>
                            <a href="index.php" class="btn btn-outline-secondary">Cancel</a>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
