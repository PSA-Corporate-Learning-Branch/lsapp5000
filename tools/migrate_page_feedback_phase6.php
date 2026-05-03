<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

require_once __DIR__ . '/../includes/config.php';

/**
 * Phase 6 migration for page feedback.
 *
 * Adds original_text + proposed_text TEXT columns to page_feedback_threads
 * so a pin can carry a "suggested edit" alongside the free-form note.
 * Both columns are nullable: plain pins (no text selection) leave them
 * NULL and the existing flow is unaffected.
 *
 * Also drops and recreates the page_feedback_threads audit triggers so
 * the new columns are captured in audit_log.context_json /
 * changes_json. The triggers use explicit json_object() column lists,
 * so omitting the new columns would silently drop them from the audit
 * record.
 *
 * Idempotent — safe to rerun.
 */
function migratePageFeedbackPhase6(PDO $db): void
{
    $columns = $db->query("PRAGMA table_info(page_feedback_threads)")->fetchAll(PDO::FETCH_ASSOC);
    $names = array_column($columns, 'name');

    if (!in_array('original_text', $names, true)) {
        $db->exec("ALTER TABLE page_feedback_threads ADD COLUMN original_text TEXT");
    }
    if (!in_array('proposed_text', $names, true)) {
        $db->exec("ALTER TABLE page_feedback_threads ADD COLUMN proposed_text TEXT");
    }

    $db->exec("DROP TRIGGER IF EXISTS audit_page_feedback_threads_ins");
    $db->exec("DROP TRIGGER IF EXISTS audit_page_feedback_threads_upd");
    $db->exec("DROP TRIGGER IF EXISTS audit_page_feedback_threads_del");

    $db->exec(<<<SQL
CREATE TRIGGER audit_page_feedback_threads_ins AFTER INSERT ON page_feedback_threads BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('page_feedback_threads.inserted', 'page_feedback_threads', CAST(NEW.id AS TEXT), 'insert',
        audit_actor(), audit_ip(),
        json_object(
            'id', NEW.id, 'site_key', NEW.site_key, 'page_url', NEW.page_url, 'page_path', NEW.page_path,
            'page_title', NEW.page_title, 'selector', NEW.selector, 'selector_text', NEW.selector_text,
            'x', NEW.x, 'y', NEW.y, 'note_title', NEW.note_title, 'priority', NEW.priority,
            'status', NEW.status, 'created_by', NEW.created_by,
            'original_text', NEW.original_text, 'proposed_text', NEW.proposed_text
        ));
END;
SQL);

    $db->exec(<<<SQL
CREATE TRIGGER audit_page_feedback_threads_upd AFTER UPDATE ON page_feedback_threads BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('page_feedback_threads.updated', 'page_feedback_threads', CAST(NEW.id AS TEXT), 'update',
        audit_actor(), audit_ip(),
        audit_diff(
            json_object(
                'page_url', OLD.page_url, 'page_path', OLD.page_path, 'page_title', OLD.page_title,
                'selector', OLD.selector, 'selector_text', OLD.selector_text, 'selector_hash', OLD.selector_hash,
                'anchor_text_before', OLD.anchor_text_before, 'anchor_text_after', OLD.anchor_text_after,
                'x', OLD.x, 'y', OLD.y, 'viewport_width', OLD.viewport_width, 'viewport_height', OLD.viewport_height,
                'scroll_x', OLD.scroll_x, 'scroll_y', OLD.scroll_y, 'note_title', OLD.note_title,
                'note_body', OLD.note_body, 'original_text', OLD.original_text, 'proposed_text', OLD.proposed_text,
                'priority', OLD.priority, 'status', OLD.status,
                'visibility', OLD.visibility, 'updated_at', OLD.updated_at, 'resolved_at', OLD.resolved_at,
                'resolved_by', OLD.resolved_by, 'sync_status', OLD.sync_status, 'sync_error', OLD.sync_error
            ),
            json_object(
                'page_url', NEW.page_url, 'page_path', NEW.page_path, 'page_title', NEW.page_title,
                'selector', NEW.selector, 'selector_text', NEW.selector_text, 'selector_hash', NEW.selector_hash,
                'anchor_text_before', NEW.anchor_text_before, 'anchor_text_after', NEW.anchor_text_after,
                'x', NEW.x, 'y', NEW.y, 'viewport_width', NEW.viewport_width, 'viewport_height', NEW.viewport_height,
                'scroll_x', NEW.scroll_x, 'scroll_y', NEW.scroll_y, 'note_title', NEW.note_title,
                'note_body', NEW.note_body, 'original_text', NEW.original_text, 'proposed_text', NEW.proposed_text,
                'priority', NEW.priority, 'status', NEW.status,
                'visibility', NEW.visibility, 'updated_at', NEW.updated_at, 'resolved_at', NEW.resolved_at,
                'resolved_by', NEW.resolved_by, 'sync_status', NEW.sync_status, 'sync_error', NEW.sync_error
            )));
END;
SQL);

    $db->exec(<<<SQL
CREATE TRIGGER audit_page_feedback_threads_del AFTER DELETE ON page_feedback_threads BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('page_feedback_threads.deleted', 'page_feedback_threads', CAST(OLD.id AS TEXT), 'delete',
        audit_actor(), audit_ip(),
        json_object(
            'id', OLD.id, 'page_path', OLD.page_path, 'note_title', OLD.note_title,
            'priority', OLD.priority, 'status', OLD.status, 'created_by', OLD.created_by,
            'original_text', OLD.original_text, 'proposed_text', OLD.proposed_text
        ));
END;
SQL);
}

if (basename(__FILE__) === basename($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    $dbFile = DATABASE_PATH;
    if (!file_exists($dbFile)) {
        echo "Database not found at $dbFile\n";
        exit(1);
    }

    $db = new PDO('sqlite:' . $dbFile);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->sqliteCreateFunction('audit_actor', fn () => 'cli', 0);
    $db->sqliteCreateFunction('audit_ip', fn () => 'cli', 0);

    migratePageFeedbackPhase6($db);
    echo "Phase 6 page feedback migration complete.\n";
}
