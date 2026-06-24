<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: bring the courses_changes github_issue_* columns into the audit
 * triggers (issue #199).
 *
 * tools/migrate_change_request_github.php added github_issue_number and
 * github_issue_url to courses_changes on live databases, but neither the
 * canonical schema nor the audit_courses_changes_{ins,upd,del} triggers were
 * updated to match. As a result, changes to those two fields were silently
 * absent from audit_log. The columns and the trigger json_object() lists are
 * now declared in database/schema.sql + tests/setup.sql; this migration
 * converges an existing database:
 *
 *   1. adds the two columns if they are missing (idempotent), and
 *   2. drops-and-recreates the three courses_changes audit triggers straight
 *      from the canonical schema, so the bodies always match it (no hand-copied
 *      trigger SQL to drift — see includes/audit_trigger_schema.php).
 *
 * Idempotent. Run once:  php tools/migrate_courses_changes_github_audit.php
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/audit_trigger_schema.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$schemaPath = __DIR__ . '/../database/schema.sql';
if (!file_exists($schemaPath)) {
    fwrite(STDERR, "Canonical schema not found at $schemaPath\n");
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// 1. Columns — may already exist from migrate_change_request_github.php.
$columns = array_column(
    $db->query("PRAGMA table_info(courses_changes)")->fetchAll(PDO::FETCH_ASSOC),
    'name'
);

echo "Ensuring courses_changes github_issue_* columns...\n";
foreach (['github_issue_number' => 'INTEGER', 'github_issue_url' => 'TEXT'] as $col => $type) {
    if (!in_array($col, $columns, true)) {
        $db->exec("ALTER TABLE courses_changes ADD COLUMN $col $type");
        echo "  + added $col\n";
    } else {
        echo "  = $col already present\n";
    }
}

// 2. Recreate the three courses_changes audit triggers from the canonical schema
//    so their json_object() lists include the github columns.
$auditTriggers = loadAuditTriggerDefinitions($schemaPath);
$targets = [
    'audit_courses_changes_ins',
    'audit_courses_changes_upd',
    'audit_courses_changes_del',
];

echo "\nRecreating courses_changes audit triggers from canonical schema...\n";
$db->beginTransaction();
try {
    foreach ($targets as $name) {
        if (!isset($auditTriggers[$name])) {
            throw new RuntimeException("Trigger $name not found in $schemaPath");
        }
        $db->exec("DROP TRIGGER IF EXISTS \"$name\"");
        $db->exec($auditTriggers[$name]);
        echo "  ~ $name\n";
    }
    $db->commit();
} catch (Throwable $e) {
    $db->rollBack();
    fwrite(STDERR, "Migration failed (rolled back): " . $e->getMessage() . "\n");
    exit(1);
}

echo "\nMigration complete: github_issue_* columns now audited on courses_changes.\n";
