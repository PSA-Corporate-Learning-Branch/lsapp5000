<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();


/**
 * Migration: Add profile_image column to people table.
 *
 * Run once:  php tools/migrate_profile_image.php
 *
 * Stores the filename of the cropped profile photo (e.g., AHAGGETT_a1b2c3d4.jpg).
 * Files are saved in storage/uploads/profile-images/.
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

$columns = $db->query("PRAGMA table_info(people)")->fetchAll(PDO::FETCH_ASSOC);
$columnNames = array_column($columns, 'name');

if (!in_array('profile_image', $columnNames)) {
    echo "Adding profile_image column to people...\n";
    $db->exec("ALTER TABLE people ADD COLUMN profile_image TEXT");
} else {
    echo "profile_image already exists.\n";
}

echo "Updating people audit triggers...\n";

$db->exec("DROP TRIGGER IF EXISTS audit_people_ins");
$db->exec("DROP TRIGGER IF EXISTS audit_people_upd");
$db->exec("DROP TRIGGER IF EXISTS audit_people_del");

$db->exec("
CREATE TRIGGER audit_people_ins AFTER INSERT ON people BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('people.inserted', 'people', NEW.IDIR, 'insert', audit_actor(), audit_ip(),
        json_object('IDIR', NEW.IDIR, 'Role', NEW.Role, 'Name', NEW.Name, 'preferred_name', NEW.preferred_name,
            'Email', NEW.Email, 'Status', NEW.Status, 'Phone', NEW.Phone, 'Title', NEW.Title,
            'Super', NEW.Super, 'Director', NEW.Director, 'Pronouns', NEW.Pronouns, 'Colors', NEW.Colors,
            'iStore', NEW.iStore, 'kepler', NEW.kepler,
            'level1_program', NEW.level1_program, 'level2_division', NEW.level2_division,
            'level3_branch', NEW.level3_branch, 'jobcode_desc', NEW.jobcode_desc,
            'GUID', NEW.GUID, 'audit_flag', NEW.audit_flag, 'profile_image', NEW.profile_image));
END
");

$db->exec("
CREATE TRIGGER audit_people_upd AFTER UPDATE ON people BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('people.updated', 'people', NEW.IDIR, 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('IDIR', OLD.IDIR, 'Role', OLD.Role, 'Name', OLD.Name, 'preferred_name', OLD.preferred_name,
                'Email', OLD.Email, 'Status', OLD.Status, 'Phone', OLD.Phone, 'Title', OLD.Title,
                'Super', OLD.Super, 'Director', OLD.Director, 'Pronouns', OLD.Pronouns, 'Colors', OLD.Colors,
                'iStore', OLD.iStore, 'kepler', OLD.kepler,
                'level1_program', OLD.level1_program, 'level2_division', OLD.level2_division,
                'level3_branch', OLD.level3_branch, 'jobcode_desc', OLD.jobcode_desc,
                'GUID', OLD.GUID, 'audit_flag', OLD.audit_flag, 'profile_image', OLD.profile_image),
            json_object('IDIR', NEW.IDIR, 'Role', NEW.Role, 'Name', NEW.Name, 'preferred_name', NEW.preferred_name,
                'Email', NEW.Email, 'Status', NEW.Status, 'Phone', NEW.Phone, 'Title', NEW.Title,
                'Super', NEW.Super, 'Director', NEW.Director, 'Pronouns', NEW.Pronouns, 'Colors', NEW.Colors,
                'iStore', NEW.iStore, 'kepler', NEW.kepler,
                'level1_program', NEW.level1_program, 'level2_division', NEW.level2_division,
                'level3_branch', NEW.level3_branch, 'jobcode_desc', NEW.jobcode_desc,
                'GUID', NEW.GUID, 'audit_flag', NEW.audit_flag, 'profile_image', NEW.profile_image)));
END
");

$db->exec("
CREATE TRIGGER audit_people_del AFTER DELETE ON people BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('people.deleted', 'people', OLD.IDIR, 'delete', audit_actor(), audit_ip(),
        json_object('IDIR', OLD.IDIR, 'Role', OLD.Role, 'Name', OLD.Name, 'preferred_name', OLD.preferred_name,
            'Email', OLD.Email, 'Status', OLD.Status, 'Phone', OLD.Phone, 'Title', OLD.Title,
            'Super', OLD.Super, 'Director', OLD.Director, 'Pronouns', OLD.Pronouns, 'Colors', OLD.Colors,
            'iStore', OLD.iStore, 'kepler', OLD.kepler,
            'level1_program', OLD.level1_program, 'level2_division', OLD.level2_division,
            'level3_branch', OLD.level3_branch, 'jobcode_desc', OLD.jobcode_desc,
            'GUID', OLD.GUID, 'audit_flag', OLD.audit_flag, 'profile_image', OLD.profile_image));
END
");

// Ensure the upload directory exists
$profileImagesDir = UPLOADS_DIR . 'profile-images';
if (!is_dir($profileImagesDir)) {
    mkdir($profileImagesDir, 0755, true);
    echo "Created directory: $profileImagesDir\n";
}

echo "\nMigration complete.\n";
