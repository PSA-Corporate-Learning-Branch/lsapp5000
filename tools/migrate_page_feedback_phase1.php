<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

require_once __DIR__ . '/../includes/config.php';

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

function migratePageFeedbackPhase1(PDO $db): void
{
    $db->exec("
        CREATE TABLE IF NOT EXISTS page_feedback_threads (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            site_key TEXT NOT NULL DEFAULT 'lsapp',
            page_url TEXT NOT NULL,
            page_path TEXT NOT NULL,
            page_title TEXT,
            selector TEXT,
            selector_text TEXT,
            selector_hash TEXT,
            anchor_text_before TEXT,
            anchor_text_after TEXT,
            x INTEGER,
            y INTEGER,
            viewport_width INTEGER,
            viewport_height INTEGER,
            scroll_x INTEGER NOT NULL DEFAULT 0,
            scroll_y INTEGER NOT NULL DEFAULT 0,
            note_title TEXT,
            note_body TEXT NOT NULL,
            priority TEXT NOT NULL DEFAULT 'normal'
                CHECK(priority IN ('low', 'normal', 'high', 'critical')),
            status TEXT NOT NULL DEFAULT 'open'
                CHECK(status IN ('open', 'triaged', 'in_progress', 'resolved', 'closed', 'archived')),
            visibility TEXT NOT NULL DEFAULT 'internal'
                CHECK(visibility IN ('internal', 'team')),
            created_by TEXT NOT NULL,
            created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
            updated_at TEXT,
            resolved_at TEXT,
            resolved_by TEXT,
            github_owner TEXT,
            github_repo TEXT,
            github_issue_number INTEGER,
            github_issue_url TEXT,
            github_issue_node_id TEXT,
            github_state TEXT,
            github_labels_json TEXT,
            github_assignees_json TEXT,
            github_milestone_number INTEGER,
            github_last_synced_at TEXT,
            sync_status TEXT NOT NULL DEFAULT 'pending'
                CHECK(sync_status IN ('pending', 'synced', 'error', 'orphaned')),
            sync_error TEXT
        )
    ");

    $db->exec("
        CREATE TABLE IF NOT EXISTS page_feedback_comments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            thread_id INTEGER NOT NULL,
            body TEXT NOT NULL,
            created_by TEXT NOT NULL,
            created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
            updated_at TEXT,
            github_comment_id INTEGER,
            github_comment_url TEXT,
            github_last_synced_at TEXT,
            sync_status TEXT NOT NULL DEFAULT 'pending'
                CHECK(sync_status IN ('pending', 'synced', 'error')),
            sync_error TEXT,
            FOREIGN KEY (thread_id) REFERENCES page_feedback_threads(id) ON DELETE CASCADE
        )
    ");

    $db->exec("
        CREATE TABLE IF NOT EXISTS page_feedback_sync_runs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            direction TEXT NOT NULL CHECK(direction IN ('push', 'pull', 'repair')),
            status TEXT NOT NULL CHECK(status IN ('running', 'success', 'partial', 'error')),
            started_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
            finished_at TEXT,
            items_processed INTEGER NOT NULL DEFAULT 0,
            items_failed INTEGER NOT NULL DEFAULT 0,
            log_json TEXT
        )
    ");

    $db->exec("CREATE INDEX IF NOT EXISTS idx_page_feedback_threads_path_status ON page_feedback_threads(page_path, status)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_page_feedback_threads_issue ON page_feedback_threads(github_owner, github_repo, github_issue_number)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_page_feedback_threads_sync_status ON page_feedback_threads(sync_status)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_page_feedback_threads_created_by ON page_feedback_threads(created_by)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_page_feedback_comments_thread ON page_feedback_comments(thread_id)");

    $db->exec("DROP TRIGGER IF EXISTS audit_page_feedback_threads_ins");
    $db->exec("DROP TRIGGER IF EXISTS audit_page_feedback_threads_upd");
    $db->exec("DROP TRIGGER IF EXISTS audit_page_feedback_threads_del");
    $db->exec("DROP TRIGGER IF EXISTS audit_page_feedback_comments_ins");
    $db->exec("DROP TRIGGER IF EXISTS audit_page_feedback_comments_upd");
    $db->exec("DROP TRIGGER IF EXISTS audit_page_feedback_comments_del");

    $db->exec("
        CREATE TRIGGER audit_page_feedback_threads_ins AFTER INSERT ON page_feedback_threads BEGIN
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
            VALUES ('page_feedback_threads.inserted', 'page_feedback_threads', CAST(NEW.id AS TEXT), 'insert',
                audit_actor(), audit_ip(),
                json_object(
                    'id', NEW.id, 'site_key', NEW.site_key, 'page_url', NEW.page_url, 'page_path', NEW.page_path,
                    'page_title', NEW.page_title, 'selector', NEW.selector, 'selector_text', NEW.selector_text,
                    'x', NEW.x, 'y', NEW.y, 'note_title', NEW.note_title, 'priority', NEW.priority,
                    'status', NEW.status, 'created_by', NEW.created_by
                ));
        END
    ");

    $db->exec("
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
                        'note_body', OLD.note_body, 'priority', OLD.priority, 'status', OLD.status,
                        'visibility', OLD.visibility, 'updated_at', OLD.updated_at, 'resolved_at', OLD.resolved_at,
                        'resolved_by', OLD.resolved_by, 'sync_status', OLD.sync_status, 'sync_error', OLD.sync_error
                    ),
                    json_object(
                        'page_url', NEW.page_url, 'page_path', NEW.page_path, 'page_title', NEW.page_title,
                        'selector', NEW.selector, 'selector_text', NEW.selector_text, 'selector_hash', NEW.selector_hash,
                        'anchor_text_before', NEW.anchor_text_before, 'anchor_text_after', NEW.anchor_text_after,
                        'x', NEW.x, 'y', NEW.y, 'viewport_width', NEW.viewport_width, 'viewport_height', NEW.viewport_height,
                        'scroll_x', NEW.scroll_x, 'scroll_y', NEW.scroll_y, 'note_title', NEW.note_title,
                        'note_body', NEW.note_body, 'priority', NEW.priority, 'status', NEW.status,
                        'visibility', NEW.visibility, 'updated_at', NEW.updated_at, 'resolved_at', NEW.resolved_at,
                        'resolved_by', NEW.resolved_by, 'sync_status', NEW.sync_status, 'sync_error', NEW.sync_error
                    )));
        END
    ");

    $db->exec("
        CREATE TRIGGER audit_page_feedback_threads_del AFTER DELETE ON page_feedback_threads BEGIN
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
            VALUES ('page_feedback_threads.deleted', 'page_feedback_threads', CAST(OLD.id AS TEXT), 'delete',
                audit_actor(), audit_ip(),
                json_object(
                    'id', OLD.id, 'page_path', OLD.page_path, 'note_title', OLD.note_title,
                    'priority', OLD.priority, 'status', OLD.status, 'created_by', OLD.created_by
                ));
        END
    ");

    $db->exec("
        CREATE TRIGGER audit_page_feedback_comments_ins AFTER INSERT ON page_feedback_comments BEGIN
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
            VALUES ('page_feedback_comments.inserted', 'page_feedback_comments', CAST(NEW.id AS TEXT), 'insert',
                audit_actor(), audit_ip(),
                json_object(
                    'id', NEW.id, 'thread_id', NEW.thread_id, 'body', NEW.body, 'created_by', NEW.created_by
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
                        'updated_at', OLD.updated_at, 'sync_status', OLD.sync_status, 'sync_error', OLD.sync_error
                    ),
                    json_object(
                        'thread_id', NEW.thread_id, 'body', NEW.body, 'created_by', NEW.created_by,
                        'updated_at', NEW.updated_at, 'sync_status', NEW.sync_status, 'sync_error', NEW.sync_error
                    )));
        END
    ");

    $db->exec("
        CREATE TRIGGER audit_page_feedback_comments_del AFTER DELETE ON page_feedback_comments BEGIN
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
            VALUES ('page_feedback_comments.deleted', 'page_feedback_comments', CAST(OLD.id AS TEXT), 'delete',
                audit_actor(), audit_ip(),
                json_object(
                    'id', OLD.id, 'thread_id', OLD.thread_id, 'body', OLD.body, 'created_by', OLD.created_by
                ));
        END
    ");
}

echo "Creating page feedback tables and triggers...\n";
migratePageFeedbackPhase1($db);
echo "Page feedback migration complete.\n";
