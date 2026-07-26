<?php

/**
 * Documentation sections (#344): create doc_sections, doc_section_pages, and
 * doc_section_teams with the doc_sections audit triggers. Idempotent.
 */

require_once __DIR__ . '/../includes/runtime_guard.php';
require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// The audit triggers call these SQLite functions the app registers in
// db_connection.php; register them here too so the run is self-contained.
$db->sqliteCreateFunction('audit_actor', static fn (): string => 'migrate-doc-sections', 0);
$db->sqliteCreateFunction('audit_ip', static fn (): string => 'cli', 0);
$db->sqliteCreateFunction('audit_diff', static fn (?string $o, ?string $n): ?string => null, 2);

$db->exec("
    CREATE TABLE IF NOT EXISTS doc_sections (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        description TEXT,
        sort_order INTEGER NOT NULL DEFAULT 0,
        created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
        updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
    )
");
$db->exec("
    CREATE TABLE IF NOT EXISTS doc_section_pages (
        section_id INTEGER NOT NULL REFERENCES doc_sections(id) ON DELETE CASCADE,
        doc_path TEXT NOT NULL,
        sort_order INTEGER NOT NULL DEFAULT 0,
        PRIMARY KEY (section_id, doc_path)
    )
");
$db->exec("CREATE INDEX IF NOT EXISTS idx_doc_section_pages_path ON doc_section_pages(doc_path)");
$db->exec("
    CREATE TABLE IF NOT EXISTS doc_section_teams (
        section_id INTEGER NOT NULL REFERENCES doc_sections(id) ON DELETE CASCADE,
        team_id TEXT NOT NULL REFERENCES teams(id) ON DELETE CASCADE,
        PRIMARY KEY (section_id, team_id)
    )
");
$db->exec("CREATE INDEX IF NOT EXISTS idx_doc_section_teams_team ON doc_section_teams(team_id)");

$db->exec("
    CREATE TRIGGER IF NOT EXISTS audit_doc_sections_ins AFTER INSERT ON doc_sections BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
        VALUES ('doc_sections.inserted', 'doc_sections', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
            json_object('id', NEW.id, 'name', NEW.name, 'description', NEW.description, 'sort_order', NEW.sort_order));
    END
");
$db->exec("
    CREATE TRIGGER IF NOT EXISTS audit_doc_sections_upd AFTER UPDATE ON doc_sections BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
        VALUES ('doc_sections.updated', 'doc_sections', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
            json_object('id', NEW.id, 'name', NEW.name, 'description', NEW.description, 'sort_order', NEW.sort_order));
    END
");
$db->exec("
    CREATE TRIGGER IF NOT EXISTS audit_doc_sections_del AFTER DELETE ON doc_sections BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
        VALUES ('doc_sections.deleted', 'doc_sections', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
            json_object('id', OLD.id, 'name', OLD.name));
    END
");

echo "doc_sections tables + audit triggers ready.\n";
