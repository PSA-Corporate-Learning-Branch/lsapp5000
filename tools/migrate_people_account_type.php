<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: add people.account_type + refresh people audit triggers.
 *
 * Issue #453 phase 2. Partner administrators are moving into `people` so the app
 * has one identity store instead of two. The catch is that a `people` row has
 * always meant "internal user" and grants role_level 0 — which is the whole
 * internal app. `account_type` is the second axis that separates what KIND of
 * account this is from what it may DO, and `requireAuth()` reads it to bounce
 * partner accounts to the LearningHUB.
 *
 * Backfills 'external' from the older is_external flag (#108). is_external is
 * deliberately NOT dropped here: dropping a column in SQLite means a full table
 * rebuild, and it still has readers in people-audit, the digest service, and the
 * people picker. It retires in phase 3, when partner_contacts is rebuilt anyway.
 *
 * Nobody becomes 'partner' here — that is the phase 3 backfill
 * (backfill_partner_contact_people.php). This migration only makes it possible.
 *
 * Idempotent. Safe to re-run.
 *
 * Run once:  php tools/migrate_people_account_type.php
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

foreach (['is_external', 'dashboard_widgets'] as $prerequisite) {
    if (!in_array($prerequisite, $columnNames, true)) {
        echo "people.$prerequisite is missing — run the earlier people migrations first. Aborting.\n";
        exit(1);
    }
}

if (!in_array('account_type', $columnNames, true)) {
    echo "Adding account_type column to people...\n";
    $db->exec(
        "ALTER TABLE people ADD COLUMN account_type TEXT NOT NULL DEFAULT 'staff' "
        . "CHECK(account_type IN ('staff', 'partner', 'external'))"
    );
} else {
    echo "account_type column already exists.\n";
}

echo "Refreshing people audit triggers to include account_type...\n";

$db->exec("DROP TRIGGER IF EXISTS audit_people_ins");
$db->exec("DROP TRIGGER IF EXISTS audit_people_upd");
$db->exec("DROP TRIGGER IF EXISTS audit_people_del");

// Mirrors database/schema.sql. Keep the two in step — the triggers use explicit
// column lists, so anything missing here is silently dropped from the audit.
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
    'annual_vacation_days', %s.annual_vacation_days, 'is_external', %s.is_external,
    'account_type', %s.account_type,
    'dashboard_widgets', %s.dashboard_widgets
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

// Carry the older shell-row flag across — AFTER the triggers are refreshed, not
// before. Run first, this UPDATE fires the OLD audit_people_upd, whose
// json_object() has no account_type key: OLD and NEW serialize identically,
// audit_diff() returns NULL, and the one write that establishes the new identity
// model lands in audit_log as a content-free row. That is also exactly the
// no-op-UPDATE noise pattern #397 was raised to clean up.
// Only touches rows still at the default, so re-running never overwrites a
// deliberate later change.
$backfilled = $db->exec("UPDATE people SET account_type = 'external' WHERE is_external = 1 AND account_type = 'staff'");
echo "Backfilled 'external' from is_external: {$backfilled} row(s).\n";

$counts = $db->query(
    "SELECT account_type, COUNT(*) AS n FROM people GROUP BY account_type ORDER BY account_type"
)->fetchAll(PDO::FETCH_ASSOC);

echo "\nMigration complete.\n";
foreach ($counts as $row) {
    printf("  %-9s : %d\n", $row['account_type'], $row['n']);
}
echo "\nNo account is 'partner' yet — run tools/backfill_partner_contact_people.php next.\n";
