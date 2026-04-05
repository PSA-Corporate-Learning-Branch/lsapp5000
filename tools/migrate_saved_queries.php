<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Create saved_queries table with audit triggers
 *
 * Also adds attachment columns to newsletter email_campaigns and email_queue tables.
 *
 * Usage:
 *   php tools/migrate_saved_queries.php
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/newsletter_db.php';

echo "Saved Queries Migration\n\n";

// ----- Main DB: saved_queries table -----
$exists = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='saved_queries'")->fetchColumn();
if ($exists) {
    echo "  Table saved_queries already exists — skipping.\n";
} else {
    $db->exec("CREATE TABLE saved_queries (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        description TEXT,
        sql_text TEXT NOT NULL,
        parameters_json TEXT,
        created_by TEXT NOT NULL,
        updated_by TEXT,
        created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
        updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
    )");
    echo "  Created table: saved_queries\n";

    $db->exec("CREATE INDEX idx_saved_queries_name ON saved_queries(name)");
    echo "  Created index: idx_saved_queries_name\n";
}

// ----- Audit triggers -----
$triggerExists = $db->query("SELECT name FROM sqlite_master WHERE type='trigger' AND name='audit_saved_queries_ins'")->fetchColumn();
if ($triggerExists) {
    echo "  Audit triggers already exist — skipping.\n";
} else {
    $db->exec("CREATE TRIGGER audit_saved_queries_ins AFTER INSERT ON saved_queries BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
        VALUES ('saved_queries.inserted', 'saved_queries', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
            json_object('id', NEW.id, 'name', NEW.name, 'description', NEW.description,
                         'sql_text', NEW.sql_text, 'parameters_json', NEW.parameters_json,
                         'created_by', NEW.created_by));
    END");

    $db->exec("CREATE TRIGGER audit_saved_queries_upd AFTER UPDATE ON saved_queries BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
        VALUES ('saved_queries.updated', 'saved_queries', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
            audit_diff(
                json_object('name', OLD.name, 'description', OLD.description,
                             'sql_text', OLD.sql_text, 'parameters_json', OLD.parameters_json,
                             'updated_by', OLD.updated_by),
                json_object('name', NEW.name, 'description', NEW.description,
                             'sql_text', NEW.sql_text, 'parameters_json', NEW.parameters_json,
                             'updated_by', NEW.updated_by)
            ));
    END");

    $db->exec("CREATE TRIGGER audit_saved_queries_del AFTER DELETE ON saved_queries BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
        VALUES ('saved_queries.deleted', 'saved_queries', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
            json_object('id', OLD.id, 'name', OLD.name, 'description', OLD.description,
                         'sql_text', OLD.sql_text, 'created_by', OLD.created_by));
    END");

    echo "  Created audit triggers for saved_queries\n";
}

// ----- Newsletter DB: attachment columns -----
echo "\nNewsletter DB:\n";
$nlDb = getNewsletterDb();

$columns = $nlDb->query("PRAGMA table_info(email_campaigns)")->fetchAll(PDO::FETCH_ASSOC);
$columnNames = array_column($columns, 'name');

if (in_array('query_id', $columnNames, true)) {
    echo "  Column email_campaigns.query_id already exists — skipping.\n";
} else {
    $nlDb->exec("ALTER TABLE email_campaigns ADD COLUMN query_id INTEGER");
    $nlDb->exec("ALTER TABLE email_campaigns ADD COLUMN query_params_json TEXT");
    $nlDb->exec("ALTER TABLE email_campaigns ADD COLUMN attachment_filename TEXT");
    $nlDb->exec("ALTER TABLE email_campaigns ADD COLUMN attachment_csv TEXT");
    echo "  Added columns: email_campaigns.query_id, query_params_json, attachment_filename, attachment_csv\n";
}

$queueColumns = $nlDb->query("PRAGMA table_info(email_queue)")->fetchAll(PDO::FETCH_ASSOC);
$queueColumnNames = array_column($queueColumns, 'name');

if (in_array('attachment_filename', $queueColumnNames, true)) {
    echo "  Column email_queue.attachment_filename already exists — skipping.\n";
} else {
    $nlDb->exec("ALTER TABLE email_queue ADD COLUMN attachment_filename TEXT");
    $nlDb->exec("ALTER TABLE email_queue ADD COLUMN attachment_base64 TEXT");
    echo "  Added columns: email_queue.attachment_filename, attachment_base64\n";
}

echo "\nMigration complete.\n";
