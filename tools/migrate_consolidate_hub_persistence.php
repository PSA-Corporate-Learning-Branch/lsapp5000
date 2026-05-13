<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: consolidate the HUB persistence quartet.
 *
 *   HubIncludePersist        (TEXT 'yes'/'no')  → hub_persistent (INTEGER 0/1)
 *   HubIncludePersistState   (TEXT)             → hub_persist_state (TEXT 'active'|'inactive', NULL when not persistent)
 *   HubPersistMessage        (TEXT)             → hub_persist_message (TEXT)
 *   HubExpirationDate        (TEXT)             → hub_persist_expires_at (TEXT)
 *
 * In addition to renaming/retyping, this migration also wipes "orphan" values
 * — i.e. state/message/expires_at values on rows that are not actually
 * persistent. The persist sub-feature only meaningfully applies to courses
 * with hub_persistent=1 (currently 2 rows). Today's database has 728 orphan
 * 'active' PersistState values, 23 orphan 'moallen' values (no theory from
 * the code — unreachable codepath), 83 orphan messages, and 5 orphan dates.
 * All get wiped to NULL since they were never read in the persistent codepath.
 *
 * See docs/guides/data-sync.md § "How feed publishing decides what to include"
 * for the full model.
 *
 * Run once:  php tools/migrate_consolidate_hub_persistence.php
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    fwrite(STDERR, "Database not found at $dbFile\n");
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$existingSql = $db->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='courses'")->fetchColumn();
if ($existingSql === false) {
    fwrite(STDERR, "courses table not found\n");
    exit(1);
}

if (preg_match('/hub_persistent\s+INTEGER/i', $existingSql)) {
    echo "hub_persistent already in place; nothing to do.\n";
    exit(0);
}

$db->exec('PRAGMA foreign_keys = OFF');
$db->beginTransaction();

