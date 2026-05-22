<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Phase E people — rename `people` PascalCase / camelCase columns
 * to snake_case behind a compatibility view.
 *
 * Tracking: #83 (database normalization cleanup) — see
 * docs/assessments/overall-technical/database-normalization-review-addendum-2026-05-19.md
 *
 * Mirrors the Phase E.2 classes migration pattern (commit c25184e). What this does:
 *
 *   1. Renames the storage table `people` -> `_people`.
 *   2. Renames 13 columns on `_people` to snake_case (see $renames below).
 *      IDIR (the primary key) becomes `idir`. The 19 foreign keys across the
 *      schema all reference `people(id)` (the integer surrogate) — none
 *      reference IDIR — so the rename is internal.
 *   3. Drops + recreates the unique IDIR-NOCASE index against `idir`.
 *   4. Recreates the audit triggers (`audit_people_ins/upd/del`) on
 *      `_people` with snake_case JSON keys in the audit payload. Historical
 *      audit_log rows retain PascalCase keys.
 *   5. Creates a compatibility VIEW named `people` that exposes the legacy
 *      PascalCase column names existing PHP code expects.
 *   6. Creates `people_view_insert/update/delete` INSTEAD OF triggers on
 *      that view so writes through `people` route to `_people`.
 *
 * Result: existing PHP that queries `SELECT IDIR FROM people` or writes to
 * it continues to work unchanged. Readers/writers will be migrated to
 * `_people` directly (snake_case columns) in follow-up reader-batch PRs.
 * Once everything is migrated, the view + INSTEAD OF triggers can be
 * dropped and `_people` renamed back to `people`.
 *
 * Run once: php tools/migrate_rename_people_pascalcase.php
 */

require_once __DIR__ . '/../includes/db_connection.php';

$existingStorage = $db->query("SELECT type FROM sqlite_master WHERE name='_people'")->fetchColumn();
if ($existingStorage === 'table') {
    echo "_people already exists; migration appears complete.\n";
    exit(0);
}
$peopleType = $db->query("SELECT type FROM sqlite_master WHERE name='people'")->fetchColumn();
if ($peopleType !== 'table') {
    fwrite(STDERR, "Expected `people` to be a table; found: " . var_export($peopleType, true) . "\n");
    exit(1);
}

// Column rename map. 13 columns that are not already snake_case.
// iStore -> istore (single-token lowercase; matches kepler/audit_flag neighbours).
// GUID -> guid (acronym lowercased).
$renames = [
    'IDIR'      => 'idir',
    'Role'      => 'role',
    'Name'      => 'name',
    'Email'     => 'email',
    'Status'    => 'status',
    'Phone'     => 'phone',
    'Title'     => 'title',
    'Super'     => 'super',
    'Director'  => 'director',
    'Pronouns'  => 'pronouns',
    'Colors'    => 'colors',
    'iStore'    => 'istore',
    'GUID'      => 'guid',
];

$db->beginTransaction();

