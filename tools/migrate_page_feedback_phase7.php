<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

require_once __DIR__ . '/../includes/config.php';

/**
 * Phase 7 migration for page feedback.
 *
 * Adds the page_feedback_relationships table and its audit triggers,
 * mirroring GitHub's issue Relationships panel: at most one parent per
 * thread, plus an arbitrary number of "blocks" links. Sub-issues and
 * "blocked by" are derived inverses (no second row stored).
 *
 * Phase 7 is local-only — github_synced stays at 0 until the GraphQL
 * sync ships in a follow-up. The columns are seeded so that follow-up
 * doesn't need another schema bump.
 *
 * Idempotent — safe to rerun.
 */
function migratePageFeedbackPhase7(PDO $db): void
{
    $db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS page_feedback_relationships (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    source_id INTEGER NOT NULL,
    target_id INTEGER NOT NULL,
    type TEXT NOT NULL CHECK(type IN ('parent', 'blocks')),
    created_by TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    github_synced INTEGER NOT NULL DEFAULT 0,
    github_last_synced_at TEXT,
    sync_error TEXT,
    UNIQUE(source_id, target_id, type),
    FOREIGN KEY (source_id) REFERENCES page_feedback_threads(id) ON DELETE CASCADE,
    FOREIGN KEY (target_id) REFERENCES page_feedback_threads(id) ON DELETE CASCADE,
    CHECK(source_id <> target_id)
)
SQL);

    $db->exec("CREATE INDEX IF NOT EXISTS idx_page_feedback_relationships_source ON page_feedback_relationships(source_id, type)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_page_feedback_relationships_target ON page_feedback_relationships(target_id, type)");

    $db->exec("DROP TRIGGER IF EXISTS audit_page_feedback_relationships_ins");
    $db->exec("DROP TRIGGER IF EXISTS audit_page_feedback_relationships_del");

    $db->exec(<<<'SQL'
CREATE TRIGGER audit_page_feedback_relationships_ins AFTER INSERT ON page_feedback_relationships BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('page_feedback_relationships.inserted', 'page_feedback_relationships', CAST(NEW.id AS TEXT), 'insert',
        audit_actor(), audit_ip(),
        json_object(
            'id', NEW.id, 'source_id', NEW.source_id, 'target_id', NEW.target_id,
            'type', NEW.type, 'created_by', NEW.created_by
        ));
END
SQL);

    $db->exec(<<<'SQL'
CREATE TRIGGER audit_page_feedback_relationships_del AFTER DELETE ON page_feedback_relationships BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('page_feedback_relationships.deleted', 'page_feedback_relationships', CAST(OLD.id AS TEXT), 'delete',
        audit_actor(), audit_ip(),
        json_object(
            'id', OLD.id, 'source_id', OLD.source_id, 'target_id', OLD.target_id,
            'type', OLD.type, 'created_by', OLD.created_by
        ));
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

    migratePageFeedbackPhase7($db);
    echo "Phase 7 page feedback migration complete.\n";
}
