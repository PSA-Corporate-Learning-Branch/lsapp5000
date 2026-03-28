<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();


/**
 * Migration: Add github_handle column to people and repository_url column to courses.
 *
 * Run once:  php tools/migrate_github_fields.php
 *
 * Also recreates audit triggers for both tables and creates the GitHub cache directory.
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$db->sqliteCreateFunction('audit_actor', fn () => 'cli', 0);
$db->sqliteCreateFunction('audit_ip', fn () => 'cli', 0);
$db->sqliteCreateFunction('audit_diff', function (?string $oldJson, ?string $newJson): ?string {
    if ($oldJson === null || $newJson === null) {
        return null;
    }
    $old = json_decode($oldJson, true) ?? [];
    $new = json_decode($newJson, true) ?? [];
    $diff = [];
    foreach ($old as $key => $val) {
        $newVal = $new[$key] ?? null;
        if ((string)($val ?? '') !== (string)($newVal ?? '')) {
            $diff[$key] = ['old' => $val, 'new' => $newVal];
        }
    }
    foreach ($new as $key => $val) {
        if (!array_key_exists($key, $old)) {
            $diff[$key] = ['old' => null, 'new' => $val];
        }
    }
    return $diff ? json_encode($diff) : null;
}, 2);

// --- people.github_handle ---
$columns = $db->query("PRAGMA table_info(people)")->fetchAll(PDO::FETCH_ASSOC);
$columnNames = array_column($columns, 'name');

if (!in_array('github_handle', $columnNames)) {
    echo "Adding github_handle column to people...\n";
    $db->exec("ALTER TABLE people ADD COLUMN github_handle TEXT");
} else {
    echo "github_handle already exists on people.\n";
}

// --- courses.repository_url ---
$columns = $db->query("PRAGMA table_info(courses)")->fetchAll(PDO::FETCH_ASSOC);
$columnNames = array_column($columns, 'name');

if (!in_array('repository_url', $columnNames)) {
    echo "Adding repository_url column to courses...\n";
    $db->exec("ALTER TABLE courses ADD COLUMN repository_url TEXT");
} else {
    echo "repository_url already exists on courses.\n";
}

// --- Recreate people audit triggers ---
echo "Updating people audit triggers...\n";

$db->exec("DROP TRIGGER IF EXISTS audit_people_ins");
$db->exec("DROP TRIGGER IF EXISTS audit_people_upd");
$db->exec("DROP TRIGGER IF EXISTS audit_people_del");

$db->exec("
CREATE TRIGGER audit_people_ins AFTER INSERT ON people BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('people.inserted', 'people', NEW.IDIR, 'insert', audit_actor(), audit_ip(),
        json_object('IDIR', NEW.IDIR, 'Role', NEW.Role, 'Name', NEW.Name, 'preferred_name', NEW.preferred_name, 'Email', NEW.Email,
            'Status', NEW.Status, 'Phone', NEW.Phone, 'Title', NEW.Title, 'Super', NEW.Super,
            'Director', NEW.Director, 'Pronouns', NEW.Pronouns, 'Colors', NEW.Colors,
            'iStore', NEW.iStore, 'kepler', NEW.kepler,
            'level1_program', NEW.level1_program, 'level2_division', NEW.level2_division,
            'level3_branch', NEW.level3_branch, 'jobcode_desc', NEW.jobcode_desc,
            'GUID', NEW.GUID, 'audit_flag', NEW.audit_flag, 'profile_image', NEW.profile_image,
            'github_handle', NEW.github_handle));
END
");

$db->exec("
CREATE TRIGGER audit_people_upd AFTER UPDATE ON people BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('people.updated', 'people', NEW.IDIR, 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('IDIR', OLD.IDIR, 'Role', OLD.Role, 'Name', OLD.Name, 'preferred_name', OLD.preferred_name, 'Email', OLD.Email,
                'Status', OLD.Status, 'Phone', OLD.Phone, 'Title', OLD.Title, 'Super', OLD.Super,
                'Director', OLD.Director, 'Pronouns', OLD.Pronouns, 'Colors', OLD.Colors,
                'iStore', OLD.iStore, 'kepler', OLD.kepler,
                'level1_program', OLD.level1_program, 'level2_division', OLD.level2_division,
                'level3_branch', OLD.level3_branch, 'jobcode_desc', OLD.jobcode_desc,
                'GUID', OLD.GUID, 'audit_flag', OLD.audit_flag, 'profile_image', OLD.profile_image,
                'github_handle', OLD.github_handle),
            json_object('IDIR', NEW.IDIR, 'Role', NEW.Role, 'Name', NEW.Name, 'preferred_name', NEW.preferred_name, 'Email', NEW.Email,
                'Status', NEW.Status, 'Phone', NEW.Phone, 'Title', NEW.Title, 'Super', NEW.Super,
                'Director', NEW.Director, 'Pronouns', NEW.Pronouns, 'Colors', NEW.Colors,
                'iStore', NEW.iStore, 'kepler', NEW.kepler,
                'level1_program', NEW.level1_program, 'level2_division', NEW.level2_division,
                'level3_branch', NEW.level3_branch, 'jobcode_desc', NEW.jobcode_desc,
                'GUID', NEW.GUID, 'audit_flag', NEW.audit_flag, 'profile_image', NEW.profile_image,
                'github_handle', NEW.github_handle)));
END
");

$db->exec("
CREATE TRIGGER audit_people_del AFTER DELETE ON people BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('people.deleted', 'people', OLD.IDIR, 'delete', audit_actor(), audit_ip(),
        json_object('IDIR', OLD.IDIR, 'Role', OLD.Role, 'Name', OLD.Name, 'preferred_name', OLD.preferred_name, 'Email', OLD.Email,
            'Status', OLD.Status, 'Phone', OLD.Phone, 'Title', OLD.Title, 'Super', OLD.Super,
            'Director', OLD.Director, 'Pronouns', OLD.Pronouns, 'Colors', OLD.Colors,
            'iStore', OLD.iStore, 'kepler', OLD.kepler,
            'level1_program', OLD.level1_program, 'level2_division', OLD.level2_division,
            'level3_branch', OLD.level3_branch, 'jobcode_desc', OLD.jobcode_desc,
            'GUID', OLD.GUID, 'audit_flag', OLD.audit_flag, 'profile_image', OLD.profile_image,
            'github_handle', OLD.github_handle));
END
");

// --- Recreate courses audit triggers ---
echo "Updating courses audit triggers...\n";

$db->exec("DROP TRIGGER IF EXISTS audit_courses_ins");
$db->exec("DROP TRIGGER IF EXISTS audit_courses_upd");
$db->exec("DROP TRIGGER IF EXISTS audit_courses_del");

$db->exec("
CREATE TRIGGER audit_courses_ins AFTER INSERT ON courses BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses.inserted', 'courses', NEW.CourseID, 'insert', audit_actor(), audit_ip(),
        json_patch(json_patch(
            json_object('CourseID', NEW.CourseID, 'Status', NEW.Status, 'CourseName', NEW.CourseName,
                'CourseShort', NEW.CourseShort, 'ItemCode', NEW.ItemCode, 'ClassTimes', NEW.ClassTimes,
                'ClassDays', NEW.ClassDays, 'ELM', NEW.ELM, 'PreWork', NEW.PreWork, 'PostWork', NEW.PostWork,
                'CourseOwner', NEW.CourseOwner, 'MinMax', NEW.MinMax, 'CourseNotes', NEW.CourseNotes,
                'Requested', NEW.Requested, 'RequestedBy', NEW.RequestedBy, 'EffectiveDate', NEW.EffectiveDate,
                'CourseDescription', NEW.CourseDescription, 'CourseAbstract', NEW.CourseAbstract,
                'Prerequisites', NEW.Prerequisites, 'Keywords', NEW.Keywords, 'Category', NEW.Category,
                'Method', NEW.Method),
            json_object('elearning', NEW.elearning, 'WeShip', NEW.WeShip,
                'ProjectNumber', NEW.ProjectNumber, 'Responsibility', NEW.Responsibility,
                'ServiceLine', NEW.ServiceLine, 'STOB', NEW.STOB, 'MinEnroll', NEW.MinEnroll,
                'MaxEnroll', NEW.MaxEnroll, 'StartTime', NEW.StartTime, 'EndTime', NEW.EndTime,
                'Color', NEW.Color, 'Featured', NEW.Featured, 'Developer', NEW.Developer,
                'EvaluationsLink', NEW.EvaluationsLink, 'LearningHubPartner', NEW.LearningHubPartner,
                'Alchemer', NEW.Alchemer, 'Topics', NEW.Topics, 'Audience', NEW.Audience,
                'topic_id', NEW.topic_id, 'audience_id', NEW.audience_id,
                'delivery_method_id', NEW.delivery_method_id, 'Levels', NEW.Levels)),
            json_object('Reporting', NEW.Reporting, 'PathLAN', NEW.PathLAN, 'PathStaging', NEW.PathStaging,
                'PathLive', NEW.PathLive, 'PathNIK', NEW.PathNIK, 'PathTeams', NEW.PathTeams,
                'isMoodle', NEW.isMoodle, 'TaxProcessed', NEW.TaxProcessed,
                'TaxProcessedBy', NEW.TaxProcessedBy, 'ELMCourseID', NEW.ELMCourseID,
                'Modified', NEW.Modified, 'Platform', NEW.Platform, 'HUBInclude', NEW.HUBInclude,
                'RegistrationLink', NEW.RegistrationLink, 'CourseNameSlug', NEW.CourseNameSlug,
                'HubExpirationDate', NEW.HubExpirationDate, 'OpenAccessOptin', NEW.OpenAccessOptin,
                'HubIncludeSync', NEW.HubIncludeSync, 'HubIncludePersist', NEW.HubIncludePersist,
                'HubPersistMessage', NEW.HubPersistMessage,
                'HubIncludePersistState', NEW.HubIncludePersistState,
                'repository_url', NEW.repository_url)));
END
");

$db->exec("
CREATE TRIGGER audit_courses_upd AFTER UPDATE ON courses BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('courses.updated', 'courses', NEW.CourseID, 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_patch(json_patch(
                json_object('CourseID', OLD.CourseID, 'Status', OLD.Status, 'CourseName', OLD.CourseName,
                    'CourseShort', OLD.CourseShort, 'ItemCode', OLD.ItemCode, 'ClassTimes', OLD.ClassTimes,
                    'ClassDays', OLD.ClassDays, 'ELM', OLD.ELM, 'PreWork', OLD.PreWork, 'PostWork', OLD.PostWork,
                    'CourseOwner', OLD.CourseOwner, 'MinMax', OLD.MinMax, 'CourseNotes', OLD.CourseNotes,
                    'Requested', OLD.Requested, 'RequestedBy', OLD.RequestedBy, 'EffectiveDate', OLD.EffectiveDate,
                    'CourseDescription', OLD.CourseDescription, 'CourseAbstract', OLD.CourseAbstract,
                    'Prerequisites', OLD.Prerequisites, 'Keywords', OLD.Keywords, 'Category', OLD.Category,
                    'Method', OLD.Method),
                json_object('elearning', OLD.elearning, 'WeShip', OLD.WeShip,
                    'ProjectNumber', OLD.ProjectNumber, 'Responsibility', OLD.Responsibility,
                    'ServiceLine', OLD.ServiceLine, 'STOB', OLD.STOB, 'MinEnroll', OLD.MinEnroll,
                    'MaxEnroll', OLD.MaxEnroll, 'StartTime', OLD.StartTime, 'EndTime', OLD.EndTime,
                    'Color', OLD.Color, 'Featured', OLD.Featured, 'Developer', OLD.Developer,
                    'EvaluationsLink', OLD.EvaluationsLink, 'LearningHubPartner', OLD.LearningHubPartner,
                    'Alchemer', OLD.Alchemer, 'Topics', OLD.Topics, 'Audience', OLD.Audience,
                    'topic_id', OLD.topic_id, 'audience_id', OLD.audience_id,
                    'delivery_method_id', OLD.delivery_method_id, 'Levels', OLD.Levels)),
                json_object('Reporting', OLD.Reporting, 'PathLAN', OLD.PathLAN, 'PathStaging', OLD.PathStaging,
                    'PathLive', OLD.PathLive, 'PathNIK', OLD.PathNIK, 'PathTeams', OLD.PathTeams,
                    'isMoodle', OLD.isMoodle, 'TaxProcessed', OLD.TaxProcessed,
                    'TaxProcessedBy', OLD.TaxProcessedBy, 'ELMCourseID', OLD.ELMCourseID,
                    'Modified', OLD.Modified, 'Platform', OLD.Platform, 'HUBInclude', OLD.HUBInclude,
                    'RegistrationLink', OLD.RegistrationLink, 'CourseNameSlug', OLD.CourseNameSlug,
                    'HubExpirationDate', OLD.HubExpirationDate, 'OpenAccessOptin', OLD.OpenAccessOptin,
                    'HubIncludeSync', OLD.HubIncludeSync, 'HubIncludePersist', OLD.HubIncludePersist,
                    'HubPersistMessage', OLD.HubPersistMessage,
                    'HubIncludePersistState', OLD.HubIncludePersistState,
                    'repository_url', OLD.repository_url)),
            json_patch(json_patch(
                json_object('CourseID', NEW.CourseID, 'Status', NEW.Status, 'CourseName', NEW.CourseName,
                    'CourseShort', NEW.CourseShort, 'ItemCode', NEW.ItemCode, 'ClassTimes', NEW.ClassTimes,
                    'ClassDays', NEW.ClassDays, 'ELM', NEW.ELM, 'PreWork', NEW.PreWork, 'PostWork', NEW.PostWork,
                    'CourseOwner', NEW.CourseOwner, 'MinMax', NEW.MinMax, 'CourseNotes', NEW.CourseNotes,
                    'Requested', NEW.Requested, 'RequestedBy', NEW.RequestedBy, 'EffectiveDate', NEW.EffectiveDate,
                    'CourseDescription', NEW.CourseDescription, 'CourseAbstract', NEW.CourseAbstract,
                    'Prerequisites', NEW.Prerequisites, 'Keywords', NEW.Keywords, 'Category', NEW.Category,
                    'Method', NEW.Method),
                json_object('elearning', NEW.elearning, 'WeShip', NEW.WeShip,
                    'ProjectNumber', NEW.ProjectNumber, 'Responsibility', NEW.Responsibility,
                    'ServiceLine', NEW.ServiceLine, 'STOB', NEW.STOB, 'MinEnroll', NEW.MinEnroll,
                    'MaxEnroll', NEW.MaxEnroll, 'StartTime', NEW.StartTime, 'EndTime', NEW.EndTime,
                    'Color', NEW.Color, 'Featured', NEW.Featured, 'Developer', NEW.Developer,
                    'EvaluationsLink', NEW.EvaluationsLink, 'LearningHubPartner', NEW.LearningHubPartner,
                    'Alchemer', NEW.Alchemer, 'Topics', NEW.Topics, 'Audience', NEW.Audience,
                    'topic_id', NEW.topic_id, 'audience_id', NEW.audience_id,
                    'delivery_method_id', NEW.delivery_method_id, 'Levels', NEW.Levels)),
                json_object('Reporting', NEW.Reporting, 'PathLAN', NEW.PathLAN, 'PathStaging', NEW.PathStaging,
                    'PathLive', NEW.PathLive, 'PathNIK', NEW.PathNIK, 'PathTeams', NEW.PathTeams,
                    'isMoodle', NEW.isMoodle, 'TaxProcessed', NEW.TaxProcessed,
                    'TaxProcessedBy', NEW.TaxProcessedBy, 'ELMCourseID', NEW.ELMCourseID,
                    'Modified', NEW.Modified, 'Platform', NEW.Platform, 'HUBInclude', NEW.HUBInclude,
                    'RegistrationLink', NEW.RegistrationLink, 'CourseNameSlug', NEW.CourseNameSlug,
                    'HubExpirationDate', NEW.HubExpirationDate, 'OpenAccessOptin', NEW.OpenAccessOptin,
                    'HubIncludeSync', NEW.HubIncludeSync, 'HubIncludePersist', NEW.HubIncludePersist,
                    'HubPersistMessage', NEW.HubPersistMessage,
                    'HubIncludePersistState', NEW.HubIncludePersistState,
                    'repository_url', NEW.repository_url))));
END
");

$db->exec("
CREATE TRIGGER audit_courses_del AFTER DELETE ON courses BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses.deleted', 'courses', OLD.CourseID, 'delete', audit_actor(), audit_ip(),
        json_patch(json_patch(
            json_object('CourseID', OLD.CourseID, 'Status', OLD.Status, 'CourseName', OLD.CourseName,
                'CourseShort', OLD.CourseShort, 'ItemCode', OLD.ItemCode, 'ClassTimes', OLD.ClassTimes,
                'ClassDays', OLD.ClassDays, 'ELM', OLD.ELM, 'PreWork', OLD.PreWork, 'PostWork', OLD.PostWork,
                'CourseOwner', OLD.CourseOwner, 'MinMax', OLD.MinMax, 'CourseNotes', OLD.CourseNotes,
                'Requested', OLD.Requested, 'RequestedBy', OLD.RequestedBy, 'EffectiveDate', OLD.EffectiveDate,
                'CourseDescription', OLD.CourseDescription, 'CourseAbstract', OLD.CourseAbstract,
                'Prerequisites', OLD.Prerequisites, 'Keywords', OLD.Keywords, 'Category', OLD.Category,
                'Method', OLD.Method),
            json_object('elearning', OLD.elearning, 'WeShip', OLD.WeShip,
                'ProjectNumber', OLD.ProjectNumber, 'Responsibility', OLD.Responsibility,
                'ServiceLine', OLD.ServiceLine, 'STOB', OLD.STOB, 'MinEnroll', OLD.MinEnroll,
                'MaxEnroll', OLD.MaxEnroll, 'StartTime', OLD.StartTime, 'EndTime', OLD.EndTime,
                'Color', OLD.Color, 'Featured', OLD.Featured, 'Developer', OLD.Developer,
                'EvaluationsLink', OLD.EvaluationsLink, 'LearningHubPartner', OLD.LearningHubPartner,
                'Alchemer', OLD.Alchemer, 'Topics', OLD.Topics, 'Audience', OLD.Audience,
                'topic_id', OLD.topic_id, 'audience_id', OLD.audience_id,
                'delivery_method_id', OLD.delivery_method_id, 'Levels', OLD.Levels)),
            json_object('Reporting', OLD.Reporting, 'PathLAN', OLD.PathLAN, 'PathStaging', OLD.PathStaging,
                'PathLive', OLD.PathLive, 'PathNIK', OLD.PathNIK, 'PathTeams', OLD.PathTeams,
                'isMoodle', OLD.isMoodle, 'TaxProcessed', OLD.TaxProcessed,
                'TaxProcessedBy', OLD.TaxProcessedBy, 'ELMCourseID', OLD.ELMCourseID,
                'Modified', OLD.Modified, 'Platform', OLD.Platform, 'HUBInclude', OLD.HUBInclude,
                'RegistrationLink', OLD.RegistrationLink, 'CourseNameSlug', OLD.CourseNameSlug,
                'HubExpirationDate', OLD.HubExpirationDate, 'OpenAccessOptin', OLD.OpenAccessOptin,
                'HubIncludeSync', OLD.HubIncludeSync, 'HubIncludePersist', OLD.HubIncludePersist,
                'HubPersistMessage', OLD.HubPersistMessage,
                'HubIncludePersistState', OLD.HubIncludePersistState,
                'repository_url', OLD.repository_url)));
END
");

// --- Create GitHub cache directory ---
$cacheDir = STORAGE_DIR . 'cache/github';
if (!is_dir($cacheDir)) {
    mkdir($cacheDir, 0755, true);
    echo "Created directory: $cacheDir\n";
} else {
    echo "Cache directory already exists: $cacheDir\n";
}

echo "\nMigration complete.\n";
