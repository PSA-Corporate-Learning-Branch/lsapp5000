<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: normalize the course-changes actor columns from free-text
 * (which the controller was storing as display NAMES, e.g. "Allan Haggett")
 * to INTEGER FKs on people(id), matching the issue #78 convention already
 * used by courses_notes / courses_links / classes_changes.
 *
 *   courses_changes.created_by   -> created_by_id   INTEGER REFERENCES people(id)
 *   courses_changes.modified_by  -> modified_by_id  INTEGER REFERENCES people(id)
 *   courses_changes_timeline.changed_by  -> changed_by_id
 *   courses_changes_files.uploaded_by    -> uploaded_by_id
 *   courses_changes_comments.created_by  -> created_by_id (table is unused, included for consistency)
 *
 * assign_to is intentionally LEFT as free text (separate follow-up — it needs
 * a person picker, not just an actor stamp).
 *
 * Nullable FKs: legacy/unresolvable values (e.g. a 'System' sentinel, or a
 * person no longer in the people table) are kept as NULL rather than dropped.
 *
 * Backfill is two-pass: primary match on LOWER(idir), then a name fallback
 * (LOWER(name)) for the handful of rows that hold a display name.
 *
 * Triggers are dropped BEFORE the backfill so the bulk UPDATEs don't spray
 * thousands of audit_log rows, then recreated at the end with the new column
 * lists (audit-trigger rule: schema.sql + tests/setup.sql + this script).
 *
 * Idempotent: guards on courses_changes.created_by_id existing with created_by
 * already dropped. Run once: php tools/migrate_courses_changes_actor_ids.php
 */

require_once __DIR__ . '/../includes/db_connection.php';

/** @return string[] column names for a table */
function ccColumns(PDO $db, string $table): array
{
    return array_column(
        $db->query("PRAGMA table_info($table)")->fetchAll(PDO::FETCH_ASSOC),
        'name'
    );
}

$ccCols = ccColumns($db, 'courses_changes');
if (in_array('created_by_id', $ccCols, true) && !in_array('created_by', $ccCols, true)) {
    echo "courses_changes.created_by_id already exists and created_by dropped; migration appears complete.\n";
    exit(0);
}

// (table, legacy text column, new id column)
$columnMigrations = [
    ['courses_changes', 'created_by', 'created_by_id'],
    ['courses_changes', 'modified_by', 'modified_by_id'],
    ['courses_changes_timeline', 'changed_by', 'changed_by_id'],
    ['courses_changes_files', 'uploaded_by', 'uploaded_by_id'],
    ['courses_changes_comments', 'created_by', 'created_by_id'],
];

$allTriggers = [
    'audit_courses_changes_ins', 'audit_courses_changes_upd', 'audit_courses_changes_del',
    'audit_changes_comments_ins', 'audit_changes_comments_del',
    'audit_changes_files_ins', 'audit_changes_files_del',
    'audit_changes_timeline_ins', 'audit_changes_timeline_del',
];

