<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();


/**
 * Migration: Update audit triggers for people and teams tables to include
 * new columns (last_audited_at, audit_flag, level3_branch, parent_team_id).
 *
 * Run once:  php tools/migrate_update_audit_triggers.php
 *
 * Safe to re-run — drops and recreates triggers idempotently.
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

// --- People triggers ---
echo "Updating people audit triggers...\n";

$db->exec("DROP TRIGGER IF EXISTS audit_people_ins");
$db->exec("DROP TRIGGER IF EXISTS audit_people_upd");
$db->exec("DROP TRIGGER IF EXISTS audit_people_del");

$db->exec("
CREATE TRIGGER audit_people_ins AFTER INSERT ON people BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('people.inserted', 'people', NEW.IDIR, 'insert', audit_actor(), audit_ip(),
        json_object('IDIR', NEW.IDIR, 'Role', NEW.Role, 'Name', NEW.Name, 'Email', NEW.Email,
            'Status', NEW.Status, 'Phone', NEW.Phone, 'Title', NEW.Title, 'Super', NEW.Super,
            'Director', NEW.Director, 'Pronouns', NEW.Pronouns, 'Colors', NEW.Colors,
            'iStore', NEW.iStore, 'kepler', NEW.kepler,
            'level3_branch', NEW.level3_branch, 'audit_flag', NEW.audit_flag));
END
");

$db->exec("
CREATE TRIGGER audit_people_upd AFTER UPDATE ON people BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('people.updated', 'people', NEW.IDIR, 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('IDIR', OLD.IDIR, 'Role', OLD.Role, 'Name', OLD.Name, 'Email', OLD.Email,
                'Status', OLD.Status, 'Phone', OLD.Phone, 'Title', OLD.Title, 'Super', OLD.Super,
                'Director', OLD.Director, 'Pronouns', OLD.Pronouns, 'Colors', OLD.Colors,
                'iStore', OLD.iStore, 'kepler', OLD.kepler,
                'level3_branch', OLD.level3_branch, 'audit_flag', OLD.audit_flag),
            json_object('IDIR', NEW.IDIR, 'Role', NEW.Role, 'Name', NEW.Name, 'Email', NEW.Email,
                'Status', NEW.Status, 'Phone', NEW.Phone, 'Title', NEW.Title, 'Super', NEW.Super,
                'Director', NEW.Director, 'Pronouns', NEW.Pronouns, 'Colors', NEW.Colors,
                'iStore', NEW.iStore, 'kepler', NEW.kepler,
                'level3_branch', NEW.level3_branch, 'audit_flag', NEW.audit_flag)));
END
");

$db->exec("
CREATE TRIGGER audit_people_del AFTER DELETE ON people BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('people.deleted', 'people', OLD.IDIR, 'delete', audit_actor(), audit_ip(),
        json_object('IDIR', OLD.IDIR, 'Role', OLD.Role, 'Name', OLD.Name, 'Email', OLD.Email,
            'Status', OLD.Status, 'Phone', OLD.Phone, 'Title', OLD.Title, 'Super', OLD.Super,
            'Director', OLD.Director, 'Pronouns', OLD.Pronouns, 'Colors', OLD.Colors,
            'iStore', OLD.iStore, 'kepler', OLD.kepler,
            'level3_branch', OLD.level3_branch, 'audit_flag', OLD.audit_flag));
END
");

// --- Teams triggers ---
echo "Updating teams audit triggers...\n";

$db->exec("DROP TRIGGER IF EXISTS audit_teams_ins");
$db->exec("DROP TRIGGER IF EXISTS audit_teams_upd");
$db->exec("DROP TRIGGER IF EXISTS audit_teams_del");

$db->exec("
CREATE TRIGGER audit_teams_ins AFTER INSERT ON teams BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('teams.inserted', 'teams', NEW.id, 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'name', NEW.name, 'is_branch', NEW.is_branch,
            'sort_order', NEW.sort_order, 'level3_branch', NEW.level3_branch,
            'parent_team_id', NEW.parent_team_id));
END
");

$db->exec("
CREATE TRIGGER audit_teams_upd AFTER UPDATE ON teams BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('teams.updated', 'teams', NEW.id, 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'name', OLD.name, 'is_branch', OLD.is_branch,
                'sort_order', OLD.sort_order, 'level3_branch', OLD.level3_branch,
                'parent_team_id', OLD.parent_team_id),
            json_object('id', NEW.id, 'name', NEW.name, 'is_branch', NEW.is_branch,
                'sort_order', NEW.sort_order, 'level3_branch', NEW.level3_branch,
                'parent_team_id', NEW.parent_team_id)));
END
");

$db->exec("
CREATE TRIGGER audit_teams_del AFTER DELETE ON teams BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('teams.deleted', 'teams', OLD.id, 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'name', OLD.name, 'is_branch', OLD.is_branch,
            'sort_order', OLD.sort_order, 'level3_branch', OLD.level3_branch,
            'parent_team_id', OLD.parent_team_id));
END
");

echo "\nMigration complete. Audit triggers updated for people and teams.\n";
