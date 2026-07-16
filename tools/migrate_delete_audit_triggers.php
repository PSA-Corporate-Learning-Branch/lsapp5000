<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: install the delete-safety audit triggers (#272).
 *
 * The super-delete harness (delete_service.php) and the FK cascades/teardowns it
 * relies on can remove rows from tables that had no AFTER DELETE audit trigger,
 * so those deletions left no trace in audit_log. This adds:
 *
 *   audit_course_changes_del                  (ELM-sync change rows)
 *   audit_partner_aliases_del                 (aliases removed with a partner)
 *   audit_course_repo_conversion_jobs_del     (conversion queue rows)
 *   audit_page_feedback_attachments_upd       (comment_id is ON DELETE SET NULL,
 *                                              so a comment delete silently
 *                                              re-points its attachments — that
 *                                              UPDATE now leaves an audit row)
 *
 * The trigger bodies are EXTRACTED FROM database/schema.sql, never retyped here
 * (the same discipline as migrate_add_people_dashboard_widgets.php). Retyping
 * multi-column json_object() lists by hand is exactly how audit gaps are born,
 * and it lets the migration drift from the canonical schema silently. schema.sql
 * is the single source of truth; this tool just replays four of its definitions
 * onto an existing database.
 *
 * Idempotent. Safe to re-run: each trigger is dropped and recreated.
 *
 * Run once:  php tools/migrate_delete_audit_triggers.php
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/audit_trigger_schema.php';

const DELETE_AUDIT_TRIGGERS = [
    'audit_course_changes_del',
    'audit_partner_aliases_del',
    'audit_course_repo_conversion_jobs_del',
    'audit_page_feedback_attachments_upd',
];

$schemaPath = __DIR__ . '/../database/schema.sql';
$defs = loadAuditTriggerDefinitions($schemaPath);

$missing = array_diff(DELETE_AUDIT_TRIGGERS, array_keys($defs));
if ($missing !== []) {
    fwrite(STDERR, 'Could not find these triggers in schema.sql: ' . implode(', ', $missing) . "\n");
    fwrite(STDERR, "Add them to database/schema.sql first — this migration only replays what is there.\n");
    exit(1);
}

$db->beginTransaction();
try {
    foreach (DELETE_AUDIT_TRIGGERS as $name) {
        $db->exec('DROP TRIGGER IF EXISTS "' . $name . '"');
        $db->exec($defs[$name]);
        echo "Installed $name from schema.sql.\n";
    }
    $db->commit();
} catch (\Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    fwrite(STDERR, 'Migration failed: ' . $e->getMessage() . "\n");
    exit(1);
}

echo "Done. " . count(DELETE_AUDIT_TRIGGERS) . " audit trigger(s) installed.\n";
