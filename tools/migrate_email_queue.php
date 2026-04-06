#!/usr/bin/env php
<?php

/**
 * Migration: Create email_queue table and update email_log status CHECK constraint.
 *
 * Run once:  php tools/migrate_email_queue.php
 *
 * Changes:
 *   1. Creates email_queue table for async email delivery
 *   2. Recreates email_log with 'queued' added to the status CHECK constraint
 */

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('PRAGMA foreign_keys = ON');

// --- 1. Create email_queue table ---

$check = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='email_queue'");
if ($check->fetch()) {
    echo "email_queue table already exists, skipping creation.\n";
} else {
    echo "Creating email_queue table...\n";
    $db->exec("
        CREATE TABLE IF NOT EXISTS email_queue (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            recipient_email TEXT NOT NULL,
            recipient_name TEXT,
            subject TEXT NOT NULL,
            body_text TEXT NOT NULL,
            body_html TEXT,
            status TEXT DEFAULT 'pending' CHECK(status IN ('pending', 'sent', 'failed')),
            attempts INTEGER DEFAULT 0,
            max_attempts INTEGER DEFAULT 3,
            last_error TEXT,
            ches_tx_id TEXT,
            context_json TEXT,
            created_at DATETIME DEFAULT (datetime('now', 'localtime')),
            sent_at DATETIME
        )
    ");

    echo "Creating email_queue indexes...\n";
    $db->exec("CREATE INDEX IF NOT EXISTS idx_email_queue_status ON email_queue(status)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_email_queue_created ON email_queue(created_at)");
    echo "  email_queue table created.\n";
}

// --- 2. Update email_log status CHECK constraint to include 'queued' ---

// Check current CHECK constraint by inspecting the table SQL
$tableSql = $db->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='email_log'")->fetchColumn();

if (!$tableSql) {
    echo "email_log table not found. Run migrate_email_tables.php first.\n";
    exit(1);
}

if (strpos($tableSql, "'queued'") !== false) {
    echo "email_log status CHECK already includes 'queued', skipping.\n";
} else {
    echo "Updating email_log status CHECK constraint to include 'queued'...\n";

    // SQLite cannot ALTER CHECK constraints, so we must recreate the table.
    // Use a transaction with the rename-copy-drop pattern.
    $db->exec('PRAGMA foreign_keys = OFF');
    $db->beginTransaction();

    try {
        // Rename existing table
        $db->exec("ALTER TABLE email_log RENAME TO email_log_old");

        // Create new table with updated CHECK constraint
        $db->exec("
            CREATE TABLE email_log (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                template_id INTEGER,
                template_slug TEXT,
                event_trigger TEXT,
                recipients TEXT,
                subject TEXT,
                body_preview TEXT,
                status TEXT NOT NULL CHECK(status IN ('sent', 'failed', 'skipped', 'queued')),
                ches_tx_id TEXT,
                error_message TEXT,
                context_json TEXT,
                sent_by TEXT,
                sent_at DATETIME DEFAULT (datetime('now', 'localtime')),
                FOREIGN KEY (template_id) REFERENCES email_templates(id)
            )
        ");

        // Copy data
        $db->exec("
            INSERT INTO email_log
                (id, template_id, template_slug, event_trigger, recipients, subject,
                 body_preview, status, ches_tx_id, error_message, context_json, sent_by, sent_at)
            SELECT
                id, template_id, template_slug, event_trigger, recipients, subject,
                body_preview, status, ches_tx_id, error_message, context_json, sent_by, sent_at
            FROM email_log_old
        ");

        // Drop old table
        $db->exec("DROP TABLE email_log_old");

        // Recreate indexes
        $db->exec("CREATE INDEX IF NOT EXISTS idx_email_log_event ON email_log(event_trigger)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_email_log_status ON email_log(status)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_email_log_sent_at ON email_log(sent_at)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_email_log_template ON email_log(template_id)");

        $db->commit();
        echo "  email_log CHECK constraint updated.\n";
    } catch (\Exception $e) {
        $db->rollBack();
        echo "ERROR: Failed to update email_log: " . $e->getMessage() . "\n";
        exit(1);
    }

    $db->exec('PRAGMA foreign_keys = ON');
}

echo "\nMigration complete.\n";
