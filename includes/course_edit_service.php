<?php

/**
 * Course Edit Service
 *
 * Validation and persistence for the course create/edit form.
 */

/**
 * Validate course form data.
 *
 * @return string[] Array of error messages (empty = valid)
 */
function validateCourseForm(array $data): array
{
    $errors = requireFields($data, [
        'course_name' => 'Course name',
        'course_short' => 'Course short name',
        'status' => 'Status',
    ]);

    $min = (int)($data['min_enroll'] ?? 0);
    $max = (int)($data['max_enroll'] ?? 0);
    $errors = array_merge($errors, validateIntRange($min, $max, 'Minimum enrollment', 'Maximum enrollment'));

    // A course can't go Active before its effective date.
    if (($data['status'] ?? '') === 'Active') {
        $pending = pendingEffectiveDate($data['effective_date'] ?? '');
        if ($pending !== null) {
            $errors[] = "Cannot set status to Active before the effective date ($pending).";
        }

        // Nor without a complete registration configuration (how learners enrol).
        $errors = array_merge($errors, courseActivationConfigErrors($data));
    }

    return $errors;
}

/**
 * Registration-config problems that must be resolved before a course can be Active.
 *
 * Activation readiness — how a learner enrols:
 *  - PSA Learning System (PSALS) courses register via ELM, so they need an ELM
 *    Item Code.
 *  - Any other registration platform enrols learners through a link, so a
 *    registration link is required — unless the completion model is "resource"
 *    (Resource / Public content needs no enrolment).
 *
 * Shared by validateCourseForm() (blocking save) and course.php (danger banner
 * on a course that is already Active but misconfigured).
 *
 * @param array $course Fields: platform, item_code, registration_link, completion_model
 * @return string[] Problem messages (empty = registration config is valid for Active)
 */
function courseActivationConfigErrors(array $course): array
{
    $problems = [];
    $platform = trim((string)($course['platform'] ?? ''));

    if ($platform === 'PSA Learning System') {
        // PSALS always needs the Item Code — the "resource" exception below does
        // not apply, because ELM is still the registration system of record.
        if (trim((string)($course['item_code'] ?? '')) === '') {
            $problems[] = 'PSA Learning System courses register through ELM, so an ELM Item Code is required before this course can be Active.';
        }
        return $problems;
    }

    // Non-PSALS: registers through a link, unless it's Resource / Public content.
    if ((string)($course['completion_model'] ?? '') === 'resource') {
        return $problems;
    }

    if (trim((string)($course['registration_link'] ?? '')) === '') {
        if ($platform === 'No registration') {
            $problems[] = 'This course is marked "No registration", but its completion model expects learners to enrol. Choose a registration platform and add a registration link, or set the completion model to Resource / Public.';
        } else {
            $problems[] = 'A registration link is required before this course can be Active. Add the link, or set the completion model to Resource / Public (which needs no registration).';
        }
    }

    return $problems;
}

/**
 * Save (create or update) a course.
 *
 * @param PDO $db
 * @param array $data Associative array of course fields (already sanitized)
 * @param string|null $courseId Existing course ID for update, null for create
 * @param string $modifiedBy IDIR of the user saving
 * @param string|null $publishBaseDir COURSES_PUBLISH_DIR override (tests)
 * @return string The course ID (existing or newly generated)
 */
