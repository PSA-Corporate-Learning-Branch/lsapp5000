<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

require_once __DIR__ . '/../includes/config.php';

/**
 * Reshape page_feedback_threads.status for the New → Backlog → In Progress
 * → Closed workflow. New feedback now starts in 'new' (untriaged); operators
 * triage into 'backlog' (ready-to-work-on); 'in_progress' and 'closed' are
 * unchanged; 'archived' remains the sticky terminal state. The 'in_review'
 * lane is removed.
 *
 * Maps legacy values:
 *   open       -> backlog   (the old "To Do" lane was post-triage)
 *   in_review  -> backlog   (re-triage; older "ready for review" semantics
 *                            don't fit the new flow)
 *
 * SQLite can't ALTER a CHECK constraint in place, so we recreate the
 * table. Idempotent — exits without action when the new CHECK is
 * already in effect.
 *
 * Usage:
 *   php tools/migrate_page_feedback_new_backlog_statuses.php
 *   php tools/migrate_page_feedback_new_backlog_statuses.php --dry-run
 */

function migratePageFeedbackNewBacklogStatuses(PDO $db, bool $dryRun = false): array
{
    $sql = $db->query("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'page_feedback_threads'")->fetchColumn();
    if (!is_string($sql)) {
        throw new RuntimeException('page_feedback_threads table not found.');
    }

    if (str_contains($sql, "'new'") && str_contains($sql, "'backlog'") && !str_contains($sql, "'in_review'")) {
        return ['skipped' => true, 'remapped' => 0];
    }

    $remappedCount = (int)$db->query(
        "SELECT COUNT(*) FROM page_feedback_threads WHERE status IN ('open', 'in_review')"
    )->fetchColumn();

    if ($dryRun) {
        return ['skipped' => false, 'remapped' => $remappedCount, 'dry_run' => true];
    }

    $db->exec('PRAGMA foreign_keys = OFF');
    // Legacy alter behavior: don't re-validate every existing trigger
    // when the table is renamed. The dev DB has pre-existing schema
    // drift in unrelated audit triggers (e.g. audit_classes_ins still
    // references a dropped column), which would otherwise abort this
    // migration even though it touches a different table.
    $db->exec('PRAGMA legacy_alter_table = ON');
    $db->beginTransaction();
    try {
        $db->exec("
            CREATE TABLE page_feedback_threads_new (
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
                anchor_offset_x REAL,
                anchor_offset_y REAL,
                anchor_strategies TEXT,
                viewport_width INTEGER,
                viewport_height INTEGER,
                scroll_x INTEGER NOT NULL DEFAULT 0,
                scroll_y INTEGER NOT NULL DEFAULT 0,
                note_title TEXT,
                note_body TEXT NOT NULL,
                original_text TEXT,
                proposed_text TEXT,
                priority TEXT NOT NULL DEFAULT 'normal'
                    CHECK(priority IN ('low', 'normal', 'high', 'critical')),
                status TEXT NOT NULL DEFAULT 'new'
                    CHECK(status IN ('new', 'backlog', 'in_progress', 'closed', 'archived')),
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

        foreach (['audit_page_feedback_threads_ins', 'audit_page_feedback_threads_upd', 'audit_page_feedback_threads_del'] as $trigger) {
            $db->exec("DROP TRIGGER IF EXISTS $trigger");
        }

        $db->exec("
            INSERT INTO page_feedback_threads_new
            SELECT
                id, site_key, page_url, page_path, page_title,
                selector, selector_text, selector_hash,
                anchor_text_before, anchor_text_after,
                x, y, anchor_offset_x, anchor_offset_y,
                anchor_strategies,
                viewport_width, viewport_height, scroll_x, scroll_y,
                note_title, note_body, original_text, proposed_text,
                priority,
                CASE
                    WHEN status = 'open' THEN 'backlog'
                    WHEN status = 'in_review' THEN 'backlog'
                    ELSE status
                END AS status,
                visibility, created_by, created_at, updated_at,
                resolved_at, resolved_by,
                github_owner, github_repo, github_issue_number, github_issue_url,
                github_issue_node_id, github_state, github_labels_json,
                github_assignees_json, github_milestone_number, github_last_synced_at,
                sync_status, sync_error
            FROM page_feedback_threads
        ");

        $db->exec("DROP TABLE page_feedback_threads");
        $db->exec("ALTER TABLE page_feedback_threads_new RENAME TO page_feedback_threads");

        $db->exec("CREATE INDEX IF NOT EXISTS idx_page_feedback_threads_path_status ON page_feedback_threads(page_path, status)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_page_feedback_threads_issue ON page_feedback_threads(github_owner, github_repo, github_issue_number)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_page_feedback_threads_sync_status ON page_feedback_threads(sync_status)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_page_feedback_threads_created_by ON page_feedback_threads(created_by)");

        $db->exec("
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
        ");
        $db->exec("
            CREATE TRIGGER audit_page_feedback_threads_del AFTER DELETE ON page_feedback_threads BEGIN
                INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
                VALUES ('page_feedback_threads.deleted', 'page_feedback_threads', CAST(OLD.id AS TEXT), 'delete',
                    audit_actor(), audit_ip(),
                    json_object(
                        'id', OLD.id, 'page_path', OLD.page_path, 'note_title', OLD.note_title,
                        'priority', OLD.priority, 'status', OLD.status, 'created_by', OLD.created_by,
                        'original_text', OLD.original_text, 'proposed_text', OLD.proposed_text
                    ));
            END
        ");

        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        $db->exec('PRAGMA foreign_keys = ON');
        throw $e;
    }

    $db->exec('PRAGMA foreign_keys = ON');
    return ['skipped' => false, 'remapped' => $remappedCount];
}

if (basename(__FILE__) === basename($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    $dryRun = in_array('--dry-run', $argv ?? [], true);

    $dbFile = DATABASE_PATH;
    if (!file_exists($dbFile)) {
        fwrite(STDERR, "Database not found at $dbFile\n");
        exit(1);
    }

    $db = new PDO('sqlite:' . $dbFile);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->sqliteCreateFunction('audit_actor', fn () => 'cli:migrate_page_feedback_new_backlog_statuses', 0);
    $db->sqliteCreateFunction('audit_ip', fn () => 'cli', 0);
    $db->sqliteCreateFunction('audit_diff', function (?string $oldJson, ?string $newJson): ?string {
        if ($oldJson === null && $newJson === null) {
            return null;
        }
        $old = $oldJson !== null ? json_decode($oldJson, true) : [];
        $new = $newJson !== null ? json_decode($newJson, true) : [];
        $diff = [];
        foreach ($new ?? [] as $k => $v) {
            if (!array_key_exists($k, $old ?? []) || ($old[$k] ?? null) !== $v) {
                $diff[$k] = ['old' => $old[$k] ?? null, 'new' => $v];
            }
        }
        return $diff ? json_encode($diff) : null;
    }, 2);

    $result = migratePageFeedbackNewBacklogStatuses($db, $dryRun);

    $tag = $dryRun ? '[dry-run] ' : '';
    if ($result['skipped'] ?? false) {
        echo $tag . "Already migrated. No changes.\n";
    } else {
        echo $tag . "Threads remapped from open/in_review to backlog: " . $result['remapped'] . "\n";
        echo $tag . "CHECK constraint updated to (new, backlog, in_progress, closed, archived).\n";
    }
}
