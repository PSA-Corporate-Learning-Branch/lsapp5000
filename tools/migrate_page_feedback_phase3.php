<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

require_once __DIR__ . '/../includes/config.php';

/**
 * Phase 3 migration for page feedback.
 *
 * Adds the `source` column to page_feedback_comments so pulled GitHub
 * comments can be distinguished from locally-authored ones, and refreshes
 * the audit triggers so the new column shows up in audit_log entries.
 *
 * Idempotent — safe to rerun.
 */
function migratePageFeedbackPhase3(PDO $db): void
{
    $columns = $db->query("PRAGMA table_info(page_feedback_comments)")->fetchAll(PDO::FETCH_ASSOC);
    $hasSource = false;
    foreach ($columns as $column) {
        if (($column['name'] ?? '') === 'source') {
            $hasSource = true;
            break;
        }
    }

    if (!$hasSource) {
        $db->exec("ALTER TABLE page_feedback_comments ADD COLUMN source TEXT NOT NULL DEFAULT 'local'");
    }

    refreshPageFeedbackPhase3CommentTriggers($db);
}

function refreshPageFeedbackPhase3CommentTriggers(PDO $db): void
{
    $db->exec("DROP TRIGGER IF EXISTS audit_page_feedback_comments_ins");
    $db->exec("DROP TRIGGER IF EXISTS audit_page_feedback_comments_upd");
    $db->exec("DROP TRIGGER IF EXISTS audit_page_feedback_comments_del");

    $db->exec("
        CREATE TRIGGER audit_page_feedback_comments_ins AFTER INSERT ON page_feedback_comments BEGIN
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
            VALUES ('page_feedback_comments.inserted', 'page_feedback_comments', CAST(NEW.id AS TEXT), 'insert',
                audit_actor(), audit_ip(),
                json_object(
                    'id', NEW.id, 'thread_id', NEW.thread_id, 'body', NEW.body, 'created_by', NEW.created_by,
                    'source', NEW.source
                ));
        END
    ");

    $db->exec("
        CREATE TRIGGER audit_page_feedback_comments_upd AFTER UPDATE ON page_feedback_comments BEGIN
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
            VALUES ('page_feedback_comments.updated', 'page_feedback_comments', CAST(NEW.id AS TEXT), 'update',
                audit_actor(), audit_ip(),
                audit_diff(
                    json_object(
                        'thread_id', OLD.thread_id, 'body', OLD.body, 'created_by', OLD.created_by,
                        'updated_at', OLD.updated_at, 'source', OLD.source,
                        'sync_status', OLD.sync_status, 'sync_error', OLD.sync_error
                    ),
                    json_object(
                        'thread_id', NEW.thread_id, 'body', NEW.body, 'created_by', NEW.created_by,
                        'updated_at', NEW.updated_at, 'source', NEW.source,
                        'sync_status', NEW.sync_status, 'sync_error', NEW.sync_error
                    )));
        END
    ");

    $db->exec("
        CREATE TRIGGER audit_page_feedback_comments_del AFTER DELETE ON page_feedback_comments BEGIN
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
            VALUES ('page_feedback_comments.deleted', 'page_feedback_comments', CAST(OLD.id AS TEXT), 'delete',
                audit_actor(), audit_ip(),
                json_object(
                    'id', OLD.id, 'thread_id', OLD.thread_id, 'body', OLD.body, 'created_by', OLD.created_by,
                    'source', OLD.source
                ));
        END
    ");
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

    migratePageFeedbackPhase3($db);
    echo "Phase 3 page feedback migration complete.\n";
}
