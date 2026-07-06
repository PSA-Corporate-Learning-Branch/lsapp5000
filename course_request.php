<?php

/**
 * Course Request — Step-by-Step Wizard
 *
 * 7-step server-side wizard using POST-redirect-GET pattern.
 * Data persists in $_SESSION['course_request_draft'] between steps.
 *
 * Steps:
 *   1. Name           — course name and short name
 *   2. Classification — completion model, registration & hosting platform, topic,
 *                       audience, delivery method, partner, registration link
 *   3. Details        — enrollment, duration, times, keywords, course technologies,
 *                       repository URL, links
 *   4. Content        — description, abstract, prerequisites
 *   5. Team           — course team member assignments
 *   6. Notes          — additional notes about the request
 *   7. Review         — summary and submit with notifications
 */

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';
require_once __DIR__ . '/includes/Parsedown.php';
require_once __DIR__ . '/includes/completion_model_service.php';
require_once __DIR__ . '/includes/hosting_platform_service.php';
require_once __DIR__ . '/includes/course_technology_service.php';

requireAuth();

$base = APP_BASE_PATH;
$parsedown = new Parsedown();
$parsedown->setSafeMode(true);
$currentUserIdir = getAuthenticatedUser();

// Cancel handler
if (($_GET['action'] ?? '') === 'cancel') {
    unset($_SESSION['course_request_draft']);
    header('Location: ' . $base . '/courses.php');
    exit;
}

// Step definitions
$steps = [
    1 => 'Name',
    2 => 'Classification',
    3 => 'Details',
    4 => 'Content',
    5 => 'Team',
    6 => 'Notes',
    7 => 'Review',
];

// Initialize draft
$draft = $_SESSION['course_request_draft'] ?? [];
if (empty($draft)) {
    $draft = [];
    $_SESSION['course_request_draft'] = $draft;
}

