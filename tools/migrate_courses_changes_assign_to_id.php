<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: normalize courses_changes.assign_to from free text (an idir or a
 * display name) to an INTEGER FK on people(id), matching the issue #78 / #201
 * convention already used by the actor columns (created_by_id, modified_by_id,
 * etc). This is the deferred follow-up #201 called out — the assignee now comes
 * from the people-picker (#108), which submits a people.id.
 *
 *   courses_changes.assign_to  ->  assign_to_id  INTEGER REFERENCES people(id)
 *
 * Nullable FK: an unassigned request (or a legacy value that resolves to nobody)
 * stays NULL rather than being dropped. Backfill is two-pass: primary match on
 * LOWER(idir), then a name fallback (LOWER(name)) for rows holding a display name.
 *
 * Only the three courses_changes audit triggers reference assign_to, so only they
 * are dropped (to keep the backfill quiet) and recreated with the new column
 * (audit-trigger rule: schema.sql + tests/setup.sql + this script stay in sync).
 *
 * Idempotent: guards on assign_to_id existing with assign_to already dropped.
 * Run once: php tools/migrate_courses_changes_assign_to_id.php
 */

require_once __DIR__ . '/../includes/db_connection.php';

/** @return string[] column names for a table */
function ccaColumns(PDO $db, string $table): array
{
    return array_column(
        $db->query("PRAGMA table_info($table)")->fetchAll(PDO::FETCH_ASSOC),
        'name'
    );
}

$cols = ccaColumns($db, 'courses_changes');
if (in_array('assign_to_id', $cols, true) && !in_array('assign_to', $cols, true)) {
    echo "courses_changes.assign_to_id already exists and assign_to dropped; migration appears complete.\n";
    exit(0);
}

$triggers = ['audit_courses_changes_ins', 'audit_courses_changes_upd', 'audit_courses_changes_del'];

$db->beginTransaction();
try {
    // 1. Add the new INTEGER FK column.
    if (!in_array('assign_to_id', ccaColumns($db, 'courses_changes'), true)) {
        echo "Adding courses_changes.assign_to_id INTEGER...\n";
        $db->exec("ALTER TABLE courses_changes ADD COLUMN assign_to_id INTEGER REFERENCES people(id)");
    }

    // 2. Drop the audit triggers so the backfill doesn't spray audit_log rows.
    echo "Dropping courses_changes audit triggers...\n";
    foreach ($triggers as $trigger) {
        $db->exec("DROP TRIGGER IF EXISTS $trigger");
    }

    // 3. Backfill: primary idir match, then name fallback.
    if (in_array('assign_to', ccaColumns($db, 'courses_changes'), true)) {
        echo "Backfilling courses_changes.assign_to_id from people...\n";
        $db->exec("
            UPDATE courses_changes
            SET assign_to_id = (SELECT p.id FROM people p WHERE LOWER(p.idir) = LOWER(courses_changes.assign_to))
            WHERE assign_to_id IS NULL AND assign_to IS NOT NULL AND assign_to != ''
        ");
        $db->exec("
            UPDATE courses_changes
            SET assign_to_id = (SELECT p.id FROM people p WHERE LOWER(p.name) = LOWER(courses_changes.assign_to))
            WHERE assign_to_id IS NULL AND assign_to IS NOT NULL AND assign_to != ''
        ");

        $total = (int)$db->query("SELECT COUNT(*) FROM courses_changes")->fetchColumn();
        $assigned = (int)$db->query("
            SELECT COUNT(*) FROM courses_changes WHERE assign_to IS NOT NULL AND assign_to != ''
        ")->fetchColumn();
        $linked = (int)$db->query("SELECT COUNT(*) FROM courses_changes WHERE assign_to_id IS NOT NULL")->fetchColumn();
        $unresolved = (int)$db->query("
            SELECT COUNT(*) FROM courses_changes
            WHERE assign_to_id IS NULL AND assign_to IS NOT NULL AND assign_to != ''
        ")->fetchColumn();
        echo "  assign_to: total=$total, assigned=$assigned, linked=$linked, unresolved(kept NULL)=$unresolved\n";

        if ($unresolved > 0) {
            $samples = $db->query("
                SELECT DISTINCT assign_to FROM courses_changes
                WHERE assign_to_id IS NULL AND assign_to IS NOT NULL AND assign_to != ''
                LIMIT 10
            ")->fetchAll(PDO::FETCH_COLUMN);
            echo "    sample unresolved: " . implode(', ', array_map('json_encode', $samples)) . "\n";
        }

        // 4. Drop the legacy text column.
        echo "Dropping courses_changes.assign_to...\n";
        $db->exec("ALTER TABLE courses_changes DROP COLUMN assign_to");
    }

    // 5. Index.
    echo "Creating index...\n";
    $db->exec("CREATE INDEX IF NOT EXISTS idx_courses_changes_assign_to_id ON courses_changes(assign_to_id)");

    // 6. Recreate the three audit triggers with assign_to_id (kept in sync with schema.sql).
    echo "Recreating courses_changes audit triggers...\n";
    $db->exec("
CREATE TRIGGER audit_courses_changes_ins AFTER INSERT ON courses_changes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_changes.inserted', 'courses_changes', NEW.changeid, 'insert',
        audit_actor(), audit_ip(),
        json_object('changeid', NEW.changeid, 'courseid', NEW.courseid, 'category', NEW.category,
            'description', NEW.description, 'scope', NEW.scope, 'urgent', NEW.urgent,
            'progress', NEW.progress, 'approval_status', NEW.approval_status,
            'assign_to_id', NEW.assign_to_id, 'crm_ticket_reference', NEW.crm_ticket_reference,
            'date_created', NEW.date_created, 'date_modified', NEW.date_modified,
            'created_by_id', NEW.created_by_id, 'modified_by_id', NEW.modified_by_id,
            'github_issue_number', NEW.github_issue_number, 'github_issue_url', NEW.github_issue_url));
END
");
    $db->exec("
CREATE TRIGGER audit_courses_changes_upd AFTER UPDATE ON courses_changes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('courses_changes.updated', 'courses_changes', NEW.changeid, 'update',
        audit_actor(), audit_ip(),
        audit_diff(
            json_object('changeid', OLD.changeid, 'courseid', OLD.courseid, 'category', OLD.category,
                'description', OLD.description, 'scope', OLD.scope, 'urgent', OLD.urgent,
                'progress', OLD.progress, 'approval_status', OLD.approval_status,
                'assign_to_id', OLD.assign_to_id, 'crm_ticket_reference', OLD.crm_ticket_reference,
                'date_created', OLD.date_created, 'date_modified', OLD.date_modified,
                'created_by_id', OLD.created_by_id, 'modified_by_id', OLD.modified_by_id,
                'github_issue_number', OLD.github_issue_number, 'github_issue_url', OLD.github_issue_url),
            json_object('changeid', NEW.changeid, 'courseid', NEW.courseid, 'category', NEW.category,
                'description', NEW.description, 'scope', NEW.scope, 'urgent', NEW.urgent,
                'progress', NEW.progress, 'approval_status', NEW.approval_status,
                'assign_to_id', NEW.assign_to_id, 'crm_ticket_reference', NEW.crm_ticket_reference,
                'date_created', NEW.date_created, 'date_modified', NEW.date_modified,
                'created_by_id', NEW.created_by_id, 'modified_by_id', NEW.modified_by_id,
                'github_issue_number', NEW.github_issue_number, 'github_issue_url', NEW.github_issue_url)));
END
");
    $db->exec("
CREATE TRIGGER audit_courses_changes_del AFTER DELETE ON courses_changes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_changes.deleted', 'courses_changes', OLD.changeid, 'delete',
        audit_actor(), audit_ip(),
        json_object('changeid', OLD.changeid, 'courseid', OLD.courseid, 'category', OLD.category,
            'description', OLD.description, 'scope', OLD.scope, 'urgent', OLD.urgent,
            'progress', OLD.progress, 'approval_status', OLD.approval_status,
            'assign_to_id', OLD.assign_to_id, 'crm_ticket_reference', OLD.crm_ticket_reference,
            'date_created', OLD.date_created, 'date_modified', OLD.date_modified,
            'created_by_id', OLD.created_by_id, 'modified_by_id', OLD.modified_by_id,
            'github_issue_number', OLD.github_issue_number, 'github_issue_url', OLD.github_issue_url));
END
");

    $db->commit();
} catch (Throwable $e) {
    $db->rollBack();
    fwrite(STDERR, "Migration FAILED, rolled back: " . $e->getMessage() . "\n");
    exit(1);
}

echo "\nMigration complete. courses_changes columns: "
    . implode(', ', ccaColumns($db, 'courses_changes')) . "\n";
