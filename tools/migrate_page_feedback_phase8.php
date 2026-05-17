<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

require_once __DIR__ . '/../includes/config.php';

/**
 * Phase 8 migration for page feedback.
 *
 * Adds `anchor_strategies` JSON column for the layered markup-free
 * anchoring approach (label-relative + text-fragment fallbacks). Also
 * rebuilds the threads audit triggers so the new column is reflected
 * in insert/update audit rows.
 *
 * Idempotent — safe to rerun.
 */
function migratePageFeedbackPhase8(PDO $db): void
{
    $columns = $db->query("PRAGMA table_info(page_feedback_threads)")->fetchAll(PDO::FETCH_ASSOC);
    $names = array_column($columns, 'name');

    if (!in_array('anchor_strategies', $names, true)) {
        $db->exec("ALTER TABLE page_feedback_threads ADD COLUMN anchor_strategies TEXT");
    }

    $db->exec("DROP TRIGGER IF EXISTS audit_page_feedback_threads_upd");

    $db->exec(<<<'SQL'
CREATE TRIGGER audit_page_feedback_threads_upd AFTER UPDATE ON page_feedback_threads BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('page_feedback_threads.updated', 'page_feedback_threads', CAST(NEW.id AS TEXT), 'update',
        audit_actor(), audit_ip(),
        audit_diff(
            json_object(
                'page_url', OLD.page_url, 'page_path', OLD.page_path, 'page_title', OLD.page_title,
                'selector', OLD.selector, 'selector_text', OLD.selector_text, 'selector_hash', OLD.selector_hash,
                'anchor_text_before', OLD.anchor_text_before, 'anchor_text_after', OLD.anchor_text_after,
                'anchor_strategies', OLD.anchor_strategies,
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
                'anchor_strategies', NEW.anchor_strategies,
                'x', NEW.x, 'y', NEW.y, 'viewport_width', NEW.viewport_width, 'viewport_height', NEW.viewport_height,
                'scroll_x', NEW.scroll_x, 'scroll_y', NEW.scroll_y, 'note_title', NEW.note_title,
                'note_body', NEW.note_body, 'original_text', NEW.original_text, 'proposed_text', NEW.proposed_text,
                'priority', NEW.priority, 'status', NEW.status,
                'visibility', NEW.visibility, 'updated_at', NEW.updated_at, 'resolved_at', NEW.resolved_at,
                'resolved_by', NEW.resolved_by, 'sync_status', NEW.sync_status, 'sync_error', NEW.sync_error
            )));
END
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

    migratePageFeedbackPhase8($db);
    echo "Phase 8 page feedback migration complete.\n";
}
