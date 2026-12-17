<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';
require_once __DIR__ . '/includes/course_edit_service.php';
require_once __DIR__ . '/includes/completion_model_service.php';
require_once __DIR__ . '/includes/hosting_platform_service.php';
require_once __DIR__ . '/includes/course_technology_service.php';
require_once __DIR__ . '/includes/course_repo_scaffold_service.php';
require_once __DIR__ . '/includes/partner_service.php';

// Require super user authentication to edit courses
requireAuth(1);
$base = APP_BASE_PATH;

$courseId = $_GET['id'] ?? '';
$success = false;
$errors = [];

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();

    // Scaffold-repo actions are standalone sidebar POSTs (own small forms), not a
    // course save — dispatch and PRG-redirect before the form-save path runs.
    $repoAction = $_POST['repo_action'] ?? '';
    if ($repoAction !== '' && $courseId) {
        $actor = getAuthenticatedUser();
        $repoResult = ['message' => 'Unknown repository action.', 'type' => 'danger'];
        switch ($repoAction) {
            case 'scaffold_repo':
            case 'retry_scaffold':
                $repoResult = enqueueCourseRepoScaffold($db, (string)$courseId, 'pending', is_string($actor) ? $actor : null);
                break;
            case 'promote_scaffold':
                $repoResult = promoteScaffoldJob($db, (int)($_POST['job_id'] ?? 0));
                break;
        }
        redirectWithFlash(
            APP_BASE_PATH . '/course_edit.php?id=' . urlencode((string)$courseId),
            $repoResult['message'],
            $repoResult['type']
        );
    }

    // Parse form data into a data array
    $formData = [
        'course_name' => sanitizeText($_POST['course_name'] ?? ''),
        'course_short' => sanitizeText($_POST['course_short'] ?? ''),
        'item_code' => trim($_POST['item_code'] ?? ''),
        'status' => $_POST['status'] ?? '',
        'effective_date' => trim($_POST['effective_date'] ?? ''),
        'course_description' => sanitizeText($_POST['course_description'] ?? ''),
        'course_abstract' => sanitizeText($_POST['course_abstract'] ?? ''),
        'topic_id' => $_POST['topic_id'] ?? '',
        'audience_id' => $_POST['audience_id'] ?? '',
        'delivery_method_id' => $_POST['delivery_method_id'] ?? '',
        'keywords' => sanitizeText($_POST['keywords'] ?? ''),
        'platform' => trim($_POST['platform'] ?? ''),
        'min_enroll' => (int)($_POST['min_enroll'] ?? 0),
        'max_enroll' => (int)($_POST['max_enroll'] ?? 0),
        'class_days' => trim($_POST['class_days'] ?? ''),
        'start_time' => trim($_POST['start_time'] ?? ''),
        'end_time' => trim($_POST['end_time'] ?? ''),
        'hub_include' => $_POST['hub_include'] ?? '',
        'registration_link' => trim($_POST['registration_link'] ?? ''),
        'pre_work' => trim($_POST['pre_work'] ?? ''),
        'post_work' => trim($_POST['post_work'] ?? ''),
        'repository_url' => trim($_POST['repository_url'] ?? ''),
        'repo_publish_target' => trim($_POST['repo_publish_target'] ?? ''),
        'legacy_content_folder' => trim($_POST['legacy_content_folder'] ?? ''),
        'legacy_content_source' => trim($_POST['legacy_content_source'] ?? 'learning'),
        'hub_expiration_date' => trim($_POST['hub_expiration_date'] ?? ''),
        'open_access_optin' => isset($_POST['open_access_optin']) ? 1 : 0,
        'course_name_slug' => trim($_POST['course_name_slug'] ?? ''),
        'chefs_form_id' => trim($_POST['chefs_form_id'] ?? ''),
        'learning_hub_partner' => $_POST['learning_hub_partner'] ?? '',
        'elm_course_id' => trim($_POST['elm_course_id'] ?? ''),
        'hub_include_persist' => $_POST['hub_include_persist'] ?? '',
        'hub_persist_state' => $_POST['hub_persist_state'] ?? '',
        'hub_persist_message' => sanitizeText($_POST['hub_persist_message'] ?? ''),
        'completion_model' => $_POST['completion_model'] ?? 'undefined',
        'hosting_platforms' => $_POST['hosting_platforms'] ?? [],
        'course_technologies' => $_POST['course_technologies'] ?? [],
    ];
    // "Managed by the ELM sync" (#575) is only on the form for PSALS courses.
    // An unticked checkbox posts nothing, so the _set sentinel tells "unticked"
    // apart from "not on the form" — only the former changes the flag.
    if (isset($_POST['hub_include_sync_set'])) {
        $formData['hub_include_sync'] = !empty($_POST['hub_include_sync']) ? 1 : 0;
    }
    if (getContentInventorySource($formData['legacy_content_source']) === null) {
        $formData['legacy_content_source'] = 'learning';
    }
    // Validate against the data-driven completion_models lookup (any defined slug,
    // active or not, so an existing inactive model isn't silently reset).
    if (!completionModelSlugIsValid($db, (string)$formData['completion_model'], false)) {
        $formData['completion_model'] = 'undefined';
    }

    $errors = validateCourseForm($formData);

    if (empty($errors)) {
        try {
            $isUpdate = (bool)$courseId;
            $courseId = saveCourse($db, $formData, $courseId ?: null, getAuthenticatedUser());
            $success = true;

            // Send course.updated email notifications (updates only, not new courses),
            // unless a super chose to save quietly. The isSuperUser() in the flag means a
            // non-super can't suppress team notifications by hand-POSTing the field.
            $suppressEmails = isSuperUser() && !empty($_POST['suppress_notifications']);
            if ($courseId && $isUpdate && !$suppressEmails) {
                require_once __DIR__ . '/includes/email_service.php';
                if (function_exists('triggerEmailEvent')) {
                    $currentUser = getAuthenticatedUser();
                    $editorStmt = $db->prepare("SELECT email, name FROM people WHERE idir = ?");
                    $editorStmt->execute([$currentUser]);
                    $editor = $editorStmt->fetch(PDO::FETCH_ASSOC);

                    $teamStmt = $db->prepare("
                        SELECT DISTINCT p.email FROM courses_people cp
                        JOIN people p ON p.id = cp.person_id
                        WHERE cp.course_id = ? AND cp.role IN ('Course Steward', 'Developer')
                          AND cp.ended_at IS NULL
                          AND p.email IS NOT NULL AND p.email != ''
                    ");
                    $teamStmt->execute([$courseId]);
                    $teamEmails = array_column($teamStmt->fetchAll(), 'email');

                    $context = [
                        'course_name' => $formData['course_name'],
                        'course_id' => $courseId,
                        'modified_by_name' => $editor['name'] ?? $currentUser,
                        'course_url' => absoluteUrl(APP_BASE_PATH . '/course.php?id=' . urlencode($courseId)),
                        'submitter_email' => $editor['email'] ?? '',
                    ];
                    triggerEmailEvent('course.updated', $context, $teamEmails);
                }
            } elseif ($courseId && $isUpdate && $suppressEmails) {
                // Quiet save (super only): send nothing, but leave an accountability trail.
                require_once __DIR__ . '/includes/audit_service.php';
                appAuditEvent('course', (string)$courseId, 'notifications_suppressed', [
                    'course_name' => $formData['course_name'],
                    'suppressed_by' => getAuthenticatedUser(),
                ]);
            }
            redirectWithFlash(
                $base . '/course.php?id=' . urlencode($courseId),
                'Course details saved.',
                'success'
            );
        } catch (PDOException $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            $errors[] = 'Error updating course: ' . $e->getMessage();
        }
    }
}