$db->beginTransaction();
try {
    // 1. Add the new INTEGER FK columns.
    foreach ($columnMigrations as [$table, $oldCol, $newCol]) {
        if (!in_array($newCol, ccColumns($db, $table), true)) {
            echo "Adding $table.$newCol INTEGER...\n";
            $db->exec("ALTER TABLE $table ADD COLUMN $newCol INTEGER REFERENCES people(id)");
        }
    }

    // 2. Drop the audit triggers up front so the backfill stays quiet.
    echo "Dropping audit triggers...\n";
    foreach ($allTriggers as $trigger) {
        $db->exec("DROP TRIGGER IF EXISTS $trigger");
    }

    // 3. Backfill: primary idir match, then name fallback.
    foreach ($columnMigrations as [$table, $oldCol, $newCol]) {
        if (!in_array($oldCol, ccColumns($db, $table), true)) {
            continue; // already dropped on a partial prior run
        }
        echo "Backfilling $table.$newCol from people...\n";
        $db->exec("
            UPDATE $table
            SET $newCol = (SELECT p.id FROM people p WHERE LOWER(p.idir) = LOWER($table.$oldCol))
            WHERE $newCol IS NULL AND $oldCol IS NOT NULL AND $oldCol != ''
        ");
        $db->exec("
            UPDATE $table
            SET $newCol = (SELECT p.id FROM people p WHERE LOWER(p.name) = LOWER($table.$oldCol))
            WHERE $newCol IS NULL AND $oldCol IS NOT NULL AND $oldCol != ''
        ");

        $total = (int)$db->query("SELECT COUNT(*) FROM $table")->fetchColumn();
        $linked = (int)$db->query("SELECT COUNT(*) FROM $table WHERE $newCol IS NOT NULL")->fetchColumn();
        $unresolved = (int)$db->query("
            SELECT COUNT(*) FROM $table
            WHERE $newCol IS NULL AND $oldCol IS NOT NULL AND $oldCol != ''
        ")->fetchColumn();
        echo "  $table.$oldCol: total=$total, linked=$linked, unresolved(kept NULL)=$unresolved\n";

        if ($unresolved > 0) {
            $samples = $db->query("
                SELECT DISTINCT $oldCol FROM $table
                WHERE $newCol IS NULL AND $oldCol IS NOT NULL AND $oldCol != ''
                LIMIT 10
            ")->fetchAll(PDO::FETCH_COLUMN);
            echo "    sample unresolved: " . implode(', ', array_map('json_encode', $samples)) . "\n";
        }
    }

    // 4. Drop the legacy text columns.
    foreach ($columnMigrations as [$table, $oldCol, $newCol]) {
        if (in_array($oldCol, ccColumns($db, $table), true)) {
            echo "Dropping $table.$oldCol...\n";
            $db->exec("ALTER TABLE $table DROP COLUMN $oldCol");
        }
    }

    // 5. Indexes.
    echo "Creating indexes...\n";
    $db->exec("CREATE INDEX IF NOT EXISTS idx_courses_changes_created_by_id ON courses_changes(created_by_id)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_courses_changes_modified_by_id ON courses_changes(modified_by_id)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_changes_comments_created_by_id ON courses_changes_comments(created_by_id)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_changes_timeline_changed_by_id ON courses_changes_timeline(changed_by_id)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_changes_files_uploaded_by_id ON courses_changes_files(uploaded_by_id)");

    // 6. Recreate the audit triggers with the new column lists.
    echo "Recreating audit triggers...\n";
    $db->exec("
CREATE TRIGGER audit_courses_changes_ins AFTER INSERT ON courses_changes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_changes.inserted', 'courses_changes', NEW.changeid, 'insert',
        audit_actor(), audit_ip(),
        json_object('changeid', NEW.changeid, 'courseid', NEW.courseid, 'category', NEW.category,
            'description', NEW.description, 'scope', NEW.scope, 'urgent', NEW.urgent,
            'progress', NEW.progress, 'approval_status', NEW.approval_status,
            'assign_to', NEW.assign_to, 'crm_ticket_reference', NEW.crm_ticket_reference,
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
                'assign_to', OLD.assign_to, 'crm_ticket_reference', OLD.crm_ticket_reference,
                'date_created', OLD.date_created, 'date_modified', OLD.date_modified,
                'created_by_id', OLD.created_by_id, 'modified_by_id', OLD.modified_by_id,
                'github_issue_number', OLD.github_issue_number, 'github_issue_url', OLD.github_issue_url),
            json_object('changeid', NEW.changeid, 'courseid', NEW.courseid, 'category', NEW.category,
                'description', NEW.description, 'scope', NEW.scope, 'urgent', NEW.urgent,
                'progress', NEW.progress, 'approval_status', NEW.approval_status,
                'assign_to', NEW.assign_to, 'crm_ticket_reference', NEW.crm_ticket_reference,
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
            'assign_to', OLD.assign_to, 'crm_ticket_reference', OLD.crm_ticket_reference,
            'date_created', OLD.date_created, 'date_modified', OLD.date_modified,
            'created_by_id', OLD.created_by_id, 'modified_by_id', OLD.modified_by_id,
            'github_issue_number', OLD.github_issue_number, 'github_issue_url', OLD.github_issue_url));
END
");
    $db->exec("
CREATE TRIGGER audit_changes_comments_ins AFTER INSERT ON courses_changes_comments BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_changes_comments.inserted', 'courses_changes_comments',
        CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'changeid', NEW.changeid, 'comment', NEW.comment,
            'created_by_id', NEW.created_by_id, 'created_at', NEW.created_at));
END
");
    $db->exec("
CREATE TRIGGER audit_changes_comments_del AFTER DELETE ON courses_changes_comments BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_changes_comments.deleted', 'courses_changes_comments',
        CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'changeid', OLD.changeid, 'comment', OLD.comment,
            'created_by_id', OLD.created_by_id, 'created_at', OLD.created_at));
END
");
    $db->exec("
CREATE TRIGGER audit_changes_files_ins AFTER INSERT ON courses_changes_files BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_changes_files.inserted', 'courses_changes_files',
        CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'changeid', NEW.changeid, 'filename', NEW.filename,
            'original_filename', NEW.original_filename, 'uploaded_at', NEW.uploaded_at,
            'uploaded_by_id', NEW.uploaded_by_id));
END
");
    $db->exec("
CREATE TRIGGER audit_changes_files_del AFTER DELETE ON courses_changes_files BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_changes_files.deleted', 'courses_changes_files',
        CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'changeid', OLD.changeid, 'filename', OLD.filename,
            'original_filename', OLD.original_filename, 'uploaded_at', OLD.uploaded_at,
            'uploaded_by_id', OLD.uploaded_by_id));
END
");
    $db->exec("
CREATE TRIGGER audit_changes_timeline_ins AFTER INSERT ON courses_changes_timeline BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_changes_timeline.inserted', 'courses_changes_timeline',
        CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'changeid', NEW.changeid, 'field', NEW.field,
            'previous_value', NEW.previous_value, 'new_value', NEW.new_value,
            'changed_by_id', NEW.changed_by_id, 'changed_at', NEW.changed_at));
END
");
    $db->exec("
CREATE TRIGGER audit_changes_timeline_del AFTER DELETE ON courses_changes_timeline BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_changes_timeline.deleted', 'courses_changes_timeline',
        CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'changeid', OLD.changeid, 'field', OLD.field,
            'previous_value', OLD.previous_value, 'new_value', OLD.new_value,
            'changed_by_id', OLD.changed_by_id, 'changed_at', OLD.changed_at));
END
");

    $db->commit();
} catch (Throwable $e) {
    $db->rollBack();
    fwrite(STDERR, "Migration FAILED, rolled back: " . $e->getMessage() . "\n");
    exit(1);
}

echo "\nMigration complete. Final columns:\n";
foreach (['courses_changes', 'courses_changes_timeline', 'courses_changes_files', 'courses_changes_comments'] as $table) {
    echo "  $table: " . implode(', ', ccColumns($db, $table)) . "\n";
}
