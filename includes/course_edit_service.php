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
    $errors = [];
    if (empty($data['course_name'])) {
        $errors[] = 'Course name is required';
    }
    if (empty($data['course_short'])) {
        $errors[] = 'Course short name is required';
    }
    if (empty($data['status'])) {
        $errors[] = 'Status is required';
    }
    $min = (int)($data['min_enroll'] ?? 0);
    $max = (int)($data['max_enroll'] ?? 0);
    if ($min < 0) {
        $errors[] = 'Minimum enrollment cannot be negative';
    }
    if ($max < 0) {
        $errors[] = 'Maximum enrollment cannot be negative';
    }
    if ($max > 0 && $min > 0 && $max < $min) {
        $errors[] = 'Maximum enrollment must be greater than or equal to minimum enrollment';
    }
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
    // Resolve text names from FK IDs to keep legacy columns in sync
    $topicName = '';
    if (!empty($data['topic_id'])) {
        $stmt = $db->prepare("SELECT name FROM topics WHERE id = ?");
        $stmt->execute([$data['topic_id']]);
        $topicName = $stmt->fetchColumn() ?: '';
    }
    $audienceName = '';
    if (!empty($data['audience_id'])) {
        $stmt = $db->prepare("SELECT name FROM audiences WHERE id = ?");
        $stmt->execute([$data['audience_id']]);
        $audienceName = $stmt->fetchColumn() ?: '';
    }
    $methodName = '';
    if (!empty($data['delivery_method_id'])) {
        $stmt = $db->prepare("SELECT name FROM delivery_methods WHERE id = ?");
        $stmt->execute([$data['delivery_method_id']]);
        $methodName = $stmt->fetchColumn() ?: '';
    }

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
        ':topics' => $topicName ?: null,
        ':audience' => $audienceName ?: null,
        ':method' => $methodName ?: null,
        ':keywords' => $data['keywords'] ?: null,
        ':platform' => $data['platform'] ?: null,
        ':min_enroll' => ((int)($data['min_enroll'] ?? 0)) ?: null,
        ':max_enroll' => ((int)($data['max_enroll'] ?? 0)) ?: null,
        ':class_days' => $data['class_days'] ?: null,
        ':start_time' => $data['start_time'] ?: null,
        ':end_time' => $data['end_time'] ?: null,
        ':hub_include' => $data['hub_include'] ?: null,
        ':registration_link' => $data['registration_link'] ?: null,
        ':repository_url' => $data['repository_url'] ?: null,
        ':legacy_content_folder' => $data['legacy_content_folder'] ?: null,
        ':legacy_content_source' => $data['legacy_content_source'] ?? 'learning',
        ':hub_expiration_date' => $data['hub_expiration_date'] ?: null,
        ':open_access_optin' => $data['open_access_optin'] ?: null,
        ':course_name_slug' => $data['course_name_slug'] ?: null,
        ':chefs_form_id' => $data['chefs_form_id'] ?: null,
        ':learning_hub_partner' => $data['learning_hub_partner'] ?: null,
        ':elm_course_id' => $data['elm_course_id'] ?: null,
        ':hub_include_persist' => $data['hub_include_persist'] ?: null,
        ':hub_persist_message' => $data['hub_persist_message'] ?: null,
        ':course_model' => $data['course_model'] ?? 'catalog',
        ':is_moodle' => $data['is_moodle'] ?: null,
    ];

    $db->beginTransaction();

    if ($courseId) {
        $params[':modifiedby'] = $modifiedBy;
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
        $stmt->execute($params);
    } else {
        $courseId = date('YmdHis') . rand(100, 999);
        $params[':course_id'] = $courseId;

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
        $stmt->execute($params);
    }

    $db->commit();
    return $courseId;
}
