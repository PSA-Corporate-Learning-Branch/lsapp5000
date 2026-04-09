<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';

// Require super user authentication to edit courses
requireAuth(1);

$courseId = $_GET['id'] ?? '';
$success = false;
$errors = [];

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Verify CSRF token
    requireCSRFToken();

    // Get form data
    $courseName = sanitizeText($_POST['course_name'] ?? '');
    $courseShort = sanitizeText($_POST['course_short'] ?? '');
    $itemCode = trim($_POST['item_code'] ?? '');
    $status = $_POST['status'] ?? '';
    $courseDescription = sanitizeText($_POST['course_description'] ?? '');
    $courseAbstract = sanitizeText($_POST['course_abstract'] ?? '');
    $topicId = $_POST['topic_id'] ?? '';
    $audienceId = $_POST['audience_id'] ?? '';
    $deliveryMethodId = $_POST['delivery_method_id'] ?? '';
    $keywords = sanitizeText($_POST['keywords'] ?? '');
    $platform = trim($_POST['platform'] ?? '');
    $minEnroll = (int)($_POST['min_enroll'] ?? 0);
    $maxEnroll = (int)($_POST['max_enroll'] ?? 0);
    $classDays = trim($_POST['class_days'] ?? '');
    $startTime = trim($_POST['start_time'] ?? '');
    $endTime = trim($_POST['end_time'] ?? '');
    $hubInclude = $_POST['hub_include'] ?? '';
    $registrationLink = trim($_POST['registration_link'] ?? '');
    $repositoryUrl = trim($_POST['repository_url'] ?? '');
    $legacyContentFolder = trim($_POST['legacy_content_folder'] ?? '');
    $legacyContentSource = trim($_POST['legacy_content_source'] ?? 'learning');
    if (getContentInventorySource($legacyContentSource) === null) {
        $legacyContentSource = 'learning';
    }
    $hubExpirationDate = trim($_POST['hub_expiration_date'] ?? '');
    $openAccessOptin = $_POST['open_access_optin'] ?? '';
    $courseNameSlug = trim($_POST['course_name_slug'] ?? '');
    $chefsFormId = trim($_POST['chefs_form_id'] ?? '');
    $learningHubPartner = $_POST['learning_hub_partner'] ?? '';
    $elmCourseId = trim($_POST['elm_course_id'] ?? '');
    $hubIncludePersist = $_POST['hub_include_persist'] ?? '';
    $hubPersistMessage = sanitizeText($_POST['hub_persist_message'] ?? '');
    $courseModel = $_POST['course_model'] ?? 'catalog';
    if (!in_array($courseModel, ['catalog', 'simple', 'advanced', 'cohort'])) {
        $courseModel = 'catalog';
    }
    $isMoodle = $_POST['is_moodle'] ?? '';

    // Validation
    if (empty($courseName)) {
        $errors[] = 'Course name is required';
    }
    if (empty($courseShort)) {
        $errors[] = 'Course short name is required';
    }
    if (empty($status)) {
        $errors[] = 'Status is required';
    }
    if ($minEnroll < 0) {
        $errors[] = 'Minimum enrollment cannot be negative';
    }
    if ($maxEnroll < 0) {
        $errors[] = 'Maximum enrollment cannot be negative';
    }
    if ($maxEnroll > 0 && $minEnroll > 0 && $maxEnroll < $minEnroll) {
        $errors[] = 'Maximum enrollment must be greater than or equal to minimum enrollment';
    }

    // If no errors, update or create the course
    if (empty($errors)) {
        try {
            $db->beginTransaction();

            // Resolve text names from FK IDs to keep legacy columns in sync
            $topicName = '';
            if ($topicId) {
                $topicName = $db->prepare("SELECT name FROM topics WHERE id = ?");
                $topicName->execute([$topicId]);
                $topicName = $topicName->fetchColumn() ?: '';
            }
            $audienceName = '';
            if ($audienceId) {
                $audienceName = $db->prepare("SELECT name FROM audiences WHERE id = ?");
                $audienceName->execute([$audienceId]);
                $audienceName = $audienceName->fetchColumn() ?: '';
            }
            $methodName = '';
            if ($deliveryMethodId) {
                $methodName = $db->prepare("SELECT name FROM delivery_methods WHERE id = ?");
                $methodName->execute([$deliveryMethodId]);
                $methodName = $methodName->fetchColumn() ?: '';
            }

            $isUpdate = (bool)$courseId;

            if ($courseId) {
                // Update existing course
                $stmt = $db->prepare("
                    UPDATE courses SET
                        CourseName = :course_name,
                        CourseShort = :course_short,
                        ItemCode = :item_code,
                        Status = :status,
                        CourseDescription = :course_description,
                        CourseAbstract = :course_abstract,
                        topic_id = :topic_id,
                        audience_id = :audience_id,
                        delivery_method_id = :delivery_method_id,
                        Topics = :topics,
                        Audience = :audience,
                        Method = :method,
                        Keywords = :keywords,
                        Platform = :platform,
                        MinEnroll = :min_enroll,
                        MaxEnroll = :max_enroll,
                        ClassDays = :class_days,
                        StartTime = :start_time,
                        EndTime = :end_time,
                        HUBInclude = :hub_include,
                        RegistrationLink = :registration_link,
                        repository_url = :repository_url,
                        legacy_content_folder = :legacy_content_folder,
                        legacy_content_source = :legacy_content_source,
                        HubExpirationDate = :hub_expiration_date,
                        OpenAccessOptin = :open_access_optin,
                        CourseNameSlug = :course_name_slug,
                        CHEFSFormID = :chefs_form_id,
                        LearningHubPartner = :learning_hub_partner,
                        ELMCourseID = :elm_course_id,
                        HubIncludePersist = :hub_include_persist,
                        HubPersistMessage = :hub_persist_message,
                        course_model = :course_model,
                        isMoodle = :is_moodle,
                        Modified = datetime('now', 'localtime'),
                        modifiedby = :modifiedby
                    WHERE CourseID = :course_id
                ");

                $stmt->execute([
                    ':course_name' => $courseName,
                    ':course_short' => $courseShort,
                    ':item_code' => $itemCode ?: null,
                    ':status' => $status,
                    ':course_description' => $courseDescription ?: null,
                    ':course_abstract' => $courseAbstract ?: null,
                    ':topic_id' => $topicId ?: null,
                    ':audience_id' => $audienceId ?: null,
                    ':delivery_method_id' => $deliveryMethodId ?: null,
                    ':topics' => $topicName ?: null,
                    ':audience' => $audienceName ?: null,
                    ':method' => $methodName ?: null,
                    ':keywords' => $keywords ?: null,
                    ':platform' => $platform ?: null,
                    ':min_enroll' => $minEnroll ?: null,
                    ':max_enroll' => $maxEnroll ?: null,
                    ':class_days' => $classDays ?: null,
                    ':start_time' => $startTime ?: null,
                    ':end_time' => $endTime ?: null,
                    ':hub_include' => $hubInclude ?: null,
                    ':registration_link' => $registrationLink ?: null,
                    ':repository_url' => $repositoryUrl ?: null,
                    ':legacy_content_folder' => $legacyContentFolder ?: null,
                    ':legacy_content_source' => $legacyContentSource,
                    ':hub_expiration_date' => $hubExpirationDate ?: null,
                    ':open_access_optin' => $openAccessOptin ?: null,
                    ':course_name_slug' => $courseNameSlug ?: null,
                    ':chefs_form_id' => $chefsFormId ?: null,
                    ':learning_hub_partner' => $learningHubPartner ?: null,
                    ':elm_course_id' => $elmCourseId ?: null,
                    ':hub_include_persist' => $hubIncludePersist ?: null,
                    ':hub_persist_message' => $hubPersistMessage ?: null,
                    ':course_model' => $courseModel,
                    ':is_moodle' => $isMoodle ?: null,
                    ':modifiedby' => getAuthenticatedUser(),
                    ':course_id' => $courseId
                ]);
            } else {
                // Create new course
                $newCourseId = date('YmdHis') . rand(100, 999);

                $stmt = $db->prepare("
                    INSERT INTO courses (
                        CourseID, Status, CourseName, CourseShort, ItemCode, CourseDescription, CourseAbstract,
                        topic_id, audience_id, delivery_method_id, Topics, Audience, Method,
                        Keywords, Platform, MinEnroll, MaxEnroll, ClassDays,
                        StartTime, EndTime, HUBInclude, RegistrationLink,
                        repository_url, legacy_content_folder, legacy_content_source,
                        HubExpirationDate, OpenAccessOptin, CourseNameSlug, CHEFSFormID,
                        LearningHubPartner, ELMCourseID, HubIncludePersist, HubPersistMessage,
                        course_model, isMoodle, Requested, Modified
                    ) VALUES (
                        :course_id, :status, :course_name, :course_short, :item_code, :course_description, :course_abstract,
                        :topic_id, :audience_id, :delivery_method_id, :topics, :audience, :method,
                        :keywords, :platform, :min_enroll, :max_enroll, :class_days,
                        :start_time, :end_time, :hub_include, :registration_link,
                        :repository_url, :legacy_content_folder, :legacy_content_source,
                        :hub_expiration_date, :open_access_optin, :course_name_slug, :chefs_form_id,
                        :learning_hub_partner, :elm_course_id, :hub_include_persist, :hub_persist_message,
                        :course_model, :is_moodle, datetime('now', 'localtime'), datetime('now', 'localtime')
                    )
                ");

                $stmt->execute([
                    ':course_id' => $newCourseId,
                    ':status' => $status,
                    ':course_name' => $courseName,
                    ':course_short' => $courseShort,
                    ':item_code' => $itemCode ?: null,
                    ':course_description' => $courseDescription ?: null,
                    ':course_abstract' => $courseAbstract ?: null,
                    ':topic_id' => $topicId ?: null,
                    ':audience_id' => $audienceId ?: null,
                    ':delivery_method_id' => $deliveryMethodId ?: null,
                    ':topics' => $topicName ?: null,
                    ':audience' => $audienceName ?: null,
                    ':method' => $methodName ?: null,
                    ':keywords' => $keywords ?: null,
                    ':platform' => $platform ?: null,
                    ':min_enroll' => $minEnroll ?: null,
                    ':max_enroll' => $maxEnroll ?: null,
                    ':class_days' => $classDays ?: null,
                    ':start_time' => $startTime ?: null,
                    ':end_time' => $endTime ?: null,
                    ':hub_include' => $hubInclude ?: null,
                    ':registration_link' => $registrationLink ?: null,
                    ':repository_url' => $repositoryUrl ?: null,
                    ':legacy_content_folder' => $legacyContentFolder ?: null,
                    ':legacy_content_source' => $legacyContentSource,
                    ':hub_expiration_date' => $hubExpirationDate ?: null,
                    ':open_access_optin' => $openAccessOptin ?: null,
                    ':course_name_slug' => $courseNameSlug ?: null,
                    ':chefs_form_id' => $chefsFormId ?: null,
                    ':learning_hub_partner' => $learningHubPartner ?: null,
                    ':elm_course_id' => $elmCourseId ?: null,
                    ':hub_include_persist' => $hubIncludePersist ?: null,
                    ':hub_persist_message' => $hubPersistMessage ?: null,
                    ':course_model' => $courseModel,
                    ':is_moodle' => $isMoodle ?: null,
                ]);

                $courseId = $newCourseId; // Set for success message link
            }

            $db->commit();
            $success = true;

            // Send course.updated email notifications (updates only, not new courses)
            if ($courseId && $isUpdate) {
                require_once __DIR__ . '/includes/email_service.php';
                if (function_exists('triggerEmailEvent')) {
                    $currentUser = getAuthenticatedUser();

                    // Look up editor's email and name
                    $editorStmt = $db->prepare("SELECT Email, Name FROM people WHERE IDIR = ?");
                    $editorStmt->execute([$currentUser]);
                    $editor = $editorStmt->fetch(PDO::FETCH_ASSOC);

                    // Collect course steward + developer emails
                    $teamStmt = $db->prepare("
                        SELECT DISTINCT p.Email FROM courses_people cp
                        JOIN people p ON cp.IDIR = p.IDIR
                        WHERE cp.CourseID = ? AND cp.Role IN ('Course Steward', 'Developer')
                          AND p.Email IS NOT NULL AND p.Email != ''
                    ");
                    $teamStmt->execute([$courseId]);
                    $teamEmails = array_column($teamStmt->fetchAll(), 'Email');

                    $context = [
                        'course_name' => $courseName,
                        'course_id' => $courseId,
                        'modified_by_name' => $editor['Name'] ?? $currentUser,
                        'course_url' => APP_BASE_PATH . '/course.php?id=' . urlencode($courseId),
                        'submitter_email' => $editor['Email'] ?? '',
                    ];

                    // Team notify (steward + developer) and telemetry (function)
                    // share the same event; submitter confirmation also fires
                    triggerEmailEvent('course.updated', $context, $teamEmails);
                }
            }
        } catch (PDOException $e) {
            $db->rollBack();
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
        WHERE c.CourseID = :id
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
        'Category' => '',
        'Platform' => '',
        'CourseOwner' => '',
        'Developer' => '',
        'MinEnroll' => '',
        'MaxEnroll' => '',
        'ClassDays' => '',
        'StartTime' => '',
        'EndTime' => '',
        'Featured' => '',
        'HUBInclude' => '',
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
                        <a href="<?= APP_BASE_PATH ?>/course-changes/create.php?courseid=<?= urlencode($courseId) ?>" class="btn btn-outline-success">Request Change</a>
                    </div>
                <?php endif; ?>

                <?php
                $isElmCourse = $courseId && ($course['Platform'] ?? '') === 'PSA Learning System' && !empty($course['ELMCourseID']);
                $elmLock = $isElmCourse ? ' disabled' : '';
                ?>

                <?php if ($isElmCourse) : ?>
                <div class="alert alert-info small" role="alert">
                    <strong>ELM-synced course.</strong> Some fields are locked. Edit via
                    <a href="<?= APP_BASE_PATH ?>/course-changes/create.php?courseid=<?= urlencode($courseId) ?>" class="alert-link">change request</a> or
                    <a href="https://learning.gov.bc.ca/psp/CHIPSPLM/EMPLOYEE/ELM/c/LM_COURSESTRUCTURE.LM_CI_LA_CMP.GBL?LM_CI_ID=<?= htmlspecialchars($course['ELMCourseID']) ?>" target="_blank" rel="noopener" class="alert-link">ELM</a>.
                </div>
                <?php endif; ?>

                <?php
                $partnerName = '';
                $partnerContacts = [];
                if ($courseId && !empty($course['LearningHubPartner'])) {
                    $pStmt = $db->prepare("SELECT name FROM partners WHERE id = :id");
                    $pStmt->execute([':id' => $course['LearningHubPartner']]);
                    $partnerName = $pStmt->fetchColumn() ?: '';
                    if ($partnerName && $partnerName !== 'PSA Corporate Learning Branch') {
                        $cStmt = $db->prepare("SELECT name, email, title FROM partner_contacts WHERE partner_id = :id ORDER BY name");
                        $cStmt->execute([':id' => $course['LearningHubPartner']]);
                        $partnerContacts = $cStmt->fetchAll(PDO::FETCH_ASSOC);
                    }
                }
                if ($partnerName && $partnerName !== 'PSA Corporate Learning Branch') : ?>
                <div class="alert alert-warning small" role="alert">
                    This course is managed by <strong><?= htmlspecialchars($partnerName) ?></strong>. Be careful editing &mdash; changes may conflict with the partner administrator's work.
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
                    <label for="learning_hub_partner" class="form-label small">Learning Partner</label>
                    <?php $partnerOptions = $db->query("SELECT id, name FROM partners WHERE status = 'active' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC); ?>
                    <select class="form-select form-select-sm" id="learning_hub_partner" name="learning_hub_partner" form="course-form">
                        <option value="">None</option>
                        <?php foreach ($partnerOptions as $po) : ?>
                            <option value="<?= $po['id'] ?>" <?= ($course['LearningHubPartner'] ?? '') == $po['id'] ? 'selected' : '' ?>><?= htmlspecialchars($po['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3">
                    <label for="repository_url" class="form-label small"><i class="bi bi-github" aria-hidden="true"></i> Repository</label>
                    <input type="url" class="form-control form-control-sm" id="repository_url" name="repository_url" form="course-form"
                           value="<?= htmlspecialchars($course['repository_url'] ?? '') ?>"
                           placeholder="https://github.com/org/repo">
                </div>
                <div class="mb-3">
                    <label for="legacy_content_folder" class="form-label small"><i class="bi bi-folder" aria-hidden="true"></i> Legacy Content</label>
                    <div class="input-group input-group-sm">
                        <select class="form-select" name="legacy_content_source" id="legacy_content_source" form="course-form" style="max-width: 120px;">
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
                <div class="form-check mb-3">
                    <input type="checkbox" class="form-check-input" id="open_access_optin" name="open_access_optin" value="Yes" form="course-form"
                           <?= in_array(strtolower($course['OpenAccessOptin'] ?? ''), ['yes', 'on', '1', 'true']) ? 'checked' : '' ?>>
                    <label for="open_access_optin" class="form-check-label small">Open Access</label>
                </div>
                <div class="mb-3">
                    <label for="elm_course_id" class="form-label small">ELM Course ID</label>
                    <input type="text" class="form-control form-control-sm" id="elm_course_id" name="elm_course_id" form="course-form"
                           value="<?= htmlspecialchars($course['ELMCourseID'] ?? '') ?>">
                </div>
                <div class="mb-3">
                    <label for="chefs_form_id" class="form-label small">CHEFS Form ID</label>
                    <input type="text" class="form-control form-control-sm" id="chefs_form_id" name="chefs_form_id" form="course-form"
                           value="<?= htmlspecialchars($course['CHEFSFormID'] ?? '') ?>">
                </div>
                <!-- Course Model: hidden until feature is fully implemented -->
                <input type="hidden" name="course_model" value="<?= htmlspecialchars($course['course_model'] ?? 'catalog') ?>" form="course-form">
                <div class="form-check mb-3">
                    <input type="checkbox" class="form-check-input" id="is_moodle" name="is_moodle" value="1" form="course-form"
                           <?= in_array($course['isMoodle'] ?? '', ['1', 'Yes']) ? 'checked' : '' ?>>
                    <label for="is_moodle" class="form-check-label small">Moodle Integration</label>
                </div>
                </div>

                <div class="bg-body-secondary rounded p-3 mb-3">
                <h2 class="h6 text-body-secondary text-uppercase mb-2">LearningHUB</h2>

                <div class="form-check mb-3">
                    <?php if ($isElmCourse) : ?>
                        <input type="hidden" name="hub_include" value="<?= htmlspecialchars($course['HUBInclude'] ?? '') ?>" form="course-form">
                    <?php endif; ?>
                    <input type="checkbox" class="form-check-input" id="hub_include" name="<?= $isElmCourse ? '' : 'hub_include' ?>" value="Yes" form="course-form"
                           <?= ($course['HUBInclude'] ?? '') === 'Yes' ? 'checked' : '' ?><?= $elmLock ?>>
                    <label for="hub_include" class="form-check-label small">Include in HUB</label>
                </div>
                <!-- URL Slug: auto-generated, not user-editable -->
                <input type="hidden" name="course_name_slug" value="<?= htmlspecialchars($course['CourseNameSlug'] ?? '') ?>" form="course-form">
                <style>.form-check:has(#hub_include_persist:not(:checked)) ~ .persist-message { display: none; }</style>
                <div class="form-check mb-3">
                    <input type="checkbox" class="form-check-input" id="hub_include_persist" name="hub_include_persist" value="Yes" form="course-form"
                           <?= ($course['HubIncludePersist'] ?? '') === 'Yes' ? 'checked' : '' ?>>
                    <label for="hub_include_persist" class="form-check-label small">Persist on HUB</label>
                </div>
                <div class="mb-3 persist-message">
                    <label for="hub_persist_message" class="form-label small">Persist Message</label>
                    <input type="text" class="form-control form-control-sm" id="hub_persist_message" name="hub_persist_message" form="course-form"
                           value="<?= htmlspecialchars($course['HubPersistMessage'] ?? '') ?>">
                </div>
                <div class="mb-3">
                    <label for="hub_expiration_date" class="form-label small">Expiration Date</label>
                    <input type="date" class="form-control form-control-sm" id="hub_expiration_date" name="hub_expiration_date" form="course-form"
                           value="<?= htmlspecialchars($course['HubExpirationDate'] ?? '') ?>">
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
                                <li class="breadcrumb-item"><a href="course.php?id=<?= htmlspecialchars(urlencode((string)$courseId)) ?>"><?= htmlspecialchars($course['CourseShort'] ?? $course['CourseName']) ?></a></li>
                                <li class="breadcrumb-item active" aria-current="page">Edit</li>
                            <?php else : ?>
                                <li class="breadcrumb-item active" aria-current="page">Add Course</li>
                            <?php endif; ?>
                        </ol>
                    </nav>

                    <div class="d-flex justify-content-between align-items-start">
                        <div>
                            <h1 class="mb-3"><?= $courseId ? 'Edit Course' : 'Add New Course' ?></h1>
                            <p class="text-body-secondary mb-0"><?= $courseId ? 'Update course information and settings' : 'Create a new course in the catalog' ?></p>
                        </div>
                    </div>
                </div>
                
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
                            <!-- Basic Information Card -->
                            <div class="card bg-body-tertiary-subtle mb-4">
                                <div class="card-header">
                                    <h2 class="h5 mb-0">Basic Information</h2>
                                </div>
                                <div class="card-body">
                                    <div class="row">
                                        <div class="col-md-6">
                                            <div class="mb-3">
                                                <label for="course_name" class="form-label">Course Name <span class="text-danger">*</span></label>
                                                <input type="text" class="form-control" id="course_name" name="course_name"
                                                       value="<?= htmlspecialchars($course['CourseName'] ?? '') ?>" required<?= $elmLock ?>><?php if ($isElmCourse) :
                                                            ?><input type="hidden" name="course_name" value="<?= htmlspecialchars($course['CourseName'] ?? '') ?>"><?php
                                                              endif; ?>
                                            </div>
                                        </div>
                                        <div class="col-md-6">
                                            <div class="mb-3">
                                                <label for="course_short" class="form-label">Short Name <span class="text-danger">*</span></label>
                                                <input type="text" class="form-control" id="course_short" name="course_short" 
                                                       value="<?= htmlspecialchars($course['CourseShort'] ?? '') ?>" required>
                                            </div>
                                        </div>
                                    </div>
                                    
                                    <div class="row">
                                        <div class="col-md-6">
                                            <div class="mb-3">
                                                <label for="item_code" class="form-label">ELM Item Code</label>
                                                <input type="text" class="form-control" id="item_code" name="item_code" 
                                                       value="<?= htmlspecialchars($course['ItemCode'] ?? '') ?>">
                                            </div>
                                        </div>
                                        <div class="col-md-6">
                                            <div class="mb-3">
                                                <label for="status" class="form-label">Status <span class="text-danger">*</span></label>
                                                <?php if ($isElmCourse) :
                                                    ?><input type="hidden" name="status" value="<?= htmlspecialchars($course['Status'] ?? '') ?>"><?php
                                                endif; ?>
                                                <select class="form-select" id="status" name="<?= $isElmCourse ? '' : 'status' ?>" required<?= $elmLock ?>>
                                                    <option value="">Select status...</option>
                                                    <option value="Active" <?= ($course['Status'] ?? '') === 'Active' ? 'selected' : '' ?>>Active</option>
                                                    <option value="Inactive" <?= ($course['Status'] ?? '') === 'Inactive' ? 'selected' : '' ?>>Inactive</option>
                                                    <option value="Draft" <?= ($course['Status'] ?? '') === 'Draft' ? 'selected' : '' ?>>Draft</option>
                                                    <option value="Requested" <?= ($course['Status'] ?? '') === 'Requested' ? 'selected' : '' ?>>Requested</option>
                                                    <option value="In Development" <?= ($course['Status'] ?? '') === 'In Development' ? 'selected' : '' ?>>In Development</option>
                                                    <option value="Retired" <?= ($course['Status'] ?? '') === 'Retired' ? 'selected' : '' ?>>Retired</option>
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
                                                <label for="platform" class="form-label">Platform</label>
                                                <?php if ($isElmCourse) :
                                                    ?><input type="hidden" name="platform" value="<?= htmlspecialchars($course['Platform'] ?? '') ?>"><?php
                                                endif; ?>
                                                <select class="form-select" id="platform" name="<?= $isElmCourse ? '' : 'platform' ?>"<?= $elmLock ?>>
                                                    <option value="">— Select —</option>
                                                    <?php
                                                    $platformOptions = $db->query("SELECT id, name FROM platforms ORDER BY display_order ASC, name ASC")->fetchAll(PDO::FETCH_ASSOC);
                                                    foreach ($platformOptions as $plat) : ?>
                                                        <option value="<?= htmlspecialchars($plat['name']) ?>"
                                                            <?= ($course['Platform'] ?? '') === $plat['name'] ? 'selected' : '' ?>>
                                                            <?= htmlspecialchars($plat['name']) ?>
                                                        </option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </div>
                                        </div>
                                    </div>
                                    
                                    <div class="mb-3">
                                        <label for="course_description" class="form-label">Course Description</label>
                                        <?php if ($isElmCourse) :
                                            ?><input type="hidden" name="course_description" value="<?= htmlspecialchars($course['CourseDescription'] ?? '') ?>"><?php
                                        endif; ?>
                                        <textarea class="form-control" id="course_description" name="<?= $isElmCourse ? '' : 'course_description' ?>"
                                                  rows="4"<?= $isElmCourse ? $elmLock : ' data-easymde' ?>><?= htmlspecialchars($course['CourseDescription'] ?? '') ?></textarea>
                                    </div>
                                    
                                    <div class="mb-3">
                                        <label for="course_abstract" class="form-label">Course Abstract</label>
                                        <textarea class="form-control" id="course_abstract" name="course_abstract"
                                                  rows="3" data-easymde><?= htmlspecialchars($course['CourseAbstract'] ?? '') ?></textarea>
                                    </div>
                                    
                                    <div class="mb-0">
                                        <label for="keywords" class="form-label">Keywords</label>
                                        <input type="text" class="form-control" id="keywords" name="keywords"
                                               value="<?= htmlspecialchars($course['Keywords'] ?? '') ?>"<?= $elmLock ?>><?php if ($isElmCourse) :
                                                    ?><input type="hidden" name="keywords" value="<?= htmlspecialchars($course['Keywords'] ?? '') ?>"><?php
                                                      endif; ?>
                                        <div class="form-text">Comma-separated keywords for search</div>
                                    </div>
                                </div>
                            </div>
                            
                            <!-- Course Details Card -->
                            <div class="card bg-body-tertiary-subtle mb-4">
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
                                                       value="<?= htmlspecialchars($course['MinEnroll'] ?? '') ?>" min="0">
                                            </div>
                                        </div>
                                        <div class="col-md-4">
                                            <div class="mb-3">
                                                <label for="max_enroll" class="form-label">Max Enrollment</label>
                                                <input type="number" class="form-control" id="max_enroll" name="max_enroll" 
                                                       value="<?= htmlspecialchars($course['MaxEnroll'] ?? '') ?>" min="0">
                                            </div>
                                        </div>
                                        <div class="col-md-4">
                                            <div class="mb-3">
                                                <label for="class_days" class="form-label">Duration (Days)</label>
                                                <input type="text" class="form-control" id="class_days" name="class_days" 
                                                       value="<?= htmlspecialchars($course['ClassDays'] ?? '') ?>">
                                            </div>
                                        </div>
                                    </div>
                                    
                                    <div class="row">
                                        <div class="col-md-6">
                                            <div class="mb-3">
                                                <label for="start_time" class="form-label">Start Time</label>
                                                <input type="time" class="form-control" id="start_time" name="start_time" 
                                                       value="<?= htmlspecialchars($course['StartTime'] ?? '') ?>">
                                            </div>
                                        </div>
                                        <div class="col-md-6">
                                            <div class="mb-0">
                                                <label for="end_time" class="form-label">End Time</label>
                                                <input type="time" class="form-control" id="end_time" name="end_time" 
                                                       value="<?= htmlspecialchars($course['EndTime'] ?? '') ?>">
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                        
                    <!-- Submit Section -->
                    <div class="card bg-body-tertiary-subtle">
                        <div class="card-body text-center">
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
