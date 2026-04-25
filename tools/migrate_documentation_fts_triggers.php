<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: keep github_docs_fts in sync with github_docs in real time.
 *
 * Run once:  php tools/migrate_documentation_fts_triggers.php
 *
 * Adds three triggers that mirror INSERT/UPDATE/DELETE on github_docs into
 * github_docs_fts so in-app writes (create/edit/delete from the
 * documentation mini-CMS) become searchable immediately, instead of
 * having to wait for the next github-docs-sync cron run.
 *
 * Also rebuilds the FTS index from the current github_docs content so any
 * pages that were inserted by the editor before this migration get indexed.
 *
 * Idempotent — drops and recreates the triggers each run.
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';

global $db;

$db->exec("DROP TRIGGER IF EXISTS github_docs_fts_ins");
$db->exec("DROP TRIGGER IF EXISTS github_docs_fts_upd");
$db->exec("DROP TRIGGER IF EXISTS github_docs_fts_del");

$db->exec(<<<SQL
    CREATE TRIGGER github_docs_fts_ins AFTER INSERT ON github_docs BEGIN
        INSERT INTO github_docs_fts(path, title, content)
        VALUES (NEW.path, NEW.title, NEW.content);
    END
SQL);

$db->exec(<<<SQL
    CREATE TRIGGER github_docs_fts_upd AFTER UPDATE ON github_docs BEGIN
        DELETE FROM github_docs_fts WHERE path = OLD.path;
        INSERT INTO github_docs_fts(path, title, content)
        VALUES (NEW.path, NEW.title, NEW.content);
    END
SQL);

$db->exec(<<<SQL
    CREATE TRIGGER github_docs_fts_del AFTER DELETE ON github_docs BEGIN
        DELETE FROM github_docs_fts WHERE path = OLD.path;
    END
SQL);

// Rebuild the FTS index from the current github_docs rows. This catches up
// any pages that were created/edited via the editor before the triggers
// existed.
$db->exec("DELETE FROM github_docs_fts");
$db->exec("INSERT INTO github_docs_fts(path, title, content)
           SELECT path, title, content FROM github_docs");

$count = (int)$db->query("SELECT COUNT(*) FROM github_docs_fts")->fetchColumn();
echo "OK: github_docs_fts triggers (re)created and index rebuilt ($count rows).\n";
