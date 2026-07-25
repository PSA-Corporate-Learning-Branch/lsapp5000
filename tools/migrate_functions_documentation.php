<?php

/**
 * Create functions_documentation (docs linked to a function, #328) with its
 * INSERT/DELETE audit triggers, matching functions_people / functions_teams.
 * Idempotent.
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

$exists = $db->query(
    "SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'functions_documentation'"
)->fetchColumn();

if ($exists !== false) {
    echo "functions_documentation already exists — nothing to do.\n";
    exit(0);
}

echo "Creating functions_documentation table + audit triggers...\n";
$db->beginTransaction();

$db->exec("
    CREATE TABLE functions_documentation (
        function_id INTEGER NOT NULL,
        doc_path TEXT NOT NULL,
        added_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
        PRIMARY KEY (function_id, doc_path),
        FOREIGN KEY (function_id) REFERENCES functions(id) ON DELETE CASCADE
    )
");

$db->exec("
    CREATE TRIGGER audit_functions_documentation_ins AFTER INSERT ON functions_documentation BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
        VALUES ('functions_documentation.inserted', 'functions_documentation',
            CAST(NEW.function_id AS TEXT) || ':' || NEW.doc_path, 'insert', audit_actor(), audit_ip(),
            json_object('function_id', NEW.function_id, 'doc_path', NEW.doc_path));
    END;
");

$db->exec("
    CREATE TRIGGER audit_functions_documentation_del AFTER DELETE ON functions_documentation BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
        VALUES ('functions_documentation.deleted', 'functions_documentation',
            CAST(OLD.function_id AS TEXT) || ':' || OLD.doc_path, 'delete', audit_actor(), audit_ip(),
            json_object('function_id', OLD.function_id, 'doc_path', OLD.doc_path));
    END;
");

$db->commit();
echo "Migration complete.\n";
