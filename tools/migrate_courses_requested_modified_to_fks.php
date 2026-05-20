<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: convert courses.RequestedBy and courses.modifiedby to *_person_id FKs.
 *
 * - Ensures a `people` row exists for IDIR='syncbot' (mirrors the existing
 *   IDIR='Imported' → AuditBot system-actor pattern). 375 courses reference
 *   syncbot across the two columns.
 * - Adds `requested_by_person_id INTEGER REFERENCES people(id)` and
 *   `modified_by_person_id INTEGER REFERENCES people(id)`.
 * - Backfills both FKs from the IDIR text via case-insensitive join.
 * - Drops the original RequestedBy and modifiedby TEXT columns.
 * - Recreates the three courses audit triggers with the new column names
 *   in their json_object payloads.
 *
 * Unmappable IDIRs (cwilton, stwilkie, mburrows, ialecsan, moallen) end up
 * NULL in the new FK columns; historical attribution remains in audit_log
 * payloads written before the drop. ~36 rows total.
 *
 * Run once:  php tools/migrate_courses_requested_modified_to_fks.php
 *
 * Prerequisite: if the courses TEXT column drop below fails with
 * "no such column: NEW.Facilitating" or NEW.avAssigned, run
 * `php tools/migrate_resync_classes_audit_triggers.php` first — that
 * indicates classes audit triggers have drifted from the canonical schema.
 */

// Use the shared connection so audit_actor()/audit_ip()/audit_diff() are
// registered — the syncbot INSERT below fires audit_people_ins.
require_once __DIR__ . '/../includes/db_connection.php';

$columns = $db->query("PRAGMA table_info(courses)")->fetchAll(PDO::FETCH_ASSOC);
$columnNames = array_column($columns, 'name');

$hasOld = in_array('RequestedBy', $columnNames, true) || in_array('modifiedby', $columnNames, true);
if (!$hasOld) {
    echo "Both columns already migrated; nothing to do.\n";
    exit(0);
}

$db->beginTransaction();

