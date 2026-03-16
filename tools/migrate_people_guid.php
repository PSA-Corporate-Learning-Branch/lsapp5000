<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();


/**
 * Migration: Add GUID column to people table.
 *
 * Run once:  php tools/migrate_people_guid.php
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

if (!in_array('GUID', $columnNames)) {
    echo "Adding GUID column to people...\n";
    $db->exec("ALTER TABLE people ADD COLUMN GUID TEXT");
} else {
    echo "GUID already exists.\n";
}

// Update audit triggers
echo "Updating people audit triggers...\n";

$db->exec("DROP TRIGGER IF EXISTS audit_people_ins");
$db->exec("DROP TRIGGER IF EXISTS audit_people_upd");
$db->exec("DROP TRIGGER IF EXISTS audit_people_del");

// Build the json_object column list — must match schema exactly
$jsonCols = "
    'IDIR', %s.IDIR, 'Role', %s.Role, 'Name', %s.Name, 'preferred_name', %s.preferred_name,
    'Email', %s.Email, 'Status', %s.Status, 'Phone', %s.Phone, 'Title', %s.Title,
    'Super', %s.Super, 'Director', %s.Director, 'Pronouns', %s.Pronouns, 'Colors', %s.Colors,
    'iStore', %s.iStore, 'kepler', %s.kepler,
    'level1_program', %s.level1_program, 'level2_division', %s.level2_division,
    'level3_branch', %s.level3_branch, 'jobcode_desc', %s.jobcode_desc,
    'GUID', %s.GUID, 'audit_flag', %s.audit_flag
";

$newJson = sprintf(str_replace('%s', 'NEW', $jsonCols));
$oldJson = sprintf(str_replace('%s', 'OLD', $jsonCols));

$db->exec("
CREATE TRIGGER audit_people_ins AFTER INSERT ON people BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('people.inserted', 'people', NEW.IDIR, 'insert', audit_actor(), audit_ip(),
        json_object($newJson));
END
");

$db->exec("
CREATE TRIGGER audit_people_upd AFTER UPDATE ON people BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('people.updated', 'people', NEW.IDIR, 'update', audit_actor(), audit_ip(),
        audit_diff(json_object($oldJson), json_object($newJson)));
END
");

$db->exec("
CREATE TRIGGER audit_people_del AFTER DELETE ON people BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('people.deleted', 'people', OLD.IDIR, 'delete', audit_actor(), audit_ip(),
        json_object($oldJson));
END
");

echo "\nMigration complete.\n";