// Lookup data
$topics = $db->query("SELECT * FROM topics ORDER BY display_order, name")->fetchAll(PDO::FETCH_ASSOC);
$audiences = $db->query("SELECT * FROM audiences ORDER BY display_order, name")->fetchAll(PDO::FETCH_ASSOC);
$deliveryMethods = $db->query("SELECT * FROM delivery_methods ORDER BY display_order, name")->fetchAll(PDO::FETCH_ASSOC);
$platforms = $db->query("SELECT * FROM platforms ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
$partners = $db->query("SELECT * FROM partners ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
$completionModels = listCompletionModels($db, true);
$hostingPlatforms = listHostingPlatforms($db, true);
$courseTechnologies = listCourseTechnologies($db, true);
$people = $db->query("SELECT id, idir, name, preferred_name, last_name FROM people WHERE status = 'Active' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
$predefinedRoles = [];
try {
    $predefinedRoles = $db->query("SELECT * FROM course_team_roles ORDER BY sort_order, name")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    // Table may not exist
}

/**
 * Render the registration-platform field for the Classification step. The built-in
 * "No registration" option is offered only for the Resource / Public completion
 * model. htmx re-renders this fragment when the model radio changes; with no JS
 * it reflects the persisted draft, and the rule is enforced again on submit.
 *
 * The select also drives a SECOND htmx interaction: changing the platform
 * re-renders the registration-link field (hidden for PSA Learning System, which
 * enrols via ELM). Those hx-* attributes live here so they survive this
 * fragment's own re-render when the completion model changes.
 *
 * @param array<int,array<string,mixed>> $platforms
 */
function renderRequestPlatformField(array $platforms, string $selectedPlatform, string $selectedModel): string
{
    $allowNoReg = ($selectedModel === 'resource');
    ob_start();
    ?>
    <div class="col-md-6" id="platform-field">
        <label for="platform_id" class="form-label">Registration Platform</label>
        <select class="form-select" id="platform_id" name="platform_id"
                hx-get="course_request.php?step=2&amp;pf=reglink"
                hx-target="#registration-link-field" hx-swap="outerHTML" hx-include="#registration_link">
            <option value="">Select platform...</option>
            <?php foreach ($platforms as $p) : ?>
                <?php if (($p['id'] ?? '') === 'no-registration') {
                    continue; // offered conditionally below, not in the general list
                } ?>
                <option value="<?= htmlspecialchars((string)$p['id']) ?>" <?= $selectedPlatform === (string)$p['id'] ? 'selected' : '' ?>><?= htmlspecialchars((string)$p['name']) ?></option>
            <?php endforeach; ?>
            <?php if ($allowNoReg) : ?>
                <option value="no-registration" <?= $selectedPlatform === 'no-registration' ? 'selected' : '' ?>>No registration</option>
            <?php endif; ?>
        </select>
        <?php if ($allowNoReg) : ?>
            <div class="form-text small">Resource / Public content may use &ldquo;No registration&rdquo;.</div>
        <?php endif; ?>
    </div>
    <?php
    return (string)ob_get_clean();
}

/**
 * Render the registration-link field for the Classification step. PSA Learning
 * System courses enrol through ELM, so the external Registration Link is hidden
 * for that platform. htmx re-renders this fragment when the platform changes;
 * with no JS it reflects the persisted draft, and the rule is enforced again on
 * submit (the link is cleared server-side for PSA Learning System).
 */
function renderRequestRegistrationLinkField(string $registrationLink, string $selectedPlatform): string
{
    $isPsals = ($selectedPlatform === 'psa-learning-system');
    ob_start();
    ?>
    <div class="mb-3" id="registration-link-field">
        <?php if ($isPsals) : ?>
            <div class="form-text">Registration Link is not required &mdash; PSA Learning System courses enrol through ELM.</div>
        <?php else : ?>
            <label for="registration_link" class="form-label">Registration Link</label>
            <input type="url" class="form-control" id="registration_link" name="registration_link"
                   value="<?= htmlspecialchars($registrationLink) ?>" placeholder="https://…">
            <div class="form-text">Where learners enrol (the external registration URL).</div>
        <?php endif; ?>
    </div>
    <?php
    return (string)ob_get_clean();
}

// htmx fragment: re-render the registration-platform field when the completion
// model changes, so "No registration" appears only for Resource / Public.
if (!empty($_SERVER['HTTP_HX_REQUEST']) && ($_GET['pf'] ?? '') === 'platform') {
    echo renderRequestPlatformField(
        $platforms,
        (string)($_GET['platform_id'] ?? ''),
        (string)($_GET['completion_model'] ?? '')
    );
    exit;
}

// htmx fragment: re-render the registration-link field when the platform changes,
// so it is hidden for PSA Learning System (which enrols via ELM).
if (!empty($_SERVER['HTTP_HX_REQUEST']) && ($_GET['pf'] ?? '') === 'reglink') {
    echo renderRequestRegistrationLinkField(
        (string)($_GET['registration_link'] ?? ''),
        (string)($_GET['platform_id'] ?? '')
    );
    exit;
}

// POST handler — save step data, redirect to next
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();
    $currentStep = (int)($_POST['current_step'] ?? 1);

    switch ($currentStep) {
        case 1:
            $draft['course_name'] = sanitizeText($_POST['course_name'] ?? '');
            $draft['course_short'] = sanitizeText($_POST['course_short'] ?? '');
            if (empty($draft['course_name'])) {
                $_SESSION['error'] = 'Course name is required.';
                header('Location: course_request.php?step=1');
                exit;
            }
            if (empty($draft['course_short'])) {
                $_SESSION['error'] = 'Short name is required.';
                header('Location: course_request.php?step=1');
                exit;
            }
            break;

        case 2:
            $draft['topic_id'] = $_POST['topic_id'] ?? '';
            $draft['audience_id'] = $_POST['audience_id'] ?? '';
            $draft['delivery_method_id'] = $_POST['delivery_method_id'] ?? '';
            $draft['platform_id'] = $_POST['platform_id'] ?? '';
            $draft['partner_id'] = $_POST['partner_id'] ?? '';
            // Hosting platform(s) — multi-select, synced via courses_hosting_platforms
            // on submit. Captured on the Classification step (moved up from Details).
            $draft['hosting_platforms'] = $_POST['hosting_platforms'] ?? [];
            // Registration is a first-class field (the courses.registration_link column),
            // not a course link.
            $draft['registration_link'] = trim($_POST['registration_link'] ?? '');
            // PSA Learning System courses enrol through ELM — never keep an external
            // registration link for them (the field is hidden, but a no-JS submit
            // could still carry a stale value).
            if ($draft['platform_id'] === 'psa-learning-system') {
                $draft['registration_link'] = '';
            }
            // Completion model is required up front — 'undefined' is not a choice here.
            $draft['completion_model'] = $_POST['completion_model'] ?? '';

            $model = (string)$draft['completion_model'];
            $errors = [];
            if ($model === '' || $model === 'undefined' || !completionModelSlugIsValid($db, $model, true)) {
                $errors[] = 'Choose a completion model.';
            }
            if (empty($draft['topic_id']) || empty($draft['audience_id']) || empty($draft['delivery_method_id'])) {
                $errors[] = 'Topic, audience, and delivery method are required.';
            }
            // "No registration" is reserved for Resource / Public content.
            if ($draft['platform_id'] === 'no-registration' && $model !== 'resource') {
                $errors[] = '"No registration" is only valid for the Resource / Public completion model.';
            }
            if ($errors) {
                // Persist before the early exit so the model pick and repo opt-in
                // (and the taxonomy selects) survive the validation-failure redirect.
                $_SESSION['course_request_draft'] = $draft;
                $_SESSION['error'] = implode(' ', $errors);
                header('Location: course_request.php?step=2');
                exit;
            }
            break;

        case 3:
            $draft['keywords'] = sanitizeText($_POST['keywords'] ?? '');
            $draft['min_enroll'] = (int)($_POST['min_enroll'] ?? 0);
            $draft['max_enroll'] = (int)($_POST['max_enroll'] ?? 0);
            $draft['class_days'] = (int)($_POST['class_days'] ?? 0);
            $draft['start_time'] = trim($_POST['start_time'] ?? '');
            $draft['end_time'] = trim($_POST['end_time'] ?? '');
            $draft['effective_date'] = trim($_POST['effective_date'] ?? '');
            $draft['course_technologies'] = $_POST['course_technologies'] ?? [];
            $draft['repository_url'] = trim($_POST['repository_url'] ?? '');
            $draft['elm_course_id'] = trim($_POST['elm_course_id'] ?? '');
            $draft['chefs_form_id'] = trim($_POST['chefs_form_id'] ?? '');
            $linkUrls = $_POST['link_url'] ?? [];
            $linkTypeIds = $_POST['link_type_id'] ?? [];
            $draft['links'] = [];
            foreach ($linkUrls as $i => $url) {
                $url = trim($url);
                if ($url === '') {
                    continue;
                }
                $draft['links'][] = [
                    'url' => $url,
                    'link_type_id' => (int)($linkTypeIds[$i] ?? 0) ?: null,
                ];
            }
            break;

        case 4:
            $draft['course_description'] = sanitizeText($_POST['course_description'] ?? '');
            $draft['course_abstract'] = sanitizeText($_POST['course_abstract'] ?? '');
            if (empty($draft['course_description'])) {
                $_SESSION['error'] = 'Course description is required.';
                header('Location: course_request.php?step=4');
                exit;
            }
            break;

        case 5:
            $draft['team_members'] = $_POST['team_members'] ?? [];
            $draft['team_roles'] = $_POST['team_roles'] ?? [];
            break;

        case 6:
            $draft['notes'] = sanitizeText($_POST['notes'] ?? '');
            break;

        case 7:
            // Submit
            try {
                $db->beginTransaction();
                $courseId = date('YmdHis') . rand(100, 999);

                // Resolve text names from FK IDs to keep legacy columns in sync
                $platformName = lookupName($platforms, $draft['platform_id'] ?? '');

                $stmt = $db->prepare("
                    INSERT INTO courses (
                        course_id, status, course_name, course_short, course_description, course_abstract,
                        topic_id, audience_id, delivery_method_id,
                        prerequisites, keywords,
                        requested_by_person_id, min_enroll, max_enroll, class_days,
                        start_time, end_time, requested, course_notes, platform, registration_link, learninghub_partner_id,
                        effective_date, repository_url, legacy_content_folder,
                        legacy_content_source, elm_course_id, chefs_form_id, completion_model
                    ) VALUES (
                        :course_id, 'Requested', :course_name, :course_short, :course_description, :course_abstract,
                        :topic_id, :audience_id, :delivery_method_id,
                        :prerequisites, :keywords,
                        (SELECT id FROM people WHERE idir = :requested_by COLLATE NOCASE),
                        :min_enroll, :max_enroll, :class_days,
                        :start_time, :end_time, datetime('now', 'localtime'), :course_notes, :platform, :registration_link, :partner_id,
                        :effective_date, :repository_url, :content_folder,
                        :content_source, :elm_course_id, :chefs_form_id, :completion_model
                    )
                ");
                $stmt->execute([
                    ':course_id' => $courseId,
                    ':course_name' => $draft['course_name'],
                    ':course_short' => $draft['course_short'],
                    ':course_description' => $draft['course_description'] ?? '',
                    ':course_abstract' => $draft['course_abstract'] ?? '',
                    // FK id fields: an unselected dropdown submits '' (not null),
                    // and '' ?? null stays '' — which the topic/audience/delivery/
                    // partner FKs reject as an orphan. Use ?: to coerce blanks to
                    // NULL (matches course_edit_service.php).
                    ':topic_id' => $draft['topic_id'] ?: null,
                    ':audience_id' => $draft['audience_id'] ?: null,
                    ':delivery_method_id' => $draft['delivery_method_id'] ?: null,
                    ':prerequisites' => null,
                    ':keywords' => $draft['keywords'] ?? null,
                    ':requested_by' => $currentUserIdir,
                    ':min_enroll' => $draft['min_enroll'] ?? 5,
                    ':max_enroll' => $draft['max_enroll'] ?? 20,
                    ':class_days' => $draft['class_days'] ?? 1,
                    ':start_time' => $draft['start_time'] ?? null,
                    ':end_time' => $draft['end_time'] ?? null,
                    ':course_notes' => $draft['notes'] ?? null,
                    ':platform' => $platformName ?: null,
                    ':registration_link' => ($draft['registration_link'] ?? '') ?: null,
                    ':partner_id' => $draft['partner_id'] ?: null,
                    ':effective_date' => $draft['effective_date'] ?: null,
                    ':repository_url' => $draft['repository_url'] ?: null,
                    ':content_folder' => ($draft['content_folder'] ?? '') ?: null,
                    ':content_source' => ($draft['content_source'] ?? '') ?: 'learning',
                    ':elm_course_id' => $draft['elm_course_id'] ?: null,
                    ':chefs_form_id' => $draft['chefs_form_id'] ?: null,
                    ':completion_model' => $draft['completion_model'] ?? 'undefined',
                ]);

                // Sync selected hosting platforms via the junction (only when any
                // were picked) — the request is keyed by the generated $courseId.
                if (!empty($draft['hosting_platforms']) && is_array($draft['hosting_platforms'])) {
                    require_once __DIR__ . '/includes/hosting_platform_service.php';
                    setHostingPlatformsForCourse($db, $courseId, $draft['hosting_platforms']);
                }

                // Sync selected course technologies via the junction (only when any
                // were picked) — the request is keyed by the generated $courseId.
                if (!empty($draft['course_technologies']) && is_array($draft['course_technologies'])) {
                    require_once __DIR__ . '/includes/course_technology_service.php';
                    setCourseTechnologiesForCourse($db, $courseId, $draft['course_technologies']);
                }

                // Team members. The picker submits a people.id; resolvePersonId()
                // also accepts a legacy idir from an older draft. (#108)
                $teamStmt = $db->prepare("INSERT OR IGNORE INTO courses_people (course_id, role, person_id, date) VALUES (?, ?, ?, date('now'))");
                foreach ($draft['team_members'] ?? [] as $i => $token) {
                    $role = $draft['team_roles'][$i] ?? '';
                    $personId = resolvePersonId($db, (string)$token);
                    if ($personId && $role) {
                        $teamStmt->execute([$courseId, $role, $personId]);
                    }
                }

                // Additional links
                if (!empty($draft['links'])) {
                    $personIdStmt = $db->prepare("SELECT id FROM people WHERE idir = ? COLLATE NOCASE");
                    $personIdStmt->execute([$currentUserIdir]);
                    $personIdResult = $personIdStmt->fetchColumn();
                    $createdById = $personIdResult !== false ? (int)$personIdResult : null;
                    $linkStmt = $db->prepare("
                        INSERT INTO courses_links (course_id, url, link_type_id, created_by_id)
                        VALUES (?, ?, ?, ?)
                    ");
                    foreach ($draft['links'] as $lnk) {
                        $linkStmt->execute([$courseId, $lnk['url'], $lnk['link_type_id'], $createdById]);
                    }
                }

                $db->commit();

                // Auto-scaffold a course repo on submit unless the requester supplied
                // an existing repository URL. The job runs automatically (status
                // 'pending'); no admin-approval gate. Non-fatal: the request is already
                // saved, and the completion model may carry no template (enqueue
                // no-ops with a warning then).
                if (empty($draft['repository_url'])) {
                    try {
                        require_once __DIR__ . '/includes/course_repo_scaffold_service.php';
                        enqueueCourseRepoScaffold($db, $courseId, 'pending', $currentUserIdir);
                    } catch (\Throwable $e) {
                        // ignore — an admin can still trigger the repo from the editor
                    }
                }

                // Trigger notification
                require_once __DIR__ . '/includes/email_service.php';
                if (function_exists('triggerEmailEvent')) {
                    $submitterEmail = $db->prepare("SELECT email FROM people WHERE idir = ?");
                    $submitterEmail->execute([$currentUserIdir]);

                    // Collect team member emails (team_members carries people.id). (#108)
                    $teamEmails = [];
                    foreach ($draft['team_members'] ?? [] as $i => $token) {
                        $personId = resolvePersonId($db, (string)$token);
                        if ($personId && ($draft['team_roles'][$i] ?? '')) {
                            $teStmt = $db->prepare("SELECT email FROM people WHERE id = ? AND email IS NOT NULL AND email != ''");
                            $teStmt->execute([$personId]);
                            $te = $teStmt->fetchColumn();
                            if ($te) {
                                $teamEmails[] = $te;
                            }
                        }
                    }

                    $context = [
                        'course_name' => $draft['course_name'],
                        'course_id' => $courseId,
                        'requested_by' => $currentUserIdir,
                        'course_url' => $base . '/course.php?id=' . urlencode($courseId),
                        'submitter_email' => $submitterEmail->fetchColumn() ?: '',
                    ];

                    // Confirmation to requester + notification to New Course Process function
                    triggerEmailEvent('course.requested', $context);

                    // Notification to team members
                    if (!empty($teamEmails)) {
                        triggerEmailEvent('course.requested.team', $context, $teamEmails);
                    }
                }

                unset($_SESSION['course_request_draft']);
                header('Location: ' . $base . '/course.php?id=' . urlencode($courseId));
                exit;
            } catch (PDOException $e) {
                $db->rollBack();
                $_SESSION['error'] = 'Error creating course request: ' . $e->getMessage();
                header('Location: course_request.php?step=7');
                exit;
            }
    }

    $_SESSION['course_request_draft'] = $draft;
    $nextStep = min($currentStep + 1, count($steps));
    header('Location: course_request.php?step=' . $nextStep);
    exit;
}

// Current step
$step = max(1, min((int)($_GET['step'] ?? 1), count($steps)));
$error = $_SESSION['error'] ?? '';
unset($_SESSION['error']);

// Lookup helpers for review step
function lookupName(array $list, $id, string $field = 'name'): string
{
    foreach ($list as $item) {
        if (($item['id'] ?? '') == $id) {
            return $item[$field] ?? '';
        }
    }
    return '';
}

$page_title = 'Request a Course — ' . $steps[$step];
include 'includes/header.php';
?>

<div class="container-fluid">
    <div class="row justify-content-center">
        <div class="col-lg-7">
            <nav aria-label="breadcrumb" class="mb-3">
                <ol class="breadcrumb">
                    <li class="breadcrumb-item"><a href="<?= $base ?>/courses.php">Courses</a></li>
                    <li class="breadcrumb-item active">Request a Course</li>
                </ol>
            </nav>

            <h1 class="h4 mb-3">Request a Course<?= docInfoIcon('docs/guides/courses.md', 'About courses') ?></h1>

            <link href="<?= $base ?>/assets/css/stepper.css" rel="stylesheet">
            <nav aria-label="Wizard progress" class="stepper mb-4">
                <div class="stepper-mobile-label">Step <?= (int)$step ?> of <?= (int)count($steps) ?>: <?= htmlspecialchars($steps[$step]) ?></div><?php // nosemgrep: echoed-request — $step is (int) cast from $_GET ?>
                <ol class="stepper-list">
                    <?php foreach ($steps as $num => $label) : ?>
                    <li class="stepper-step <?= $num < $step ? 'completed' : '' ?> <?= $num === $step ? 'active' : '' ?>">
                        <span class="stepper-circle" aria-hidden="true"><?= $num < $step ? '&#10003;' : $num ?></span>
                        <span class="stepper-label"><?= htmlspecialchars($label) ?></span>
                    </li>
                    <?php endforeach; ?>
                </ol>
            </nav>

            <?php if ($error) : ?>
            <div class="alert alert-danger" role="alert"><?= htmlspecialchars($error) ?></div>
            <?php endif; ?>

            <div class="card">
                <div class="card-header">
                    <h2 class="h5 mb-0">Step <?= (int)$step ?>: <?= htmlspecialchars($steps[$step]) ?></h2><?php // nosemgrep: echoed-request ?>
                </div>
                <div class="card-body">

            <?php if ($step === 1) : ?>
                    <form method="post">
                        <?= csrfField() ?>
                        <input type="hidden" name="current_step" value="1">
                        <div class="mb-3">
                            <label for="course_name" class="form-label">Course Name <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="course_name" name="course_name" value="<?= htmlspecialchars($draft['course_name'] ?? '') ?>" required>
                            <div class="form-text">Full course title as it will appear in the catalog</div>
                        </div>
                        <div class="mb-3">
                            <label for="course_short" class="form-label">Short Name <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="course_short" name="course_short" value="<?= htmlspecialchars($draft['course_short'] ?? '') ?>" required>
                            <div class="form-text">Abbreviated name or acronym</div>
                        </div>
                        <div class="d-flex justify-content-between">
                            <a href="course_request.php?action=cancel" class="btn btn-outline-secondary">Cancel</a>
                            <button type="submit" class="btn btn-primary">Next: Classification <i class="bi bi-arrow-right" aria-hidden="true"></i></button>
                        </div>
                    </form>

            <?php elseif ($step === 2) : ?>
                    <form method="post">
                        <?= csrfField() ?>
                        <input type="hidden" name="current_step" value="2">

                        <?php $selectedModel = (string)($draft['completion_model'] ?? ''); ?>
                        <fieldset class="mb-4">
                            <legend class="form-label h6">Completion Model <span class="text-danger">*</span><?= docInfoIcon('docs/guides/completion-models.md', 'About completion models') ?></legend>
                            <p class="text-body-secondary small">Choose how this course is delivered. The model drives its delivery behaviour and, later, what starter content its repository gets. You can change it anytime.</p>
                            <div class="row g-3">
                                <?php foreach ($completionModels as $cm) : ?>
                                    <?php if (($cm['slug'] ?? '') === 'undefined') {
                                        continue; // 'undefined' is the system default, not a choice here
                                    } ?>
                                <div class="col-md-6">
                                    <label class="card h-100 p-3 <?= $selectedModel === $cm['slug'] ? 'border-primary' : '' ?>" style="cursor: pointer;">
                                        <div class="form-check mb-1">
                                            <input class="form-check-input" type="radio" name="completion_model" value="<?= htmlspecialchars($cm['slug']) ?>" <?= $selectedModel === $cm['slug'] ? 'checked' : '' ?> required
                                                   hx-get="course_request.php?step=2&amp;pf=platform"
                                                   hx-target="#platform-field" hx-swap="outerHTML" hx-include="#platform_id">
                                            <span class="form-check-label fw-semibold">
                                                <?= htmlspecialchars($cm['name']) ?>
                                            </span>
                                        </div>
                                        <span class="small text-body-secondary"><?= htmlspecialchars($cm['description'] ?? '') ?></span>
                                    </label>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        </fieldset>

                        <div class="row g-3 mb-3">
                            <?= renderRequestPlatformField($platforms, (string)($draft['platform_id'] ?? ''), $selectedModel) ?>
                            <?php if (!empty($hostingPlatforms)) :
                                $selectedHostingPlatformIds = array_map('intval', $draft['hosting_platforms'] ?? []);
                                ?>
                            <div class="col-md-6">
                                <fieldset class="mb-0">
                                    <legend class="form-label">Hosting Platform</legend>
                                    <?php foreach ($hostingPlatforms as $hp) : ?>
                                        <div class="form-check">
                                            <input type="checkbox" class="form-check-input" id="hosting_platform_<?= (int)$hp['id'] ?>"
                                                   name="hosting_platforms[]" value="<?= (int)$hp['id'] ?>"
                                                   <?= in_array((int)$hp['id'], $selectedHostingPlatformIds, true) ? 'checked' : '' ?>>
                                            <label for="hosting_platform_<?= (int)$hp['id'] ?>" class="form-check-label"><?= htmlspecialchars($hp['name']) ?></label>
                                        </div>
                                    <?php endforeach; ?>
                                    <div class="form-text small">Where this course is hosted &mdash; e.g. PSA Moodle, a standalone website, or GitHub Pages.</div>
                                </fieldset>
                            </div>
                            <?php endif; ?>
                        </div>

                        <div class="mb-3">
                            <label for="topic_id" class="form-label">Topic <span class="text-danger">*</span></label>
                            <select class="form-select" id="topic_id" name="topic_id" required>
                                <option value="">Select a topic...</option>
                                <?php foreach ($topics as $t) : ?>
                                <option value="<?= $t['id'] ?>" <?= ($draft['topic_id'] ?? '') == $t['id'] ? 'selected' : '' ?>><?= htmlspecialchars($t['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="row g-3 mb-3">
                            <div class="col-md-6">
                                <label for="audience_id" class="form-label">Audience <span class="text-danger">*</span></label>
                                <select class="form-select" id="audience_id" name="audience_id" required>
                                    <option value="">Select audience...</option>
                                    <?php foreach ($audiences as $a) : ?>
                                    <option value="<?= $a['id'] ?>" <?= ($draft['audience_id'] ?? '') == $a['id'] ? 'selected' : '' ?>><?= htmlspecialchars($a['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label for="delivery_method_id" class="form-label">Delivery Method <span class="text-danger">*</span></label>
                                <select class="form-select" id="delivery_method_id" name="delivery_method_id" required>
                                    <option value="">Select method...</option>
                                    <?php foreach ($deliveryMethods as $m) : ?>
                                    <option value="<?= $m['id'] ?>" <?= ($draft['delivery_method_id'] ?? '') == $m['id'] ? 'selected' : '' ?>><?= htmlspecialchars($m['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        <div class="mb-3">
                            <label for="partner_id" class="form-label">Learning Partner</label>
                            <select class="form-select" id="partner_id" name="partner_id">
                                <option value="">Select partner...</option>
                                <?php foreach ($partners as $p) : ?>
                                <option value="<?= $p['id'] ?>" <?= ($draft['partner_id'] ?? '') == $p['id'] ? 'selected' : '' ?>><?= htmlspecialchars($p['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <?= renderRequestRegistrationLinkField((string)($draft['registration_link'] ?? ''), (string)($draft['platform_id'] ?? '')) ?>
                        <div class="d-flex justify-content-between">
                            <a href="course_request.php?step=1" class="btn btn-outline-secondary"><i class="bi bi-arrow-left" aria-hidden="true"></i> Back</a>
                            <button type="submit" class="btn btn-primary">Next: Details <i class="bi bi-arrow-right" aria-hidden="true"></i></button>
                        </div>
                    </form>

            <?php elseif ($step === 3) :
                    $selectedMethodName = strtolower(lookupName($deliveryMethods, $draft['delivery_method_id'] ?? ''));
                    $hasScheduling = str_contains($selectedMethodName, 'webinar') || str_contains($selectedMethodName, 'blended') || str_contains($selectedMethodName, 'classroom');
                    $isPsaLearningSystem = ($draft['platform_id'] ?? '') === 'psa-learning-system';
                    $linkTypes = $db->query("SELECT id, name FROM link_types ORDER BY display_order, name")->fetchAll(PDO::FETCH_ASSOC);
                    $linkRows = $draft['links'] ?? [];
                while (count($linkRows) < 3) {
                    $linkRows[] = ['url' => '', 'link_type_id' => ''];
                }
                ?>
                    <form method="post">
                        <?= csrfField() ?>
                        <input type="hidden" name="current_step" value="3">
                        <?php if ($hasScheduling) : ?>
                        <div class="row g-3 mb-3">
                            <div class="col-md-4">
                                <label for="min_enroll" class="form-label">Min Enrollment</label>
                                <input type="number" class="form-control" id="min_enroll" name="min_enroll" value="<?= htmlspecialchars($draft['min_enroll'] ?: '5') ?>" min="1">
                            </div>
                            <div class="col-md-4">
                                <label for="max_enroll" class="form-label">Max Enrollment</label>
                                <input type="number" class="form-control" id="max_enroll" name="max_enroll" value="<?= htmlspecialchars($draft['max_enroll'] ?: '20') ?>" min="1">
                            </div>
                            <div class="col-md-4">
                                <label for="class_days" class="form-label">Duration (Days)</label>
                                <input type="number" class="form-control" id="class_days" name="class_days" value="<?= htmlspecialchars($draft['class_days'] ?: '1') ?>" min="1">
                            </div>
                        </div>
                        <div class="row g-3 mb-3">
                            <div class="col-md-6">
                                <label for="start_time" class="form-label">Start Time</label>
                                <input type="time" class="form-control" id="start_time" name="start_time" value="<?= htmlspecialchars($draft['start_time'] ?? '') ?>">
                            </div>
                            <div class="col-md-6">
                                <label for="end_time" class="form-label">End Time</label>
                                <input type="time" class="form-control" id="end_time" name="end_time" value="<?= htmlspecialchars($draft['end_time'] ?? '') ?>">
                            </div>
                        </div>
                        <?php else : ?>
                        <p class="text-body-secondary small mb-3">Enrollment and scheduling details are not applicable for <?= htmlspecialchars(lookupName($deliveryMethods, $draft['delivery_method_id'] ?? '')) ?> courses.</p>
                        <?php endif; ?>
                        <div class="row g-3 mb-3">
                            <div class="col-md-6">
                                <label for="effective_date" class="form-label">Effective Date</label>
                                <input type="date" class="form-control" id="effective_date" name="effective_date" value="<?= htmlspecialchars($draft['effective_date'] ?? date('Y-m-d')) ?>">
                                <div class="form-text">Date this course becomes active</div>
                            </div>
                            <div class="col-md-6">
                                <label for="keywords" class="form-label">Keywords</label>
                                <input type="text" class="form-control" id="keywords" name="keywords" value="<?= htmlspecialchars($draft['keywords'] ?? '') ?>">
                                <div class="form-text">Comma-separated keywords for search</div>
                            </div>
                        </div>
                        <div class="row g-3 mb-3">
                            <?php if ($isPsaLearningSystem) : ?>
                            <div class="col-md-6">
                                <label for="elm_course_id" class="form-label">ELM Course ID</label>
                                <input type="text" class="form-control" id="elm_course_id" name="elm_course_id" value="<?= htmlspecialchars($draft['elm_course_id'] ?? '') ?>">
                                <div class="form-text">PSA Learning System course identifier</div>
                            </div>
                            <?php endif; ?>
                            <div class="col-md-6">
                                <label for="chefs_form_id" class="form-label">CHEFS Form ID</label>
                                <input type="text" class="form-control" id="chefs_form_id" name="chefs_form_id" value="<?= htmlspecialchars($draft['chefs_form_id'] ?? '') ?>">
                                <div class="form-text">CHEFS evaluation / survey form identifier</div>
                            </div>
                        </div>
                        <div class="mb-3">
                            <label for="repository_url" class="form-label"><i class="bi bi-github me-1" aria-hidden="true"></i>GitHub Repository</label><?= docInfoIcon('docs/guides/course-repo-scaffolding.md', 'About course repo scaffolding') ?>
                            <input type="url" class="form-control" id="repository_url" name="repository_url" value="<?= htmlspecialchars($draft['repository_url'] ?? '') ?>" placeholder="https://github.com/org/repo">
                            <div class="form-text">Leave blank to have one created automatically when you submit (for completion models with a starter template).</div>
                        </div>
                        <?php if (!empty($courseTechnologies)) :
                            $selectedTechnologyIds = array_map('intval', $draft['course_technologies'] ?? []);
                            ?>
                        <div class="card mb-3">
                            <div class="card-body">
                                <fieldset class="mb-0">
                                    <legend class="form-label">Course Technologies</legend>
                                    <?php foreach ($courseTechnologies as $ct) : ?>
                                        <div class="form-check">
                                            <input type="checkbox" class="form-check-input" id="course_technology_<?= (int)$ct['id'] ?>"
                                                   name="course_technologies[]" value="<?= (int)$ct['id'] ?>"
                                                   <?= in_array((int)$ct['id'], $selectedTechnologyIds, true) ? 'checked' : '' ?>>
                                            <label for="course_technology_<?= (int)$ct['id'] ?>" class="form-check-label"><?= htmlspecialchars($ct['name']) ?></label>
                                        </div>
                                    <?php endforeach; ?>
                                    <div class="form-text small">Authoring or runtime technologies used in this course.</div>
                                </fieldset>
                            </div>
                        </div>
                        <?php endif; ?>
                        <fieldset class="mb-3">
                            <legend class="form-label h6"><i class="bi bi-link-45deg me-1" aria-hidden="true"></i>Links</legend>
                            <div class="form-text mb-2">Add any relevant links (registration, content, documentation, etc.). Empty rows are ignored.</div>
                            <?php foreach ($linkRows as $i => $lnk) : ?>
                            <div class="row g-2 mb-2">
                                <div class="col-md-7">
                                    <input type="text" class="form-control form-control-sm" name="link_url[]" value="<?= htmlspecialchars($lnk['url']) ?>" placeholder="https://... or \\server\path" aria-label="Link URL <?= $i + 1 ?>">
                                </div>
                                <div class="col-md-5">
                                    <select class="form-select form-select-sm" name="link_type_id[]" aria-label="Link type <?= $i + 1 ?>">
                                        <option value="">-- Type --</option>
                                        <?php foreach ($linkTypes as $lt) : ?>
                                            <option value="<?= $lt['id'] ?>" <?= (int)($lnk['link_type_id'] ?? 0) === (int)$lt['id'] ? 'selected' : '' ?>><?= htmlspecialchars($lt['name']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </fieldset>
                        <div class="d-flex justify-content-between">
                            <a href="course_request.php?step=2" class="btn btn-outline-secondary"><i class="bi bi-arrow-left" aria-hidden="true"></i> Back</a>
                            <button type="submit" class="btn btn-primary">Next: Content <i class="bi bi-arrow-right" aria-hidden="true"></i></button>
                        </div>
                    </form>

            <?php elseif ($step === 4) : ?>
                    <form method="post">
                        <?= csrfField() ?>
                        <input type="hidden" name="current_step" value="4">
                        <div class="mb-3">
                            <label for="course_description" class="form-label">Course Description <span class="text-danger">*</span></label>
                            <textarea class="form-control" id="course_description" name="course_description" rows="6" data-easymde data-easymde-min-height="200px"><?= htmlspecialchars($draft['course_description'] ?? '') ?></textarea>
                            <div class="form-text">Detailed description of the course content and objectives</div>
                        </div>
                        <div class="mb-3">
                            <label for="course_abstract" class="form-label">Course Abstract</label>
                            <textarea class="form-control" id="course_abstract" name="course_abstract" rows="3" data-easymde data-easymde-min-height="100px"><?= htmlspecialchars($draft['course_abstract'] ?? '') ?></textarea>
                            <div class="form-text">Brief summary or overview</div>
                        </div>
                        <div class="d-flex justify-content-between">
                            <a href="course_request.php?step=3" class="btn btn-outline-secondary"><i class="bi bi-arrow-left" aria-hidden="true"></i> Back</a>
                            <button type="submit" class="btn btn-primary">Next: Team <i class="bi bi-arrow-right" aria-hidden="true"></i></button>
                        </div>
                    </form>

            <?php elseif ($step === 5) : ?>
                    <form method="post">
                        <?= csrfField() ?>
                        <input type="hidden" name="current_step" value="5">
                        <p class="text-body-secondary mb-3">Assign team members to this course. A Course Steward and Developer are recommended.</p>
                        <?php
                        // Render one team-member row: a people-picker (person) + a role
                        // select. $suffix makes the element ids unique per row; $selId is
                        // the pre-selected people.id (resolved from a saved token). (#108)
                        $renderTeamRow = function (string $suffix, $selId, string $selRole) use ($db, $predefinedRoles) {
                            ob_start(); ?>
                            <div class="row g-2 mb-2 team-member-row">
                                <div class="col-md-7">
                                    <?= peoplePickerField($db, [
                                        'name' => 'team_members[]',
                                        'scope' => 'active',
                                        'label' => 'Team member',
                                        'placeholder' => 'Type a name…',
                                        'selected' => $selId,
                                        'auto_submit' => false,
                                        'show_submit' => false,
                                        'label_sr_only' => true,
                                        'id_suffix' => $suffix,
                                    ]) ?>
                                </div>
                                <div class="col-md-5">
                                    <label class="form-label visually-hidden" for="team-role-<?= htmlspecialchars($suffix) ?>">Role</label>
                                    <select class="form-select form-select-sm" name="team_roles[]" id="team-role-<?= htmlspecialchars($suffix) ?>" aria-label="Team member role">
                                        <option value="">Select role...</option>
                                        <?php foreach ($predefinedRoles as $r) : ?>
                                        <option value="<?= htmlspecialchars($r['name']) ?>" <?= $selRole === $r['name'] ? 'selected' : '' ?>><?= htmlspecialchars($r['name']) ?><?= $r['importance'] === 'required' ? ' *' : '' ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            </div>
                            <?php return ob_get_clean();
                        };
                        $savedMembers = $draft['team_members'] ?? ['', ''];
                        $savedRoles = $draft['team_roles'] ?? ['Course Steward', 'Developer'];
    ?>
                        <div id="team-members">
                            <?php foreach ($savedMembers as $i => $savedToken) :
                                $selId = $savedToken !== '' ? (resolvePersonId($db, (string)$savedToken) ?? '') : '';
                                echo $renderTeamRow('row' . $i, $selId, $savedRoles[$i] ?? '');
                            endforeach; ?>
                        </div>
                        <!-- Pristine row template for "Add another". A custom element inside
                             a <template> is inert (not enhanced) until cloned into the live
                             DOM, so each added row's <people-picker> enhances fresh — unlike
                             cloning an already-enhanced row. JS-only progressive enhancement;
                             no-JS users get the two pre-seeded rows above. -->
                        <template id="team-member-row-template"><?= $renderTeamRow('tpl', '', '') ?></template>
                        <button type="button" class="btn btn-sm btn-outline-secondary mb-3" onclick="
                            var c = document.getElementById('team-members');
                            var n = c.querySelectorAll('.team-member-row').length + 1;
                            var frag = document.getElementById('team-member-row-template').content.cloneNode(true);
                            frag.querySelectorAll('[id]').forEach(function(el){ el.id = el.id + '-add' + n; });
                            frag.querySelectorAll('label[for]').forEach(function(l){ l.htmlFor = l.htmlFor + '-add' + n; });
                            c.appendChild(frag);
                        "><i class="bi bi-plus" aria-hidden="true"></i> Add another</button>
                        <div class="d-flex justify-content-between">
                            <a href="course_request.php?step=4" class="btn btn-outline-secondary"><i class="bi bi-arrow-left" aria-hidden="true"></i> Back</a>
                            <button type="submit" class="btn btn-primary">Next: Notes <i class="bi bi-arrow-right" aria-hidden="true"></i></button>
                        </div>
                    </form>

            <?php elseif ($step === 6) : ?>
                    <form method="post">
                        <?= csrfField() ?>
                        <input type="hidden" name="current_step" value="6">
                        <div class="mb-3">
                            <label for="notes" class="form-label">Additional Notes</label>
                            <textarea class="form-control" id="notes" name="notes" rows="5" data-easymde data-easymde-min-height="150px"><?= htmlspecialchars($draft['notes'] ?? '') ?></textarea>
                            <div class="form-text">Any additional context, requirements, or information about this course request</div>
                        </div>
                        <div class="d-flex justify-content-between">
                            <a href="course_request.php?step=5" class="btn btn-outline-secondary"><i class="bi bi-arrow-left" aria-hidden="true"></i> Back</a>
                            <button type="submit" class="btn btn-primary">Next: Review <i class="bi bi-arrow-right" aria-hidden="true"></i></button>
                        </div>
                    </form>

            <?php elseif ($step === 7) : ?>
                    <dl class="row mb-0">
                        <dt class="col-sm-4">Course Name</dt>
                        <dd class="col-sm-8"><?= htmlspecialchars($draft['course_name'] ?? '') ?></dd>
                        <dt class="col-sm-4">Short Name</dt>
                        <dd class="col-sm-8"><?= htmlspecialchars($draft['course_short'] ?? '') ?></dd>
                        <dt class="col-sm-4">Topic</dt>
                        <dd class="col-sm-8"><?= htmlspecialchars(lookupName($topics, $draft['topic_id'] ?? '')) ?></dd>
                        <dt class="col-sm-4">Audience</dt>
                        <dd class="col-sm-8"><?= htmlspecialchars(lookupName($audiences, $draft['audience_id'] ?? '')) ?></dd>
                        <dt class="col-sm-4">Delivery Method</dt>
                        <dd class="col-sm-8"><?= htmlspecialchars(lookupName($deliveryMethods, $draft['delivery_method_id'] ?? '')) ?></dd>
                        <dt class="col-sm-4">Completion Model</dt>
                        <dd class="col-sm-8">
                            <?php
                            $cmName = $draft['completion_model'] ?? 'undefined';
                            foreach ($completionModels as $cm) {
                                if ($cm['slug'] === ($draft['completion_model'] ?? 'undefined')) {
                                    $cmName = $cm['name'];
                                    break;
                                }
                            }
                            echo htmlspecialchars($cmName);
                            ?>
                        </dd>
                        <?php if (empty($draft['repository_url'])) : ?>
                        <dt class="col-sm-4">GitHub repository</dt>
                        <dd class="col-sm-8">A repository will be created automatically when you submit (for completion models with a starter template).</dd>
                        <?php endif; ?>
                        <?php if ($draft['platform_id'] ?? '') : ?>
                        <dt class="col-sm-4">Registration Platform</dt>
                        <dd class="col-sm-8"><?= htmlspecialchars(lookupName($platforms, $draft['platform_id'], 'name')) ?></dd>
                        <?php endif; ?>
                        <?php if ($draft['partner_id'] ?? '') : ?>
                        <dt class="col-sm-4">Partner</dt>
                        <dd class="col-sm-8"><?= htmlspecialchars(lookupName($partners, $draft['partner_id'])) ?></dd>
                        <?php endif; ?>
                        <dt class="col-sm-4">Enrollment</dt>
                        <dd class="col-sm-8"><?= htmlspecialchars((string)(int)($draft['min_enroll'] ?? 5)) ?> — <?= htmlspecialchars((string)(int)($draft['max_enroll'] ?? 20)) ?></dd>
                        <dt class="col-sm-4">Duration</dt>
                        <dd class="col-sm-8"><?= htmlspecialchars((string)(int)($draft['class_days'] ?? 1)) ?> day(s)<?= ($draft['start_time'] ?? '') ? ' / ' . htmlspecialchars($draft['start_time']) . ' — ' . htmlspecialchars($draft['end_time'] ?? '') : '' ?></dd>
                        <?php if ($draft['effective_date'] ?? '') : ?>
                        <dt class="col-sm-4">Effective Date</dt>
                        <dd class="col-sm-8"><?= htmlspecialchars($draft['effective_date']) ?></dd>
                        <?php endif; ?>
                        <?php if (!empty($draft['hosting_platforms'])) :
                            $reviewHostingIds = array_map('intval', $draft['hosting_platforms']);
                            $reviewHostingNames = [];
                            foreach ($hostingPlatforms as $hp) {
                                if (in_array((int)$hp['id'], $reviewHostingIds, true)) {
                                    $reviewHostingNames[] = $hp['name'];
                                }
                            }
                            if (!empty($reviewHostingNames)) :
                                ?>
                        <dt class="col-sm-4">Hosting Platform</dt>
                        <dd class="col-sm-8"><?= htmlspecialchars(implode(', ', $reviewHostingNames)) ?></dd>
                            <?php endif; ?>
                        <?php endif; ?>
                        <?php if (!empty($draft['course_technologies'])) :
                            $reviewTechIds = array_map('intval', $draft['course_technologies']);
                            $reviewTechNames = [];
                            foreach ($courseTechnologies as $ct) {
                                if (in_array((int)$ct['id'], $reviewTechIds, true)) {
                                    $reviewTechNames[] = $ct['name'];
                                }
                            }
                            if (!empty($reviewTechNames)) :
                                ?>
                        <dt class="col-sm-4">Course Technologies</dt>
                        <dd class="col-sm-8"><?= htmlspecialchars(implode(', ', $reviewTechNames)) ?></dd>
                            <?php endif; ?>
                        <?php endif; ?>
                        <?php if ($draft['repository_url'] ?? '') : ?>
                        <dt class="col-sm-4">Repository</dt>
                        <dd class="col-sm-8"><?= htmlspecialchars($draft['repository_url']) ?></dd>
                        <?php endif; ?>
                        <?php if ($draft['elm_course_id'] ?? '') : ?>
                        <dt class="col-sm-4">ELM Course ID</dt>
                        <dd class="col-sm-8"><?= htmlspecialchars($draft['elm_course_id']) ?></dd>
                        <?php endif; ?>
                        <?php if ($draft['chefs_form_id'] ?? '') : ?>
                        <dt class="col-sm-4">CHEFS Form ID</dt>
                        <dd class="col-sm-8"><?= htmlspecialchars($draft['chefs_form_id']) ?></dd>
                        <?php endif; ?>
                        <?php if (!empty($draft['links'])) :
                            $reviewLinkTypes = $db->query("SELECT id, name FROM link_types ORDER BY display_order, name")->fetchAll(PDO::FETCH_ASSOC);
                            ?>
                        <dt class="col-sm-4">Links</dt>
                        <dd class="col-sm-8">
                            <ul class="list-unstyled mb-0">
                                <?php foreach ($draft['links'] as $lnk) :
                                    $ltName = lookupName($reviewLinkTypes, $lnk['link_type_id'] ?? '');
                                    ?>
                                <li><?= $ltName !== '' ? htmlspecialchars($ltName) . ' — ' : '' ?><?= htmlspecialchars($lnk['url']) ?></li>
                                <?php endforeach; ?>
                            </ul>
                        </dd>
                        <?php endif; ?>
                    </dl>

                    <?php if ($draft['course_description'] ?? '') : ?>
                    <hr>
                    <h3 class="h6">Description</h3>
                    <div class="small"><?= $parsedown->text($draft['course_description']) ?></div><?php // nosemgrep: echoed-request — Parsedown safe-mode HTML output ?>
                    <?php endif; ?>

                    <?php if ($draft['course_abstract'] ?? '') : ?>
                    <h3 class="h6 mt-3">Abstract</h3>
                    <div class="small"><?= $parsedown->text($draft['course_abstract']) ?></div><?php // nosemgrep: echoed-request — Parsedown safe-mode HTML output ?>
                    <?php endif; ?>

                    <?php
                    $teamPairs = [];
                    foreach ($draft['team_members'] ?? [] as $i => $token) {
                        $role = $draft['team_roles'][$i] ?? '';
                        if ($token !== '' && $role) {
                            // team_members carries a people.id; map it to a display name. (#108)
                            $name = (string)$token;
                            foreach ($people as $p) {
                                if ((string)$p['id'] === (string)$token) {
                                    $name = displayName($p);
                                    break;
                                }
                            }
                            $teamPairs[] = ['name' => $name, 'role' => $role];
                        }
                    }
                    if (!empty($teamPairs)) : ?>
                    <hr>
                    <h3 class="h6">Course Team</h3>
                    <ul class="small mb-0">
                        <?php foreach ($teamPairs as $tp) : ?>
                        <li><strong><?= htmlspecialchars($tp['name']) ?></strong> — <?= htmlspecialchars($tp['role']) ?></li>
                        <?php endforeach; ?>
                    </ul>
                    <?php endif; ?>

                    <hr>
                    <div class="alert alert-info-subtle small mb-3">
                        <i class="bi bi-bell me-1" aria-hidden="true"></i>
                        A confirmation will be sent to you (<strong><?= htmlspecialchars($currentUserIdir) ?></strong>) and a notification will be sent to the New Course Process team.
                    </div>

                    <form method="post">
                        <?= csrfField() ?>
                        <input type="hidden" name="current_step" value="7">
                        <div class="d-flex justify-content-between">
                            <a href="course_request.php?step=6" class="btn btn-outline-secondary"><i class="bi bi-arrow-left" aria-hidden="true"></i> Back</a>
                            <button type="submit" class="btn btn-success btn-lg"><i class="bi bi-check-lg me-1" aria-hidden="true"></i> Submit Course Request</button>
                        </div>
                    </form>
            <?php endif; ?>

                </div>
            </div>
        </div>
    </div>
</div>

<?php include 'includes/easymde.php'; ?>
<?php include 'includes/footer.php'; ?>
