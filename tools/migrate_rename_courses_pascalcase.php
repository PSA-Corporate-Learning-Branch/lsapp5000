<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Phase E.1 — rename `courses` PascalCase columns to snake_case
 * behind a compatibility view.
 *
 * Tracking: #83 (database normalization cleanup) — see
 * docs/assessments/overall-technical/database-normalization-review-addendum-2026-05-19.md
 *
 * What this does:
 *
 *   1. Renames the storage table `courses` → `_courses`.
 *   2. Renames 33 PascalCase columns on `_courses` to snake_case (see $renames
 *      below). SQLite ≥3.25 auto-updates the foreign keys in `classes`,
 *      `courses_people`, `courses_links`, `courses_notes`,
 *      `courses_development_partners`, `courses_changes` that reference them.
 *   3. Recreates the FTS triggers (`courses_fts_insert/update/delete`) on
 *      `_courses` with snake_case column refs. The `courses_fts` shadow
 *      table keeps its existing PascalCase column names so PHP queries
 *      against it keep working until those entrypoints are migrated.
 *   4. Recreates the audit triggers (`audit_courses_ins/upd/del`) on
 *      `_courses` with snake_case JSON keys in the audit payload. Historical
 *      audit_log rows retain PascalCase keys (cleanly partitioned by event
 *      date if a consumer needs to differentiate).
 *   5. Creates a compatibility VIEW named `courses` that exposes the
 *      PascalCase column names PHP code expects today.
 *   6. Creates `courses_view_insert/update/delete` INSTEAD OF triggers on
 *      that view to translate writes to `_courses`.
 *
 * Result: existing PHP that queries `SELECT CourseID FROM courses` or writes
 * to it continues to work unchanged. Readers/writers will be migrated to
 * `_courses` directly (with snake_case columns) entrypoint-by-entrypoint
 * in follow-up commits. Once everything is migrated, the view + INSTEAD OF
 * triggers can be dropped and `_courses` renamed back to `courses` (E.3).
 *
 * Run once: php tools/migrate_rename_courses_pascalcase.php
 */

require_once __DIR__ . '/../includes/db_connection.php';

// ---------------------------------------------------------------------------
// Idempotency check
// ---------------------------------------------------------------------------
$existingStorage = $db->query("SELECT type FROM sqlite_master WHERE name='_courses'")->fetchColumn();
if ($existingStorage === 'table') {
    echo "_courses already exists; migration appears complete.\n";
    exit(0);
}
$coursesType = $db->query("SELECT type FROM sqlite_master WHERE name='courses'")->fetchColumn();
if ($coursesType !== 'table') {
    fwrite(STDERR, "Expected `courses` to be a table; found: " . var_export($coursesType, true) . "\n");
    exit(1);
}

// ---------------------------------------------------------------------------
// Column rename map (PascalCase → snake_case)
// ---------------------------------------------------------------------------
$renames = [
    'CourseID'             => 'course_id',
    'Status'               => 'status',
    'CourseName'           => 'course_name',
    'CourseShort'          => 'course_short',
    'ItemCode'             => 'item_code',
    'ClassTimes'           => 'class_times',
    'ClassDays'            => 'class_days',
    'ELM'                  => 'elm',
    'PreWork'              => 'pre_work',
    'PostWork'             => 'post_work',
    'MinMax'               => 'min_max',
    'CourseNotes'          => 'course_notes',
    'Requested'            => 'requested',
    'EffectiveDate'        => 'effective_date',
    'CourseDescription'    => 'course_description',
    'CourseAbstract'       => 'course_abstract',
    'Prerequisites'        => 'prerequisites',
    'Keywords'             => 'keywords',
    'ProjectNumber'        => 'project_number',
    'Responsibility'       => 'responsibility',
    'ServiceLine'          => 'service_line',
    'STOB'                 => 'stob',
    'MinEnroll'            => 'min_enroll',
    'MaxEnroll'            => 'max_enroll',
    'StartTime'            => 'start_time',
    'EndTime'              => 'end_time',
    'Color'                => 'color',
    'Featured'             => 'featured',
    'EvaluationsLink'      => 'evaluations_link',
    'LearningHubPartner'   => 'learninghub_partner_id',
    'Alchemer'             => 'alchemer',
    'Levels'               => 'levels',
    'Reporting'            => 'reporting',
    'PathLAN'              => 'path_lan',
    'PathStaging'          => 'path_staging',
    'PathLive'             => 'path_live',
    'PathNIK'              => 'path_nik',
    'isMoodle'             => 'is_moodle',
    'ELMCourseID'          => 'elm_course_id',
    'Modified'             => 'modified_at',
    'Platform'             => 'platform',
    'RegistrationLink'     => 'registration_link',
    'CourseNameSlug'       => 'course_name_slug',
    'OpenAccessOptin'      => 'open_access_optin',
    'HubIncludeSync'       => 'hub_include_sync',
    'CHEFSFormID'          => 'chefs_form_id',
];