try {
    // 1. Ensure syncbot person row exists with a non-null id (mirrors the
    //    IDIR='Imported' → AuditBot pattern). people.id is INTEGER UNIQUE,
    //    not autoincrement, so we assign explicitly.
    $syncStmt = $db->prepare("SELECT id FROM people WHERE IDIR = 'syncbot' COLLATE NOCASE");
    $syncStmt->execute();
    $syncbotId = $syncStmt->fetchColumn();
    if ($syncbotId === false || $syncbotId === null || $syncbotId === '') {
        $nextId = (int)$db->query("SELECT COALESCE(MAX(id), 0) + 1 FROM people")->fetchColumn();
        if ($syncbotId === false) {
            echo "Inserting syncbot system actor into people (id=$nextId)...\n";
            $insert = $db->prepare("INSERT INTO people (id, IDIR, Name, Status, role_level) VALUES (?, 'syncbot', 'SyncBot', 'Active', 0)");
            $insert->execute([$nextId]);
        } else {
            echo "Assigning explicit id=$nextId to existing syncbot row...\n";
            $db->prepare("UPDATE people SET id = ? WHERE IDIR = 'syncbot' COLLATE NOCASE")->execute([$nextId]);
        }
        $syncbotId = $nextId;
    }
    echo "syncbot person.id = $syncbotId\n";

    // 2. Add the new FK columns if missing
    if (!in_array('requested_by_person_id', $columnNames, true)) {
        echo "Adding courses.requested_by_person_id...\n";
        $db->exec("ALTER TABLE courses ADD COLUMN requested_by_person_id INTEGER REFERENCES people(id)");
    }
    if (!in_array('modified_by_person_id', $columnNames, true)) {
        echo "Adding courses.modified_by_person_id...\n";
        $db->exec("ALTER TABLE courses ADD COLUMN modified_by_person_id INTEGER REFERENCES people(id)");
    }

    // 3. Backfill FKs from the legacy IDIR columns
    if (in_array('RequestedBy', $columnNames, true)) {
        echo "Backfilling requested_by_person_id from RequestedBy...\n";
        $db->exec("
            UPDATE courses
               SET requested_by_person_id = (
                   SELECT p.id FROM people p
                   WHERE p.IDIR = courses.RequestedBy COLLATE NOCASE
               )
             WHERE RequestedBy IS NOT NULL AND TRIM(RequestedBy) != ''
        ");
        $count = $db->query("SELECT COUNT(*) FROM courses WHERE requested_by_person_id IS NOT NULL")->fetchColumn();
        echo "  $count courses now have a non-null requested_by_person_id.\n";
    }

    if (in_array('modifiedby', $columnNames, true)) {
        echo "Backfilling modified_by_person_id from modifiedby...\n";
        $db->exec("
            UPDATE courses
               SET modified_by_person_id = (
                   SELECT p.id FROM people p
                   WHERE p.IDIR = courses.modifiedby COLLATE NOCASE
               )
             WHERE modifiedby IS NOT NULL AND TRIM(modifiedby) != ''
        ");
        $count = $db->query("SELECT COUNT(*) FROM courses WHERE modified_by_person_id IS NOT NULL")->fetchColumn();
        echo "  $count courses now have a non-null modified_by_person_id.\n";
    }

    // 4. Drop the three courses audit triggers (they reference the soon-to-be-dropped columns)
    echo "Dropping courses audit triggers...\n";
    $db->exec("DROP TRIGGER IF EXISTS audit_courses_ins");
    $db->exec("DROP TRIGGER IF EXISTS audit_courses_upd");
    $db->exec("DROP TRIGGER IF EXISTS audit_courses_del");

    // 5. Drop the old TEXT columns
    if (in_array('RequestedBy', $columnNames, true)) {
        echo "Dropping courses.RequestedBy...\n";
        $db->exec("ALTER TABLE courses DROP COLUMN RequestedBy");
    }
    if (in_array('modifiedby', $columnNames, true)) {
        echo "Dropping courses.modifiedby...\n";
        $db->exec("ALTER TABLE courses DROP COLUMN modifiedby");
    }

    // 6. Recreate the three courses audit triggers with the new FK columns in their payloads
    echo "Recreating courses audit triggers...\n";

    $db->exec(<<<'SQL'
CREATE TRIGGER audit_courses_ins AFTER INSERT ON courses BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses.inserted', 'courses', NEW.CourseID, 'insert', audit_actor(), audit_ip(),
        json_patch(json_patch(
            json_object('CourseID', NEW.CourseID, 'Status', NEW.Status, 'CourseName', NEW.CourseName,
                'CourseShort', NEW.CourseShort, 'ItemCode', NEW.ItemCode, 'ClassTimes', NEW.ClassTimes,
                'ClassDays', NEW.ClassDays, 'ELM', NEW.ELM, 'PreWork', NEW.PreWork, 'PostWork', NEW.PostWork,
                'MinMax', NEW.MinMax, 'CourseNotes', NEW.CourseNotes,
                'Requested', NEW.Requested, 'requested_by_person_id', NEW.requested_by_person_id, 'EffectiveDate', NEW.EffectiveDate,
                'CourseDescription', NEW.CourseDescription, 'CourseAbstract', NEW.CourseAbstract,
                'Prerequisites', NEW.Prerequisites, 'Keywords', NEW.Keywords),
            json_object('ProjectNumber', NEW.ProjectNumber, 'Responsibility', NEW.Responsibility,
                'ServiceLine', NEW.ServiceLine, 'STOB', NEW.STOB, 'MinEnroll', NEW.MinEnroll,
                'MaxEnroll', NEW.MaxEnroll, 'StartTime', NEW.StartTime, 'EndTime', NEW.EndTime,
                'Color', NEW.Color, 'Featured', NEW.Featured,
                'EvaluationsLink', NEW.EvaluationsLink, 'LearningHubPartner', NEW.LearningHubPartner,
                'Alchemer', NEW.Alchemer,
                'topic_id', NEW.topic_id, 'audience_id', NEW.audience_id,
                'delivery_method_id', NEW.delivery_method_id, 'Levels', NEW.Levels)),
            json_object('Reporting', NEW.Reporting, 'PathLAN', NEW.PathLAN, 'PathStaging', NEW.PathStaging,
                'PathLive', NEW.PathLive, 'PathNIK', NEW.PathNIK,
                'isMoodle', NEW.isMoodle, 'ELMCourseID', NEW.ELMCourseID,
                'Modified', NEW.Modified, 'modified_by_person_id', NEW.modified_by_person_id,
                'Platform', NEW.Platform, 'hub_published', NEW.hub_published,
                'RegistrationLink', NEW.RegistrationLink, 'CourseNameSlug', NEW.CourseNameSlug,
                'hub_expires_at', NEW.hub_expires_at, 'OpenAccessOptin', NEW.OpenAccessOptin,
                'HubIncludeSync', NEW.HubIncludeSync, 'hub_persistent', NEW.hub_persistent,
                'hub_persist_message', NEW.hub_persist_message,
                'hub_persist_state', NEW.hub_persist_state,
                'repository_url', NEW.repository_url, 'legacy_content_folder', NEW.legacy_content_folder, 'legacy_content_source', NEW.legacy_content_source,
                'course_model', NEW.course_model, 'revoke_access_on_completion', NEW.revoke_access_on_completion)));
END
SQL);

    $db->exec(<<<'SQL'
CREATE TRIGGER audit_courses_upd AFTER UPDATE ON courses BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('courses.updated', 'courses', NEW.CourseID, 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_patch(json_patch(
                json_object('CourseID', OLD.CourseID, 'Status', OLD.Status, 'CourseName', OLD.CourseName,
                    'CourseShort', OLD.CourseShort, 'ItemCode', OLD.ItemCode, 'ClassTimes', OLD.ClassTimes,
                    'ClassDays', OLD.ClassDays, 'ELM', OLD.ELM, 'PreWork', OLD.PreWork, 'PostWork', OLD.PostWork,
                    'MinMax', OLD.MinMax, 'CourseNotes', OLD.CourseNotes,
                    'Requested', OLD.Requested, 'requested_by_person_id', OLD.requested_by_person_id, 'EffectiveDate', OLD.EffectiveDate,
                    'CourseDescription', OLD.CourseDescription, 'CourseAbstract', OLD.CourseAbstract,
                    'Prerequisites', OLD.Prerequisites, 'Keywords', OLD.Keywords),
                json_object('ProjectNumber', OLD.ProjectNumber, 'Responsibility', OLD.Responsibility,
                    'ServiceLine', OLD.ServiceLine, 'STOB', OLD.STOB, 'MinEnroll', OLD.MinEnroll,
                    'MaxEnroll', OLD.MaxEnroll, 'StartTime', OLD.StartTime, 'EndTime', OLD.EndTime,
                    'Color', OLD.Color, 'Featured', OLD.Featured,
                    'EvaluationsLink', OLD.EvaluationsLink, 'LearningHubPartner', OLD.LearningHubPartner,
                    'Alchemer', OLD.Alchemer,
                    'topic_id', OLD.topic_id, 'audience_id', OLD.audience_id,
                    'delivery_method_id', OLD.delivery_method_id, 'Levels', OLD.Levels)),
                json_object('Reporting', OLD.Reporting, 'PathLAN', OLD.PathLAN, 'PathStaging', OLD.PathStaging,
                    'PathLive', OLD.PathLive, 'PathNIK', OLD.PathNIK,
                    'isMoodle', OLD.isMoodle, 'ELMCourseID', OLD.ELMCourseID,
                    'Modified', OLD.Modified, 'modified_by_person_id', OLD.modified_by_person_id,
                    'Platform', OLD.Platform, 'hub_published', OLD.hub_published,
                    'RegistrationLink', OLD.RegistrationLink, 'CourseNameSlug', OLD.CourseNameSlug,
                    'hub_expires_at', OLD.hub_expires_at, 'OpenAccessOptin', OLD.OpenAccessOptin,
                    'HubIncludeSync', OLD.HubIncludeSync, 'hub_persistent', OLD.hub_persistent,
                    'hub_persist_message', OLD.hub_persist_message,
                    'hub_persist_state', OLD.hub_persist_state,
                    'repository_url', OLD.repository_url, 'legacy_content_folder', OLD.legacy_content_folder, 'legacy_content_source', OLD.legacy_content_source,
                    'course_model', OLD.course_model, 'revoke_access_on_completion', OLD.revoke_access_on_completion)),
            json_patch(json_patch(
                json_object('CourseID', NEW.CourseID, 'Status', NEW.Status, 'CourseName', NEW.CourseName,
                    'CourseShort', NEW.CourseShort, 'ItemCode', NEW.ItemCode, 'ClassTimes', NEW.ClassTimes,
                    'ClassDays', NEW.ClassDays, 'ELM', NEW.ELM, 'PreWork', NEW.PreWork, 'PostWork', NEW.PostWork,
                    'MinMax', NEW.MinMax, 'CourseNotes', NEW.CourseNotes,
                    'Requested', NEW.Requested, 'requested_by_person_id', NEW.requested_by_person_id, 'EffectiveDate', NEW.EffectiveDate,
                    'CourseDescription', NEW.CourseDescription, 'CourseAbstract', NEW.CourseAbstract,
                    'Prerequisites', NEW.Prerequisites, 'Keywords', NEW.Keywords),
                json_object('ProjectNumber', NEW.ProjectNumber, 'Responsibility', NEW.Responsibility,
                    'ServiceLine', NEW.ServiceLine, 'STOB', NEW.STOB, 'MinEnroll', NEW.MinEnroll,
                    'MaxEnroll', NEW.MaxEnroll, 'StartTime', NEW.StartTime, 'EndTime', NEW.EndTime,
                    'Color', NEW.Color, 'Featured', NEW.Featured,
                    'EvaluationsLink', NEW.EvaluationsLink, 'LearningHubPartner', NEW.LearningHubPartner,
                    'Alchemer', NEW.Alchemer,
                    'topic_id', NEW.topic_id, 'audience_id', NEW.audience_id,
                    'delivery_method_id', NEW.delivery_method_id, 'Levels', NEW.Levels)),
                json_object('Reporting', NEW.Reporting, 'PathLAN', NEW.PathLAN, 'PathStaging', NEW.PathStaging,
                    'PathLive', NEW.PathLive, 'PathNIK', NEW.PathNIK,
                    'isMoodle', NEW.isMoodle, 'ELMCourseID', NEW.ELMCourseID,
                    'Modified', NEW.Modified, 'modified_by_person_id', NEW.modified_by_person_id,
                    'Platform', NEW.Platform, 'hub_published', NEW.hub_published,
                    'RegistrationLink', NEW.RegistrationLink, 'CourseNameSlug', NEW.CourseNameSlug,
                    'hub_expires_at', NEW.hub_expires_at, 'OpenAccessOptin', NEW.OpenAccessOptin,
                    'HubIncludeSync', NEW.HubIncludeSync, 'hub_persistent', NEW.hub_persistent,
                    'hub_persist_message', NEW.hub_persist_message,
                    'hub_persist_state', NEW.hub_persist_state,
                    'repository_url', NEW.repository_url, 'legacy_content_folder', NEW.legacy_content_folder, 'legacy_content_source', NEW.legacy_content_source,
                    'course_model', NEW.course_model, 'revoke_access_on_completion', NEW.revoke_access_on_completion))));
END
SQL);

    $db->exec(<<<'SQL'
CREATE TRIGGER audit_courses_del AFTER DELETE ON courses BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses.deleted', 'courses', OLD.CourseID, 'delete', audit_actor(), audit_ip(),
        json_patch(json_patch(
            json_object('CourseID', OLD.CourseID, 'Status', OLD.Status, 'CourseName', OLD.CourseName,
                'CourseShort', OLD.CourseShort, 'ItemCode', OLD.ItemCode, 'ClassTimes', OLD.ClassTimes,
                'ClassDays', OLD.ClassDays, 'ELM', OLD.ELM, 'PreWork', OLD.PreWork, 'PostWork', OLD.PostWork,
                'MinMax', OLD.MinMax, 'CourseNotes', OLD.CourseNotes,
                'Requested', OLD.Requested, 'requested_by_person_id', OLD.requested_by_person_id, 'EffectiveDate', OLD.EffectiveDate,
                'CourseDescription', OLD.CourseDescription, 'CourseAbstract', OLD.CourseAbstract,
                'Prerequisites', OLD.Prerequisites, 'Keywords', OLD.Keywords),
            json_object('ProjectNumber', OLD.ProjectNumber, 'Responsibility', OLD.Responsibility,
                'ServiceLine', OLD.ServiceLine, 'STOB', OLD.STOB, 'MinEnroll', OLD.MinEnroll,
                'MaxEnroll', OLD.MaxEnroll, 'StartTime', OLD.StartTime, 'EndTime', OLD.EndTime,
                'Color', OLD.Color, 'Featured', OLD.Featured,
                'EvaluationsLink', OLD.EvaluationsLink, 'LearningHubPartner', OLD.LearningHubPartner,
                'Alchemer', OLD.Alchemer,
                'topic_id', OLD.topic_id, 'audience_id', OLD.audience_id,
                'delivery_method_id', OLD.delivery_method_id, 'Levels', OLD.Levels)),
            json_object('Reporting', OLD.Reporting, 'PathLAN', OLD.PathLAN, 'PathStaging', OLD.PathStaging,
                'PathLive', OLD.PathLive, 'PathNIK', OLD.PathNIK,
                'isMoodle', OLD.isMoodle, 'ELMCourseID', OLD.ELMCourseID,
                'Modified', OLD.Modified, 'modified_by_person_id', OLD.modified_by_person_id,
                'Platform', OLD.Platform, 'hub_published', OLD.hub_published,
                'RegistrationLink', OLD.RegistrationLink, 'CourseNameSlug', OLD.CourseNameSlug,
                'hub_expires_at', OLD.hub_expires_at, 'OpenAccessOptin', OLD.OpenAccessOptin,
                'HubIncludeSync', OLD.HubIncludeSync, 'hub_persistent', OLD.hub_persistent,
                'hub_persist_message', OLD.hub_persist_message,
                'hub_persist_state', OLD.hub_persist_state,
                'repository_url', OLD.repository_url, 'legacy_content_folder', OLD.legacy_content_folder, 'legacy_content_source', OLD.legacy_content_source,
                'course_model', OLD.course_model, 'revoke_access_on_completion', OLD.revoke_access_on_completion)));
END
SQL);

    $db->commit();
    echo "Done.\n";
} catch (\Throwable $e) {
    $db->rollBack();
    fwrite(STDERR, "Migration failed: " . $e->getMessage() . "\n");
    exit(1);
}