function saveCourse(PDO $db, array $data, ?string $courseId, string $modifiedBy, ?string $publishBaseDir = null): string
{
    $repositoryUrl = $data['repository_url'] ?: null;
    // A publish target only means something while there is a repo to publish.
    $publishTarget = $repositoryUrl !== null && in_array($data['repo_publish_target'] ?? '', ['private', 'public'], true)
        ? $data['repo_publish_target']
        : null;

    $params = [
        ':course_name' => $data['course_name'],
        ':course_short' => $data['course_short'],
        ':item_code' => $data['item_code'] ?: null,
        ':status' => $data['status'],
        ':effective_date' => $data['effective_date'] ?: null,
        ':course_description' => $data['course_description'] ?: null,
        ':course_abstract' => $data['course_abstract'] ?: null,
        ':topic_id' => $data['topic_id'] ?: null,
        ':audience_id' => $data['audience_id'] ?: null,
        ':delivery_method_id' => $data['delivery_method_id'] ?: null,
        ':keywords' => $data['keywords'] ?: null,
        ':platform' => $data['platform'] ?: null,
        ':min_enroll' => ((int)($data['min_enroll'] ?? 0)) ?: null,
        ':max_enroll' => ((int)($data['max_enroll'] ?? 0)) ?: null,
        ':class_days' => $data['class_days'] ?: null,
        ':start_time' => $data['start_time'] ?: null,
        ':end_time' => $data['end_time'] ?: null,
        ':hub_published' => !empty($data['hub_include']) ? 1 : 0,
        ':registration_link' => $data['registration_link'] ?: null,
        ':repository_url' => $repositoryUrl,
        ':repo_publish_target' => $publishTarget,
        ':legacy_content_folder' => $data['legacy_content_folder'] ?: null,
        ':legacy_content_source' => $data['legacy_content_source'] ?? 'learning',
        ':hub_expires_at' => $data['hub_expiration_date'] ?: null,
        ':open_access_optin' => !empty($data['open_access_optin']) ? 1 : 0,
        ':course_name_slug' => $data['course_name_slug'] ?: null,
        ':chefs_form_id' => $data['chefs_form_id'] ?: null,
        ':learning_hub_partner' => $data['learning_hub_partner'] ?: null,
        ':elm_course_id' => $data['elm_course_id'] ?: null,
        ':hub_persistent' => !empty($data['hub_include_persist']) ? 1 : 0,
        ':hub_persist_state' => !empty($data['hub_include_persist']) ? (($data['hub_persist_state'] ?? '') === 'inactive' ? 'inactive' : 'active') : null,
        ':hub_persist_message' => $data['hub_persist_message'] ?: null,
        ':completion_model' => $data['completion_model'] ?? 'undefined',
    ];

    // Snapshot the publish-relevant fields before an update so the deployed
    // course-site folders can be reconciled after the save (moved on a side
    // switch, removed on unpublish or repo change).
    $oldPublishState = null;
    if ($courseId) {
        $prev = $db->prepare("SELECT repository_url, repo_publish_target FROM courses WHERE course_id = ?");
        $prev->execute([$courseId]);
        $oldPublishState = $prev->fetch(PDO::FETCH_ASSOC) ?: null;
        $prev->closeCursor();
    }

    $db->beginTransaction();

    if ($courseId) {
        $params[':modified_by_idir'] = $modifiedBy;
        $params[':course_id'] = $courseId;

        $stmt = $db->prepare("
            UPDATE courses SET
                course_name = :course_name,
                course_short = :course_short,
                item_code = :item_code,
                status = :status,
                effective_date = :effective_date,
                course_description = :course_description,
                course_abstract = :course_abstract,
                topic_id = :topic_id,
                audience_id = :audience_id,
                delivery_method_id = :delivery_method_id,
                keywords = :keywords,
                platform = :platform,
                min_enroll = :min_enroll,
                max_enroll = :max_enroll,
                class_days = :class_days,
                start_time = :start_time,
                end_time = :end_time,
                hub_published = :hub_published,
                registration_link = :registration_link,
                repository_url = :repository_url,
                repo_publish_target = :repo_publish_target,
                legacy_content_folder = :legacy_content_folder,
                legacy_content_source = :legacy_content_source,
                hub_expires_at = :hub_expires_at,
                open_access_optin = :open_access_optin,
                course_name_slug = :course_name_slug,
                chefs_form_id = :chefs_form_id,
                learninghub_partner_id = :learning_hub_partner,
                elm_course_id = :elm_course_id,
                hub_persistent = :hub_persistent,
                hub_persist_state = :hub_persist_state,
                hub_persist_message = :hub_persist_message,
                completion_model = :completion_model,
                modified_at = datetime('now', 'localtime'),
                modified_by_person_id = (SELECT id FROM people WHERE idir = :modified_by_idir COLLATE NOCASE)
            WHERE course_id = :course_id
        ");
        $stmt->execute($params);
    } else {
        $courseId = date('YmdHis') . rand(100, 999);
        $params[':course_id'] = $courseId;

        $stmt = $db->prepare("
            INSERT INTO courses (
                course_id, status, effective_date, course_name, course_short, item_code, course_description, course_abstract,
                topic_id, audience_id, delivery_method_id,
                keywords, platform, min_enroll, max_enroll, class_days,
                start_time, end_time, hub_published, registration_link,
                repository_url, repo_publish_target, legacy_content_folder, legacy_content_source,
                hub_expires_at, open_access_optin, course_name_slug, chefs_form_id,
                learninghub_partner_id, elm_course_id, hub_persistent, hub_persist_state, hub_persist_message,
                completion_model, requested, modified_at
            ) VALUES (
                :course_id, :status, :effective_date, :course_name, :course_short, :item_code, :course_description, :course_abstract,
                :topic_id, :audience_id, :delivery_method_id,
                :keywords, :platform, :min_enroll, :max_enroll, :class_days,
                :start_time, :end_time, :hub_published, :registration_link,
                :repository_url, :repo_publish_target, :legacy_content_folder, :legacy_content_source,
                :hub_expires_at, :open_access_optin, :course_name_slug, :chefs_form_id,
                :learning_hub_partner, :elm_course_id, :hub_persistent, :hub_persist_state, :hub_persist_message,
                :completion_model, datetime('now', 'localtime'), datetime('now', 'localtime')
            )
        ");
        $stmt->execute($params);
    }

    // Course technologies (multi-select) — only synced when the caller passes them,
    // so callers that don't manage technologies leave existing links untouched.
    if (array_key_exists('course_technologies', $data)) {
        require_once __DIR__ . '/course_technology_service.php';
        $techIds = is_array($data['course_technologies']) ? $data['course_technologies'] : [];
        setCourseTechnologiesForCourse($db, $courseId, $techIds);
    }

    // Hosting platforms (multi-select) — same opt-in contract as technologies.
    if (array_key_exists('hosting_platforms', $data)) {
        require_once __DIR__ . '/hosting_platform_service.php';
        $hostingIds = is_array($data['hosting_platforms']) ? $data['hosting_platforms'] : [];
        setHostingPlatformsForCourse($db, $courseId, $hostingIds);
    }

    $db->commit();

    // After the row is committed, bring the deployed course-site folders in
    // step with the new state. Loaded lazily so saves that don't touch the
    // publish fields never pay for it.
    if ($oldPublishState !== null
        && (($oldPublishState['repository_url'] ?? null) !== $repositoryUrl
            || ($oldPublishState['repo_publish_target'] ?? null) !== $publishTarget)) {
        require_once __DIR__ . '/course_publish_service.php';
        reconcileCoursePublishTransition(
            $db,
            $courseId,
            $oldPublishState['repository_url'] ?? null,
            $oldPublishState['repo_publish_target'] ?? null,
            $repositoryUrl,
            $publishTarget,
            $publishBaseDir
        );
    }

    return $courseId;
}
