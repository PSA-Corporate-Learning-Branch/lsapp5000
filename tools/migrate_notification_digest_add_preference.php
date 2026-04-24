<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: add people.email_notification_mode and rebuild the three
 * people audit triggers so they include the new column.
 *
 * Idempotent. Safe to re-run.
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';

$cols = $db->query("PRAGMA table_info(people)")->fetchAll(PDO::FETCH_ASSOC);
$hasColumn = false;
foreach ($cols as $c) {
    if ($c['name'] === 'email_notification_mode') {
        $hasColumn = true;
        break;
    }
}

if (!$hasColumn) {
    $db->exec("ALTER TABLE people ADD COLUMN email_notification_mode TEXT NOT NULL DEFAULT 'instant'");
    echo "  + added people.email_notification_mode\n";
} else {
    echo "  – people.email_notification_mode already present\n";
}

$db->exec("DROP TRIGGER IF EXISTS audit_people_ins");
$db->exec("DROP TRIGGER IF EXISTS audit_people_upd");
$db->exec("DROP TRIGGER IF EXISTS audit_people_del");

$db->exec(<<<'SQL'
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
            'github_handle', NEW.github_handle, 'contractor_org', NEW.contractor_org, 'role_level', NEW.role_level,
            'flex_schedule', NEW.flex_schedule, 'email_notification_mode', NEW.email_notification_mode));
END;
SQL);

$db->exec(<<<'SQL'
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
                'github_handle', OLD.github_handle, 'contractor_org', OLD.contractor_org, 'role_level', OLD.role_level,
                'flex_schedule', OLD.flex_schedule, 'email_notification_mode', OLD.email_notification_mode),
            json_object('IDIR', NEW.IDIR, 'Role', NEW.Role, 'Name', NEW.Name, 'preferred_name', NEW.preferred_name, 'Email', NEW.Email,
                'Status', NEW.Status, 'Phone', NEW.Phone, 'Title', NEW.Title, 'Super', NEW.Super,
                'Director', NEW.Director, 'Pronouns', NEW.Pronouns, 'Colors', NEW.Colors,
                'iStore', NEW.iStore, 'kepler', NEW.kepler,
                'level1_program', NEW.level1_program, 'level2_division', NEW.level2_division,
                'level3_branch', NEW.level3_branch, 'jobcode_desc', NEW.jobcode_desc,
                'GUID', NEW.GUID, 'audit_flag', NEW.audit_flag, 'profile_image', NEW.profile_image,
                'github_handle', NEW.github_handle, 'contractor_org', NEW.contractor_org, 'role_level', NEW.role_level,
                'flex_schedule', NEW.flex_schedule, 'email_notification_mode', NEW.email_notification_mode)));
END;
SQL);

$db->exec(<<<'SQL'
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
            'github_handle', OLD.github_handle, 'contractor_org', OLD.contractor_org, 'role_level', OLD.role_level,
            'flex_schedule', OLD.flex_schedule, 'email_notification_mode', OLD.email_notification_mode));
END;
SQL);

echo "  + rebuilt people audit triggers\n";
echo "\nDone.\n";