// Get course details
if ($courseId) {
    $courseStmt = $db->prepare("
        SELECT c.*,
               t.name as topic_name,
               a.name as audience_name,
               dm.name as delivery_method_name
        FROM courses c
        LEFT JOIN topics t ON c.topic_id = t.id
        LEFT JOIN audiences a ON c.audience_id = a.id
        LEFT JOIN delivery_methods dm ON c.delivery_method_id = dm.id
        WHERE c.course_id = :id
    ");
    $courseStmt->execute([':id' => $courseId]);
    $course = $courseStmt->fetch();

    if (!$course) {
        header('Location: courses.php');
        exit;
    }
} else {
    // New course - initialize empty course array
    $course = [
        'CourseID' => '',
        'CourseName' => '',
        'CourseShort' => '',
        'ItemCode' => '',
        'Status' => 'Draft',
        'CourseDescription' => '',
        'CourseAbstract' => '',
        'topic_id' => '',
        'audience_id' => '',
        'delivery_method_id' => '',
        'Keywords' => '',
        'Platform' => '',
        'MinEnroll' => '',
        'MaxEnroll' => '',
        'ClassDays' => '',
        'StartTime' => '',
        'EndTime' => '',
        'hub_published' => 0,
        'RegistrationLink' => '',
        'CourseNotes' => '',
        'EvaluationsLink' => '',
        'Color' => ''
    ];
}

// Get lookup data for dropdowns
$topics = $db->query("SELECT * FROM topics ORDER BY display_order, name")->fetchAll();
$audiences = $db->query("SELECT * FROM audiences ORDER BY display_order, name")->fetchAll();
$deliveryMethods = $db->query("SELECT * FROM delivery_methods ORDER BY display_order, name")->fetchAll();
$completionModels = listCompletionModels($db, true); // active models for the Completion Model selector
$hostingPlatforms = listHostingPlatforms($db, true); // active hosting platforms for the multi-select group
$selectedHostingPlatformIds = $courseId ? getHostingPlatformIdsForCourse($db, (string)$courseId) : [];
$courseTechnologies = listCourseTechnologies($db, true); // active technologies for the multi-select group
$selectedTechnologyIds = $courseId ? getCourseTechnologyIdsForCourse($db, (string)$courseId) : [];

// Scaffold-repo state for the Course Settings panel (existing courses only).
$scaffoldJob = null;
$currentModelTemplate = '';
if ($courseId) {
    $scaffoldJob = latestCourseRepoScaffold($db, (string)$courseId);
    $cmRow = getCompletionModelBySlug($db, (string)($course['completion_model'] ?? 'undefined'));
    $currentModelTemplate = trim((string)($cmRow['repo_template'] ?? ''));
}
$flash = getFlash();

// Identify the eLearning delivery method so the form can hide the Course Details
// card (CSS :has(), no JS) when eLearning is the selected delivery method.
$elearningId = null;
foreach ($deliveryMethods as $dm) {
    if (($dm['slug'] ?? '') === 'elearning') {
        $elearningId = (int)$dm['id'];
        break;
    }
}

// When the effective date is a valid date already in the past, it is locked in —
// show it read-only and tuck the editor inside a details/summary disclosure.
$effDateRaw = trim((string)($course['effective_date'] ?? ''));
$effDateObj = $effDateRaw !== '' ? DateTime::createFromFormat('!Y-m-d', $effDateRaw) : false;
$effDatePassed = $effDateObj && $effDateObj->format('Y-m-d') === $effDateRaw && $effDateObj < new DateTime('today');
$effDateDisplay = $effDateObj ? $effDateObj->format('M j, Y') : $effDateRaw;

$page_title = $courseId ? 'Edit Course' : 'Add Course';
include 'includes/header.php';
?>
    
    <div class="container-fluid">
        <div class="row">
            <!-- Sidebar -->
            <div class="col-md-3 bg-body-tertiary border-end p-4" style="min-height: 100vh;">
                <?php if ($courseId) : ?>
                    <div class="d-grid gap-2 mb-3">
                        <a href="course.php?id=<?= htmlspecialchars(urlencode((string)$courseId)) ?>" class="btn btn-outline-primary">View Course</a>
                        <a href="<?= APP_BASE_PATH ?>/course-changes/create.php?courseid=<?= htmlspecialchars(urlencode($courseId)) ?>" class="btn btn-outline-success">Request Change</a>
                    </div>
                <?php endif; ?>

                <?php
                $isElmCourse = $courseId && ($course['platform'] ?? '') === 'PSA Learning System' && !empty($course['elm_course_id']);
                $elmLock = $isElmCourse ? ' disabled' : '';
                // "Include in HUB" is decided by the ELM sync for PSA Learning System
                // courses it manages (hub_include_sync = 1, the default) — for those
                // the checkbox is shown but disabled. A person can exclude a PSALS
                // course from the sync with the "Managed by the ELM sync" checkbox
                // (hub_include_sync = 0, #575; the sync leaves it alone entirely,
                // e.g. Annual Review, which Stage 1 always drops for having no partner
                // keyword), and then publishes/unpublishes it here.
                // Distinct from $isElmCourse, which also locks ELM-owned content fields
                // and requires an actually-synced course.
                $isPsalsCourse = ($course['platform'] ?? '') === 'PSA Learning System';
                $hubManagedBySync = $isPsalsCourse && (int) ($course['hub_include_sync'] ?? 0) === 1;
                ?>

                <?php if ($isElmCourse) : ?>
                <div class="alert alert-info small" role="alert">
                    <strong>ELM-synced course.</strong> Some fields are locked. Edit via
                    <a href="<?= APP_BASE_PATH ?>/course-changes/create.php?courseid=<?= htmlspecialchars(urlencode($courseId)) ?>" class="alert-link">change request</a> or
                    <a href="https://learning.gov.bc.ca/psp/CHIPSPLM/EMPLOYEE/ELM/c/LM_COURSESTRUCTURE.LM_CI_LA_CMP.GBL?LM_CI_ID=<?= htmlspecialchars($course['elm_course_id']) ?>" target="_blank" rel="noopener" class="alert-link">ELM</a>.
                </div>
                <?php endif; ?>

                <?php
                $partnerName = '';
                $partnerContacts = [];
                if ($courseId && !empty($course['learninghub_partner_id'])) {
                    $pStmt = $db->prepare("SELECT name FROM partners WHERE id = :id");
                    $pStmt->execute([':id' => $course['learninghub_partner_id']]);
                    $partnerName = $pStmt->fetchColumn() ?: '';
                    if ($partnerName && $partnerName !== 'PSA Corporate Learning Branch') {
                        $partnerContacts = partnerContactsForDisplay(
                            $db,
                            (int)$course['learninghub_partner_id']
                        );
                    }
                }
                if ($partnerName && $partnerName !== 'PSA Corporate Learning Branch') : ?>
                <div class="alert alert-warning small" role="alert">
                    This course is managed by <a href="<?= APP_BASE_PATH ?>/partner_view.php?id=<?= (int)$course['learninghub_partner_id'] ?>" class="alert-link fw-bold"><?= htmlspecialchars($partnerName) ?></a>. Be careful editing &mdash; changes may conflict with the partner administrator's work.
                    <?php if ($partnerContacts) : ?>
                    <hr class="my-2">
                        <?php foreach ($partnerContacts as $pc) : ?>
                        <div><?php if ($pc['email'] && $pc['email'] !== 'unknown@gov.bc.ca') :
                            ?><a href="mailto:<?= htmlspecialchars($pc['email']) ?>" class="alert-link"><?= htmlspecialchars($pc['name']) ?></a><?php
                             else :
                                    ?><?= htmlspecialchars($pc['name']) ?><?php
                             endif; ?><?php if ($pc['title'] && $pc['title'] !== 'Unknown') :
    ?> <span class="text-body-secondary">&mdash; <?= htmlspecialchars($pc['title']) ?></span><?php
                             endif; ?></div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
                <?php endif; ?>

                <div class="bg-body-secondary rounded p-3 mb-3">
                <h2 class="h6 text-body-secondary text-uppercase mb-2">Course Settings</h2>
                <div class="mb-3">
                    <label for="repository_url" class="form-label small"><i class="bi bi-github" aria-hidden="true"></i> Repository</label>
                    <input type="url" class="form-control form-control-sm" id="repository_url" name="repository_url" form="course-form"
                           value="<?= htmlspecialchars($course['repository_url'] ?? '') ?>"
                           placeholder="https://github.com/org/repo">
                </div>
                <?php $hasRepo = trim($course['repository_url'] ?? '') !== ''; ?>
                <div class="mb-3">
                    <label for="repo_publish_target" class="form-label small"><i class="bi bi-globe" aria-hidden="true"></i> Publish course site</label>
                    <select class="form-select form-select-sm" id="repo_publish_target" name="repo_publish_target" form="course-form"<?= $hasRepo ? '' : ' disabled' ?>>
                        <option value="" <?= empty($course['repo_publish_target']) ? 'selected' : '' ?>>Not published</option>
                        <option value="private" <?= ($course['repo_publish_target'] ?? '') === 'private' ? 'selected' : '' ?>>IDIR-protected (private)</option>
                        <option value="public" <?= ($course['repo_publish_target'] ?? '') === 'public' ? 'selected' : '' ?>>Public</option>
                    </select>
                    <div class="form-text small">
                        <?php if ($hasRepo) : ?>
                            Choose where to deploy the repo contents, then use <strong>Sync repo</strong> on the course page to publish.
                        <?php else : ?>
                            Set a repository URL first to enable publishing.
                        <?php endif; ?>
                    </div>
                </div>
                <div class="mb-3">
                    <label for="legacy_content_folder" class="form-label small"><i class="bi bi-folder" aria-hidden="true"></i> Legacy Content</label>
                    <div class="input-group input-group-sm">
                        <select class="form-select" name="legacy_content_source" id="legacy_content_source" form="course-form" style="max-width: 120px;" aria-label="Legacy content source">
                            <?php foreach (CONTENT_INVENTORY_SOURCES as $srcKey => $srcCfg) : ?>
                                <option value="<?= htmlspecialchars($srcKey) ?>"
                                    <?= ($course['legacy_content_source'] ?? 'learning') === $srcKey ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($srcCfg['label']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <input type="text" class="form-control" id="legacy_content_folder" name="legacy_content_folder" form="course-form"
                               value="<?= htmlspecialchars($course['legacy_content_folder'] ?? '') ?>"
                               placeholder="e.g. BRIW">
                    </div>
                </div>
                <div class="mb-3">
                    <div class="form-check">
                        <input type="checkbox" class="form-check-input" id="open_access_optin" name="open_access_optin" value="1" form="course-form"
                               <?= !empty($course['open_access_optin']) ? 'checked' : '' ?>>
                        <label for="open_access_optin" class="form-check-label small">Open Access</label>
                    </div>
                    <div class="form-text small ms-4 mt-1">Publishes a public, access-code-gated version of this course at <code>/openaccess/</code>. <a href="<?= APP_BASE_PATH ?>/documentation/github-doc.php?path=<?= urlencode('docs/guides/open-access.md') ?>" target="_blank" rel="noopener">Read the guide</a>.</div>
                </div>
                <div class="mb-3">
                    <label for="completion_model" class="form-label small"><i class="bi bi-mortarboard" aria-hidden="true"></i> Completion Model</label><?= docInfoIcon('docs/guides/completion-models.md', 'About completion models') ?>
                    <?php
                    $currentModel = $course['completion_model'] ?? 'undefined';
                    $modelOptions = $completionModels;
                    // Keep the current model visible even if it has since been deactivated.
                    if ($currentModel !== '' && !in_array($currentModel, array_column($modelOptions, 'slug'), true)) {
                        $inactiveModel = getCompletionModelBySlug($db, (string)$currentModel);
                        if ($inactiveModel) {
                            $modelOptions[] = $inactiveModel;
                        }
                    }
                    ?>
                    <select class="form-select form-select-sm" id="completion_model" name="completion_model" form="course-form">
                        <?php foreach ($modelOptions as $cm) : ?>
                            <option value="<?= htmlspecialchars($cm['slug']) ?>" <?= $currentModel === $cm['slug'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($cm['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <div class="form-text small">How this course is delivered. <a href="<?= APP_BASE_PATH ?>/taxonomy.php?tab=completion_models">What are completion models?</a></div>
                </div>
                <?php if ($courseId) :
                    $scaffoldActive = $scaffoldJob && in_array($scaffoldJob['status'], ['pending', 'running'], true);
                    $repoActionUrl = htmlspecialchars(APP_BASE_PATH . '/course_edit.php?id=' . urlencode((string)$courseId));
                    ?>
                <div class="mb-3">
                    <span class="form-label small d-block"><i class="bi bi-github" aria-hidden="true"></i> Course repository</span>
                    <?php if ($hasRepo) : ?>
                        <div class="form-text small mt-0">Linked above. Publish it from the
                            <a href="<?= APP_BASE_PATH ?>/course.php?id=<?= htmlspecialchars(urlencode((string)$courseId)) ?>#course-repository">course page</a>.</div>
                    <?php elseif ($scaffoldActive) : ?>
                        <div class="d-flex align-items-center gap-2 small text-body-emphasis">
                            <span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span>
                            Creating <code><?= htmlspecialchars((string)$scaffoldJob['repo_name']) ?></code>&hellip;
                        </div>
                        <div class="form-text small">Runs in the background &mdash; reload to check.</div>
                    <?php elseif ($scaffoldJob && $scaffoldJob['status'] === 'awaiting_approval') : ?>
                        <div class="alert alert-info py-2 px-2 small mb-2">The requester asked for a GitHub repository.</div>
                        <form method="post" action="<?= $repoActionUrl ?>">
                            <?= csrfField() ?>
                            <input type="hidden" name="repo_action" value="promote_scaffold">
                            <input type="hidden" name="job_id" value="<?= (int)$scaffoldJob['id'] ?>">
                            <button type="submit" class="btn btn-sm btn-primary w-100"
                                    onclick="return confirm('Create the GitHub repository for this course now?');">
                                <i class="bi bi-github me-1" aria-hidden="true"></i>Create repository now
                            </button>
                        </form>
                    <?php elseif ($currentModelTemplate !== '') : ?>
                        <?php if ($scaffoldJob && $scaffoldJob['status'] === 'error') : ?>
                            <div class="alert alert-warning py-2 px-2 small mb-2">Last attempt failed: <?= htmlspecialchars((string)$scaffoldJob['message']) ?></div>
                        <?php endif; ?>
                        <form method="post" action="<?= $repoActionUrl ?>">
                            <?= csrfField() ?>
                            <input type="hidden" name="repo_action" value="<?= $scaffoldJob && $scaffoldJob['status'] === 'error' ? 'retry_scaffold' : 'scaffold_repo' ?>">
                            <button type="submit" class="btn btn-sm btn-outline-primary w-100"
                                    onclick="return confirm('Create a new GitHub repository seeded with this model’s starter template?');">
                                <i class="bi bi-github me-1" aria-hidden="true"></i><?= $scaffoldJob && $scaffoldJob['status'] === 'error' ? 'Retry repository' : 'Create course repository' ?>
                            </button>
                        </form>
                        <div class="form-text small">Seeds a private repo from the <strong><?= htmlspecialchars((string)($course['completion_model'] ?? '')) ?></strong> model template. Runs in the background.</div>
                    <?php else : ?>
                        <div class="form-text small mt-0">This model has no repository template &mdash; choose a model like Simple or Cohort to enable this.</div>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
                <?php if (!empty($hostingPlatforms)) : ?>
                <fieldset class="mb-3">
                    <legend class="form-label small"><i class="bi bi-hdd-network" aria-hidden="true"></i> Hosting Platform<?= docInfoIcon('docs/guides/completion-models.md', 'About course classification') ?></legend>
                    <?php foreach ($hostingPlatforms as $hp) : ?>
                        <div class="form-check">
                            <input type="checkbox" class="form-check-input" id="hosting_platform_<?= (int)$hp['id'] ?>"
                                   name="hosting_platforms[]" value="<?= (int)$hp['id'] ?>" form="course-form"
                                   <?= in_array((int)$hp['id'], $selectedHostingPlatformIds, true) ? 'checked' : '' ?>>
                            <label for="hosting_platform_<?= (int)$hp['id'] ?>" class="form-check-label small"><?= htmlspecialchars($hp['name']) ?></label>
                        </div>
                    <?php endforeach; ?>
                    <div class="form-text small">Where this course is hosted &mdash; e.g. PSA Moodle, a standalone website, or GitHub Pages.</div>
                </fieldset>
                <?php endif; ?>
                <?php if (!empty($courseTechnologies)) : ?>
                <fieldset class="mb-3">
                    <legend class="form-label small"><i class="bi bi-tools" aria-hidden="true"></i> Course Technologies<?= docInfoIcon('docs/guides/course-technologies.md', 'About course technologies') ?></legend>
                    <?php foreach ($courseTechnologies as $ct) : ?>
                        <div class="form-check">
                            <input type="checkbox" class="form-check-input" id="course_technology_<?= (int)$ct['id'] ?>"
                                   name="course_technologies[]" value="<?= (int)$ct['id'] ?>" form="course-form"
                                   <?= in_array((int)$ct['id'], $selectedTechnologyIds, true) ? 'checked' : '' ?>>
                            <label for="course_technology_<?= (int)$ct['id'] ?>" class="form-check-label small"><?= htmlspecialchars($ct['name']) ?></label>
                        </div>
                    <?php endforeach; ?>
                    <div class="form-text small">Authoring or runtime technologies used in this course.</div>
                </fieldset>
                <?php endif; ?>
                </div>

                <div class="bg-body-secondary rounded p-3 mb-3">
                <h2 class="h6 text-body-secondary text-uppercase mb-2">LearningHUB<?= docInfoIcon('docs/guides/partners.md', 'About Learning Partners') ?></h2>

                <?php if ($courseId && $isPsalsCourse) : ?>
                <div class="form-check mb-1">
                    <input type="hidden" name="hub_include_sync_set" value="1" form="course-form">
                    <input type="checkbox" class="form-check-input" id="hub_include_sync" name="hub_include_sync" value="1" form="course-form"
                           aria-describedby="hub_include_sync_help"<?= $hubManagedBySync ? ' checked' : '' ?>>
                    <label for="hub_include_sync" class="form-check-label small">Managed by the ELM sync</label>
                </div>
                <div class="form-text small mb-3" id="hub_include_sync_help">
                    <?php if ($hubManagedBySync) : ?>
                        The sync puts this course on the HUB while it&rsquo;s in the ELM feed and takes it off when it leaves. Untick only if the sync must leave this course alone &mdash; e.g. the feed can&rsquo;t carry it, or its ELM link mustn&rsquo;t be public. After saving, <strong>Include in HUB</strong> and the Registration Link are yours to set.
                    <?php else : ?>
                        <strong>Excluded from the ELM sync.</strong> The sync won&rsquo;t update, publish or remove this course: you control <strong>Include in HUB</strong>, and the HUB links to the Registration Link instead of ELM. Tick to hand it back to the sync.
                    <?php endif; ?>
                </div>
                <?php endif; ?>

                <div class="form-check mb-3">
                    <?php if ($hubManagedBySync) : ?>
                        <input type="hidden" name="hub_include" value="<?= (int)($course['hub_published'] ?? 0) === 1 ? '1' : '0' ?>" form="course-form">
                    <?php endif; ?>
                    <input type="checkbox" class="form-check-input" id="hub_include" name="<?= $hubManagedBySync ? '' : 'hub_include' ?>" value="1" form="course-form"
                           <?= (int)($course['hub_published'] ?? 0) === 1 ? 'checked' : '' ?><?= $hubManagedBySync ? ' disabled' : '' ?>>
                    <label for="hub_include" class="form-check-label small">Include in HUB</label>
                </div>
                <?php if ($hubManagedBySync) : ?>
                    <div class="form-text small mb-3">Set by the ELM sync while <strong>Managed by the ELM sync</strong> is ticked. <strong>Persist on HUB</strong> below keeps it there after it leaves the feed.</div>
                <?php elseif (!$courseId) : ?>
                    <div class="form-text small mb-3">Not for <strong>PSA Learning System</strong> courses &mdash; the ELM sync puts those on the HUB once ELM carries them.</div>
                <?php endif; ?>
                <!-- URL Slug: auto-generated, not user-editable -->
                <input type="hidden" name="course_name_slug" value="<?= htmlspecialchars($course['course_name_slug'] ?? '') ?>" form="course-form">
                <style>.form-check:has(#hub_include_persist:not(:checked)) ~ .persist-message { display: none; }</style>
                <div class="form-check mb-1">
                    <input type="checkbox" class="form-check-input" id="hub_include_persist" name="hub_include_persist" value="1" form="course-form"
                           <?= (int)($course['hub_persistent'] ?? 0) === 1 ? 'checked' : '' ?>>
                    <label for="hub_include_persist" class="form-check-label small">Persist on HUB</label>
                </div>
                <div class="form-text small mb-3">Keep this course on the HUB even after it leaves the ELM feed, instead of dropping it.</div>
                <div class="mb-3 persist-message">
                    <label for="hub_persist_state" class="form-label small">Persist State</label>
                    <select class="form-select form-select-sm" id="hub_persist_state" name="hub_persist_state" form="course-form">
                        <option value="active" <?= ($course['hub_persist_state'] ?? 'active') !== 'inactive' ? 'selected' : '' ?>>Active &mdash; Launch button shown</option>
                        <option value="inactive" <?= ($course['hub_persist_state'] ?? '') === 'inactive' ? 'selected' : '' ?>>Retired &mdash; Launch button replaced by the message</option>
                    </select>
                    <div class="form-text small"><strong>Active</strong> keeps the course launchable on the HUB. <strong>Retired</strong> hides the Launch button and shows the message below instead &mdash; use it when the course is no longer available, and always pair it with a message explaining why.</div>
                </div>
                <div class="mb-3 persist-message">
                    <label for="hub_persist_message" class="form-label small">Persist Message</label>
                    <textarea class="form-control" id="hub_persist_message" name="hub_persist_message" form="course-form"
                              rows="3" data-easymde data-easymde-min-height="120px"><?= htmlspecialchars($course['hub_persist_message'] ?? '') ?></textarea>
                    <div class="form-text small">Supports Markdown. Shown to learners on the HUB &mdash; on an <strong>Active</strong> course it appears as a note alongside the Launch button; on a <strong>Retired</strong> course it replaces the Launch button.</div>
                </div>
                <div class="mb-3">
                    <label for="hub_expiration_date" class="form-label small">Expiration Date</label>
                    <input type="date" class="form-control form-control-sm" id="hub_expiration_date" name="hub_expiration_date" form="course-form"
                           value="<?= htmlspecialchars($course['hub_expires_at'] ?? '') ?>">
                    <div class="form-text small">Course drops off the HUB on this date (not the day after). <strong>Overrides persistence</strong> &mdash; an expired course is removed entirely, with no Retired message shown.</div>
                </div>
                </div>

            </div>

            <!-- Main Content -->
            <div class="col p-4">
                <!-- Header -->
                <div class="bg-body-secondary-subtle p-4 mb-4 rounded">
                    <nav aria-label="breadcrumb">
                        <ol class="breadcrumb mb-3">
                            <li class="breadcrumb-item"><a href="courses.php">Courses</a></li>
                            <?php if ($courseId) : ?>
                                <li class="breadcrumb-item"><a href="course.php?id=<?= htmlspecialchars(urlencode((string)$courseId)) ?>"><?= htmlspecialchars($course['course_short'] ?? $course['course_name']) ?></a></li>
                                <li class="breadcrumb-item active" aria-current="page">Edit</li>
                            <?php else : ?>
                                <li class="breadcrumb-item active" aria-current="page">Add Course</li>
                            <?php endif; ?>
                        </ol>
                    </nav>

                    <div class="d-flex justify-content-between align-items-start">
                        <div>
                            <h1 class="mb-3"><?= $courseId ? 'Edit Course' : 'Add New Course' ?><?= docInfoIcon('docs/guides/courses.md', 'About courses') ?></h1>
                            <p class="text-body-secondary mb-0"><?= $courseId ? 'Update course information and settings' : 'Create a new course in the catalog' ?></p>
                        </div>
                    </div>
                </div>
                
                <?php if ($flash) : ?>
                <div class="alert alert-<?= htmlspecialchars($flash['type'] ?: 'info') ?> mb-4" role="alert">
                    <?= htmlspecialchars($flash['message']) ?>
                </div>
                <?php endif; ?>

                <?php if ($success) : ?>
                <div class="alert alert-success d-flex align-items-center mb-4" role="alert">
                    <div>
                        <strong>Success!</strong> Course has been <?= $courseId ? 'updated' : 'created' ?> successfully.
                        <?php if ($courseId) : ?>
                            <br><a href="course.php?id=<?= htmlspecialchars(urlencode((string)$courseId)) ?>" class="alert-link">View updated course</a>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endif; ?>
                
                <?php if (!empty($errors)) : ?>
                <div class="alert alert-danger mb-4" role="alert">
                    <strong>Please correct the following errors:</strong>
                    <ul class="mb-0 mt-2">
                        <?php foreach ($errors as $error) : ?>
                            <li><?= htmlspecialchars($error) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
                <?php endif; ?>

                <form method="post" id="course-form">
                    <?= csrfField() ?>
                            <?php if ($elearningId !== null) : ?>
                            <style>
                                /* Hide the Course Details card entirely when eLearning is the selected delivery method (no JS). */
                                .course-taxonomy-card:has(#delivery_method_id option[value="<?= $elearningId ?>"]:checked) ~ .course-details-card {
                                    display: none;
                                }
                            </style>
                            <?php endif; ?>

                            <!-- Effective Date (top, no card) -->
                            <?php if ($effDatePassed) : ?>
                            <div class="mb-4">
                                <p class="small text-body-secondary mb-1">Effective date <strong><?= htmlspecialchars($effDateDisplay) ?></strong> &mdash; already in effect.</p>
                                <details class="small">
                                    <summary class="text-body-secondary" style="cursor: pointer;">Change effective date</summary>
                                    <div class="mt-2" style="max-width: 16rem;">
                                        <label for="effective_date" class="form-label">Effective Date</label>
                                        <input type="date" class="form-control form-control-sm" id="effective_date" name="effective_date"
                                               value="<?= htmlspecialchars($course['effective_date'] ?? '') ?>">
                                        <div class="form-text small">A course can&rsquo;t be set Active before this date, and it won&rsquo;t publish to the LearningHUB until it passes.</div>
                                    </div>
                                </details>
                            </div>
                            <?php else : ?>
                            <div class="row">
                                <div class="col-md-4">
                                    <div class="mb-4">
                                        <label for="effective_date" class="form-label">Effective Date</label>
                                        <input type="date" class="form-control" id="effective_date" name="effective_date"
                                               value="<?= htmlspecialchars($course['effective_date'] ?? '') ?>">
                                        <div class="form-text small">A course can&rsquo;t be set Active before this date, and it won&rsquo;t publish to the LearningHUB until it passes.</div>
                                    </div>
                                </div>
                            </div>
                            <?php endif; ?>
                            <div class="row">
                                <div class="col-md-4">
                                    <div class="mb-4">
                                        <label for="status" class="form-label">Status <span class="text-danger">*</span></label>
                                        <select class="form-select" id="status" name="status" required>
                                            <option value="">Select status...</option>
                                            <option value="Active" <?= ($course['status'] ?? '') === 'Active' ? 'selected' : '' ?>>Active</option>
                                            <option value="Inactive" <?= ($course['status'] ?? '') === 'Inactive' ? 'selected' : '' ?>>Inactive</option>
                                            <option value="Draft" <?= ($course['status'] ?? '') === 'Draft' ? 'selected' : '' ?>>Draft</option>
                                            <option value="Requested" <?= ($course['status'] ?? '') === 'Requested' ? 'selected' : '' ?>>Requested</option>
                                            <option value="In Development" <?= ($course['status'] ?? '') === 'In Development' ? 'selected' : '' ?>>In Development</option>
                                            <option value="Retired" <?= ($course['status'] ?? '') === 'Retired' ? 'selected' : '' ?>>Retired</option>
                                        </select>
                                    </div>
                                </div>
                            </div>
                            <!-- Name, Short Name &amp; Status (no card) -->
                            <div class="row">
                                <div class="col-md-6">
                                    <div class="mb-3">
                                        <label for="course_name" class="form-label">Course Name <span class="text-danger">*</span></label>
                                        <input type="text" class="form-control" id="course_name" name="course_name"
                                               value="<?= htmlspecialchars($course['course_name'] ?? '') ?>" required<?= $elmLock ?>><?php if ($isElmCourse) :
                                                    ?><input type="hidden" name="course_name" value="<?= htmlspecialchars($course['course_name'] ?? '') ?>"><?php
                                                      endif; ?>
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <div class="mb-3">
                                        <label for="course_short" class="form-label">Short Name <span class="text-danger">*</span></label>
                                        <input type="text" class="form-control" id="course_short" name="course_short"
                                               value="<?= htmlspecialchars($course['course_short'] ?? '') ?>" required>
                                    </div>
                                </div>
                            </div>

                            <!-- Course Identifiers Card -->
                            <div class="card mb-4">
                                <div class="card-header">
                                    <h2 class="h5 mb-0">Course identifiers</h2>
                                </div>
                                <div class="card-body">
                                    <?php
                                    // The ELM Item Code and Course ID are PSA Learning System concepts, so they
                                    // only show for a PSALS course; otherwise their values are preserved in
                                    // hidden inputs (so saving doesn't wipe them) and the fields are hidden.
                                    // On an ACTIVE PSALS course both are effectively required — the Item Code
                                    // drives the sync/feed, the Course ID (LM_CI_ID) builds the registration
                                    // link — so highlight whichever is missing. The Course ID is normally
                                    // backfilled by the sync from the Item Code, so a missing Course ID is only
                                    // *broken* (danger) once a sync has run since the course went Active; before
                                    // that it is merely *pending* (warning). Same verdict as course.php.
                                    $isPsals = (($course['platform'] ?? '') === 'PSA Learning System');
                                    $psalsActive = $isPsals && (($course['status'] ?? '') === 'Active');
                                    $itemCodeMissing = $psalsActive && empty($course['item_code']);
                                    $courseIdMissing = $psalsActive && empty($course['elm_course_id']);
                                    $psalsAlert = $psalsActive ? psalsElmIdentifierAlert($db, $course) : ['level' => null, 'reason' => null];
                                    // Course-ID field states: broken (synced, still empty), pending (no sync
                                    // yet), or 'both' (Item Code also missing — the real blocker). It's danger
                                    // unless specifically pending its first sync.
                                    $courseIdBroken = ($psalsAlert['reason'] === 'course_id_broken');
                                    $courseIdPending = ($psalsAlert['reason'] === 'course_id_pending');
                                    ?>
                                    <div class="row">
                                        <?php if ($isPsals) : ?>
                                        <div class="col-md-4">
                                            <div class="mb-3 mb-md-0">
                                                <label for="item_code" class="form-label">ELM Item Code<?= $psalsActive ? ' <span class="text-danger" title="Required for an active PSA Learning System course">*</span>' : '' ?></label>
                                                <input type="text" class="form-control<?= $itemCodeMissing ? ' border-danger border-2' : '' ?>" id="item_code" name="item_code"
                                                       value="<?= htmlspecialchars($course['item_code'] ?? '') ?>" aria-describedby="item_code_help">
                                                <?php if ($itemCodeMissing) : ?>
                                                <div class="text-danger small mt-1"><i class="bi bi-exclamation-triangle-fill me-1" aria-hidden="true"></i>Required &mdash; an active PSA Learning System course can&rsquo;t sync without an Item Code.</div>
                                                <?php endif; ?>
                                                <div id="item_code_help" class="form-text small">ELM&rsquo;s <strong>Course Code</strong> (catalog identifier). Drives the PSA Learning System sync and the published HUB feed &mdash; see the <a href="<?= APP_BASE_PATH ?>/documentation/github-doc.php?path=<?= urlencode('docs/guides/data-sync.md') ?>" target="_blank" rel="noopener">data sync guide</a> for the full breakdown.</div>
                                            </div>
                                        </div>
                                        <div class="col-md-4">
                                            <div class="mb-3 mb-md-0">
                                                <label for="elm_course_id" class="form-label">ELM Course ID<?= $psalsActive ? ' <span class="text-danger" title="Required for an active PSA Learning System course">*</span>' : '' ?></label>
                                                <input type="text" class="form-control<?= $courseIdMissing ? ($courseIdPending ? ' border-warning border-2' : ' border-danger border-2') : '' ?>" id="elm_course_id" name="elm_course_id"
                                                       value="<?= htmlspecialchars($course['elm_course_id'] ?? '') ?>" aria-describedby="elm_course_id_help">
                                                <?php if ($courseIdBroken) : ?>
                                                <div class="text-danger small mt-1"><i class="bi bi-exclamation-triangle-fill me-1" aria-hidden="true"></i><strong>Didn&rsquo;t sync.</strong> A course sync has run since this course went Active, but the Course ID is still empty &mdash; the registration link can&rsquo;t be built. Check that the <strong>Item Code</strong> matches the course in ELM.</div>
                                                <?php elseif ($courseIdPending) : ?>
                                                <div class="text-warning-emphasis small mt-1"><i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>Not synced yet &mdash; the ELM sync fills this from the Item Code, so running a course sync should bring it in. You can also paste it manually.</div>
                                                <?php elseif ($courseIdMissing) : ?>
                                                <div class="text-danger small mt-1"><i class="bi bi-exclamation-triangle-fill me-1" aria-hidden="true"></i>The registration link can&rsquo;t be built without this. Set the <strong>Item Code</strong> above; the ELM sync backfills the Course ID once the course is matched in the feed.</div>
                                                <?php endif; ?>
                                                <div id="elm_course_id_help" class="form-text small">ELM&rsquo;s internal course id (the <code>LM_CI_ID</code> in the course&rsquo;s ELM URL); builds the registration link. To find it, open the course in ELM (Catalog &rarr; Maintain Courses &rarr; Course Details) and copy the <code>LM_CI_ID=</code> value from the address bar.</div>
                                            </div>
                                        </div>
                                        <?php else : ?>
                                        <input type="hidden" name="item_code" value="<?= htmlspecialchars($course['item_code'] ?? '') ?>">
                                        <input type="hidden" name="elm_course_id" value="<?= htmlspecialchars($course['elm_course_id'] ?? '') ?>">
                                        <?php endif; ?>
                                        <div class="col-md-4">
                                            <div class="mb-0">
                                                <label for="chefs_form_id" class="form-label">Survey ID <small class="text-body-secondary">(CHEFS form ID)</small></label>
                                                <input type="text" class="form-control" id="chefs_form_id" name="chefs_form_id"
                                                       value="<?= htmlspecialchars($course['chefs_form_id'] ?? '') ?>" aria-describedby="chefs_form_id_help">
                                                <div id="chefs_form_id_help" class="form-text small">Links this course to its CHEFS feedback survey (enables the Survey tab). See <a href="<?= APP_BASE_PATH ?>/documentation/github-doc.php?path=<?= urlencode('docs/guides/creating-surveys.md') ?>" target="_blank" rel="noopener">Creating surveys</a> for how to build one and find its form ID.</div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- Taxonomy Card -->
                            <div class="card mb-4 course-taxonomy-card">
                                <div class="card-header">
                                    <h2 class="h5 mb-0">Taxonomy</h2>
                                </div>
                                <div class="card-body">
                                    <div class="row">
                                        <div class="col-md-3">
                                            <div class="mb-3">
                                                <label for="learning_hub_partner" class="form-label">Learning Partner</label>
                                                <?php $partnerOptions = $db->query("SELECT id, name FROM partners WHERE status = 'active' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC); ?>
                                                <select class="form-select" id="learning_hub_partner" name="learning_hub_partner" form="course-form">
                                                    <option value="">None</option>
                                                    <?php foreach ($partnerOptions as $po) : ?>
                                                        <option value="<?= $po['id'] ?>" <?= ($course['learninghub_partner_id'] ?? '') == $po['id'] ? 'selected' : '' ?>><?= htmlspecialchars($po['name']) ?></option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="row">
                                        <div class="col-md-3">
                                            <div class="mb-3">
                                                <label for="topic_id" class="form-label">Topic</label>
                                                <?php if ($isElmCourse) :
                                                    ?><input type="hidden" name="topic_id" value="<?= htmlspecialchars($course['topic_id'] ?? '') ?>"><?php
                                                endif; ?>
                                                <select class="form-select" id="topic_id" name="<?= $isElmCourse ? '' : 'topic_id' ?>"<?= $elmLock ?>>
                                                    <option value="">Select topic...</option>
                                                    <?php foreach ($topics as $topic) : ?>
                                                        <option value="<?= $topic['id'] ?>"
                                                                <?= ($course['topic_id'] ?? '') == $topic['id'] ? 'selected' : '' ?>>
                                                            <?= htmlspecialchars($topic['name']) ?>
                                                        </option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </div>
                                        </div>
                                        <div class="col-md-3">
                                            <div class="mb-3">
                                                <label for="audience_id" class="form-label">Target Audience</label>
                                                <?php if ($isElmCourse) :
                                                    ?><input type="hidden" name="audience_id" value="<?= htmlspecialchars($course['audience_id'] ?? '') ?>"><?php
                                                endif; ?>
                                                <select class="form-select" id="audience_id" name="<?= $isElmCourse ? '' : 'audience_id' ?>"<?= $elmLock ?>>
                                                    <option value="">Select audience...</option>
                                                    <?php foreach ($audiences as $audience) : ?>
                                                        <option value="<?= $audience['id'] ?>"
                                                                <?= ($course['audience_id'] ?? '') == $audience['id'] ? 'selected' : '' ?>>
                                                            <?= htmlspecialchars($audience['name']) ?>
                                                        </option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </div>
                                        </div>
                                        <div class="col-md-3">
                                            <div class="mb-3">
                                                <label for="delivery_method_id" class="form-label">Delivery Method</label>
                                                <?php if ($isElmCourse) :
                                                    ?><input type="hidden" name="delivery_method_id" value="<?= htmlspecialchars($course['delivery_method_id'] ?? '') ?>"><?php
                                                endif; ?>
                                                <select class="form-select" id="delivery_method_id" name="<?= $isElmCourse ? '' : 'delivery_method_id' ?>"<?= $elmLock ?>>
                                                    <option value="">Select method...</option>
                                                    <?php foreach ($deliveryMethods as $method) : ?>
                                                        <option value="<?= $method['id'] ?>"
                                                                <?= ($course['delivery_method_id'] ?? '') == $method['id'] ? 'selected' : '' ?>>
                                                            <?= htmlspecialchars($method['name']) ?>
                                                        </option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </div>
                                        </div>
                                        <div class="col-md-3">
                                            <div class="mb-3">
                                                <label for="platform" class="form-label">Registration Platform</label>
                                                <select class="form-select" id="platform" name="platform">
                                                    <option value="">— Select —</option>
                                                    <?php
                                                    $platformOptions = $db->query("SELECT id, name FROM platforms ORDER BY display_order ASC, name ASC")->fetchAll(PDO::FETCH_ASSOC);
                                                    $currentPlatform = $course['platform'] ?? '';
                                                    foreach ($platformOptions as $plat) :
                                                        // Match against name or slug (id), case-insensitive — tolerates
                                                        // legacy rows where Platform holds a slug or differs in case.
                                                        $isSelected = strcasecmp($currentPlatform, $plat['name']) === 0
                                                            || strcasecmp($currentPlatform, (string)$plat['id']) === 0;
                                                        ?>
                                                        <option value="<?= htmlspecialchars($plat['name']) ?>"
                                                            <?= $isSelected ? 'selected' : '' ?>>
                                                            <?= htmlspecialchars($plat['name']) ?>
                                                        </option>
                                                    <?php endforeach; ?>
                                                </select>
                                                <?php
                                                $editIsResource = (($course['completion_model'] ?? '') === 'resource');
                                                $editNoRegistration = (($course['platform'] ?? '') === 'No registration');
                                                if ($editNoRegistration && !$editIsResource) : ?>
                                                <div class="alert alert-warning py-2 px-2 small mt-2 mb-0 d-flex align-items-start gap-2" role="alert">
                                                    <i class="bi bi-exclamation-triangle mt-1 flex-shrink-0" aria-hidden="true"></i>
                                                    <div><strong>&ldquo;No registration&rdquo; with a completion model that expects enrolment.</strong> Only the Resource / Public model can have no registration &mdash; pick a registration platform or change the completion model.</div>
                                                </div>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    </div>

                                    <?php
                                    // A registration link is required for courses that register through it: any
                                    // real platform that isn't "No registration" and isn't PSA Learning System
                                    // (which registers via ELM / the Course ID). An empty platform is handled by
                                    // the missing-platform alert on the course page, not here.
                                    $platformVal = $course['platform'] ?? '';
                                    $registrationLinkRequired = $platformVal !== ''
                                        && $platformVal !== 'No registration'
                                        && $platformVal !== 'PSA Learning System';
                                    $registrationLinkMissing = $registrationLinkRequired && empty($course['registration_link']);
                                    ?>
                                    <?php
                                    // The Registration Link stays editable on a PSALS course excluded
                                    // from the sync (hub_include_sync = 0): the feed publishes this
                                    // field for those instead of constructing an ELM deep link
                                    // (e.g. Annual Review links to ELM search results). Sync-managed
                                    // ELM courses keep the lock — the feed ignores the field there.
                                    $regLinkLocked = $isElmCourse && $hubManagedBySync;
                                    ?>
                                    <div class="mb-3">
                                        <label for="registration_link" class="form-label">Registration Link<?= $registrationLinkRequired ? ' <span class="text-danger" title="Required — this platform registers through the link">*</span>' : '' ?></label>
                                        <input type="url" class="form-control<?= $registrationLinkMissing ? ' border-danger border-2' : '' ?>" id="registration_link" name="registration_link" placeholder="https://..."
                                               value="<?= htmlspecialchars($course['registration_link'] ?? '') ?>"<?= $regLinkLocked ? ' disabled' : '' ?>><?php if ($regLinkLocked) :
                                                    ?><input type="hidden" name="registration_link" value="<?= htmlspecialchars($course['registration_link'] ?? '') ?>"><?php
                                                      endif; ?>
                                        <?php if ($registrationLinkMissing) : ?>
                                        <div class="text-danger small mt-1"><i class="bi bi-exclamation-triangle-fill me-1" aria-hidden="true"></i>Required &mdash; learners register through this link, so they can&rsquo;t enrol while it&rsquo;s blank.</div>
                                        <?php endif; ?>
                                        <?php if ($isElmCourse && !$hubManagedBySync) : ?>
                                        <div class="form-text">This course is <strong>excluded from the ELM sync</strong>, so the HUB feed publishes this link instead of constructing an ELM deep link &mdash; point it wherever learners should land (e.g. an ELM search-results URL).</div>
                                        <?php else : ?>
                                        <div class="form-text">Where learners enrol. PSA Learning System courses register via ELM (from the ELM Course ID); &ldquo;No registration&rdquo; courses need none; otherwise paste the external registration URL.</div>
                                        <?php endif; ?>
                                    </div>

                                    <div class="mb-0">
                                        <label for="keywords" class="form-label">Keywords</label>
                                        <input type="text" class="form-control" id="keywords" name="keywords"
                                               value="<?= htmlspecialchars($course['keywords'] ?? '') ?>"<?= $elmLock ?>><?php if ($isElmCourse) :
                                                    ?><input type="hidden" name="keywords" value="<?= htmlspecialchars($course['keywords'] ?? '') ?>"><?php
                                                      endif; ?>
                                        <div class="form-text">Comma-separated keywords for search</div>
                                    </div>
                                </div>
                            </div>

                            <!-- Description Card -->
                            <div class="card mb-4">
                                <div class="card-header">
                                    <h2 class="h5 mb-0">Description</h2>
                                </div>
                                <div class="card-body">
                                    <div class="mb-3">
                                        <label for="course_description" class="form-label">Course Description</label>
                                        <?php if ($isElmCourse) :
                                            ?><input type="hidden" name="course_description" value="<?= htmlspecialchars($course['course_description'] ?? '') ?>"><?php
                                        endif; ?>
                                        <textarea class="form-control" id="course_description" name="<?= $isElmCourse ? '' : 'course_description' ?>"
                                                  rows="4"<?= $isElmCourse ? $elmLock : ' data-easymde' ?>><?= htmlspecialchars($course['course_description'] ?? '') ?></textarea>
                                    </div>

                                    <div class="mb-0">
                                        <label for="course_abstract" class="form-label">Course Abstract</label>
                                        <textarea class="form-control" id="course_abstract" name="course_abstract"
                                                  rows="3" data-easymde><?= htmlspecialchars($course['course_abstract'] ?? '') ?></textarea>
                                    </div>
                                </div>
                            </div>
                            
                            <!-- Course Details Card (hidden when delivery method is eLearning) -->
                            <div class="card mb-4 course-details-card">
                                <div class="card-header">
                                    <h2 class="h5 mb-0">Course Details</h2>
                                </div>
                                <div class="card-body">
                                    <div class="row">
                                    </div>
                                    
                                    <div class="row">
                                        <div class="col-md-4">
                                            <div class="mb-3">
                                                <label for="min_enroll" class="form-label">Min Enrollment</label>
                                                <input type="number" class="form-control" id="min_enroll" name="min_enroll" 
                                                       value="<?= htmlspecialchars($course['min_enroll'] ?? '') ?>" min="0">
                                            </div>
                                        </div>
                                        <div class="col-md-4">
                                            <div class="mb-3">
                                                <label for="max_enroll" class="form-label">Max Enrollment</label>
                                                <input type="number" class="form-control" id="max_enroll" name="max_enroll" 
                                                       value="<?= htmlspecialchars($course['max_enroll'] ?? '') ?>" min="0">
                                            </div>
                                        </div>
                                        <div class="col-md-4">
                                            <div class="mb-3">
                                                <label for="class_days" class="form-label">Duration (Days)</label>
                                                <input type="text" class="form-control" id="class_days" name="class_days" 
                                                       value="<?= htmlspecialchars($course['class_days'] ?? '') ?>">
                                            </div>
                                        </div>
                                    </div>
                                    
                                    <div class="row">
                                        <div class="col-md-6">
                                            <div class="mb-3">
                                                <label for="start_time" class="form-label">Start Time</label>
                                                <input type="time" class="form-control" id="start_time" name="start_time" 
                                                       value="<?= htmlspecialchars($course['start_time'] ?? '') ?>">
                                            </div>
                                        </div>
                                        <div class="col-md-6">
                                            <div class="mb-0">
                                                <label for="end_time" class="form-label">End Time</label>
                                                <input type="time" class="form-control" id="end_time" name="end_time" 
                                                       value="<?= htmlspecialchars($course['end_time'] ?? '') ?>">
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- Pre-work / Post-work Card -->
                            <div class="card mb-4">
                                <div class="card-header">
                                    <h2 class="h5 mb-0">Pre-work &amp; Post-work</h2>
                                </div>
                                <div class="card-body">
                                    <p class="form-text small mt-0 mb-3">Links to material learners complete before (pre-work) or after (post-work) the course. Leave blank if none.</p>
                                    <div class="row">
                                        <div class="col-md-6">
                                            <div class="mb-3 mb-md-0">
                                                <label for="pre_work" class="form-label">Pre-work URL</label>
                                                <input type="url" class="form-control" id="pre_work" name="pre_work" placeholder="https://..."
                                                       value="<?= htmlspecialchars($course['pre_work'] ?? '') ?>">
                                            </div>
                                        </div>
                                        <div class="col-md-6">
                                            <div class="mb-0">
                                                <label for="post_work" class="form-label">Post-work URL</label>
                                                <input type="url" class="form-control" id="post_work" name="post_work" placeholder="https://..."
                                                       value="<?= htmlspecialchars($course['post_work'] ?? '') ?>">
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>

                    <!-- Submit Section -->
                    <div id="sticky-bar" class="mb-3 pb-3 sticky-bottom justify-content-center">
                        <div class="p-3 mx-3 border border-secondary-subtle rounded bg-body text-center">
                            <?php // Quiet-save: supers can update without emailing the course team (#383). ?>
                            <?php if ($courseId && isSuperUser()) : ?>
                            <div class="form-check d-inline-flex align-items-center gap-2 mb-3">
                                <input class="form-check-input mt-0" type="checkbox" value="1" id="suppress_notifications" name="suppress_notifications">
                                <label class="form-check-label small text-body-secondary" for="suppress_notifications">
                                    Save quietly &mdash; don&rsquo;t email the course team
                                    <span class="badge text-bg-danger ms-1">Super</span>
                                </label>
                            </div>
                            <div class="w-100"></div>
                            <?php endif; ?>
                            <button type="submit" class="btn btn-primary btn-lg me-3">
                                <?= $courseId ? 'Update Course' : 'Create Course' ?>
                            </button>
                            <?php if ($courseId) : ?>
                                <a href="course.php?id=<?= htmlspecialchars(urlencode((string)$courseId)) ?>" class="btn btn-outline-secondary">Cancel</a>
                            <?php else : ?>
                                <a href="courses.php" class="btn btn-outline-secondary">Cancel</a>
                            <?php endif; ?>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>
<?php include 'includes/easymde.php'; ?>
<?php include 'includes/footer.php'; ?>

<script>
    // Toggle the submit div's shadow and border upon reaching its home location
    const stickyBar = document.querySelector('#sticky-bar');
    const observer = new IntersectionObserver(
        ([entry]) => {
            child = entry.target.firstElementChild;
            if (child) {
                child.style.transition = 'box-shadow 0.3s ease-in-out';
                child.style.boxShadow = entry.intersectionRatio < 1
                    ? '0 0 15px 3px rgba(0, 0, 0, 0.1), 0 4px 6px -4px rgba(0, 0, 0, 0.2)'
                    : '0 0 15px 3px rgba(0, 0, 0, 0), 0 4px 6px -4px rgba(0, 0, 0, 0)';
                child.classList.toggle('border', entry.intersectionRatio < 1);
            }
        }, { rootMargin: '0px 0px -1px 0px', threshold: [1] }
    )
    observer.observe(stickyBar);

</script>
