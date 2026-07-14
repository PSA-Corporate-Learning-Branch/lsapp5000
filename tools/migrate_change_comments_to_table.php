<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration (#106): move existing change-request comments out of
 * courses_changes_timeline (field='comment') into their dedicated table
 * courses_changes_comments — the single source of truth.
 *
 * Comments were historically written to the timeline as field='comment' with
 * the text in new_value. This backfills them into courses_changes_comments
 * (new_value -> comment, changed_by_id -> created_by_id, changed_at ->
 * created_at; all integer unix epoch, no conversion) and removes them from the
 * timeline so comment content has exactly one home.
 *
 * Audit-honest: the four audit triggers on both tables are dropped before the
 * move so it does NOT spray ~2 audit_log rows per comment (one insert into the
 * comments table + one delete from the timeline). One summary audit_log row is
 * written instead. The triggers are recreated verbatim from database/schema.sql
 * at the end (same drop/recreate pattern as migrate_courses_changes_actor_ids.php).
 *
 * Idempotent: guards on field='comment' rows still present in the timeline. The
 * insert + delete run in one transaction, so a crash rolls back cleanly and a
 * completed run leaves zero field='comment' timeline rows — a re-run is a no-op.
 *
 * Function-only file (so it can be unit-tested); the CLI runner at the bottom
 * opens the DB and invokes it when executed directly.
 *
 * Run once:  php tools/migrate_change_comments_to_table.php
 */

/**
 * @return array{moved:int, already:bool}
 */
function migrateChangeCommentsToTable(PDO $db): array
{
    $remaining = (int) $db->query(
        "SELECT COUNT(*) FROM courses_changes_timeline WHERE field = 'comment' AND new_value IS NOT NULL"
    )->fetchColumn();

    if ($remaining === 0) {
        return ['moved' => 0, 'already' => true];
    }

    $triggers = [
        'audit_changes_comments_ins',
        'audit_changes_comments_del',
        'audit_changes_timeline_ins',
        'audit_changes_timeline_del',
    ];

    $db->beginTransaction();
    try {
        // Drop the audit triggers so the bulk move doesn't spray audit_log rows.
        foreach ($triggers as $t) {
            $db->exec("DROP TRIGGER IF EXISTS $t");
        }

        $moved = (int) $db->exec(
            "INSERT INTO courses_changes_comments (changeid, comment, created_by_id, created_at)
             SELECT changeid, new_value, changed_by_id, changed_at
             FROM courses_changes_timeline
             WHERE field = 'comment' AND new_value IS NOT NULL"
        );

        if ($moved !== $remaining) {
            throw new RuntimeException("Expected to move $remaining comment(s) but moved $moved");
        }

        $db->exec("DELETE FROM courses_changes_timeline WHERE field = 'comment' AND new_value IS NOT NULL");

        // Recreate the audit triggers exactly as defined in database/schema.sql.
        $db->exec(<<<'SQL'
CREATE TRIGGER audit_changes_comments_ins AFTER INSERT ON courses_changes_comments BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_changes_comments.inserted', 'courses_changes_comments',
        CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'changeid', NEW.changeid, 'comment', NEW.comment,
            'created_by_id', NEW.created_by_id, 'created_at', NEW.created_at));
END
SQL);
        $db->exec(<<<'SQL'
CREATE TRIGGER audit_changes_comments_del AFTER DELETE ON courses_changes_comments BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_changes_comments.deleted', 'courses_changes_comments',
        CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'changeid', OLD.changeid, 'comment', OLD.comment,
            'created_by_id', OLD.created_by_id, 'created_at', OLD.created_at));
END
SQL);
        $db->exec(<<<'SQL'
CREATE TRIGGER audit_changes_timeline_ins AFTER INSERT ON courses_changes_timeline BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_changes_timeline.inserted', 'courses_changes_timeline',
        CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'changeid', NEW.changeid, 'field', NEW.field,
            'previous_value', NEW.previous_value, 'new_value', NEW.new_value,
            'changed_by_id', NEW.changed_by_id, 'changed_at', NEW.changed_at));
END
SQL);
        $db->exec(<<<'SQL'
CREATE TRIGGER audit_changes_timeline_del AFTER DELETE ON courses_changes_timeline BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_changes_timeline.deleted', 'courses_changes_timeline',
        CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'changeid', OLD.changeid, 'field', OLD.field,
            'previous_value', OLD.previous_value, 'new_value', OLD.new_value,
            'changed_by_id', OLD.changed_by_id, 'changed_at', OLD.changed_at));
END
SQL);

        // One summary audit row instead of ~2 per comment.
        $summary = $db->prepare(
            "INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
             VALUES ('courses_changes_comments.migrated', 'courses_changes_comments', ?, 'migrate', 'system', '', ?)"
        );
        $summary->execute([
            (string) $moved,
            json_encode(['moved' => $moved, 'source' => 'courses_changes_timeline', 'field' => 'comment']),
        ]);

        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }

    return ['moved' => $moved, 'already' => false];
}

// Run migration if executed directly
if (php_sapi_name() === 'cli' && basename(__FILE__) === basename($_SERVER['PHP_SELF'] ?? '')) {
    require_once __DIR__ . '/../includes/db_connection.php';

    $result = migrateChangeCommentsToTable($db);
    if ($result['already']) {
        echo "No field='comment' rows remain in courses_changes_timeline; migration already complete.\n";
    } else {
        echo "Done. Moved {$result['moved']} comment(s); recreated 4 audit triggers; wrote 1 summary audit row.\n";
    }
}
