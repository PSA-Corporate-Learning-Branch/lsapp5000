<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Add description column to teams table.
 *
 * Run once:  php tools/migrate_team_description.php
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

$columns = $db->query("PRAGMA table_info(teams)")->fetchAll(PDO::FETCH_ASSOC);
$columnNames = array_column($columns, 'name');

if (!in_array('description', $columnNames)) {
    echo "Adding description column to teams...\n";
    $db->exec("ALTER TABLE teams ADD COLUMN description TEXT");
} else {
    echo "description already exists.\n";
}

echo "Updating teams audit triggers...\n";

$db->exec("DROP TRIGGER IF EXISTS audit_teams_ins");
$db->exec("DROP TRIGGER IF EXISTS audit_teams_upd");
$db->exec("DROP TRIGGER IF EXISTS audit_teams_del");

$db->exec("
CREATE TRIGGER audit_teams_ins AFTER INSERT ON teams BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('teams.inserted', 'teams', NEW.id, 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'name', NEW.name, 'description', NEW.description,
            'is_branch', NEW.is_branch, 'sort_order', NEW.sort_order,
            'level3_branch', NEW.level3_branch, 'parent_team_id', NEW.parent_team_id));
END
");

$db->exec("
CREATE TRIGGER audit_teams_upd AFTER UPDATE ON teams BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('teams.updated', 'teams', NEW.id, 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'name', OLD.name, 'description', OLD.description,
                'is_branch', OLD.is_branch, 'sort_order', OLD.sort_order,
                'level3_branch', OLD.level3_branch, 'parent_team_id', OLD.parent_team_id),
            json_object('id', NEW.id, 'name', NEW.name, 'description', NEW.description,
                'is_branch', NEW.is_branch, 'sort_order', NEW.sort_order,
                'level3_branch', NEW.level3_branch, 'parent_team_id', NEW.parent_team_id)));
END
");

$db->exec("
CREATE TRIGGER audit_teams_del AFTER DELETE ON teams BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('teams.deleted', 'teams', OLD.id, 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'name', OLD.name, 'description', OLD.description,
            'is_branch', OLD.is_branch, 'sort_order', OLD.sort_order,
            'level3_branch', OLD.level3_branch, 'parent_team_id', OLD.parent_team_id));
END
");

echo "\nMigration complete.\n";
