<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: add people.is_external flag + refresh people audit triggers.
 *
 * Issue #108 (unified people assignment). External assignees — people who do not
 * exist in the directory — are stored as shell `people` rows so they can reuse
 * every person_id NOT NULL junction and display path. They are marked with an
 * additive `is_external` flag rather than via `status`, because the status CHECK
 * only allows Active/Inactive/On Hold.
 *
 * Adds the column (default 0) and recreates the three audit_people_* triggers so
 * the new column is captured (per the project's audit-trigger rule). The trigger
 * bodies below mirror database/schema.sql verbatim (post-Phase-6 snake_case).
 *
 * Idempotent. Safe to re-run.
 *
 * Run once:  php tools/migrate_people_is_external.php
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// Audit triggers reference these SQLite functions; register before any write.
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

$columnNames = array_column($db->query("PRAGMA table_info(people)")->fetchAll(PDO::FETCH_ASSOC), 'name');

if (!in_array('idir', $columnNames, true)) {
    echo "people table is not in post-Phase-E snake_case state (no 'idir' column). "
       . "Run the people.id migrations first. Aborting.\n";
    exit(1);
}

if (!in_array('is_external', $columnNames, true)) {
    echo "Adding is_external column to people...\n";
    $db->exec("ALTER TABLE people ADD COLUMN is_external INTEGER NOT NULL DEFAULT 0 CHECK(is_external IN (0, 1))");
} else {
    echo "is_external column already exists.\n";
}

echo "Refreshing people audit triggers to include is_external...\n";

$db->exec("DROP TRIGGER IF EXISTS audit_people_ins");
$db->exec("DROP TRIGGER IF EXISTS audit_people_upd");
$db->exec("DROP TRIGGER IF EXISTS audit_people_del");

$jsonCols = "
    'id', %s.id, 'idir', %s.idir, 'role', %s.role, 'name', %s.name, 'preferred_name', %s.preferred_name, 'email', %s.email,
    'status', %s.status, 'phone', %s.phone, 'title', %s.title, 'super', %s.super,
    'director', %s.director, 'pronouns', %s.pronouns, 'colors', %s.colors,
    'istore', %s.istore, 'kepler', %s.kepler,
    'level1_program', %s.level1_program, 'level2_division', %s.level2_division,
    'level3_branch', %s.level3_branch, 'jobcode_desc', %s.jobcode_desc,
    'guid', %s.guid, 'audit_flag', %s.audit_flag, 'profile_image', %s.profile_image,
    'github_handle', %s.github_handle, 'contractor_org', %s.contractor_org, 'role_level', %s.role_level,
    'flex_schedule', %s.flex_schedule, 'email_notification_mode', %s.email_notification_mode,
    'annual_vacation_days', %s.annual_vacation_days, 'is_external', %s.is_external
";

$newJson = str_replace('%s', 'NEW', $jsonCols);
$oldJson = str_replace('%s', 'OLD', $jsonCols);

$db->exec("
CREATE TRIGGER audit_people_ins AFTER INSERT ON people BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('people.inserted', 'people', NEW.idir, 'insert', audit_actor(), audit_ip(),
        json_object($newJson));
END
");

$db->exec("
CREATE TRIGGER audit_people_upd AFTER UPDATE ON people BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('people.updated', 'people', NEW.idir, 'update', audit_actor(), audit_ip(),
        audit_diff(json_object($oldJson), json_object($newJson)));
END
");

$db->exec("
CREATE TRIGGER audit_people_del AFTER DELETE ON people BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('people.deleted', 'people', OLD.idir, 'delete', audit_actor(), audit_ip(),
        json_object($oldJson));
END
");

$total = (int)$db->query("SELECT COUNT(*) FROM people")->fetchColumn();
$external = (int)$db->query("SELECT COUNT(*) FROM people WHERE is_external = 1")->fetchColumn();

echo "\nMigration complete.\n";
echo "  people rows total    : $total\n";
echo "  external (shell) rows : $external\n";
