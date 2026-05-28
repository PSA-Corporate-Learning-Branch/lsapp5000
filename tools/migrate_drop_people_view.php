<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Phase E people closeout — drop the compatibility view and
 * rename the storage table `_people` back to `people`.
 *
 * Tracking: #83 (database normalization cleanup).
 *
 * Mirrors the Phase E.1 courses closeout (PR #122) and the Phase E.2
 * classes closeout (PR #134). What this does:
 *
 *   1. Drop the `people_view_insert/update/delete` INSTEAD OF triggers.
 *   2. Drop the `audit_people_ins/upd/del` triggers that fire on `_people`.
 *   3. Drop the `people` compatibility VIEW.
 *   4. Rename the storage table `_people` -> `people`. SQLite >= 3.25
 *      auto-rewrites FK refs on every child table that previously
 *      referenced `_people(id)` (courses, classes, courses_people,
 *      classes_people, functions_people, partner_contacts,
 *      leave_entries, api_tokens, scheduling_*, page_feedback,
 *      notification_digest_items, course_changes, etc.).
 *   5. Recreate the audit triggers on the renamed `people` table with
 *      snake_case JSON keys (unchanged shape; just retargeting from
 *      `_people` to `people`). Historical audit_log rows keep their
 *      keys regardless of trigger target.
 *
 * Idempotent: detects whether the migration has already run by looking
 * for the compatibility view; if `people` is already a plain table, the
 * script is a no-op.
 *
 * Run once: php tools/migrate_drop_people_view.php
 */

require_once __DIR__ . '/../includes/db_connection.php';

$peopleType = $db->query("SELECT type FROM sqlite_master WHERE name = 'people'")->fetchColumn();
$shadowType = $db->query("SELECT type FROM sqlite_master WHERE name = '_people'")->fetchColumn();

if ($peopleType === 'table' && $shadowType === false) {
    echo "people is already a plain table; migration appears complete.\n";
    exit(0);
}
if ($peopleType !== 'view' || $shadowType !== 'table') {
    fwrite(STDERR, "Unexpected state: people=" . var_export($peopleType, true)
        . ", _people=" . var_export($shadowType, true) . ". Aborting.\n");
    exit(1);
}

$db->beginTransaction();

try {
    echo "Dropping INSTEAD OF view triggers (people_view_insert/update/delete)...\n";
    $db->exec("DROP TRIGGER IF EXISTS people_view_insert");
    $db->exec("DROP TRIGGER IF EXISTS people_view_update");
    $db->exec("DROP TRIGGER IF EXISTS people_view_delete");

    echo "Dropping audit triggers on _people...\n";
    $db->exec("DROP TRIGGER IF EXISTS audit_people_ins");
    $db->exec("DROP TRIGGER IF EXISTS audit_people_upd");
    $db->exec("DROP TRIGGER IF EXISTS audit_people_del");

    echo "Dropping compatibility view people...\n";
    $db->exec("DROP VIEW IF EXISTS people");

    echo "Renaming _people -> people (SQLite auto-rewrites FK refs on child tables)...\n";
    $db->exec("ALTER TABLE _people RENAME TO people");

    echo "Recreating audit triggers on people with snake_case JSON keys...\n";

    $db->exec(<<<'SQL'
CREATE TRIGGER audit_people_ins AFTER INSERT ON people BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('people.inserted', 'people', NEW.idir, 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'idir', NEW.idir, 'role', NEW.role, 'name', NEW.name, 'preferred_name', NEW.preferred_name, 'email', NEW.email,
            'status', NEW.status, 'phone', NEW.phone, 'title', NEW.title, 'super', NEW.super,
            'director', NEW.director, 'pronouns', NEW.pronouns, 'colors', NEW.colors,
            'istore', NEW.istore, 'kepler', NEW.kepler,
            'level1_program', NEW.level1_program, 'level2_division', NEW.level2_division,
            'level3_branch', NEW.level3_branch, 'jobcode_desc', NEW.jobcode_desc,
            'guid', NEW.guid, 'audit_flag', NEW.audit_flag, 'profile_image', NEW.profile_image,
            'github_handle', NEW.github_handle, 'contractor_org', NEW.contractor_org, 'role_level', NEW.role_level,
            'flex_schedule', NEW.flex_schedule, 'email_notification_mode', NEW.email_notification_mode));
END
SQL);

    $db->exec(<<<'SQL'
CREATE TRIGGER audit_people_upd AFTER UPDATE ON people BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('people.updated', 'people', NEW.idir, 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'idir', OLD.idir, 'role', OLD.role, 'name', OLD.name, 'preferred_name', OLD.preferred_name, 'email', OLD.email,
                'status', OLD.status, 'phone', OLD.phone, 'title', OLD.title, 'super', OLD.super,
                'director', OLD.director, 'pronouns', OLD.pronouns, 'colors', OLD.colors,
                'istore', OLD.istore, 'kepler', OLD.kepler,
                'level1_program', OLD.level1_program, 'level2_division', OLD.level2_division,
                'level3_branch', OLD.level3_branch, 'jobcode_desc', OLD.jobcode_desc,
                'guid', OLD.guid, 'audit_flag', OLD.audit_flag, 'profile_image', OLD.profile_image,
                'github_handle', OLD.github_handle, 'contractor_org', OLD.contractor_org, 'role_level', OLD.role_level,
                'flex_schedule', OLD.flex_schedule, 'email_notification_mode', OLD.email_notification_mode),
            json_object('id', NEW.id, 'idir', NEW.idir, 'role', NEW.role, 'name', NEW.name, 'preferred_name', NEW.preferred_name, 'email', NEW.email,
                'status', NEW.status, 'phone', NEW.phone, 'title', NEW.title, 'super', NEW.super,
                'director', NEW.director, 'pronouns', NEW.pronouns, 'colors', NEW.colors,
                'istore', NEW.istore, 'kepler', NEW.kepler,
                'level1_program', NEW.level1_program, 'level2_division', NEW.level2_division,
                'level3_branch', NEW.level3_branch, 'jobcode_desc', NEW.jobcode_desc,
                'guid', NEW.guid, 'audit_flag', NEW.audit_flag, 'profile_image', NEW.profile_image,
                'github_handle', NEW.github_handle, 'contractor_org', NEW.contractor_org, 'role_level', NEW.role_level,
                'flex_schedule', NEW.flex_schedule, 'email_notification_mode', NEW.email_notification_mode)));
END
SQL);

    $db->exec(<<<'SQL'
CREATE TRIGGER audit_people_del AFTER DELETE ON people BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('people.deleted', 'people', OLD.idir, 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'idir', OLD.idir, 'role', OLD.role, 'name', OLD.name, 'preferred_name', OLD.preferred_name, 'email', OLD.email,
            'status', OLD.status, 'phone', OLD.phone, 'title', OLD.title, 'super', OLD.super,
            'director', OLD.director, 'pronouns', OLD.pronouns, 'colors', OLD.colors,
            'istore', OLD.istore, 'kepler', OLD.kepler,
            'level1_program', OLD.level1_program, 'level2_division', OLD.level2_division,
            'level3_branch', OLD.level3_branch, 'jobcode_desc', OLD.jobcode_desc,
            'guid', OLD.guid, 'audit_flag', OLD.audit_flag, 'profile_image', OLD.profile_image,
            'github_handle', OLD.github_handle, 'contractor_org', OLD.contractor_org, 'role_level', OLD.role_level,
            'flex_schedule', OLD.flex_schedule, 'email_notification_mode', OLD.email_notification_mode));
END
SQL);

    $db->commit();

    echo "Done. people is now a plain table.\n";
} catch (\Throwable $e) {
    $db->rollBack();
    fwrite(STDERR, "Migration failed: " . $e->getMessage() . "\n");
    exit(1);
}
