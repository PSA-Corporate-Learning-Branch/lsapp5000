<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: add CHECK constraint on courses.Levels.
 *
 * Restricts values to 'All Employees', 'Complementary', 'Core', 'Executive',
 * 'Mandatory' (plus NULL). 534 of 864 rows have a value; all conform. The
 * remaining 330 are NULL.
 *
 * SQLite does not support adding CHECK constraints in place — this is the
 * 12-step table rebuild. FKs disabled around the rebuild per SQLite docs.
 *
 * Run once:  php tools/migrate_add_courses_levels_check.php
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

if (preg_match('/Levels\s+TEXT\s+CHECK/i', $existingSql)) {
    echo "CHECK constraint already present on courses.Levels; nothing to do.\n";
    exit(0);
}

$allowed = "('All Employees', 'Complementary', 'Core', 'Executive', 'Mandatory')";
$invalid = $db->query(
    "SELECT COUNT(*) FROM courses WHERE Levels IS NOT NULL AND Levels NOT IN $allowed"
)->fetchColumn();
if ($invalid > 0) {
    fwrite(STDERR, "Refusing to rebuild: $invalid rows have Levels values outside the new enum.\n");
    fwrite(STDERR, "Inspect with: SELECT DISTINCT Levels FROM courses WHERE Levels NOT IN $allowed;\n");
    exit(1);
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

    echo "Creating courses_new with CHECK constraint...\n";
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
    WeShip TEXT,
    ProjectNumber TEXT,
    Responsibility TEXT,
    ServiceLine TEXT,
    STOB TEXT,
    MinEnroll INTEGER,
    MaxEnroll INTEGER,
    StartTime TEXT,
    EndTime TEXT,
    Color TEXT,
    Featured TEXT,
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
    isMoodle TEXT,
    ELMCourseID TEXT,
    Modified TEXT,
    Platform TEXT,
    HUBInclude TEXT,
    RegistrationLink TEXT,
    CourseNameSlug TEXT,
    HubExpirationDate TEXT,
    OpenAccessOptin TEXT,
    HubIncludeSync TEXT,
    HubIncludePersist TEXT,
    HubPersistMessage TEXT,
    HubIncludePersistState TEXT,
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

    echo "Copying rows...\n";
    $copied = $db->exec("INSERT INTO courses_new SELECT * FROM courses");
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
            json_object('WeShip', NEW.WeShip,
                'ProjectNumber', NEW.ProjectNumber, 'Responsibility', NEW.Responsibility,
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
                'Modified', NEW.Modified, 'Platform', NEW.Platform, 'HUBInclude', NEW.HUBInclude,
                'RegistrationLink', NEW.RegistrationLink, 'CourseNameSlug', NEW.CourseNameSlug,
                'HubExpirationDate', NEW.HubExpirationDate, 'OpenAccessOptin', NEW.OpenAccessOptin,
                'HubIncludeSync', NEW.HubIncludeSync, 'HubIncludePersist', NEW.HubIncludePersist,
                'HubPersistMessage', NEW.HubPersistMessage,
                'HubIncludePersistState', NEW.HubIncludePersistState,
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
                json_object('WeShip', OLD.WeShip,
                    'ProjectNumber', OLD.ProjectNumber, 'Responsibility', OLD.Responsibility,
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
                    'Modified', OLD.Modified, 'Platform', OLD.Platform, 'HUBInclude', OLD.HUBInclude,
                    'RegistrationLink', OLD.RegistrationLink, 'CourseNameSlug', OLD.CourseNameSlug,
                    'HubExpirationDate', OLD.HubExpirationDate, 'OpenAccessOptin', OLD.OpenAccessOptin,
                    'HubIncludeSync', OLD.HubIncludeSync, 'HubIncludePersist', OLD.HubIncludePersist,
                    'HubPersistMessage', OLD.HubPersistMessage,
                    'HubIncludePersistState', OLD.HubIncludePersistState,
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
                json_object('WeShip', NEW.WeShip,
                    'ProjectNumber', NEW.ProjectNumber, 'Responsibility', NEW.Responsibility,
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
                    'Modified', NEW.Modified, 'Platform', NEW.Platform, 'HUBInclude', NEW.HUBInclude,
                    'RegistrationLink', NEW.RegistrationLink, 'CourseNameSlug', NEW.CourseNameSlug,
                    'HubExpirationDate', NEW.HubExpirationDate, 'OpenAccessOptin', NEW.OpenAccessOptin,
                    'HubIncludeSync', NEW.HubIncludeSync, 'HubIncludePersist', NEW.HubIncludePersist,
                    'HubPersistMessage', NEW.HubPersistMessage,
                    'HubIncludePersistState', NEW.HubIncludePersistState,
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
            json_object('WeShip', OLD.WeShip,
                'ProjectNumber', OLD.ProjectNumber, 'Responsibility', OLD.Responsibility,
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
                'Modified', OLD.Modified, 'Platform', OLD.Platform, 'HUBInclude', OLD.HUBInclude,
                'RegistrationLink', OLD.RegistrationLink, 'CourseNameSlug', OLD.CourseNameSlug,
                'HubExpirationDate', OLD.HubExpirationDate, 'OpenAccessOptin', OLD.OpenAccessOptin,
                'HubIncludeSync', OLD.HubIncludeSync, 'HubIncludePersist', OLD.HubIncludePersist,
                'HubPersistMessage', OLD.HubPersistMessage,
                'HubIncludePersistState', OLD.HubIncludePersistState,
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