try {
    echo "Dropping triggers on courses...\n";
    $db->exec("DROP TRIGGER IF EXISTS audit_courses_ins");
    $db->exec("DROP TRIGGER IF EXISTS audit_courses_upd");
    $db->exec("DROP TRIGGER IF EXISTS audit_courses_del");
    $db->exec("DROP TRIGGER IF EXISTS courses_fts_insert");
    $db->exec("DROP TRIGGER IF EXISTS courses_fts_update");
    $db->exec("DROP TRIGGER IF EXISTS courses_fts_delete");

    echo "Dropping indexes on courses...\n";
    $db->exec("DROP INDEX IF EXISTS idx_courses_topic_id");
    $db->exec("DROP INDEX IF EXISTS idx_courses_audience_id");
    $db->exec("DROP INDEX IF EXISTS idx_courses_delivery_method_id");

    echo "Creating courses_new with consolidated persistence columns...\n";
    $db->exec(<<<'SQL'
CREATE TABLE courses_new (
    CourseID TEXT PRIMARY KEY,
    Status TEXT CHECK(Status IN ('Active', 'Inactive', 'Draft', 'Requested')),
    CourseName TEXT,
    CourseShort TEXT,
    ItemCode TEXT,
    ClassTimes TEXT,
    ClassDays TEXT,
    ELM TEXT,
    PreWork TEXT,
    PostWork TEXT,
    MinMax TEXT,
    CourseNotes TEXT,
    Requested TEXT,
    RequestedBy TEXT,
    EffectiveDate TEXT,
    CourseDescription TEXT,
    CourseAbstract TEXT,
    Prerequisites TEXT,
    Keywords TEXT,
    ProjectNumber TEXT,
    Responsibility TEXT,
    ServiceLine TEXT,
    STOB TEXT,
    MinEnroll INTEGER,
    MaxEnroll INTEGER,
    StartTime TEXT,
    EndTime TEXT,
    Color TEXT,
    Featured INTEGER NOT NULL DEFAULT 0 CHECK(Featured IN (0, 1)),
    EvaluationsLink TEXT,
    LearningHubPartner INTEGER,
    Alchemer TEXT,
    topic_id INTEGER,
    audience_id INTEGER,
    delivery_method_id INTEGER,
    Levels TEXT CHECK(Levels IN ('All Employees', 'Complementary', 'Core', 'Executive', 'Mandatory')),
    Reporting TEXT,
    PathLAN TEXT,
    PathStaging TEXT,
    PathLive TEXT,
    PathNIK TEXT,
    isMoodle INTEGER NOT NULL DEFAULT 0 CHECK(isMoodle IN (0, 1)),
    ELMCourseID TEXT,
    Modified TEXT,
    Platform TEXT,
    hub_published INTEGER NOT NULL DEFAULT 0 CHECK(hub_published IN (0, 1)),
    RegistrationLink TEXT,
    CourseNameSlug TEXT,
    OpenAccessOptin TEXT,
    HubIncludeSync TEXT,
    hub_persistent INTEGER NOT NULL DEFAULT 0 CHECK(hub_persistent IN (0, 1)),
    hub_persist_state TEXT CHECK(hub_persist_state IN ('active', 'inactive')),
    hub_persist_message TEXT,
    hub_persist_expires_at TEXT,
    repository_url TEXT,
    legacy_content_folder TEXT,
    CHEFSFormID TEXT,
    modifiedby TEXT,
    legacy_content_source TEXT NOT NULL DEFAULT 'learning',
    course_model TEXT DEFAULT 'catalog' CHECK(course_model IN ('catalog', 'simple', 'advanced', 'cohort')),
    revoke_access_on_completion INTEGER DEFAULT 0,
    FOREIGN KEY (LearningHubPartner) REFERENCES partners(id),
    FOREIGN KEY (topic_id) REFERENCES topics(id),
    FOREIGN KEY (audience_id) REFERENCES audiences(id),
    FOREIGN KEY (delivery_method_id) REFERENCES delivery_methods(id)
)
SQL);

    echo "Copying rows (consolidating persistence, wiping orphans)...\n";
    $copied = $db->exec(<<<'SQL'
INSERT INTO courses_new (
    CourseID, Status, CourseName, CourseShort, ItemCode, ClassTimes, ClassDays,
    ELM, PreWork, PostWork, MinMax, CourseNotes, Requested, RequestedBy,
    EffectiveDate, CourseDescription, CourseAbstract, Prerequisites, Keywords,
    ProjectNumber, Responsibility, ServiceLine, STOB, MinEnroll, MaxEnroll,
    StartTime, EndTime, Color, Featured, EvaluationsLink, LearningHubPartner,
    Alchemer, topic_id, audience_id, delivery_method_id, Levels, Reporting,
    PathLAN, PathStaging, PathLive, PathNIK, isMoodle, ELMCourseID, Modified,
    Platform, hub_published, RegistrationLink, CourseNameSlug,
    OpenAccessOptin, HubIncludeSync,
    hub_persistent, hub_persist_state, hub_persist_message, hub_persist_expires_at,
    repository_url, legacy_content_folder, CHEFSFormID,
    modifiedby, legacy_content_source, course_model, revoke_access_on_completion
)
SELECT
    CourseID, Status, CourseName, CourseShort, ItemCode, ClassTimes, ClassDays,
    ELM, PreWork, PostWork, MinMax, CourseNotes, Requested, RequestedBy,
    EffectiveDate, CourseDescription, CourseAbstract, Prerequisites, Keywords,
    ProjectNumber, Responsibility, ServiceLine, STOB, MinEnroll, MaxEnroll,
    StartTime, EndTime, Color, Featured, EvaluationsLink, LearningHubPartner,
    Alchemer, topic_id, audience_id, delivery_method_id, Levels, Reporting,
    PathLAN, PathStaging, PathLive, PathNIK, isMoodle, ELMCourseID, Modified,
    Platform, hub_published, RegistrationLink, CourseNameSlug,
    OpenAccessOptin, HubIncludeSync,
    CASE
        WHEN LOWER(TRIM(COALESCE(HubIncludePersist, ''))) IN ('1', 'yes', 'true') THEN 1
        ELSE 0
    END AS hub_persistent,
    CASE
        WHEN LOWER(TRIM(COALESCE(HubIncludePersist, ''))) IN ('1', 'yes', 'true') THEN
            CASE
                WHEN LOWER(TRIM(COALESCE(HubIncludePersistState, ''))) = 'inactive' THEN 'inactive'
                ELSE 'active'
            END
        ELSE NULL
    END AS hub_persist_state,
    CASE
        WHEN LOWER(TRIM(COALESCE(HubIncludePersist, ''))) IN ('1', 'yes', 'true') THEN NULLIF(HubPersistMessage, '')
        ELSE NULL
    END AS hub_persist_message,
    CASE
        WHEN LOWER(TRIM(COALESCE(HubIncludePersist, ''))) IN ('1', 'yes', 'true') THEN NULLIF(HubExpirationDate, '')
        ELSE NULL
    END AS hub_persist_expires_at,
    repository_url, legacy_content_folder, CHEFSFormID,
    modifiedby, legacy_content_source, course_model, revoke_access_on_completion
FROM courses
SQL);
    echo "  Copied $copied rows.\n";

    echo "Swapping tables...\n";
    $db->exec("DROP TABLE courses");
    $db->exec("ALTER TABLE courses_new RENAME TO courses");

    echo "Recreating indexes...\n";
    $db->exec("CREATE INDEX idx_courses_topic_id ON courses(topic_id)");
    $db->exec("CREATE INDEX idx_courses_audience_id ON courses(audience_id)");
    $db->exec("CREATE INDEX idx_courses_delivery_method_id ON courses(delivery_method_id)");

    echo "Recreating audit triggers...\n";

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
                'hub_persist_expires_at', NEW.hub_persist_expires_at, 'OpenAccessOptin', NEW.OpenAccessOptin,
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
                    'hub_persist_expires_at', OLD.hub_persist_expires_at, 'OpenAccessOptin', OLD.OpenAccessOptin,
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
                    'hub_persist_expires_at', NEW.hub_persist_expires_at, 'OpenAccessOptin', NEW.OpenAccessOptin,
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
                'hub_persist_expires_at', OLD.hub_persist_expires_at, 'OpenAccessOptin', OLD.OpenAccessOptin,
                'HubIncludeSync', OLD.HubIncludeSync, 'hub_persistent', OLD.hub_persistent,
                'hub_persist_message', OLD.hub_persist_message,
                'hub_persist_state', OLD.hub_persist_state,
                'repository_url', OLD.repository_url, 'legacy_content_folder', OLD.legacy_content_folder, 'legacy_content_source', OLD.legacy_content_source,
                'course_model', OLD.course_model, 'revoke_access_on_completion', OLD.revoke_access_on_completion)));