try {
    echo "Dropping people audit triggers...\n";
    $db->exec("DROP TRIGGER IF EXISTS audit_people_ins");
    $db->exec("DROP TRIGGER IF EXISTS audit_people_upd");
    $db->exec("DROP TRIGGER IF EXISTS audit_people_del");

    echo "Dropping people indexes that reference renamed columns (will recreate against snake_case)...\n";
    $db->exec("DROP INDEX IF EXISTS idx_people_idir_nocase");
    $db->exec("DROP INDEX IF EXISTS idx_people_role");

    echo "Renaming people -> _people (SQLite auto-rewrites FK refs in child tables)...\n";
    $db->exec("ALTER TABLE people RENAME TO _people");

    echo "Renaming 13 columns on _people...\n";
    foreach ($renames as $old => $new) {
        $db->exec("ALTER TABLE _people RENAME COLUMN \"$old\" TO \"$new\"");
    }

    echo "Recreating people indexes on _people with snake_case columns...\n";
    $db->exec("CREATE UNIQUE INDEX idx_people_idir_nocase ON _people(idir COLLATE NOCASE)");
    $db->exec("CREATE INDEX idx_people_role ON _people(role)");

    echo "Recreating audit triggers on _people with snake_case JSON keys...\n";

    $db->exec(<<<'SQL'
CREATE TRIGGER audit_people_ins AFTER INSERT ON _people BEGIN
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
CREATE TRIGGER audit_people_upd AFTER UPDATE ON _people BEGIN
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
CREATE TRIGGER audit_people_del AFTER DELETE ON _people BEGIN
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

    echo "Creating compatibility VIEW people -> _people...\n";
    $db->exec(<<<'SQL'
CREATE VIEW people AS
SELECT
    idir AS IDIR,
    id,
    role AS Role,
    name AS Name,
    email AS Email,
    status AS Status,
    phone AS Phone,
    title AS Title,
    super AS Super,
    director AS Director,
    pronouns AS Pronouns,
    colors AS Colors,
    istore AS iStore,
    kepler,
    last_audited_at,
    audit_flag,
    level1_program,
    level2_division,
    level3_branch,
    jobcode_desc,
    preferred_name,
    first_name,
    last_name,
    guid AS GUID,
    profile_image,
    github_handle,
    github_commits,
    github_prs,
    github_issues,
    github_last_synced,
    last_accessed_at,
    contractor_org,
    role_level,
    flex_schedule,
    email_notification_mode
FROM _people
SQL);

    echo "Creating INSTEAD OF triggers on people view...\n";
    $db->exec(<<<'SQL'
CREATE TRIGGER people_view_insert INSTEAD OF INSERT ON people
BEGIN
    INSERT INTO _people (
        idir, id, role, name, email, status, phone, title, super, director,
        pronouns, colors, istore, kepler, last_audited_at, audit_flag,
        level1_program, level2_division, level3_branch, jobcode_desc,
        preferred_name, first_name, last_name, guid, profile_image,
        github_handle, github_commits, github_prs, github_issues,
        github_last_synced, last_accessed_at, contractor_org, role_level,
        flex_schedule, email_notification_mode
    ) VALUES (
        NEW.IDIR, NEW.id, NEW.Role, NEW.Name, NEW.Email, NEW.Status, NEW.Phone, NEW.Title, NEW.Super, NEW.Director,
        NEW.Pronouns, NEW.Colors, NEW.iStore, NEW.kepler, NEW.last_audited_at, NEW.audit_flag,
        NEW.level1_program, NEW.level2_division, NEW.level3_branch, NEW.jobcode_desc,
        NEW.preferred_name, NEW.first_name, NEW.last_name, NEW.GUID, NEW.profile_image,
        NEW.github_handle, COALESCE(NEW.github_commits, 0), COALESCE(NEW.github_prs, 0), COALESCE(NEW.github_issues, 0),
        NEW.github_last_synced, NEW.last_accessed_at, NEW.contractor_org, COALESCE(NEW.role_level, 0),
        NEW.flex_schedule, COALESCE(NEW.email_notification_mode, 'instant')
    );
END
SQL);

    $db->exec(<<<'SQL'
CREATE TRIGGER people_view_update INSTEAD OF UPDATE ON people
BEGIN
    UPDATE _people SET
        idir = NEW.IDIR,
        id = NEW.id,
        role = NEW.Role,
        name = NEW.Name,
        email = NEW.Email,
        status = NEW.Status,
        phone = NEW.Phone,
        title = NEW.Title,
        super = NEW.Super,
        director = NEW.Director,
        pronouns = NEW.Pronouns,
        colors = NEW.Colors,
        istore = NEW.iStore,
        kepler = NEW.kepler,
        last_audited_at = NEW.last_audited_at,
        audit_flag = NEW.audit_flag,
        level1_program = NEW.level1_program,
        level2_division = NEW.level2_division,
        level3_branch = NEW.level3_branch,
        jobcode_desc = NEW.jobcode_desc,
        preferred_name = NEW.preferred_name,
        first_name = NEW.first_name,
        last_name = NEW.last_name,
        guid = NEW.GUID,
        profile_image = NEW.profile_image,
        github_handle = NEW.github_handle,
        github_commits = NEW.github_commits,
        github_prs = NEW.github_prs,
        github_issues = NEW.github_issues,
        github_last_synced = NEW.github_last_synced,
        last_accessed_at = NEW.last_accessed_at,
        contractor_org = NEW.contractor_org,
        role_level = NEW.role_level,
        flex_schedule = NEW.flex_schedule,
        email_notification_mode = NEW.email_notification_mode
    WHERE idir = OLD.IDIR;
END
SQL);

    $db->exec(<<<'SQL'
CREATE TRIGGER people_view_delete INSTEAD OF DELETE ON people
BEGIN
    DELETE FROM _people WHERE idir = OLD.IDIR;
END
SQL);

    $db->commit();

    echo "Done.\n";
} catch (\Throwable $e) {
    $db->rollBack();
    fwrite(STDERR, "Migration failed: " . $e->getMessage() . "\n");
    exit(1);
}
