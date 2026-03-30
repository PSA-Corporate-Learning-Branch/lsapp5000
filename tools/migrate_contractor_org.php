<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Add contractor_org column to the people table.
 *
 * Run once:  php tools/migrate_contractor_org.php
 *
 * Adds:
 *   contractor_org — null for regular employees, or the contracting org name (e.g. "TES")
 *
 * Also recreates audit triggers to include the new column.
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// Register custom SQLite functions required by audit triggers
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

// Check if column already exists
$columns = $db->query("PRAGMA table_info(people)")->fetchAll(PDO::FETCH_ASSOC);
$columnNames = array_column($columns, 'name');

if (!in_array('contractor_org', $columnNames)) {
    echo "Adding contractor_org column to people...\n";
    $db->exec("ALTER TABLE people ADD COLUMN contractor_org TEXT");
} else {
    echo "contractor_org column already exists.\n";
}

// Recreate audit triggers to include contractor_org
echo "Recreating people audit triggers...\n";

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
            'github_handle', NEW.github_handle, 'contractor_org', NEW.contractor_org));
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
                'github_handle', OLD.github_handle, 'contractor_org', OLD.contractor_org),
            json_object('IDIR', NEW.IDIR, 'Role', NEW.Role, 'Name', NEW.Name, 'preferred_name', NEW.preferred_name, 'Email', NEW.Email,
                'Status', NEW.Status, 'Phone', NEW.Phone, 'Title', NEW.Title, 'Super', NEW.Super,
                'Director', NEW.Director, 'Pronouns', NEW.Pronouns, 'Colors', NEW.Colors,
                'iStore', NEW.iStore, 'kepler', NEW.kepler,
                'level1_program', NEW.level1_program, 'level2_division', NEW.level2_division,
                'level3_branch', NEW.level3_branch, 'jobcode_desc', NEW.jobcode_desc,
                'GUID', NEW.GUID, 'audit_flag', NEW.audit_flag, 'profile_image', NEW.profile_image,
                'github_handle', NEW.github_handle, 'contractor_org', NEW.contractor_org)));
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
            'github_handle', OLD.github_handle, 'contractor_org', OLD.contractor_org));
END
");

echo "\nMigration complete.\n";
