<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

require_once __DIR__ . '/../includes/config.php';

/**
 * Phase 4 migration for page feedback.
 *
 * Adds the page_feedback_attachments table and its audit triggers.
 * Idempotent — safe to rerun.
 */
function migratePageFeedbackPhase4(PDO $db): void
{
    $db->exec("
        CREATE TABLE IF NOT EXISTS page_feedback_attachments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            thread_id INTEGER NOT NULL,
            comment_id INTEGER,
            filename TEXT NOT NULL,
            mime_type TEXT NOT NULL,
            size_bytes INTEGER NOT NULL,
            storage_path TEXT NOT NULL,
            sha256 TEXT NOT NULL,
            created_by TEXT NOT NULL,
            created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
            FOREIGN KEY (thread_id) REFERENCES page_feedback_threads(id) ON DELETE CASCADE,
            FOREIGN KEY (comment_id) REFERENCES page_feedback_comments(id) ON DELETE SET NULL
        )
    ");

    $db->exec("CREATE INDEX IF NOT EXISTS idx_page_feedback_attachments_thread ON page_feedback_attachments(thread_id)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_page_feedback_attachments_sha ON page_feedback_attachments(sha256)");

    $db->exec("DROP TRIGGER IF EXISTS audit_page_feedback_attachments_ins");
    $db->exec("DROP TRIGGER IF EXISTS audit_page_feedback_attachments_del");

    $db->exec("
        CREATE TRIGGER audit_page_feedback_attachments_ins AFTER INSERT ON page_feedback_attachments BEGIN
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
            VALUES ('page_feedback_attachments.inserted', 'page_feedback_attachments', CAST(NEW.id AS TEXT), 'insert',
                audit_actor(), audit_ip(),
                json_object(
                    'id', NEW.id, 'thread_id', NEW.thread_id, 'comment_id', NEW.comment_id,
                    'filename', NEW.filename, 'mime_type', NEW.mime_type, 'size_bytes', NEW.size_bytes,
                    'sha256', NEW.sha256, 'created_by', NEW.created_by
                ));
        END
    ");

    $db->exec("
        CREATE TRIGGER audit_page_feedback_attachments_del AFTER DELETE ON page_feedback_attachments BEGIN
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
            VALUES ('page_feedback_attachments.deleted', 'page_feedback_attachments', CAST(OLD.id AS TEXT), 'delete',
                audit_actor(), audit_ip(),
                json_object(
                    'id', OLD.id, 'thread_id', OLD.thread_id, 'filename', OLD.filename,
                    'sha256', OLD.sha256, 'created_by', OLD.created_by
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

    migratePageFeedbackPhase4($db);
    echo "Phase 4 page feedback migration complete.\n";
}
