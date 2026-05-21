<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Phase E.1 closeout migration: drop the `courses` compatibility view,
 * rename `_courses` → `courses`, and flip the FTS5 shadow to snake_case.
 *
 * Tracking: #83 (database normalization cleanup) — see
 * docs/assessments/overall-technical/database-normalization-review-addendum-2026-05-19.md
 *
 * This is the final step of Phase E.1. After this runs, the schema is in
 * its end state: a single `courses` table with snake_case columns, no
 * compatibility view, and FTS5 shadow columns that match the underlying
 * table.
 *
 * Sequence (in one transaction):
 *   1. Drop INSTEAD OF triggers on the `courses` view
 *   2. Drop FTS triggers (fire on `_courses` with snake_case refs)
 *   3. Drop audit triggers (fire on `_courses`)
 *   4. Drop the `courses` view
 *   5. Drop the `courses_fts` shadow (its PascalCase columns are about to
 *      stop matching the underlying table; rebuilt below)
 *   6. ALTER TABLE _courses RENAME TO courses
 *      (SQLite ≥3.25 auto-updates FK references in classes, courses_people,
 *      courses_links, courses_notes, courses_changes,
 *      courses_development_partners; we're on 3.43+)
 *   7. Recreate `courses_fts` with snake_case columns and content='courses'
 *   8. Recreate FTS triggers on `courses` (the table now) with snake_case refs
 *   9. Recreate audit triggers on `courses` with snake_case refs / JSON keys
 *  10. Rebuild the FTS index
 *
 * Run once: php tools/migrate_drop_courses_view.php
 */

require_once __DIR__ . '/../includes/db_connection.php';

// ---------------------------------------------------------------------------
// Idempotency check
// ---------------------------------------------------------------------------
$viewExists = $db->query("SELECT type FROM sqlite_master WHERE name='courses'")->fetchColumn();
if ($viewExists === 'table') {
    echo "courses is already a table; closeout appears complete.\n";
    exit(0);
}
if ($viewExists !== 'view') {
    fwrite(STDERR, "Expected `courses` to be a view; found: " . var_export($viewExists, true) . "\n");
    exit(1);
}

$storageExists = $db->query("SELECT type FROM sqlite_master WHERE name='_courses'")->fetchColumn();
if ($storageExists !== 'table') {
    fwrite(STDERR, "Expected `_courses` storage table; found: " . var_export($storageExists, true) . "\n");
    exit(1);
}

$db->beginTransaction();

try {
    echo "Dropping INSTEAD OF triggers on courses view...\n";
    $db->exec("DROP TRIGGER IF EXISTS courses_view_insert");
    $db->exec("DROP TRIGGER IF EXISTS courses_view_update");
    $db->exec("DROP TRIGGER IF EXISTS courses_view_delete");

    echo "Dropping FTS triggers on _courses...\n";
    $db->exec("DROP TRIGGER IF EXISTS courses_fts_insert");
    $db->exec("DROP TRIGGER IF EXISTS courses_fts_update");
    $db->exec("DROP TRIGGER IF EXISTS courses_fts_delete");

    echo "Dropping audit triggers on _courses...\n";
    $db->exec("DROP TRIGGER IF EXISTS audit_courses_ins");
    $db->exec("DROP TRIGGER IF EXISTS audit_courses_upd");
    $db->exec("DROP TRIGGER IF EXISTS audit_courses_del");

    echo "Dropping compatibility view `courses`...\n";
    $db->exec("DROP VIEW IF EXISTS courses");

    echo "Dropping FTS5 shadow `courses_fts` (will be rebuilt below)...\n";
    $db->exec("DROP TABLE IF EXISTS courses_fts");

    // Before the rename, resync any drifted triggers in the rest of the
    // database. SQLite's ALTER TABLE RENAME validates every trigger
    // schema-wide, so a stale trigger anywhere will abort us. The classes
    // audit triggers historically drifted out of sync with #104 (which
    // dropped Assigned/CheckedBy/Shipper/RequestedBy/ModifiedBy/etc.),
    // and the older resync script in tools/ uses pre-#104 definitions —
    // we recreate them inline here from the canonical post-#104 shape.
    $classesAuditNeedsResync = $db->query(
        "SELECT 1 FROM sqlite_master WHERE type='trigger' AND name='audit_classes_ins'"
        . " AND (sql LIKE '%NEW.Assigned,%' OR sql LIKE '%NEW.RequestedBy%'"
        . " OR sql LIKE '%NEW.ModifiedBy%' OR sql LIKE '%NEW.CheckedBy%'"
        . " OR sql LIKE '%NEW.Shipper%' OR sql LIKE '%NEW.Facilitating%'"
        . " OR sql LIKE '%NEW.avAssigned%')"
    )->fetchColumn();
    if ($classesAuditNeedsResync) {
        echo "Resyncing drifted classes audit triggers to current schema...\n";
        $db->exec("DROP TRIGGER IF EXISTS audit_classes_ins");
        $db->exec("DROP TRIGGER IF EXISTS audit_classes_upd");
        $db->exec("DROP TRIGGER IF EXISTS audit_classes_del");
        recreateClassesAuditTriggers($db);
    }

    echo "Renaming _courses → courses...\n";
    $db->exec("ALTER TABLE _courses RENAME TO courses");

    echo "Recreating courses_fts with snake_case columns...\n";
    $db->exec(<<<'SQL'
CREATE VIRTUAL TABLE courses_fts USING fts5(
    course_id UNINDEXED,
    course_name,
    course_short,
    item_code,
    course_description,
    course_abstract,
    keywords,
    prerequisites,
    content='courses',
    content_rowid='rowid'
)
SQL);

    echo "Recreating FTS triggers on courses...\n";
    $db->exec(<<<'SQL'
CREATE TRIGGER courses_fts_insert AFTER INSERT ON courses BEGIN
    INSERT INTO courses_fts(rowid, course_id, course_name, course_short, item_code, course_description, course_abstract, keywords, prerequisites)
    VALUES (new.rowid, new.course_id, new.course_name, new.course_short, new.item_code, new.course_description, new.course_abstract, new.keywords, new.prerequisites);
END
SQL);
    $db->exec(<<<'SQL'
CREATE TRIGGER courses_fts_update AFTER UPDATE ON courses BEGIN
    INSERT INTO courses_fts(courses_fts, rowid, course_id, course_name, course_short, item_code, course_description, course_abstract, keywords, prerequisites)
    VALUES ('delete', old.rowid, old.course_id, old.course_name, old.course_short, old.item_code, old.course_description, old.course_abstract, old.keywords, old.prerequisites);
    INSERT INTO courses_fts(rowid, course_id, course_name, course_short, item_code, course_description, course_abstract, keywords, prerequisites)
    VALUES (new.rowid, new.course_id, new.course_name, new.course_short, new.item_code, new.course_description, new.course_abstract, new.keywords, new.prerequisites);
END
SQL);
    $db->exec(<<<'SQL'
CREATE TRIGGER courses_fts_delete AFTER DELETE ON courses BEGIN
    INSERT INTO courses_fts(courses_fts, rowid, course_id, course_name, course_short, item_code, course_description, course_abstract, keywords, prerequisites)
    VALUES ('delete', old.rowid, old.course_id, old.course_name, old.course_short, old.item_code, old.course_description, old.course_abstract, old.keywords, old.prerequisites);
END
SQL);

    echo "Recreating audit triggers on courses...\n";
    $db->exec(<<<'SQL'
CREATE TRIGGER audit_courses_ins AFTER INSERT ON courses BEGIN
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
CREATE TRIGGER audit_courses_upd AFTER UPDATE ON courses BEGIN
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
CREATE TRIGGER audit_courses_del AFTER DELETE ON courses BEGIN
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

    echo "Rebuilding FTS index...\n";
    $db->exec("INSERT INTO courses_fts(courses_fts) VALUES('rebuild')");

    $db->commit();
    echo "Done.\n";
} catch (\Throwable $e) {
    $db->rollBack();
    fwrite(STDERR, "Migration failed: " . $e->getMessage() . "\n");
    exit(1);
}

/**
 * Recreate the three classes audit triggers from the canonical schema.sql
 * shape (post-#104, after Facilitating/avAssigned/Assigned/CheckedBy/
 * Shipper/RequestedBy/ModifiedBy were dropped).
 */
function recreateClassesAuditTriggers(PDO $db): void
{
    $db->exec(<<<'SQL'
CREATE TRIGGER audit_classes_ins AFTER INSERT ON classes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('classes.inserted', 'classes', NEW.ClassID, 'insert', audit_actor(), audit_ip(),
        json_patch(json_patch(
            json_object('ClassID', NEW.ClassID, 'Status', NEW.Status, 'Requested', NEW.Requested,
                'requested_by_person_id', NEW.requested_by_person_id, 'Dedicated', NEW.Dedicated, 'CourseID', NEW.CourseID,
                'CourseName', NEW.CourseName, 'ItemCode', NEW.ItemCode, 'StartDate', NEW.StartDate,
                'EndDate', NEW.EndDate, 'Times', NEW.Times, 'MinEnroll', NEW.MinEnroll,
                'MaxEnroll', NEW.MaxEnroll, 'ShipDate', NEW.ShipDate,
                'WebinarLink', NEW.WebinarLink, 'WebinarDate', NEW.WebinarDate, 'CourseDays', NEW.CourseDays,
                'Enrolled', NEW.Enrolled),
            json_object('ReservedSeats', NEW.ReservedSeats,
                'PendingApproval', NEW.PendingApproval, 'Waitlisted', NEW.Waitlisted,
                'Dropped', NEW.Dropped, 'VenueID', NEW.VenueID, 'VenueName', NEW.VenueName,
                'VenueCity', NEW.VenueCity, 'VenueAddress', NEW.VenueAddress,
                'VenuePostalCode', NEW.VenuePostalCode, 'VenueContactName', NEW.VenueContactName,
                'VenuePhone', NEW.VenuePhone, 'VenueEmail', NEW.VenueEmail,
                'VenueAttention', NEW.VenueAttention, 'RequestNotes', NEW.RequestNotes,
                'Boxes', NEW.Boxes, 'Weight', NEW.Weight,
                'Courier', NEW.Courier, 'TrackingOut', NEW.TrackingOut)),
            json_object('TrackingIn', NEW.TrackingIn,
                'AttendanceReturned', NEW.AttendanceReturned, 'EvaluationsReturned', NEW.EvaluationsReturned,
                'VenueNotified', NEW.VenueNotified, 'Modified', NEW.Modified, 'modified_by_person_id', NEW.modified_by_person_id,
                'assigned_person_id', NEW.assigned_person_id, 'DeliveryMethod', NEW.DeliveryMethod,
                'CourseCategory', NEW.CourseCategory, 'Region', NEW.Region, 'ShippingStatus', NEW.ShippingStatus, 'PickupIn', NEW.PickupIn,
                'venueCost', NEW.venueCost, 'venueBEO', NEW.venueBEO,
                'StartTime', NEW.StartTime, 'EndTime', NEW.EndTime, 'CourseColor', NEW.CourseColor,
                'EvaluationsSent', NEW.EvaluationsSent, 'EvaluationsLink', NEW.EvaluationsLink)));
END
SQL);
    $db->exec(<<<'SQL'
CREATE TRIGGER audit_classes_upd AFTER UPDATE ON classes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('classes.updated', 'classes', NEW.ClassID, 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_patch(json_patch(
                json_object('ClassID', OLD.ClassID, 'Status', OLD.Status, 'Requested', OLD.Requested,
                    'requested_by_person_id', OLD.requested_by_person_id, 'Dedicated', OLD.Dedicated, 'CourseID', OLD.CourseID,
                    'CourseName', OLD.CourseName, 'ItemCode', OLD.ItemCode, 'StartDate', OLD.StartDate,
                    'EndDate', OLD.EndDate, 'Times', OLD.Times, 'MinEnroll', OLD.MinEnroll,
                    'MaxEnroll', OLD.MaxEnroll, 'ShipDate', OLD.ShipDate,
                    'WebinarLink', OLD.WebinarLink, 'WebinarDate', OLD.WebinarDate, 'CourseDays', OLD.CourseDays,
                    'Enrolled', OLD.Enrolled),
                json_object('ReservedSeats', OLD.ReservedSeats,
                    'PendingApproval', OLD.PendingApproval, 'Waitlisted', OLD.Waitlisted,
                    'Dropped', OLD.Dropped, 'VenueID', OLD.VenueID, 'VenueName', OLD.VenueName,
                    'VenueCity', OLD.VenueCity, 'VenueAddress', OLD.VenueAddress,
                    'VenuePostalCode', OLD.VenuePostalCode, 'VenueContactName', OLD.VenueContactName,
                    'VenuePhone', OLD.VenuePhone, 'VenueEmail', OLD.VenueEmail,
                    'VenueAttention', OLD.VenueAttention, 'RequestNotes', OLD.RequestNotes,
                    'Boxes', OLD.Boxes, 'Weight', OLD.Weight,
                    'Courier', OLD.Courier, 'TrackingOut', OLD.TrackingOut)),
                json_object('TrackingIn', OLD.TrackingIn,
                    'AttendanceReturned', OLD.AttendanceReturned, 'EvaluationsReturned', OLD.EvaluationsReturned,
                    'VenueNotified', OLD.VenueNotified, 'Modified', OLD.Modified, 'modified_by_person_id', OLD.modified_by_person_id,
                    'assigned_person_id', OLD.assigned_person_id, 'DeliveryMethod', OLD.DeliveryMethod,
                    'CourseCategory', OLD.CourseCategory, 'Region', OLD.Region, 'ShippingStatus', OLD.ShippingStatus, 'PickupIn', OLD.PickupIn,
                    'venueCost', OLD.venueCost, 'venueBEO', OLD.venueBEO,
                    'StartTime', OLD.StartTime, 'EndTime', OLD.EndTime, 'CourseColor', OLD.CourseColor,
                    'EvaluationsSent', OLD.EvaluationsSent, 'EvaluationsLink', OLD.EvaluationsLink)),
            json_patch(json_patch(
                json_object('ClassID', NEW.ClassID, 'Status', NEW.Status, 'Requested', NEW.Requested,
                    'requested_by_person_id', NEW.requested_by_person_id, 'Dedicated', NEW.Dedicated, 'CourseID', NEW.CourseID,
                    'CourseName', NEW.CourseName, 'ItemCode', NEW.ItemCode, 'StartDate', NEW.StartDate,
                    'EndDate', NEW.EndDate, 'Times', NEW.Times, 'MinEnroll', NEW.MinEnroll,
                    'MaxEnroll', NEW.MaxEnroll, 'ShipDate', NEW.ShipDate,
                    'WebinarLink', NEW.WebinarLink, 'WebinarDate', NEW.WebinarDate, 'CourseDays', NEW.CourseDays,
                    'Enrolled', NEW.Enrolled),
                json_object('ReservedSeats', NEW.ReservedSeats,
                    'PendingApproval', NEW.PendingApproval, 'Waitlisted', NEW.Waitlisted,
                    'Dropped', NEW.Dropped, 'VenueID', NEW.VenueID, 'VenueName', NEW.VenueName,
                    'VenueCity', NEW.VenueCity, 'VenueAddress', NEW.VenueAddress,
                    'VenuePostalCode', NEW.VenuePostalCode, 'VenueContactName', NEW.VenueContactName,
                    'VenuePhone', NEW.VenuePhone, 'VenueEmail', NEW.VenueEmail,
                    'VenueAttention', NEW.VenueAttention, 'RequestNotes', NEW.RequestNotes,
                    'Boxes', NEW.Boxes, 'Weight', NEW.Weight,
                    'Courier', NEW.Courier, 'TrackingOut', NEW.TrackingOut)),
                json_object('TrackingIn', NEW.TrackingIn,
                    'AttendanceReturned', NEW.AttendanceReturned, 'EvaluationsReturned', NEW.EvaluationsReturned,
                    'VenueNotified', NEW.VenueNotified, 'Modified', NEW.Modified, 'modified_by_person_id', NEW.modified_by_person_id,
                    'assigned_person_id', NEW.assigned_person_id, 'DeliveryMethod', NEW.DeliveryMethod,
                    'CourseCategory', NEW.CourseCategory, 'Region', NEW.Region, 'ShippingStatus', NEW.ShippingStatus, 'PickupIn', NEW.PickupIn,
                    'venueCost', NEW.venueCost, 'venueBEO', NEW.venueBEO,
                    'StartTime', NEW.StartTime, 'EndTime', NEW.EndTime, 'CourseColor', NEW.CourseColor,
                    'EvaluationsSent', NEW.EvaluationsSent, 'EvaluationsLink', NEW.EvaluationsLink))));
END
SQL);
    $db->exec(<<<'SQL'
CREATE TRIGGER audit_classes_del AFTER DELETE ON classes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('classes.deleted', 'classes', OLD.ClassID, 'delete', audit_actor(), audit_ip(),
        json_patch(json_patch(
            json_object('ClassID', OLD.ClassID, 'Status', OLD.Status, 'Requested', OLD.Requested,
                'requested_by_person_id', OLD.requested_by_person_id, 'Dedicated', OLD.Dedicated, 'CourseID', OLD.CourseID,
                'CourseName', OLD.CourseName, 'ItemCode', OLD.ItemCode, 'StartDate', OLD.StartDate,
                'EndDate', OLD.EndDate, 'Times', OLD.Times, 'MinEnroll', OLD.MinEnroll,
                'MaxEnroll', OLD.MaxEnroll, 'ShipDate', OLD.ShipDate,
                'WebinarLink', OLD.WebinarLink, 'WebinarDate', OLD.WebinarDate, 'CourseDays', OLD.CourseDays,
                'Enrolled', OLD.Enrolled),
            json_object('ReservedSeats', OLD.ReservedSeats,
                'PendingApproval', OLD.PendingApproval, 'Waitlisted', OLD.Waitlisted,
                'Dropped', OLD.Dropped, 'VenueID', OLD.VenueID, 'VenueName', OLD.VenueName,
                'VenueCity', OLD.VenueCity, 'VenueAddress', OLD.VenueAddress,
                'VenuePostalCode', OLD.VenuePostalCode, 'VenueContactName', OLD.VenueContactName,
                'VenuePhone', OLD.VenuePhone, 'VenueEmail', OLD.VenueEmail,
                'VenueAttention', OLD.VenueAttention, 'RequestNotes', OLD.RequestNotes,
                'Boxes', OLD.Boxes, 'Weight', OLD.Weight,
                'Courier', OLD.Courier, 'TrackingOut', OLD.TrackingOut)),
            json_object('TrackingIn', OLD.TrackingIn,
                'AttendanceReturned', OLD.AttendanceReturned, 'EvaluationsReturned', OLD.EvaluationsReturned,
                'VenueNotified', OLD.VenueNotified, 'Modified', OLD.Modified, 'modified_by_person_id', OLD.modified_by_person_id,
                'assigned_person_id', OLD.assigned_person_id, 'DeliveryMethod', OLD.DeliveryMethod,
                'CourseCategory', OLD.CourseCategory, 'Region', OLD.Region, 'ShippingStatus', OLD.ShippingStatus, 'PickupIn', OLD.PickupIn,
                'venueCost', OLD.venueCost, 'venueBEO', OLD.venueBEO,
                'StartTime', OLD.StartTime, 'EndTime', OLD.EndTime, 'CourseColor', OLD.CourseColor,
                'EvaluationsSent', OLD.EvaluationsSent, 'EvaluationsLink', OLD.EvaluationsLink)));
END
SQL);
}
