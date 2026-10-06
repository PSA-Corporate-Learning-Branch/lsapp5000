<?php

/**
 * Course Change Request — Step-by-Step Wizard
 *
 * 8-step server-side wizard using POST-redirect-GET pattern.
 * Data persists in $_SESSION['change_request_draft'] between steps.
 *
 * Steps:
 *   1. Category        — choose the type of change
 *   2. Scope & Urgency — estimate effort and urgency
 *   3. Describe        — detailed description (Markdown)
 *   4. Approval        — approval status and CRM reference
 *   5. Assignment      — (optional) assign to someone
 *   6. Links & Files   — supporting materials
 *   7. Final Directions — first comment / additional context
 *   8. Review & Notify — summary, notification recipients, submit
 */

require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/Parsedown.php';
require_once __DIR__ . '/../includes/course_change_file_service.php';

requireAuth();

$base = APP_BASE_PATH;
$parsedown = new Parsedown();
$parsedown->setSafeMode(true);

function deleteDraftTempFile(string $path): void
{
    $tempDir = sys_get_temp_dir() . '/lsapp_change_uploads_' . session_id();
    $tempDirReal = realpath($tempDir);
    $pathReal = realpath($path);

    if ($tempDirReal === false || $pathReal === false) {
        return;
    }

    $tempDirPrefix = rtrim($tempDirReal, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    if (!str_starts_with($pathReal, $tempDirPrefix) || !is_file($pathReal)) {
        return;
    }

    @unlink($pathReal);
}

function isA11yTestModeEnabled(): bool
{
    $value = getenv('LSAPP_A11Y_TEST_MODE');
    if ($value === false) {
        return false;
    }

    return in_array(strtolower(trim((string)$value)), ['1', 'true', 'yes', 'on'], true);
}

function seedA11yWizardDraft(array $draft, array $course): array
{
    if (!empty($draft['category']) && !empty($draft['scope']) && !empty($draft['description'])) {
        return $draft;
    }

    $draft['courseid'] = $draft['courseid'] ?? ($course['course_id'] ?? '');
    $draft['category'] = $draft['category'] ?? 'Content Update';
    $draft['scope'] = $draft['scope'] ?? 'Moderate';
    $draft['urgent'] = $draft['urgent'] ?? 0;
    $draft['description'] = $draft['description'] ?? 'Accessibility audit test draft for seeded change-request wizard coverage.';
    $draft['approval_status'] = $draft['approval_status'] ?? 'Not Required';
    $draft['crm_ticket_reference'] = $draft['crm_ticket_reference'] ?? '';
    $draft['assign_to'] = $draft['assign_to'] ?? '';
    $draft['hyperlinks'] = $draft['hyperlinks'] ?? [];
    $draft['descriptions'] = $draft['descriptions'] ?? [];
    $draft['temp_files'] = $draft['temp_files'] ?? [];
    $draft['final_comment'] = $draft['final_comment'] ?? 'Seeded draft used by automated accessibility audits.';

    return $draft;
}

// ── Course validation ────────────────────────────────────────────────

$courseid = $_GET['courseid'] ?? $_POST['courseid'] ?? '';
if (!$courseid) {
    $_SESSION['error'] = 'Please select a course before creating a change request.';
    header('Location: index.php');
    exit;
}

$cnStmt = $db->prepare("SELECT course_id, course_name, status, delivery_method_id, alchemer FROM courses WHERE course_id = ?");
$cnStmt->execute([$courseid]);
$course = $cnStmt->fetch();
if (!$course) {
    $_SESSION['error'] = 'Course not found.';
    header('Location: index.php');
    exit;
}
$courseName = $course['course_name'];

// "Is it a Moodle course?" is now a courses_hosting_platforms link to the
// hosting platform whose slug = 'moodle' (the scalar courses.hosting_platform
// column was replaced by a MULTI-select junction). Resolve it once here so
// categoryDisabledReason() can gate the 'New Moodle Cohort' category.
$moodleStmt = $db->prepare("
    SELECT 1
    FROM courses_hosting_platforms j
    JOIN hosting_platforms hp ON hp.id = j.hosting_platform_id
    WHERE j.course_id = ? AND hp.slug = 'moodle'
    LIMIT 1
");
$moodleStmt->execute([$courseid]);
$course['is_moodle'] = $moodleStmt->fetchColumn() !== false;

/**
 * Returns null if the category applies to this course, or a reason string
 * explaining why it does not. Reasons are shown in the disabled UI.
 */
function categoryDisabledReason(string $category, array $course): ?string
{
    $isActive = ($course['status'] ?? '') === 'Active';
    $isMoodle = !empty($course['is_moodle']);
    $isCuratedPathway = (int)($course['delivery_method_id'] ?? 0) === 4;
    $hasSurvey = trim((string)($course['chefs_form_id'] ?? '')) !== '';

    return match ($category) {
        'Open Course'             => $isActive ? 'This course is already Active.' : null,
        'Close Course'            => !$isActive ? 'This course is not currently Active.' : null,
        'New Moodle Cohort'       => !$isMoodle ? 'This course is not a Moodle course.' : null,
        'Curated Pathway Update'  => !$isCuratedPathway ? 'Delivery method is not Curated Pathway.' : null,
        'Survey Request'          => $hasSurvey ? 'A survey ID is already on file for this course.' : null,
        default                   => null,
    };
}

// ── Cancel handler ───────────────────────────────────────────────────

if (($_GET['action'] ?? '') === 'cancel') {
    // Clean up temp files
    $draft = $_SESSION['change_request_draft'] ?? [];
    if (!empty($draft['temp_files'])) {
        $tempDir = sys_get_temp_dir() . '/lsapp_change_uploads_' . session_id();
        foreach ($draft['temp_files'] as $f) {
            $tmpName = (string)($f['tmp_name'] ?? '');
            if ($tmpName !== '') {
                deleteDraftTempFile($tmpName);
            }
        }
        @rmdir($tempDir);
    }
    unset($_SESSION['change_request_draft']);
    header('Location: ' . APP_BASE_PATH . '/course.php?id=' . urlencode($courseid));
    exit;
}

// ── Step definitions ─────────────────────────────────────────────────

$steps = [
    1 => 'Category',
    2 => 'Scope',
    3 => 'Describe',
    4 => 'Approval',
    5 => 'Assignment',
    6 => 'Links & Files',
    7 => 'Directions',
    8 => 'Review',
];

// Initialize draft if not present or if courseid changed
$draft = $_SESSION['change_request_draft'] ?? [];
if (empty($draft) || ($draft['courseid'] ?? '') !== $courseid) {
    $draft = ['courseid' => $courseid];
    $_SESSION['change_request_draft'] = $draft;
}

// ── POST handler — store current step data, redirect to next ─────────

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();
    $currentStep = (int)($_POST['current_step'] ?? 1);

    switch ($currentStep) {
        case 1:
            $category = $_POST['category'] ?? '';
            // Validate category exists and is active
            $catStmt = $db->prepare("SELECT id FROM courses_changes_categories WHERE category = ? AND active = 1");
            $catStmt->execute([$category]);
            if (!$catStmt->fetch()) {
                $_SESSION['error'] = 'Please select a valid category.';
                header('Location: create.php?courseid=' . urlencode($courseid) . '&step=1'); // nosemgrep: php.lang.security.injection.tainted-sql-string.tainted-sql-string
                exit;
            }
            $disabledReason = categoryDisabledReason($category, $course);
            if ($disabledReason !== null) {
                $_SESSION['error'] = 'That category is not applicable: ' . $disabledReason;
                header('Location: create.php?courseid=' . urlencode($courseid) . '&step=1'); // nosemgrep: php.lang.security.injection.tainted-sql-string.tainted-sql-string
                exit;
            }
            $draft['category'] = $category;
            break;

        case 2:
            $scope = $_POST['scope'] ?? '';
            if (!in_array($scope, ['Minor', 'Moderate', 'Major', 'Unknown'], true)) {
                $_SESSION['error'] = 'Please select a scope.';
                header('Location: create.php?courseid=' . urlencode($courseid) . '&step=2'); // nosemgrep: php.lang.security.injection.tainted-sql-string.tainted-sql-string
                exit;
            }
            $draft['scope'] = $scope;
            $draft['urgent'] = isset($_POST['urgent']) ? 1 : 0;
            break;

        case 3:
            $description = $_POST['description'] ?? '';
            if (mb_strlen(trim($description)) < 10) {
                $_SESSION['error'] = 'Please provide a description (at least 10 characters).';
                header('Location: create.php?courseid=' . urlencode($courseid) . '&step=3'); // nosemgrep: php.lang.security.injection.tainted-sql-string.tainted-sql-string
                exit;
            }
            $draft['description'] = $description;
            break;

        case 4:
            $draft['approval_status'] = $_POST['approval_status'] ?? 'Not Required';
            $draft['crm_ticket_reference'] = trim($_POST['crm_ticket_reference'] ?? '');
            break;

        case 5:
            $draft['assign_to'] = trim($_POST['assign_to'] ?? '');
            break;

        case 6:
            // Links
            $draft['hyperlinks'] = $_POST['hyperlinks'] ?? [];
            $draft['descriptions'] = $_POST['descriptions'] ?? [];

            // File uploads — validate NOW, then store in temp dir.
            //
            // This used to accept anything and list it as attached, leaving the
            // real check to the final submit at step 8 — which threw inside the
            // open transaction and discarded the whole draft. Rejecting here
            // costs the user one file, not seven steps of work (#440).
            if (!empty($_FILES['uploaded_files']['name'][0])) {
                $tempDir = sys_get_temp_dir() . '/lsapp_change_uploads_' . session_id();
                if (!is_dir($tempDir)) {
                    mkdir($tempDir, 0700, true);
                }
                $existingFiles = $draft['temp_files'] ?? [];
                $rejected = [];
                foreach ($_FILES['uploaded_files']['name'] as $i => $name) {
                    if ($_FILES['uploaded_files']['error'][$i] !== UPLOAD_ERR_OK) {
                        continue;
                    }
                    $uploadedTmp = $_FILES['uploaded_files']['tmp_name'][$i];
                    $size = (int)($_FILES['uploaded_files']['size'][$i] ?? 0);

                    try {
                        $extension = assertChangeFileAcceptable($name, $uploadedTmp, $size);
                    } catch (InvalidArgumentException $e) {
                        $rejected[] = $e->getMessage();
                        continue;
                    }

                    // Never build the temp path from the client's filename —
                    // two uploads called "image.png" would clobber each other,
                    // and the name is attacker-controlled.
                    $tempPath = $tempDir . '/' . bin2hex(random_bytes(8)) . '.' . $extension;
                    if (!move_uploaded_file($uploadedTmp, $tempPath)) {
                        $rejected[] = '"' . changeFileSafeName($name) . '" could not be saved.';
                        continue;
                    }

                    $existingFiles[] = [
                        'name' => changeFileSafeName($name),
                        'tmp_name' => $tempPath,
                        'size' => $size,
                        'type' => $_FILES['uploaded_files']['type'][$i],
                    ];
                }
                $draft['temp_files'] = $existingFiles;

                if ($rejected) {
                    $_SESSION['error'] = implode(' ', $rejected);
                    $_SESSION['change_request_draft'] = $draft;
                    header('Location: create.php?courseid=' . urlencode($courseid) . '&step=6'); // nosemgrep: php.lang.security.injection.tainted-sql-string.tainted-sql-string
                    exit;
                }
            }

            // Handle file removals. changeWizardRemovalIndex() exists because
            // this is where #446 lived: the button posts the file's array
            // index, so the first file posts "0", and the old !empty() test
            // read that as "no removal" and fell through to the advance-a-step
            // redirect at the bottom.
            $removeIndex = changeWizardRemovalIndex($_POST);
            if ($removeIndex !== null) {
                $tempFiles = $draft['temp_files'] ?? [];
                if (isset($tempFiles[$removeIndex])) {
                    $tmpName = (string)($tempFiles[$removeIndex]['tmp_name'] ?? '');
                    if ($tmpName !== '') {
                        deleteDraftTempFile($tmpName);
                    }
                    array_splice($tempFiles, $removeIndex, 1);
                    $draft['temp_files'] = $tempFiles;
                }
                // Stay on step 6 for removals
                $_SESSION['change_request_draft'] = $draft;
                header('Location: create.php?courseid=' . urlencode($courseid) . '&step=6'); // nosemgrep: php.lang.security.injection.tainted-sql-string.tainted-sql-string
                exit;
            }
            break;

        case 7:
            $draft['initial_comment'] = $_POST['initial_comment'] ?? '';
            break;
    }

    $_SESSION['change_request_draft'] = $draft;

    // Redirect to next step (or stay if step 8 — that posts to controller)
    $nextStep = min($currentStep + 1, 8);
    header('Location: create.php?courseid=' . urlencode($courseid) . '&step=' . $nextStep); // nosemgrep: php.lang.security.injection.tainted-sql-string.tainted-sql-string
    exit;
}

// ── GET handler — determine step, validate guard, render ─────────────

$step = max(1, min(8, (int)($_GET['step'] ?? 1)));

if (
    $step > 1
    && isA11yTestModeEnabled()
    && (($_GET['a11y_seed'] ?? '') === '1')
) {
    $draft = seedA11yWizardDraft($draft, $course);
    $_SESSION['change_request_draft'] = $draft;
}

// Step guard: ensure prerequisites are met
$requiredForStep = [
    2 => ['category'],
    3 => ['category', 'scope'],
    4 => ['category', 'scope', 'description'],
    5 => ['category', 'scope', 'description'],
    6 => ['category', 'scope', 'description'],
    7 => ['category', 'scope', 'description'],
    8 => ['category', 'scope', 'description'],
];

if (isset($requiredForStep[$step])) {
    foreach ($requiredForStep[$step] as $field) {
        if (empty($draft[$field])) {
            header('Location: create.php?courseid=' . urlencode($courseid) . '&step=1'); // nosemgrep: php.lang.security.injection.tainted-sql-string.tainted-sql-string
            exit;
        }
    }
}

// Load categories for step 1
$categoriesData = [];
if ($step === 1 || $step === 8) {
    $catStmt = $db->prepare("
        SELECT id, category, summary, guidance
        FROM courses_changes_categories
        WHERE active = 1
        ORDER BY sort_order, category
    ");
    $catStmt->execute();
    $categoriesData = $catStmt->fetchAll();
}

// Resolve notification recipients for step 8
$allRecipients = [];
$recipientNames = [];
$recipientGroups = [];
$notificationPreview = [];
if ($step === 8) {
    require_once __DIR__ . '/../includes/email_service.php';
    repairDefaultEmailTemplates($db);

    $authenticatedUser = getAuthenticatedUser();
    $creatorData = getUserData($authenticatedUser);
    $creatorEmail = $creatorData['email'] ?? '';
    $creatorName = $creatorData ? displayName($creatorData) : ($authenticatedUser ?: 'System');

    // Assignee email. The draft carries a people.id from the picker
    // (resolvePersonId also accepts a legacy idir). (#108)
    $assigneeEmail = '';
    $assigneeName = '';
    $assigneeId = resolvePersonId($db, (string)($draft['assign_to'] ?? ''));
    if ($assigneeId) {
        $aStmt = $db->prepare("SELECT name, email FROM people WHERE id = ?");
        $aStmt->execute([$assigneeId]);
        $assigneeRow = $aStmt->fetch();
        if ($assigneeRow) {
            $assigneeName = $assigneeRow['name'];
            $assigneeEmail = $assigneeRow['email'];
        }
    }

    $emailContext = [
        'changeid' => '(pending)',
        'course_name' => $courseName,
        'category' => $draft['category'] ?? '',
        'description_preview' => mb_substr(strip_tags($draft['description'] ?? ''), 0, 200),
        'scope' => $draft['scope'] ?? '',
        'creator_name' => $creatorName,
        'assignee_name' => $assigneeName ?: 'Unassigned',
        'assignment_status' => $assigneeName ? ('assigned to ' . $assigneeName) : 'currently unassigned',
        'submitter_email' => $creatorEmail,
    ];
    $notificationRecipients = $assigneeEmail ? [$assigneeEmail] : [];

    // Current course team members (ended_at IS NULL means still on the team)
    $teamStmt = $db->prepare("
        SELECT DISTINCT p.email FROM courses_people cp
        JOIN people p ON p.id = cp.person_id
        WHERE cp.course_id = ?
          AND cp.ended_at IS NULL
          AND p.email IS NOT NULL AND p.email != '' AND p.status = 'Active'
    ");
    $teamStmt->execute([$courseid]);
    $teamEmails = array_column($teamStmt->fetchAll(), 'email');
    $notificationRecipients = array_unique(array_merge($notificationRecipients, $teamEmails));

    // Urgent requests always notify directors of Employees and Leaders teams
    $urgentDirectorEmails = [];
    if (!empty($draft['urgent'])) {
        $dirStmt = $db->prepare("
            SELECT email FROM people
            WHERE role IN ('Employees', 'Leaders')
              AND director = 'Director'
              AND email IS NOT NULL AND email <> ''
              AND status = 'Active'
        ");
        $dirStmt->execute();
        $urgentDirectorEmails = array_column($dirStmt->fetchAll(), 'email');
        $notificationRecipients = array_unique(array_merge($notificationRecipients, $urgentDirectorEmails));
    }

    $assigneeRecipients = $assigneeEmail ? [$assigneeEmail] : [];
    $stakeholderRecipients = array_values(array_diff($notificationRecipients, $assigneeRecipients));

    // Template-based recipients — grouped by source for display
    // Groups: 'submitter' => [...], 'function:FunctionName' => [...], 'role:Steward' => [...]
    $recipientGroups = [];

    $eventRecipientMap = [
        'course.change.created' => $assigneeRecipients,
        'course.change.created.stakeholder' => $stakeholderRecipients,
    ];

    foreach ($eventRecipientMap as $eventTrigger => $dynamicRecipients) {
        $tplStmt = $db->prepare("SELECT * FROM email_templates WHERE event_trigger = ? AND is_active = 1");
        $tplStmt->execute([$eventTrigger]);
        foreach ($tplStmt->fetchAll() as $tpl) {
            $recipients = resolveRecipients($tpl, $emailContext, $dynamicRecipients);
            if (empty($recipients)) {
                continue;
            }

            $notificationPreview[] = [
                'slug' => $tpl['slug'],
                'name' => $tpl['name'],
                'recipients' => $recipients,
                'recipient_type' => $tpl['recipient_type'],
            ];

            switch ($tpl['recipient_type']) {
                case 'submitter':
                    $groupKey = 'submitter';
                    break;
                case 'function':
                    $funcName = 'Function';
                    if (!empty($tpl['recipient_function_id'])) {
                        $fnStmt = $db->prepare("SELECT name FROM functions WHERE id = ?");
                        $fnStmt->execute([$tpl['recipient_function_id']]);
                        $funcName = $fnStmt->fetchColumn() ?: 'Function';
                    }
                    $groupKey = 'function:' . $funcName;
                    break;
                case 'dynamic':
                    $groupKey = 'dynamic';
                    break;
                case 'superusers':
                    $groupKey = 'superusers';
                    break;
                default:
                    $groupKey = 'other';
            }

            foreach ($recipients as $email) {
                $recipientGroups[$groupKey][$email] = true;
            }
        }
    }

    // For dynamic recipients, resolve their course roles for display labels
    $courseRolesByEmail = [];
    if (!empty($notificationRecipients)) {
        // Look up course-people roles for this course
        $rolePlaceholders = implode(',', array_fill(0, count($notificationRecipients), '?'));
        $roleStmt = $db->prepare("
            SELECT p.email, cp.role
            FROM courses_people cp
            JOIN people p ON p.id = cp.person_id
            WHERE cp.course_id = ? AND cp.ended_at IS NULL
              AND p.email IN ($rolePlaceholders)
        ");
        $roleStmt->execute(array_merge([$courseid], $notificationRecipients));
        foreach ($roleStmt->fetchAll() as $row) {
            $courseRolesByEmail[$row['email']][] = ucfirst($row['role']);
        }
    }

    // Split dynamic group into sub-groups by role
    if (isset($recipientGroups['dynamic'])) {
        $dynamicEmails = array_keys($recipientGroups['dynamic']);
        unset($recipientGroups['dynamic']);

        // Urgent directors get their own locked group
        if ($urgentDirectorEmails) {
            foreach ($urgentDirectorEmails as $dirEmail) {
                if (in_array($dirEmail, $dynamicEmails, true)) {
                    $recipientGroups['locked:Directors (Urgent)'][$dirEmail] = true;
                    $dynamicEmails = array_diff($dynamicEmails, [$dirEmail]);
                }
            }
        }

        // Assignee gets their own group
        if ($assigneeEmail && in_array($assigneeEmail, $dynamicEmails, true)) {
            $recipientGroups['role:Assignee'][$assigneeEmail] = true;
            $dynamicEmails = array_diff($dynamicEmails, [$assigneeEmail]);
        }

        // Group remaining by their course role
        foreach ($dynamicEmails as $email) {
            $roles = $courseRolesByEmail[$email] ?? ['Team Member'];
            $roleLabel = implode(' / ', array_unique($roles));
            $recipientGroups['role:' . $roleLabel][$email] = true;
        }
    }

    // Order groups: submitter first, then role-based, then functions, then superusers
    $orderedGroups = [];
    if (isset($recipientGroups['submitter'])) {
        $orderedGroups['submitter'] = $recipientGroups['submitter'];
        unset($recipientGroups['submitter']);
    }
    // Locked groups (urgent directors — non-removable)
    foreach ($recipientGroups as $key => $emails) {
        if (str_starts_with($key, 'locked:')) {
            $orderedGroups[$key] = $emails;
        }
    }
    // Role-based groups (assignee, steward, dev, etc.)
    foreach ($recipientGroups as $key => $emails) {
        if (str_starts_with($key, 'role:')) {
            $orderedGroups[$key] = $emails;
        }
    }
    // Function-based groups
    foreach ($recipientGroups as $key => $emails) {
        if (str_starts_with($key, 'function:')) {
            $orderedGroups[$key] = $emails;
        }
    }
    // Everything else (superusers, other)
    foreach ($recipientGroups as $key => $emails) {
        if (!isset($orderedGroups[$key])) {
            $orderedGroups[$key] = $emails;
        }
    }
    $recipientGroups = $orderedGroups;

    // One checkbox per person, even when they belong to several notification groups.
    // Mandatory urgent recipients take precedence over optional groups.
    $uniqueGroups = [];
    $seenRecipients = [];
    foreach ([true, false] as $lockedPass) {
        foreach ($recipientGroups as $key => $emails) {
            if (str_starts_with($key, 'locked:') !== $lockedPass) {
                continue;
            }
            foreach (array_keys($emails) as $email) {
                $normalized = strtolower(trim($email));
                if (!isset($seenRecipients[$normalized])) {
                    $uniqueGroups[$key][$normalized] = true;
                    $seenRecipients[$normalized] = true;
                }
            }
        }
    }
    $recipientGroups = $uniqueGroups;

    // Collect all unique emails
    foreach ($recipientGroups as $emails) {
        foreach (array_keys($emails) as $email) {
            $allRecipients[$email] = true;
        }
    }
    $allRecipients = array_keys($allRecipients);

    // Look up display names
    if ($allRecipients) {
        $placeholders = implode(',', array_fill(0, count($allRecipients), '?'));
        $nameStmt = $db->prepare("SELECT email, name, preferred_name, last_name FROM people WHERE email IN ($placeholders)");
        $nameStmt->execute($allRecipients);
        foreach ($nameStmt->fetchAll() as $p) {
            $recipientNames[$p['email']] = displayName($p);
        }
    }
}

// Load selected category guidance for display
$selectedCategory = null;
if (!empty($draft['category'])) {
    foreach ($categoriesData as $cat) {
        if ($cat['category'] === $draft['category']) {
            $selectedCategory = $cat;
            break;
        }
    }
    // Load from DB if not in the cached list (steps 2-7 don't load categories)
    if (!$selectedCategory) {
        $scStmt = $db->prepare("SELECT * FROM courses_changes_categories WHERE category = ? AND active = 1");
        $scStmt->execute([$draft['category']]);
        $selectedCategory = $scStmt->fetch();
    }
}

// Current user for hidden fields
$authenticatedUser = $authenticatedUser ?? getAuthenticatedUser();
$userData = $userData ?? getUserData($authenticatedUser);
$currentUser = $userData ? ($userData['name'] ?? '') : ($authenticatedUser ?: 'System');

$page_title = 'Create Change Request — Step ' . (int)$step; // nosemgrep: tainted-sql-string
include __DIR__ . '/../includes/header.php';
?>
<link href="<?= $base ?>/assets/css/stepper.css" rel="stylesheet">

<div class="container-fluid mt-4">
    <div class="row justify-content-center">
        <div class="col-lg-8">

            <nav aria-label="breadcrumb" class="mb-3">
                <ol class="breadcrumb mb-0">
                    <li class="breadcrumb-item"><a href="index.php">Change Requests</a></li>
                    <li class="breadcrumb-item"><a href="<?= $base ?>/course.php?id=<?= htmlspecialchars(urlencode($courseid)) ?>"><?= htmlspecialchars($courseName) ?></a></li>
                    <li class="breadcrumb-item active" aria-current="page"><?= htmlspecialchars($steps[$step]) ?></li>
                </ol>
            </nav>

            <!-- Course header -->
            <h1 class="mb-1"><?= htmlspecialchars($courseName) ?></h1>
            <p class="text-body-secondary mb-4">New Change Request</p>

            <!-- Stepper -->
            <nav aria-label="Wizard progress" class="stepper mb-4">
                <div class="stepper-mobile-label">Step <?= (int)$step ?> of 8: <?= htmlspecialchars($steps[$step]) ?></div>
                <ol class="stepper-list">
                    <?php foreach ($steps as $num => $label) : ?>
                        <li class="stepper-step <?= $num < (int)$step ? 'completed' : '' ?> <?= $num === (int)$step ? 'active' : '' ?>">
                            <span class="stepper-circle" aria-hidden="true"><?= $num < (int)$step ? '&#10003;' : (int)$num ?></span>
                            <span class="stepper-label"><?= htmlspecialchars($label) ?></span>
                        </li>
                    <?php endforeach; ?>
                </ol>
            </nav>

            <?php if (!empty($_SESSION['error'])) : ?>
                <div class="alert alert-danger"><?= htmlspecialchars($_SESSION['error']) ?></div>
                <?php unset($_SESSION['error']); ?>
            <?php endif; ?>

            <?php if (!empty($_SESSION['success'])) : ?>
                <div class="alert alert-success"><?= htmlspecialchars($_SESSION['success']) ?></div>
                <?php unset($_SESSION['success']); ?>
            <?php endif; ?>

            <!-- ═══════════════════════════════════════════════════════════ -->
            <!-- STEP 1: CATEGORY                                           -->
            <!-- ═══════════════════════════════════════════════════════════ -->
            <?php if ($step === 1) : ?>
                <div class="card">
                    <div class="card-header">
                        <h2 class="h5 mb-0">What type of change do you need?</h2>
                    </div>
                    <div class="card-body">
                        <p class="text-body-secondary">Choose the category that best describes your request. Each category has specific guidance to help you provide the right information. Expand any category to read the full guidance before deciding.</p>

                        <?php foreach ($categoriesData as $cat) :
                            $disabledReason = categoryDisabledReason($cat['category'], $course);
                            $isDisabled = $disabledReason !== null;
                            ?>
                            <form method="post" class="mb-3">
                                <input type="hidden" name="courseid" value="<?= htmlspecialchars($courseid) ?>">
                                <input type="hidden" name="current_step" value="1">
                                <input type="hidden" name="category" value="<?= htmlspecialchars($cat['category']) ?>">
                                <?= csrfField() ?>

                                <div class="card <?= ($draft['category'] ?? '') === $cat['category'] ? 'border-primary' : '' ?> <?= $isDisabled ? 'opacity-75 bg-body-tertiary' : '' ?>">
                                    <div class="card-body">
                                        <div class="d-flex justify-content-between align-items-start">
                                            <div class="flex-grow-1">
                                                <h3 class="h6 mb-1">
                                                    <?= htmlspecialchars($cat['category']) ?>
                                                    <?php if ($isDisabled) : ?>
                                                        <span class="badge bg-secondary-subtle text-secondary-emphasis ms-1">Not applicable</span>
                                                    <?php endif; ?>
                                                </h3>
                                                <?php if ($isDisabled) : ?>
                                                    <p class="text-body-secondary mb-0 small fst-italic"><?= htmlspecialchars($disabledReason) ?></p>
                                                <?php elseif ($cat['summary']) : ?>
                                                    <p class="text-body-secondary mb-0 small"><?= htmlspecialchars($cat['summary']) ?></p>
                                                <?php endif; ?>
                                            </div>
                                            <button type="submit" class="btn btn-primary btn-sm ms-3 flex-shrink-0" <?= $isDisabled ? 'disabled' : '' ?>>Select</button>
                                        </div>
                                        <?php if ($cat['guidance']) : ?>
                                            <details class="mt-2">
                                                <summary class="small">View full guidance</summary>
                                                <div class="mt-2 p-3 bg-body-tertiary rounded small">
                                                    <?= $parsedown->text($cat['guidance']) ?>
                                                </div>
                                            </details>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </form>
                        <?php endforeach; ?>

                        <div class="d-flex gap-2 mt-3">
                            <a href="create.php?courseid=<?= urlencode($courseid) ?>&action=cancel" class="btn btn-outline-secondary">Cancel</a>
                        </div>
                    </div>
                </div>


            <!-- ═══════════════════════════════════════════════════════════ -->
            <!-- STEP 2: SCOPE & URGENCY                                    -->
            <!-- ═══════════════════════════════════════════════════════════ -->
            <?php elseif ($step === 2) : ?>
                <div class="card">
                    <div class="card-header">
                        <h2 class="h5 mb-0">How large is this change?</h2>
                    </div>
                    <div class="card-body">
                        <p class="text-body-secondary">Estimating the scope helps the team prioritize and plan. Choose the option that best describes the expected effort. If you're unsure, choose "Unknown" and the team will assess it.</p>

                        <form method="post">
                            <input type="hidden" name="courseid" value="<?= htmlspecialchars($courseid) ?>">
                            <input type="hidden" name="current_step" value="2">
                            <?= csrfField() ?>

                            <div class="mb-4">
                                <label for="scope" class="form-label fw-semibold">Scope <span class="text-danger">*</span></label>
                                <select class="form-select" id="scope" name="scope" required>
                                    <option value="">Choose a scope...</option>
                                    <option value="Minor" <?= ($draft['scope'] ?? '') === 'Minor' ? 'selected' : '' ?>>Minor</option>
                                    <option value="Moderate" <?= ($draft['scope'] ?? '') === 'Moderate' ? 'selected' : '' ?>>Moderate</option>
                                    <option value="Major" <?= ($draft['scope'] ?? '') === 'Major' ? 'selected' : '' ?>>Major</option>
                                    <option value="Unknown" <?= ($draft['scope'] ?? '') === 'Unknown' ? 'selected' : '' ?>>Unknown</option>
                                </select>

                                <div class="mt-3">
                                    <dl class="row mb-0 small">
                                        <dt class="col-sm-3"><span class="badge bg-success-subtle text-success-emphasis">Minor</span></dt>
                                        <dd class="col-sm-9">Less than half a day of developer work. Typos, small text fixes, link updates, simple image swaps.</dd>

                                        <dt class="col-sm-3"><span class="badge bg-warning-subtle text-warning-emphasis">Moderate</span></dt>
                                        <dd class="col-sm-9">Half a day to one full day. Content reorganization, survey updates, adding new sections, multi-page changes.</dd>

                                        <dt class="col-sm-3"><span class="badge bg-danger-subtle text-danger-emphasis">Major</span></dt>
                                        <dd class="col-sm-9">More than one day. Overhauls, video creation, extensive consultation, new course development, structural redesign.</dd>

                                        <dt class="col-sm-3"><span class="badge bg-secondary-subtle text-body-emphasis">Unknown</span></dt>
                                        <dd class="col-sm-9 mb-0">You're not sure how large the change is. The team will assess the scope after reviewing the request.</dd>
                                    </dl>
                                </div>
                            </div>

                            <div class="mb-4">
                                <div class="alert alert-warning-subtle border-warning-subtle">
                                    <div class="form-check mb-0">
                                        <input type="checkbox" id="urgent" name="urgent" class="form-check-input" value="1"
                                            <?= !empty($draft['urgent']) ? 'checked' : '' ?>>
                                        <label for="urgent" class="form-check-label fw-semibold">This change is urgent</label>
                                    </div>
                                    <p class="small text-body-secondary mb-0 mt-1">Only mark as urgent if there is a regulatory, legal, or executive deadline within 5 business days. Urgent requests are flagged for immediate review and will automatically notify the directors of Corp Learning All Employees and Corp Learning People Leaders.</p>
                                </div>
                            </div>

                            <div class="d-flex gap-2">
                                <button type="submit" class="btn btn-primary">Continue</button>
                                <a href="create.php?courseid=<?= urlencode($courseid) ?>&step=1" class="btn btn-outline-secondary">Back</a>
                                <a href="create.php?courseid=<?= urlencode($courseid) ?>&action=cancel" class="btn btn-outline-secondary ms-auto">Cancel</a>
                            </div>
                        </form>
                    </div>
                </div>


            <!-- ═══════════════════════════════════════════════════════════ -->
            <!-- STEP 3: DESCRIBE                                           -->
            <!-- ═══════════════════════════════════════════════════════════ -->
            <?php elseif ($step === 3) : ?>
                <div class="card">
                    <div class="card-header">
                        <h2 class="h5 mb-0">Describe the change</h2>
                    </div>
                    <div class="card-body">
                        <p class="text-body-secondary">Provide a clear, detailed description of what needs to change and why. The more context you include, the faster the team can act on your request.</p>

                        <?php if ($selectedCategory && $selectedCategory['guidance']) : ?>
                            <details class="mb-3">
                                <summary class="small fw-semibold">Guidance for "<?= htmlspecialchars($selectedCategory['category']) ?>" requests</summary>
                                <div class="mt-2 p-3 bg-body-tertiary rounded small">
                                    <?= $parsedown->text($selectedCategory['guidance']) ?>
                                </div>
                            </details>
                        <?php endif; ?>

                        <form method="post">
                            <input type="hidden" name="courseid" value="<?= htmlspecialchars($courseid) ?>">
                            <input type="hidden" name="current_step" value="3">
                            <?= csrfField() ?>

                            <div class="mb-3">
                                <label for="description" class="form-label fw-semibold">Description <span class="text-danger">*</span></label>
                                <textarea class="form-control" id="description" name="description" rows="8" data-easymde
                                    placeholder="What needs to change? Why? Include specific page or section references if applicable."><?= htmlspecialchars($draft['description'] ?? '') ?></textarea>
                                <div class="form-text">Markdown formatting is supported. Consider including: what exactly needs to change, which page or section, why the change is needed, and any reference materials.</div>
                            </div>

                            <div class="d-flex gap-2">
                                <button type="submit" class="btn btn-primary">Continue</button>
                                <a href="create.php?courseid=<?= urlencode($courseid) ?>&step=2" class="btn btn-outline-secondary">Back</a>
                                <a href="create.php?courseid=<?= urlencode($courseid) ?>&action=cancel" class="btn btn-outline-secondary ms-auto">Cancel</a>
                            </div>
                        </form>
                    </div>
                </div>


            <!-- ═══════════════════════════════════════════════════════════ -->
            <!-- STEP 4: APPROVAL                                           -->
            <!-- ═══════════════════════════════════════════════════════════ -->
            <?php elseif ($step === 4) : ?>
                <div class="card">
                    <div class="card-header">
                        <h2 class="h5 mb-0">Approval and references</h2>
                    </div>
                    <div class="card-body">
                        <p class="text-body-secondary">Some changes require leadership approval before work begins. If your change originated from a support ticket, link it here for traceability.</p>

                        <form method="post">
                            <input type="hidden" name="courseid" value="<?= htmlspecialchars($courseid) ?>">
                            <input type="hidden" name="current_step" value="4">
                            <?= csrfField() ?>

                            <div class="mb-4">
                                <label for="approval_status" class="form-label fw-semibold">Approval Status</label>
                                <select class="form-select" id="approval_status" name="approval_status">
                                    <?php
                                    // value => [label, description]. 'Pending' is stored
                                    // (matches the courses_changes CHECK constraint and
                                    // legacy data) but labelled "Pending Approval".
                                    $approvalOptions = [
                                        'Not Required' => ['Not Required', 'No approval needed — the change is within standard operating scope.'],
                                        'Pending' => ['Pending Approval', 'Leadership approval is needed before work can begin.'],
                                        'Approved' => ['Approved', 'This change has already been approved by leadership.'],
                                        'On Hold' => ['On Hold', 'Work is paused until further notice.'],
                                        'Denied' => ['Denied', 'This change has been reviewed and will not proceed.'],
                                    ];
                                    foreach ($approvalOptions as $value => [$label, $desc]) : ?>
                                        <option value="<?= htmlspecialchars($value) ?>"
                                            <?= ($draft['approval_status'] ?? 'Not Required') === $value ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($label) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <div class="mt-3">
                                    <dl class="row mb-0 small">
                                        <?php foreach ($approvalOptions as $value => [$label, $desc]) : ?>
                                            <dt class="col-sm-4"><?= htmlspecialchars($label) ?></dt>
                                            <dd class="col-sm-8"><?= htmlspecialchars($desc) ?></dd>
                                        <?php endforeach; ?>
                                    </dl>
                                </div>
                            </div>

                            <div class="mb-4">
                                <label for="crm_ticket_reference" class="form-label fw-semibold">CRM Ticket / Resource Review Reference</label>
                                <input type="text" class="form-control" id="crm_ticket_reference" name="crm_ticket_reference"
                                       value="<?= htmlspecialchars($draft['crm_ticket_reference'] ?? '') ?>"
                                       placeholder="e.g. INC0012345">
                                <div class="form-text">If this request originated from a CRM support ticket or resource review, enter the reference number here.</div>
                            </div>

                            <div class="d-flex gap-2">
                                <button type="submit" class="btn btn-primary">Continue</button>
                                <a href="create.php?courseid=<?= urlencode($courseid) ?>&step=3" class="btn btn-outline-secondary">Back</a>
                                <a href="create.php?courseid=<?= urlencode($courseid) ?>&action=cancel" class="btn btn-outline-secondary ms-auto">Cancel</a>
                            </div>
                        </form>
                    </div>
                </div>


            <!-- ═══════════════════════════════════════════════════════════ -->
            <!-- STEP 5: ASSIGNMENT                                         -->
            <!-- ═══════════════════════════════════════════════════════════ -->
            <?php elseif ($step === 5) : ?>
                <div class="card">
                    <div class="card-header">
                        <h2 class="h5 mb-0">Assignment</h2>
                    </div>
                    <div class="card-body">
                        <div class="alert bg-info-subtle border-info-subtle mb-4">
                            <strong>Assignment is a group effort.</strong>
                            <p class="mb-0 mt-1">After your request is submitted, the team reviews incoming requests and determines who is best suited to work on each one. You're welcome to suggest someone below, but in most cases it's best to leave this blank and let the team decide.</p>
                        </div>

                        <form method="post">
                            <input type="hidden" name="courseid" value="<?= htmlspecialchars($courseid) ?>">
                            <input type="hidden" name="current_step" value="5">
                            <?= csrfField() ?>

                            <div class="mb-4">
                                <?= peoplePickerField($db, [
                                    'name' => 'assign_to',
                                    'scope' => 'active',
                                    'label' => 'Assign To (optional)',
                                    'placeholder' => 'Type a name or IDIR…',
                                    'selected' => resolvePersonId($db, (string)($draft['assign_to'] ?? '')) ?? '',
                                    'auto_submit' => false,
                                    'show_submit' => false,
                                ]) ?>
                                <div class="form-text">Suggest a specific person if you know who should handle this request. Otherwise, leave blank and the team will decide.</div>
                            </div>

                            <div class="d-flex gap-2">
                                <button type="submit" class="btn btn-primary">Continue</button>
                                <a href="create.php?courseid=<?= urlencode($courseid) ?>&step=4" class="btn btn-outline-secondary">Back</a>
                                <a href="create.php?courseid=<?= urlencode($courseid) ?>&action=cancel" class="btn btn-outline-secondary ms-auto">Cancel</a>
                            </div>
                        </form>
                    </div>
                </div>


            <!-- ═══════════════════════════════════════════════════════════ -->
            <!-- STEP 6: LINKS & FILES                                      -->
            <!-- ═══════════════════════════════════════════════════════════ -->
            <?php elseif ($step === 6) : ?>
                <div class="card">
                    <div class="card-header">
                        <h2 class="h5 mb-0">Supporting materials</h2>
                    </div>
                    <div class="card-body">
                        <p class="text-body-secondary">Attach any links or files that support your request — reference pages, screenshots, documents, or examples. These help the team understand the change quickly.</p>

                        <form method="post" enctype="multipart/form-data">
                            <input type="hidden" name="courseid" value="<?= htmlspecialchars($courseid) ?>">
                            <input type="hidden" name="current_step" value="6">
                            <?= csrfField() ?>

                            <!-- Links -->
                            <div class="mb-4">
                                <label class="form-label fw-semibold">Hyperlinks</label>
                                <div id="links-container">
                                    <?php
                                    $links = $draft['hyperlinks'] ?? [''];
                                    $descs = $draft['descriptions'] ?? [''];
                                    // Ensure at least one empty row
                                    if (empty($links)) {
                                        $links = [''];
                                        $descs = [''];
                                    }
                                    foreach ($links as $i => $link) : ?>
                                        <div class="link-group mb-2">
                                            <div class="row">
                                                <div class="col-md-6">
                                                    <input type="url" class="form-control" name="hyperlinks[]" aria-label="Link URL"
                                                           value="<?= htmlspecialchars($link) ?>" placeholder="https://example.com">
                                                </div>
                                                <div class="col-md-6">
                                                    <div class="input-group">
                                                        <input type="text" class="form-control" name="descriptions[]" aria-label="Link description"
                                                               value="<?= htmlspecialchars($descs[$i] ?? '') ?>" placeholder="Link description">
                                                        <button type="button" class="btn btn-outline-danger" onclick="removeLink(this)">Remove</button>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                                <button type="button" class="btn btn-outline-primary btn-sm" onclick="addLink()">Add Another Link</button>
                            </div>

                            <!-- Already-uploaded files -->
                            <?php if (!empty($draft['temp_files'])) : ?>
                                <div class="mb-3">
                                    <label class="form-label fw-semibold">Uploaded files</label>
                                    <ul class="list-group">
                                        <?php foreach ($draft['temp_files'] as $i => $f) : ?>
                                            <li class="list-group-item d-flex justify-content-between align-items-center">
                                                <span><?= htmlspecialchars($f['name']) ?></span>
                                                <button type="submit" name="remove_file" value="<?= $i ?>" class="btn btn-sm btn-outline-danger">Remove</button>
                                            </li>
                                        <?php endforeach; ?>
                                    </ul>
                                </div>
                            <?php endif; ?>

                            <!-- New file uploads -->
                            <div class="mb-4">
                                <label for="uploaded_files" class="form-label fw-semibold">Upload files</label>
                                <input type="file" class="form-control" id="uploaded_files" name="uploaded_files[]" multiple>
                                <div class="form-text">Screenshots, documents, spreadsheets, saved emails, etc. <?= htmlspecialchars(changeFileTypeHint()) ?></div>
                            </div>

                            <div class="d-flex gap-2">
                                <button type="submit" class="btn btn-primary">Continue</button>
                                <a href="create.php?courseid=<?= urlencode($courseid) ?>&step=5" class="btn btn-outline-secondary">Back</a>
                                <a href="create.php?courseid=<?= urlencode($courseid) ?>&action=cancel" class="btn btn-outline-secondary ms-auto">Cancel</a>
                            </div>
                        </form>
                    </div>
                </div>

                <!-- JavaScript required for dynamic link add/remove in the form -->
                <script>
                function addLink() {
                    var container = document.getElementById('links-container');
                    var linkGroup = document.createElement('div');
                    linkGroup.className = 'link-group mb-2';
                    linkGroup.innerHTML = '<div class="row"><div class="col-md-6"><input type="url" class="form-control" name="hyperlinks[]" aria-label="Link URL" placeholder="https://example.com"></div><div class="col-md-6"><div class="input-group"><input type="text" class="form-control" name="descriptions[]" aria-label="Link description" placeholder="Link description"><button type="button" class="btn btn-outline-danger" onclick="removeLink(this)">Remove</button></div></div></div>';
                    container.appendChild(linkGroup);
                }
                function removeLink(button) {
                    button.closest('.link-group').remove();
                }
                </script>


            <!-- ═══════════════════════════════════════════════════════════ -->
            <!-- STEP 7: FINAL DIRECTIONS                                   -->
            <!-- ═══════════════════════════════════════════════════════════ -->
            <?php elseif ($step === 7) : ?>
                <div class="card">
                    <div class="card-header">
                        <h2 class="h5 mb-0">Final directions</h2>
                    </div>
                    <div class="card-body">
                        <p class="text-body-secondary">Use this space to add any additional context, instructions, or notes for the team. This will be recorded as the first comment on your request.</p>

                        <form method="post">
                            <input type="hidden" name="courseid" value="<?= htmlspecialchars($courseid) ?>">
                            <input type="hidden" name="current_step" value="7">
                            <?= csrfField() ?>

                            <div class="mb-4">
                                <label for="initial_comment" class="form-label fw-semibold">First Comment <span class="text-body-secondary fw-normal">(optional)</span></label>
                                <textarea class="form-control" id="initial_comment" name="initial_comment" rows="5"
                                    placeholder="Any additional context, deadlines, or instructions for the team..."><?= htmlspecialchars($draft['initial_comment'] ?? '') ?></textarea>
                                <div class="form-text">This is optional. You can always add more comments after the request is created.</div>
                            </div>

                            <div class="d-flex gap-2">
                                <button type="submit" class="btn btn-primary">Continue to Review</button>
                                <a href="create.php?courseid=<?= urlencode($courseid) ?>&step=6" class="btn btn-outline-secondary">Back</a>
                                <a href="create.php?courseid=<?= urlencode($courseid) ?>&action=cancel" class="btn btn-outline-secondary ms-auto">Cancel</a>
                            </div>
                        </form>
                    </div>
                </div>


            <!-- ═══════════════════════════════════════════════════════════ -->
            <!-- STEP 8: REVIEW & NOTIFY                                    -->
            <!-- ═══════════════════════════════════════════════════════════ -->
            <?php elseif ($step === 8) : ?>
                <!-- Request Summary -->
                <div class="card mb-4">
                    <div class="card-header">
                        <h2 class="h5 mb-0">Review your request</h2>
                    </div>
                    <div class="card-body">
                        <p class="text-body-secondary">Please review the details below before submitting. You can go back to any step to make changes.</p>

                        <dl class="row mb-0">
                            <dt class="col-sm-3">Category</dt>
                            <dd class="col-sm-9">
                                <span class="badge text-bg-primary"><?= htmlspecialchars($draft['category'] ?? '') ?></span>
                                <a href="create.php?courseid=<?= urlencode($courseid) ?>&step=1" class="small ms-2">Change</a>
                            </dd>

                            <dt class="col-sm-3">Scope</dt>
                            <dd class="col-sm-9">
                                <?= htmlspecialchars($draft['scope'] ?? '') ?>
                                <?php if (!empty($draft['urgent'])) : ?>
                                    <span class="badge text-bg-danger ms-1">Urgent</span>
                                <?php endif; ?>
                                <a href="create.php?courseid=<?= urlencode($courseid) ?>&step=2" class="small ms-2">Change</a>
                            </dd>

                            <dt class="col-sm-3">Description</dt>
                            <dd class="col-sm-9">
                                <div class="p-2 bg-body-tertiary rounded small mb-1">
                                    <?= nl2br(htmlspecialchars(mb_substr($draft['description'] ?? '', 0, 500))) ?>
                                    <?= mb_strlen($draft['description'] ?? '') > 500 ? '...' : '' ?>
                                </div>
                                <a href="create.php?courseid=<?= urlencode($courseid) ?>&step=3" class="small">Edit</a>
                            </dd>

                            <dt class="col-sm-3">Approval</dt>
                            <dd class="col-sm-9">
                                <?= htmlspecialchars($draft['approval_status'] ?? 'Not Required') ?>
                                <?php if (!empty($draft['crm_ticket_reference'])) : ?>
                                    <span class="text-body-secondary ms-2">CRM: <?= htmlspecialchars($draft['crm_ticket_reference']) ?></span>
                                <?php endif; ?>
                                <a href="create.php?courseid=<?= urlencode($courseid) ?>&step=4" class="small ms-2">Change</a>
                            </dd>

                            <dt class="col-sm-3">Assigned To</dt>
                            <dd class="col-sm-9">
                                <?= !empty($assigneeName) ? htmlspecialchars($assigneeName) : '<span class="text-body-secondary">Unassigned</span>' ?>
                                <a href="create.php?courseid=<?= urlencode($courseid) ?>&step=5" class="small ms-2">Change</a>
                            </dd>

                            <?php
                            $validLinks = array_filter($draft['hyperlinks'] ?? [], fn($l) => trim($l) !== '');
                            $tempFileCount = count($draft['temp_files'] ?? []);
                            ?>
                            <?php if (!empty($validLinks) || $tempFileCount > 0) : ?>
                                <dt class="col-sm-3">Attachments</dt>
                                <dd class="col-sm-9">
                                    <?php if (!empty($validLinks)) : ?>
                                        <?= count($validLinks) ?> link(s)
                                    <?php endif; ?>
                                    <?php if ($tempFileCount > 0) : ?>
                                        <?= $tempFileCount ?> file(s)
                                    <?php endif; ?>
                                    <a href="create.php?courseid=<?= urlencode($courseid) ?>&step=6" class="small ms-2">Change</a>
                                </dd>
                            <?php endif; ?>

                            <?php if (!empty($draft['initial_comment'])) : ?>
                                <dt class="col-sm-3">First Comment</dt>
                                <dd class="col-sm-9">
                                    <?= nl2br(htmlspecialchars(mb_substr($draft['initial_comment'], 0, 200))) ?>
                                    <?= mb_strlen($draft['initial_comment']) > 200 ? '...' : '' ?>
                                    <a href="create.php?courseid=<?= urlencode($courseid) ?>&step=7" class="small ms-2">Edit</a>
                                </dd>
                            <?php endif; ?>
                        </dl>
                    </div>
                </div>

                <!-- Notification Preview & Submit -->
                <div class="card mb-4">
                    <div class="card-header">
                        <h2 class="h5 mb-0">Notifications</h2>
                    </div>
                    <div class="card-body">
                        <form action="controller.php" method="post" enctype="multipart/form-data">
                            <input type="hidden" name="action" value="create">
                            <input type="hidden" name="from_wizard" value="1">
                            <?= csrfField() ?>

                            <!-- Re-post all form data as hidden fields -->
                            <input type="hidden" name="courseid" value="<?= htmlspecialchars($courseid) ?>">
                            <input type="hidden" name="category" value="<?= htmlspecialchars($draft['category'] ?? '') ?>">
                            <input type="hidden" name="description" value="<?= htmlspecialchars($draft['description'] ?? '') ?>">
                            <input type="hidden" name="scope" value="<?= htmlspecialchars($draft['scope'] ?? '') ?>">
                            <?php if (!empty($draft['urgent'])) : ?>
                                <input type="hidden" name="urgent" value="1">
                            <?php endif; ?>
                            <input type="hidden" name="assign_to" value="<?= htmlspecialchars($draft['assign_to'] ?? '') ?>">
                            <input type="hidden" name="crm_ticket_reference" value="<?= htmlspecialchars($draft['crm_ticket_reference'] ?? '') ?>">
                            <input type="hidden" name="approval_status" value="<?= htmlspecialchars($draft['approval_status'] ?? 'Not Required') ?>">
                            <input type="hidden" name="initial_comment" value="<?= htmlspecialchars($draft['initial_comment'] ?? '') ?>">
                            <input type="hidden" name="changed_by" value="<?= htmlspecialchars($currentUser) ?>">

                            <!-- Re-post links -->
                            <?php foreach (($draft['hyperlinks'] ?? []) as $i => $link) : ?>
                                <input type="hidden" name="hyperlinks[]" value="<?= htmlspecialchars($link) ?>">
                                <input type="hidden" name="descriptions[]" value="<?= htmlspecialchars($draft['descriptions'][$i] ?? '') ?>">
                            <?php endforeach; ?>

                            <?php if (empty($allRecipients)) : ?>
                                <p class="text-body-secondary">No email notifications will be sent (no recipients resolved).</p>
                                <input type="hidden" name="skip_notifications" value="1">
                            <?php else : ?>
                                <p class="text-body-secondary mb-3">Each person receives one summary of this request's activity after about 10 minutes, or in their daily digest. Additional changes during those 10 minutes join the same summary. Uncheck anyone you don't want to notify, or skip notifications entirely.</p>

                                <?php foreach ($recipientGroups as $groupKey => $emails) :
                                    $emailList = array_keys($emails);
                                    $isSubmitter = $groupKey === 'submitter';

                                    // Determine display label and locked state
                                    $isLocked = str_starts_with($groupKey, 'locked:');
                                    if ($isSubmitter) {
                                        $groupLabel = 'Submitter';
                                    } elseif ($isLocked) {
                                        $groupLabel = substr($groupKey, 7);
                                    } elseif (str_starts_with($groupKey, 'function:')) {
                                        $groupLabel = substr($groupKey, 9);
                                    } elseif (str_starts_with($groupKey, 'role:')) {
                                        $groupLabel = substr($groupKey, 5);
                                    } elseif ($groupKey === 'superusers') {
                                        $groupLabel = 'Superadmins';
                                    } else {
                                        $groupLabel = $groupKey;
                                    }
                                    ?>

                                    <?php if ($isSubmitter || count($emailList) === 1) : ?>
                                    <!-- Single recipient — shown inline -->
                                    <div class="mb-3">
                                        <?php $email = $emailList[0]; ?>
                                        <?php if ($isLocked) : ?>
                                            <input type="hidden" name="notify_emails[]" value="<?= htmlspecialchars($email) ?>">
                                        <?php endif; ?>
                                        <div class="form-check">
                                            <input class="form-check-input" type="checkbox"
                                                   name="<?= $isLocked ? '' : 'notify_emails[]' ?>" value="<?= htmlspecialchars($email) ?>"
                                                   id="notify_<?= md5($email) ?>" checked <?= $isLocked ? 'disabled' : '' ?>>
                                            <label class="form-check-label" for="notify_<?= md5($email) ?>">
                                                <?php if (isset($recipientNames[$email])) : ?>
                                                    <strong><?= htmlspecialchars($recipientNames[$email]) ?></strong>
                                                <?php endif; ?>
                                                <span class="text-body-secondary">(<?= htmlspecialchars($email) ?>)</span>
                                                <?php if ($isLocked) : ?>
                                                    <span class="badge bg-danger-subtle text-danger-emphasis ms-1"><?= htmlspecialchars($groupLabel) ?></span>
                                                <?php else : ?>
                                                    <span class="badge bg-<?= $isSubmitter ? 'primary' : 'secondary' ?>-subtle text-<?= $isSubmitter ? 'primary' : 'secondary' ?>-emphasis ms-1"><?= $isSubmitter ? 'You' : htmlspecialchars($groupLabel) ?></span>
                                                <?php endif; ?>
                                            </label>
                                        </div>
                                    </div>
                                    <?php else : ?>
                                    <!-- Multiple recipients — collapsed -->
                                    <div class="mb-3 p-3 bg-body-tertiary rounded">
                                        <details>
                                            <summary class="fw-semibold small">
                                                <?= htmlspecialchars($groupLabel) ?>
                                                <span class="badge bg-secondary-subtle text-secondary-emphasis ms-1"><?= count($emailList) ?></span>
                                            </summary>
                                            <div class="mt-2">
                                                <?php foreach ($emailList as $email) : ?>
                                                    <?php if ($isLocked) : ?>
                                                        <input type="hidden" name="notify_emails[]" value="<?= htmlspecialchars($email) ?>">
                                                    <?php endif; ?>
                                                    <div class="form-check">
                                                        <input class="form-check-input" type="checkbox"
                                                               name="<?= $isLocked ? '' : 'notify_emails[]' ?>" value="<?= htmlspecialchars($email) ?>"
                                                               id="notify_<?= md5($email) ?>" checked <?= $isLocked ? 'disabled' : '' ?>>
                                                        <label class="form-check-label" for="notify_<?= md5($email) ?>">
                                                            <?php if (isset($recipientNames[$email])) : ?>
                                                                <strong><?= htmlspecialchars($recipientNames[$email]) ?></strong>
                                                                <span class="text-body-secondary">(<?= htmlspecialchars($email) ?>)</span>
                                                            <?php else : ?>
                                                                <?= htmlspecialchars($email) ?>
                                                            <?php endif; ?>
                                                        </label>
                                                    </div>
                                                <?php endforeach; ?>
                                            </div>
                                        </details>
                                    </div>
                                    <?php endif; ?>

                                <?php endforeach; ?>

                                <div class="form-check mb-3">
                                    <input class="form-check-input" type="checkbox" name="skip_notifications" value="1" id="skip_all">
                                    <label class="form-check-label" for="skip_all">
                                        <strong>Skip all notifications</strong> — create the request without sending any emails
                                    </label>
                                </div>
                            <?php endif; ?>

                            <hr>

                            <div class="d-flex gap-2">
                                <button type="submit" class="btn btn-primary btn-lg">Submit Request</button>
                                <a href="create.php?courseid=<?= urlencode($courseid) ?>&step=7" class="btn btn-outline-secondary">Back</a>
                                <a href="create.php?courseid=<?= urlencode($courseid) ?>&action=cancel" class="btn btn-outline-secondary ms-auto">Cancel</a>
                            </div>
                        </form>
                    </div>
                </div>

            <?php endif; ?>

        </div>
    </div>
</div>

<?php if ($step === 3) : ?>
    <?php include __DIR__ . '/../includes/easymde.php'; ?>
<?php endif; ?>
<?php include __DIR__ . '/../includes/footer.php'; ?>