$db->beginTransaction();

try {
    echo "Dropping FTS triggers on courses...\n";
    $db->exec("DROP TRIGGER IF EXISTS courses_fts_insert");
    $db->exec("DROP TRIGGER IF EXISTS courses_fts_update");
    $db->exec("DROP TRIGGER IF EXISTS courses_fts_delete");

    echo "Dropping audit triggers on courses...\n";
    $db->exec("DROP TRIGGER IF EXISTS audit_courses_ins");
    $db->exec("DROP TRIGGER IF EXISTS audit_courses_upd");
    $db->exec("DROP TRIGGER IF EXISTS audit_courses_del");

    echo "Renaming table courses → _courses...\n";
    $db->exec("ALTER TABLE courses RENAME TO _courses");

    echo "Renaming " . count($renames) . " columns to snake_case...\n";
    foreach ($renames as $old => $new) {
        $db->exec("ALTER TABLE _courses RENAME COLUMN \"$old\" TO \"$new\"");
    }

    echo "Recreating FTS triggers on _courses...\n";
    $db->exec(<<<'SQL'
CREATE TRIGGER courses_fts_insert AFTER INSERT ON _courses BEGIN
    INSERT INTO courses_fts(rowid, CourseID, CourseName, CourseShort, ItemCode, CourseDescription, CourseAbstract, Keywords, Prerequisites)
    VALUES (new.rowid, new.course_id, new.course_name, new.course_short, new.item_code, new.course_description, new.course_abstract, new.keywords, new.prerequisites);
END
SQL);
    $db->exec(<<<'SQL'
CREATE TRIGGER courses_fts_update AFTER UPDATE ON _courses BEGIN
    INSERT INTO courses_fts(courses_fts, rowid, CourseID, CourseName, CourseShort, ItemCode, CourseDescription, CourseAbstract, Keywords, Prerequisites)
    VALUES ('delete', old.rowid, old.course_id, old.course_name, old.course_short, old.item_code, old.course_description, old.course_abstract, old.keywords, old.prerequisites);
    INSERT INTO courses_fts(rowid, CourseID, CourseName, CourseShort, ItemCode, CourseDescription, CourseAbstract, Keywords, Prerequisites)
    VALUES (new.rowid, new.course_id, new.course_name, new.course_short, new.item_code, new.course_description, new.course_abstract, new.keywords, new.prerequisites);
END
SQL);
    $db->exec(<<<'SQL'
CREATE TRIGGER courses_fts_delete AFTER DELETE ON _courses BEGIN
    INSERT INTO courses_fts(courses_fts, rowid, CourseID, CourseName, CourseShort, ItemCode, CourseDescription, CourseAbstract, Keywords, Prerequisites)
    VALUES ('delete', old.rowid, old.course_id, old.course_name, old.course_short, old.item_code, old.course_description, old.course_abstract, old.keywords, old.prerequisites);
END
SQL);

    echo "Recreating audit triggers on _courses with snake_case keys...\n";
    $db->exec(<<<'SQL'
CREATE TRIGGER audit_courses_ins AFTER INSERT ON _courses BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses.inserted', 'courses', NEW.course_id, 'insert', audit_actor(), audit_ip(),
        json_patch(json_patch(
            json_object('course_id', NEW.course_id, 'status', NEW.status, 'course_name', NEW.course_name,
                'course_short', NEW.course_short, 'item_code', NEW.item_code, 'class_times', NEW.class_times,
                'class_days', NEW.class_days, 'elm', NEW.elm, 'pre_work', NEW.pre_work, 'post_work', NEW.post_work,
                'min_max', NEW.min_max, 'course_notes', NEW.course_notes,
                'requested', NEW.requested, 'requested_by_person_id', NEW.requested_by_person_id, 'effective_date', NEW.effective_date,
                'course_description', NEW.course_description, 'course_abstract', NEW.course_abstract,
                'prerequisites', NEW.prerequisites, 'keywords', NEW.keywords),
            json_object('project_number', NEW.project_number, 'responsibility', NEW.responsibility,
                'service_line', NEW.service_line, 'stob', NEW.stob, 'min_enroll', NEW.min_enroll,
                'max_enroll', NEW.max_enroll, 'start_time', NEW.start_time, 'end_time', NEW.end_time,
                'color', NEW.color, 'featured', NEW.featured,
                'evaluations_link', NEW.evaluations_link, 'learninghub_partner_id', NEW.learninghub_partner_id,
                'alchemer', NEW.alchemer,
                'topic_id', NEW.topic_id, 'audience_id', NEW.audience_id,
                'delivery_method_id', NEW.delivery_method_id, 'levels', NEW.levels)),
            json_object('reporting', NEW.reporting, 'path_lan', NEW.path_lan, 'path_staging', NEW.path_staging,
                'path_live', NEW.path_live, 'path_nik', NEW.path_nik,
                'is_moodle', NEW.is_moodle, 'elm_course_id', NEW.elm_course_id,
                'modified_at', NEW.modified_at, 'modified_by_person_id', NEW.modified_by_person_id,
                'platform', NEW.platform, 'hub_published', NEW.hub_published,
                'registration_link', NEW.registration_link, 'course_name_slug', NEW.course_name_slug,
                'hub_expires_at', NEW.hub_expires_at, 'open_access_optin', NEW.open_access_optin,
                'hub_include_sync', NEW.hub_include_sync, 'hub_persistent', NEW.hub_persistent,
                'hub_persist_message', NEW.hub_persist_message,
                'hub_persist_state', NEW.hub_persist_state,
                'repository_url', NEW.repository_url, 'legacy_content_folder', NEW.legacy_content_folder, 'legacy_content_source', NEW.legacy_content_source,
                'chefs_form_id', NEW.chefs_form_id,
                'course_model', NEW.course_model, 'revoke_access_on_completion', NEW.revoke_access_on_completion)));
END
SQL);
    $db->exec(<<<'SQL'
CREATE TRIGGER audit_courses_upd AFTER UPDATE ON _courses BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('courses.updated', 'courses', NEW.course_id, 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_patch(json_patch(
                json_object('course_id', OLD.course_id, 'status', OLD.status, 'course_name', OLD.course_name,
                    'course_short', OLD.course_short, 'item_code', OLD.item_code, 'class_times', OLD.class_times,
                    'class_days', OLD.class_days, 'elm', OLD.elm, 'pre_work', OLD.pre_work, 'post_work', OLD.post_work,
                    'min_max', OLD.min_max, 'course_notes', OLD.course_notes,
                    'requested', OLD.requested, 'requested_by_person_id', OLD.requested_by_person_id, 'effective_date', OLD.effective_date,
                    'course_description', OLD.course_description, 'course_abstract', OLD.course_abstract,
                    'prerequisites', OLD.prerequisites, 'keywords', OLD.keywords),
                json_object('project_number', OLD.project_number, 'responsibility', OLD.responsibility,
                    'service_line', OLD.service_line, 'stob', OLD.stob, 'min_enroll', OLD.min_enroll,
                    'max_enroll', OLD.max_enroll, 'start_time', OLD.start_time, 'end_time', OLD.end_time,
                    'color', OLD.color, 'featured', OLD.featured,
                    'evaluations_link', OLD.evaluations_link, 'learninghub_partner_id', OLD.learninghub_partner_id,
                    'alchemer', OLD.alchemer,
                    'topic_id', OLD.topic_id, 'audience_id', OLD.audience_id,
                    'delivery_method_id', OLD.delivery_method_id, 'levels', OLD.levels)),
                json_object('reporting', OLD.reporting, 'path_lan', OLD.path_lan, 'path_staging', OLD.path_staging,
                    'path_live', OLD.path_live, 'path_nik', OLD.path_nik,
                    'is_moodle', OLD.is_moodle, 'elm_course_id', OLD.elm_course_id,
                    'modified_at', OLD.modified_at, 'modified_by_person_id', OLD.modified_by_person_id,
                    'platform', OLD.platform, 'hub_published', OLD.hub_published,
                    'registration_link', OLD.registration_link, 'course_name_slug', OLD.course_name_slug,
                    'hub_expires_at', OLD.hub_expires_at, 'open_access_optin', OLD.open_access_optin,
                    'hub_include_sync', OLD.hub_include_sync, 'hub_persistent', OLD.hub_persistent,
                    'hub_persist_message', OLD.hub_persist_message,
                    'hub_persist_state', OLD.hub_persist_state,
                    'repository_url', OLD.repository_url, 'legacy_content_folder', OLD.legacy_content_folder, 'legacy_content_source', OLD.legacy_content_source,
                    'chefs_form_id', OLD.chefs_form_id,
                    'course_model', OLD.course_model, 'revoke_access_on_completion', OLD.revoke_access_on_completion)),
            json_patch(json_patch(
                json_object('course_id', NEW.course_id, 'status', NEW.status, 'course_name', NEW.course_name,
                    'course_short', NEW.course_short, 'item_code', NEW.item_code, 'class_times', NEW.class_times,
                    'class_days', NEW.class_days, 'elm', NEW.elm, 'pre_work', NEW.pre_work, 'post_work', NEW.post_work,
                    'min_max', NEW.min_max, 'course_notes', NEW.course_notes,
                    'requested', NEW.requested, 'requested_by_person_id', NEW.requested_by_person_id, 'effective_date', NEW.effective_date,
                    'course_description', NEW.course_description, 'course_abstract', NEW.course_abstract,
                    'prerequisites', NEW.prerequisites, 'keywords', NEW.keywords),
                json_object('project_number', NEW.project_number, 'responsibility', NEW.responsibility,
                    'service_line', NEW.service_line, 'stob', NEW.stob, 'min_enroll', NEW.min_enroll,
                    'max_enroll', NEW.max_enroll, 'start_time', NEW.start_time, 'end_time', NEW.end_time,
                    'color', NEW.color, 'featured', NEW.featured,
                    'evaluations_link', NEW.evaluations_link, 'learninghub_partner_id', NEW.learninghub_partner_id,
                    'alchemer', NEW.alchemer,
                    'topic_id', NEW.topic_id, 'audience_id', NEW.audience_id,
                    'delivery_method_id', NEW.delivery_method_id, 'levels', NEW.levels)),
                json_object('reporting', NEW.reporting, 'path_lan', NEW.path_lan, 'path_staging', NEW.path_staging,
                    'path_live', NEW.path_live, 'path_nik', NEW.path_nik,
                    'is_moodle', NEW.is_moodle, 'elm_course_id', NEW.elm_course_id,
                    'modified_at', NEW.modified_at, 'modified_by_person_id', NEW.modified_by_person_id,
                    'platform', NEW.platform, 'hub_published', NEW.hub_published,
                    'registration_link', NEW.registration_link, 'course_name_slug', NEW.course_name_slug,
                    'hub_expires_at', NEW.hub_expires_at, 'open_access_optin', NEW.open_access_optin,
                    'hub_include_sync', NEW.hub_include_sync, 'hub_persistent', NEW.hub_persistent,
                    'hub_persist_message', NEW.hub_persist_message,
                    'hub_persist_state', NEW.hub_persist_state,
                    'repository_url', NEW.repository_url, 'legacy_content_folder', NEW.legacy_content_folder, 'legacy_content_source', NEW.legacy_content_source,
                    'chefs_form_id', NEW.chefs_form_id,
                    'course_model', NEW.course_model, 'revoke_access_on_completion', NEW.revoke_access_on_completion))));
