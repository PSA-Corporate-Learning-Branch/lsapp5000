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

    return $errors;
}

/**
 * Save (create or update) a course.
 *
 * @param PDO $db
 * @param array $data Associative array of course fields (already sanitized)
 * @param string|null $courseId Existing course ID for update, null for create
 * @param string $modifiedBy IDIR of the user saving
 * @return string The course ID (existing or newly generated)
 */
function saveCourse(PDO $db, array $data, ?string $courseId, string $modifiedBy): string
{
    $params = [
        ':course_name' => $data['course_name'],
        ':course_short' => $data['course_short'],
        ':item_code' => $data['item_code'] ?: null,
        ':status' => $data['status'],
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
        ':repository_url' => $data['repository_url'] ?: null,
        ':legacy_content_folder' => $data['legacy_content_folder'] ?: null,
        ':legacy_content_source' => $data['legacy_content_source'] ?? 'learning',
        ':hub_expires_at' => $data['hub_expiration_date'] ?: null,
        ':open_access_optin' => $data['open_access_optin'] ?: null,
        ':course_name_slug' => $data['course_name_slug'] ?: null,
        ':chefs_form_id' => $data['chefs_form_id'] ?: null,
        ':learning_hub_partner' => $data['learning_hub_partner'] ?: null,
        ':elm_course_id' => $data['elm_course_id'] ?: null,
        ':hub_persistent' => !empty($data['hub_include_persist']) ? 1 : 0,
        ':hub_persist_message' => $data['hub_persist_message'] ?: null,
        ':course_model' => $data['course_model'] ?? 'catalog',
        ':is_moodle' => !empty($data['is_moodle']) ? 1 : 0,
    ];

    $db->beginTransaction();

    if ($courseId) {
        $params[':modified_by_idir'] = $modifiedBy;
        $params[':course_id'] = $courseId;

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
                Keywords = :keywords,
                Platform = :platform,
                MinEnroll = :min_enroll,
                MaxEnroll = :max_enroll,
                ClassDays = :class_days,
                StartTime = :start_time,
                EndTime = :end_time,
                hub_published = :hub_published,
                RegistrationLink = :registration_link,
                repository_url = :repository_url,
                legacy_content_folder = :legacy_content_folder,
                legacy_content_source = :legacy_content_source,
                hub_expires_at = :hub_expires_at,
                OpenAccessOptin = :open_access_optin,
                CourseNameSlug = :course_name_slug,
                CHEFSFormID = :chefs_form_id,
                LearningHubPartner = :learning_hub_partner,
                ELMCourseID = :elm_course_id,
                hub_persistent = :hub_persistent,
                hub_persist_message = :hub_persist_message,
                course_model = :course_model,
                isMoodle = :is_moodle,
                Modified = datetime('now', 'localtime'),
                modified_by_person_id = (SELECT id FROM people WHERE IDIR = :modified_by_idir COLLATE NOCASE)
            WHERE CourseID = :course_id
        ");
        $stmt->execute($params);
    } else {
        $courseId = date('YmdHis') . rand(100, 999);
        $params[':course_id'] = $courseId;

        $stmt = $db->prepare("
            INSERT INTO courses (
                CourseID, Status, CourseName, CourseShort, ItemCode, CourseDescription, CourseAbstract,
                topic_id, audience_id, delivery_method_id,
                Keywords, Platform, MinEnroll, MaxEnroll, ClassDays,
                StartTime, EndTime, hub_published, RegistrationLink,
                repository_url, legacy_content_folder, legacy_content_source,
                hub_expires_at, OpenAccessOptin, CourseNameSlug, CHEFSFormID,
                LearningHubPartner, ELMCourseID, hub_persistent, hub_persist_message,
                course_model, isMoodle, Requested, Modified
            ) VALUES (
                :course_id, :status, :course_name, :course_short, :item_code, :course_description, :course_abstract,
                :topic_id, :audience_id, :delivery_method_id,
                :keywords, :platform, :min_enroll, :max_enroll, :class_days,
                :start_time, :end_time, :hub_published, :registration_link,
                :repository_url, :legacy_content_folder, :legacy_content_source,
                :hub_expires_at, :open_access_optin, :course_name_slug, :chefs_form_id,
                :learning_hub_partner, :elm_course_id, :hub_persistent, :hub_persist_message,
                :course_model, :is_moodle, datetime('now', 'localtime'), datetime('now', 'localtime')
            )
        ");
        $stmt->execute($params);
    }

    $db->commit();
    return $courseId;
}
