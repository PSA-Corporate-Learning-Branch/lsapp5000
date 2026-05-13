<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: rename hub_persist_expires_at → hub_expires_at, restore wiped
 * orphan dates, and update audit triggers.
 *
 * The previous commit (hub persistence consolidation) misunderstood the
 * intent of this column. It was treated as persist-only: renamed to
 * hub_persist_expires_at and dates on non-persistent courses were wiped.
 * In fact the date is a general-purpose "drop from HUB on this date"
 * mechanism — used especially by non-PSA-Learning-System courses (added
 * by corporate partners on other systems) that need to come off the HUB
 * without going through the ELM persistence machinery.
 *
 * This migration:
 *   1. Renames hub_persist_expires_at → hub_expires_at on courses.
 *   2. Restores the 5 wiped dates from a pre-rebuild backup, if available
 *      at storage/course_management.db.pre-hub-persistence. Looks for the
 *      legacy HubExpirationDate column on the backup.
 *   3. Rebuilds the audit triggers so the JSON keys match the new name.
 *
 * The feed-publish.php gate is updated separately to filter out courses
 * with a past hub_expires_at via a WHERE clause; that change ships in
 * the same commit as this migration.
 *
 * Run once:  php tools/migrate_rename_hub_expires_at.php
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    fwrite(STDERR, "Database not found at $dbFile\n");
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$columns = $db->query("PRAGMA table_info(courses)")->fetchAll(PDO::FETCH_COLUMN, 1);
if (in_array('hub_expires_at', $columns, true)) {
    echo "hub_expires_at already in place; nothing to do.\n";
    exit(0);
}
if (!in_array('hub_persist_expires_at', $columns, true)) {
    fwrite(STDERR, "Neither hub_persist_expires_at nor hub_expires_at found on courses.\n");
    exit(1);
}

// Read wiped dates from the backup with a separate connection — avoids ATTACH/
// DETACH headaches inside the main transaction.
$backupPath = STORAGE_DIR . 'course_management.db.pre-hub-persistence';
$datesToRestore = [];
if (file_exists($backupPath)) {
    $backup = new PDO("sqlite:$backupPath");
    $backup->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $stmt = $backup->query(
        "SELECT CourseID, HubExpirationDate FROM courses "
        . "WHERE HubExpirationDate IS NOT NULL AND HubExpirationDate != ''"
    );
    foreach ($stmt as $row) {
        $datesToRestore[$row['CourseID']] = $row['HubExpirationDate'];
    }
    $backup = null;
    echo "Found " . count($datesToRestore) . " wiped dates in backup.\n";
} else {
    echo "Backup not found at $backupPath — skipping date restoration.\n";
}

$db->exec('PRAGMA foreign_keys = OFF');
$db->beginTransaction();

try {
    echo "Dropping courses audit triggers (will recreate at the end)...\n";
    $db->exec("DROP TRIGGER IF EXISTS audit_courses_ins");
    $db->exec("DROP TRIGGER IF EXISTS audit_courses_upd");
    $db->exec("DROP TRIGGER IF EXISTS audit_courses_del");

    echo "Renaming column hub_persist_expires_at → hub_expires_at...\n";
    $db->exec("ALTER TABLE courses RENAME COLUMN hub_persist_expires_at TO hub_expires_at");

    if (!empty($datesToRestore)) {
        echo "Restoring wiped dates...\n";
        $update = $db->prepare(
            "UPDATE courses SET hub_expires_at = :date "
            . "WHERE CourseID = :id AND (hub_expires_at IS NULL OR hub_expires_at = '')"
        );
        $restored = 0;
        foreach ($datesToRestore as $courseId => $date) {
            $update->execute([':id' => $courseId, ':date' => $date]);
            $restored += $update->rowCount();
        }
        echo "  Restored $restored rows.\n";
    }

    echo "Recreating courses audit triggers with new column name...\n";

    $db->exec(<<<'SQL'
CREATE TRIGGER audit_courses_ins AFTER INSERT ON courses BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses.inserted', 'courses', NEW.CourseID, 'insert', audit_actor(), audit_ip(),
        json_patch(json_patch(
            json_object('CourseID', NEW.CourseID, 'Status', NEW.Status, 'CourseName', NEW.CourseName,
                'CourseShort', NEW.CourseShort, 'ItemCode', NEW.ItemCode, 'ClassTimes', NEW.ClassTimes,
                'ClassDays', NEW.ClassDays, 'ELM', NEW.ELM, 'PreWork', NEW.PreWork, 'PostWork', NEW.PostWork,
                'MinMax', NEW.MinMax, 'CourseNotes', NEW.CourseNotes,
                'Requested', NEW.Requested, 'RequestedBy', NEW.RequestedBy, 'EffectiveDate', NEW.EffectiveDate,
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
                'Modified', NEW.Modified, 'Platform', NEW.Platform, 'hub_published', NEW.hub_published,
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
                    'Requested', OLD.Requested, 'RequestedBy', OLD.RequestedBy, 'EffectiveDate', OLD.EffectiveDate,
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
                    'Modified', OLD.Modified, 'Platform', OLD.Platform, 'hub_published', OLD.hub_published,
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
                    'Requested', NEW.Requested, 'RequestedBy', NEW.RequestedBy, 'EffectiveDate', NEW.EffectiveDate,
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
                    'Modified', NEW.Modified, 'Platform', NEW.Platform, 'hub_published', NEW.hub_published,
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
                'Requested', OLD.Requested, 'RequestedBy', OLD.RequestedBy, 'EffectiveDate', OLD.EffectiveDate,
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
                'Modified', OLD.Modified, 'Platform', OLD.Platform, 'hub_published', OLD.hub_published,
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
    $db->exec('PRAGMA foreign_keys = ON');
    echo "Done.\n";
} catch (\Throwable $e) {
    $db->rollBack();
    $db->exec('PRAGMA foreign_keys = ON');
    fwrite(STDERR, "Migration failed: " . $e->getMessage() . "\n");
    exit(1);
}