END
SQL);
    $db->exec(<<<'SQL'
CREATE TRIGGER audit_courses_del AFTER DELETE ON _courses BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses.deleted', 'courses', OLD.course_id, 'delete', audit_actor(), audit_ip(),
        json_patch(json_patch(
            json_object('course_id', OLD.course_id, 'status', OLD.status, 'course_name', OLD.course_name,
                'course_short', OLD.course_short, 'item_code', OLD.item_code, 'class_times', OLD.class_times,
                'class_days', OLD.class_days, 'elm', OLD.elm, 'pre_work', OLD.pre_work, 'post_work', OLD.post_work,
                'min_max', OLD.min_max, 'course_notes', OLD.course_notes,
                'requested', OLD.requested, 'requested_by_person_id', OLD.requested_by_person_id, 'effective_date', OLD.effective_date,
                'course_description', OLD.course_description, 'course_abstract', OLD.course_abstract,
                'prerequisites', OLD.prerequisites, 'keywords', OLD.keywords),
            json_object('project_number', OLD.project_number, 'responsibility', OLD.responsibility,
                'service_line', OLD.service_line, 'stob', OLD.stob, 'min_enroll', OLD.min_enroll,
                'max_enroll', OLD.max_enroll, 'start_time', OLD.start_time, 'end_time', OLD.end_time,
                'color', OLD.color, 'featured', OLD.featured,
                'evaluations_link', OLD.evaluations_link, 'learninghub_partner_id', OLD.learninghub_partner_id,
                'alchemer', OLD.alchemer,
                'topic_id', OLD.topic_id, 'audience_id', OLD.audience_id,
                'delivery_method_id', OLD.delivery_method_id, 'levels', OLD.levels)),
            json_object('reporting', OLD.reporting, 'path_lan', OLD.path_lan, 'path_staging', OLD.path_staging,
                'path_live', OLD.path_live, 'path_nik', OLD.path_nik,
                'is_moodle', OLD.is_moodle, 'elm_course_id', OLD.elm_course_id,
                'modified_at', OLD.modified_at, 'modified_by_person_id', OLD.modified_by_person_id,
                'platform', OLD.platform, 'hub_published', OLD.hub_published,
                'registration_link', OLD.registration_link, 'course_name_slug', OLD.course_name_slug,
                'hub_expires_at', OLD.hub_expires_at, 'open_access_optin', OLD.open_access_optin,
                'hub_include_sync', OLD.hub_include_sync, 'hub_persistent', OLD.hub_persistent,
                'hub_persist_message', OLD.hub_persist_message,
                'hub_persist_state', OLD.hub_persist_state,
                'repository_url', OLD.repository_url, 'legacy_content_folder', OLD.legacy_content_folder, 'legacy_content_source', OLD.legacy_content_source,
                'chefs_form_id', OLD.chefs_form_id,
                'course_model', OLD.course_model, 'revoke_access_on_completion', OLD.revoke_access_on_completion)));