END
SQL);

    echo "Recreating FTS triggers...\n";

    $db->exec(<<<'SQL'
CREATE TRIGGER courses_fts_insert AFTER INSERT ON courses BEGIN
    INSERT INTO courses_fts(rowid, CourseID, CourseName, CourseShort, ItemCode, CourseDescription, CourseAbstract, Keywords, Prerequisites)
    VALUES (new.rowid, new.CourseID, new.CourseName, new.CourseShort, new.ItemCode, new.CourseDescription, new.CourseAbstract, new.Keywords, new.Prerequisites);
END
SQL);

    $db->exec(<<<'SQL'
CREATE TRIGGER courses_fts_update AFTER UPDATE ON courses BEGIN
    INSERT INTO courses_fts(courses_fts, rowid, CourseID, CourseName, CourseShort, ItemCode, CourseDescription, CourseAbstract, Keywords, Prerequisites)
    VALUES ('delete', old.rowid, old.CourseID, old.CourseName, old.CourseShort, old.ItemCode, old.CourseDescription, old.CourseAbstract, old.Keywords, old.Prerequisites);
    INSERT INTO courses_fts(rowid, CourseID, CourseName, CourseShort, ItemCode, CourseDescription, CourseAbstract, Keywords, Prerequisites)
    VALUES (new.rowid, new.CourseID, new.CourseName, new.CourseShort, new.ItemCode, new.CourseDescription, new.CourseAbstract, new.Keywords, new.Prerequisites);
END
SQL);

    $db->exec(<<<'SQL'
CREATE TRIGGER courses_fts_delete AFTER DELETE ON courses BEGIN
    INSERT INTO courses_fts(courses_fts, rowid, CourseID, CourseName, CourseShort, ItemCode, CourseDescription, CourseAbstract, Keywords, Prerequisites)
    VALUES ('delete', old.rowid, old.CourseID, old.CourseName, old.CourseShort, old.ItemCode, old.CourseDescription, old.CourseAbstract, old.Keywords, old.Prerequisites);
END
SQL);

    $db->commit();

    echo "Running PRAGMA foreign_key_check...\n";
    $fkProblems = $db->query("PRAGMA foreign_key_check")->fetchAll(PDO::FETCH_ASSOC);
    if (!empty($fkProblems)) {
        fwrite(STDERR, "Foreign key violations detected after rebuild:\n");
        foreach ($fkProblems as $row) {
            fwrite(STDERR, "  " . json_encode($row) . "\n");
        }
        exit(1);
    }

    $db->exec('PRAGMA foreign_keys = ON');
    echo "Done.\n";
} catch (\Throwable $e) {
    $db->rollBack();
    $db->exec('PRAGMA foreign_keys = ON');
    fwrite(STDERR, "Migration failed: " . $e->getMessage() . "\n");
    exit(1);
}
