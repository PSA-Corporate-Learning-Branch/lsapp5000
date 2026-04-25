<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: add audit triggers to the github_docs table.
 *
 * Run once:  php tools/migrate_documentation_audit.php
 *
 * Idempotent — drops and recreates the three triggers each run, so it can
 * be re-applied freely if the schema definitions change.
 *
 * After this runs, every change to github_docs (whether from the
 * documentation mini-CMS edit UI or the existing tools/github-docs-sync.php
 * cron) will produce an audit_log row. Cron-driven rows have actor='cli',
 * so they are distinguishable from user-driven rows in the audit log.
 *
 * Body content is intentionally NOT included in the audit JSON — the sha
 * column is the canonical pointer to the body in GitHub commit history,
 * and embedding markdown bodies would balloon audit_log fast.
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';

global $db;

$db->exec("DROP TRIGGER IF EXISTS audit_github_docs_ins");
$db->exec("DROP TRIGGER IF EXISTS audit_github_docs_upd");
$db->exec("DROP TRIGGER IF EXISTS audit_github_docs_del");

$db->exec(<<<SQL
    CREATE TRIGGER audit_github_docs_ins AFTER INSERT ON github_docs BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
        VALUES ('github_docs.inserted', 'github_docs', NEW.path, 'insert', audit_actor(), audit_ip(),
            json_object('path', NEW.path, 'name', NEW.name, 'directory', NEW.directory,
                'title', NEW.title, 'sha', NEW.sha, 'size', NEW.size));
    END
SQL);

$db->exec(<<<SQL
    CREATE TRIGGER audit_github_docs_upd AFTER UPDATE ON github_docs BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
        VALUES ('github_docs.updated', 'github_docs', NEW.path, 'update', audit_actor(), audit_ip(),
            audit_diff(
                json_object('path', OLD.path, 'name', OLD.name, 'directory', OLD.directory,
                    'title', OLD.title, 'sha', OLD.sha, 'size', OLD.size),
                json_object('path', NEW.path, 'name', NEW.name, 'directory', NEW.directory,
                    'title', NEW.title, 'sha', NEW.sha, 'size', NEW.size)));
    END
SQL);

$db->exec(<<<SQL
    CREATE TRIGGER audit_github_docs_del AFTER DELETE ON github_docs BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
        VALUES ('github_docs.deleted', 'github_docs', OLD.path, 'delete', audit_actor(), audit_ip(),
            json_object('path', OLD.path, 'name', OLD.name, 'directory', OLD.directory,
                'title', OLD.title, 'sha', OLD.sha, 'size', OLD.size));
    END
SQL);

echo "OK: audit_github_docs_ins / _upd / _del triggers (re)created.\n";
echo "NOTE: subsequent github-docs-sync.php cron runs will write audit rows\n";
echo "      with actor='cli' for every doc the sync touches.\n";