END
SQL);

    echo "Creating compatibility view `courses`...\n";
    // _courses.rowid is exposed so FTS5 (content='courses', content_rowid='rowid')
    // can still resolve content lookups when the FTS5 module reads through the view.
    $db->exec(<<<'SQL'
CREATE VIEW courses AS
SELECT
    _courses.rowid         AS rowid,
    course_id              AS CourseID,
    status                 AS Status,
    course_name            AS CourseName,
    course_short           AS CourseShort,
    item_code              AS ItemCode,
    class_times            AS ClassTimes,
    class_days             AS ClassDays,
    elm                    AS ELM,
    pre_work               AS PreWork,
    post_work              AS PostWork,
    min_max                AS MinMax,
    course_notes           AS CourseNotes,
    requested              AS Requested,
    requested_by_person_id,
    effective_date         AS EffectiveDate,
    course_description     AS CourseDescription,
    course_abstract        AS CourseAbstract,
    prerequisites          AS Prerequisites,
    keywords               AS Keywords,
    project_number         AS ProjectNumber,
    responsibility         AS Responsibility,
    service_line           AS ServiceLine,
    stob                   AS STOB,
    min_enroll             AS MinEnroll,
    max_enroll             AS MaxEnroll,
    start_time             AS StartTime,
    end_time               AS EndTime,
    color                  AS Color,
    featured               AS Featured,
    evaluations_link       AS EvaluationsLink,
    learninghub_partner_id AS LearningHubPartner,
    alchemer               AS Alchemer,
    topic_id,
    audience_id,
    delivery_method_id,
    levels                 AS Levels,
    reporting              AS Reporting,
    path_lan               AS PathLAN,
    path_staging           AS PathStaging,
    path_live              AS PathLive,
    path_nik               AS PathNIK,
    is_moodle              AS isMoodle,
    elm_course_id          AS ELMCourseID,
    modified_at            AS Modified,
    modified_by_person_id,
    platform               AS Platform,
    hub_published,
    registration_link      AS RegistrationLink,
    course_name_slug       AS CourseNameSlug,
    open_access_optin      AS OpenAccessOptin,
    hub_include_sync       AS HubIncludeSync,
    hub_persistent,
    hub_persist_state,
    hub_persist_message,
    hub_expires_at,
    repository_url,
    legacy_content_folder,
    chefs_form_id          AS CHEFSFormID,
    legacy_content_source,
    course_model,
    revoke_access_on_completion
FROM _courses
SQL);

    echo "Creating INSTEAD OF triggers on `courses` view...\n";
    $db->exec(<<<'SQL'
CREATE TRIGGER courses_view_insert INSTEAD OF INSERT ON courses
BEGIN
    INSERT INTO _courses (
        course_id, status, course_name, course_short, item_code, class_times, class_days,
        elm, pre_work, post_work, min_max, course_notes, requested, requested_by_person_id,
        effective_date, course_description, course_abstract, prerequisites, keywords,
        project_number, responsibility, service_line, stob, min_enroll, max_enroll,
        start_time, end_time, color, featured, evaluations_link, learninghub_partner_id,
        alchemer, topic_id, audience_id, delivery_method_id, levels, reporting,
        path_lan, path_staging, path_live, path_nik, is_moodle, elm_course_id, modified_at,
        modified_by_person_id, platform, hub_published, registration_link, course_name_slug,
        open_access_optin, hub_include_sync, hub_persistent, hub_persist_state,
        hub_persist_message, hub_expires_at, repository_url, legacy_content_folder,
        chefs_form_id, legacy_content_source, course_model, revoke_access_on_completion
    ) VALUES (
        NEW.CourseID, NEW.Status, NEW.CourseName, NEW.CourseShort, NEW.ItemCode, NEW.ClassTimes, NEW.ClassDays,
        NEW.ELM, NEW.PreWork, NEW.PostWork, NEW.MinMax, NEW.CourseNotes, NEW.Requested, NEW.requested_by_person_id,
        NEW.EffectiveDate, NEW.CourseDescription, NEW.CourseAbstract, NEW.Prerequisites, NEW.Keywords,
        NEW.ProjectNumber, NEW.Responsibility, NEW.ServiceLine, NEW.STOB, NEW.MinEnroll, NEW.MaxEnroll,
        NEW.StartTime, NEW.EndTime, NEW.Color, COALESCE(NEW.Featured, 0), NEW.EvaluationsLink, NEW.LearningHubPartner,
        NEW.Alchemer, NEW.topic_id, NEW.audience_id, NEW.delivery_method_id, NEW.Levels, NEW.Reporting,
        NEW.PathLAN, NEW.PathStaging, NEW.PathLive, NEW.PathNIK, COALESCE(NEW.isMoodle, 0), NEW.ELMCourseID, NEW.Modified,
        NEW.modified_by_person_id, NEW.Platform, COALESCE(NEW.hub_published, 0), NEW.RegistrationLink, NEW.CourseNameSlug,
        NEW.OpenAccessOptin, NEW.HubIncludeSync, COALESCE(NEW.hub_persistent, 0), NEW.hub_persist_state,
        NEW.hub_persist_message, NEW.hub_expires_at, NEW.repository_url, NEW.legacy_content_folder,
        NEW.CHEFSFormID, COALESCE(NEW.legacy_content_source, 'learning'),
        COALESCE(NEW.course_model, 'catalog'), COALESCE(NEW.revoke_access_on_completion, 0)
    );
END
SQL);

    $db->exec(<<<'SQL'
CREATE TRIGGER courses_view_update INSTEAD OF UPDATE ON courses
BEGIN
    UPDATE _courses SET
        course_id              = NEW.CourseID,
        status                 = NEW.Status,
        course_name            = NEW.CourseName,
        course_short           = NEW.CourseShort,
        item_code              = NEW.ItemCode,
        class_times            = NEW.ClassTimes,
        class_days             = NEW.ClassDays,
        elm                    = NEW.ELM,
        pre_work               = NEW.PreWork,
        post_work              = NEW.PostWork,
        min_max                = NEW.MinMax,
        course_notes           = NEW.CourseNotes,
        requested              = NEW.Requested,
        requested_by_person_id = NEW.requested_by_person_id,
        effective_date         = NEW.EffectiveDate,
        course_description     = NEW.CourseDescription,
        course_abstract        = NEW.CourseAbstract,
        prerequisites          = NEW.Prerequisites,
        keywords               = NEW.Keywords,
        project_number         = NEW.ProjectNumber,
        responsibility         = NEW.Responsibility,
        service_line           = NEW.ServiceLine,
        stob                   = NEW.STOB,
        min_enroll             = NEW.MinEnroll,
        max_enroll             = NEW.MaxEnroll,
        start_time             = NEW.StartTime,
        end_time               = NEW.EndTime,
        color                  = NEW.Color,
        featured               = NEW.Featured,
        evaluations_link       = NEW.EvaluationsLink,
        learninghub_partner_id = NEW.LearningHubPartner,
        alchemer               = NEW.Alchemer,
        topic_id               = NEW.topic_id,
        audience_id            = NEW.audience_id,
        delivery_method_id     = NEW.delivery_method_id,
        levels                 = NEW.Levels,
        reporting              = NEW.Reporting,
        path_lan               = NEW.PathLAN,
        path_staging           = NEW.PathStaging,
        path_live              = NEW.PathLive,
        path_nik               = NEW.PathNIK,
        is_moodle              = NEW.isMoodle,
        elm_course_id          = NEW.ELMCourseID,
        modified_at            = NEW.Modified,
        modified_by_person_id  = NEW.modified_by_person_id,
        platform               = NEW.Platform,
        hub_published          = NEW.hub_published,
        registration_link      = NEW.RegistrationLink,
        course_name_slug       = NEW.CourseNameSlug,
        open_access_optin      = NEW.OpenAccessOptin,
        hub_include_sync       = NEW.HubIncludeSync,
        hub_persistent         = NEW.hub_persistent,
        hub_persist_state      = NEW.hub_persist_state,
        hub_persist_message    = NEW.hub_persist_message,
        hub_expires_at         = NEW.hub_expires_at,
        repository_url         = NEW.repository_url,
        legacy_content_folder  = NEW.legacy_content_folder,
        chefs_form_id          = NEW.CHEFSFormID,
        legacy_content_source  = NEW.legacy_content_source,
        course_model           = NEW.course_model,
        revoke_access_on_completion = NEW.revoke_access_on_completion
    WHERE course_id = OLD.CourseID;
END
SQL);

    $db->exec(<<<'SQL'
CREATE TRIGGER courses_view_delete INSTEAD OF DELETE ON courses
BEGIN
    DELETE FROM _courses WHERE course_id = OLD.CourseID;
END
SQL);

    $db->commit();
    echo "Done.\n";
} catch (\Throwable $e) {
    $db->rollBack();
    fwrite(STDERR, "Migration failed: " . $e->getMessage() . "\n");
    exit(1);
}
