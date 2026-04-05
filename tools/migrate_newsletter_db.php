<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();


/**
 * Migration: Create the newsletter SQLite database and schema.
 *
 * Run once:  php tools/migrate_newsletter_db.php
 *
 * Creates a separate database at NEWSLETTER_DB_PATH for newsletter
 * management (subscribers, campaigns, email queue).
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = NEWSLETTER_DB_PATH;
echo "Newsletter database: $dbFile\n";

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('PRAGMA journal_mode = WAL');
$db->exec('PRAGMA foreign_keys = ON');

echo "Creating tables...\n";

$db->exec("
    CREATE TABLE IF NOT EXISTS newsletters (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        description TEXT,
        form_id TEXT UNIQUE,
        api_username TEXT,
        api_password TEXT,
        api_url TEXT DEFAULT 'https://submit.digital.gov.bc.ca/app/api/v1/forms',
        tracking_url TEXT,
        is_active INTEGER DEFAULT 1,
        created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
        updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
    )
");

$db->exec("
    CREATE TABLE IF NOT EXISTS subscriptions (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        email TEXT NOT NULL,
        newsletter_id INTEGER NOT NULL,
        status TEXT DEFAULT 'active',
        source TEXT DEFAULT 'form',
        created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
        updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
        UNIQUE(email, newsletter_id),
        FOREIGN KEY (newsletter_id) REFERENCES newsletters(id)
    )
");

$db->exec("
    CREATE TABLE IF NOT EXISTS subscription_history (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        email TEXT NOT NULL,
        newsletter_id INTEGER NOT NULL,
        action TEXT NOT NULL,
        timestamp TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
        submission_id TEXT,
        raw_data TEXT
    )
");

$db->exec("
    CREATE TABLE IF NOT EXISTS last_sync (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        newsletter_id INTEGER NOT NULL,
        last_sync_timestamp TEXT,
        sync_type TEXT DEFAULT 'submissions',
        records_processed INTEGER DEFAULT 0,
        created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
    )
");

$db->exec("
    CREATE TABLE IF NOT EXISTS email_campaigns (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        newsletter_id INTEGER,
        subject TEXT NOT NULL,
        html_body TEXT NOT NULL,
        text_body TEXT,
        from_email TEXT NOT NULL,
        sent_to_count INTEGER DEFAULT 0,
        sent_at TEXT,
        ches_transaction_id TEXT,
        status TEXT DEFAULT 'pending',
        processing_status TEXT DEFAULT 'pending',
        processed_count INTEGER DEFAULT 0,
        failed_count INTEGER DEFAULT 0,
        last_processed_id INTEGER DEFAULT 0,
        paused_at TEXT,
        completed_at TEXT,
        error_message TEXT,
        created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
        FOREIGN KEY (newsletter_id) REFERENCES newsletters(id)
    )
");

$db->exec("
    CREATE TABLE IF NOT EXISTS email_queue (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        campaign_id INTEGER NOT NULL,
        recipient_email TEXT NOT NULL,
        subject TEXT NOT NULL,
        html_body TEXT NOT NULL,
        text_body TEXT,
        from_email TEXT NOT NULL,
        status TEXT DEFAULT 'pending',
        attempts INTEGER DEFAULT 0,
        ches_transaction_id TEXT,
        error_message TEXT,
        created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
        sent_at TEXT,
        FOREIGN KEY (campaign_id) REFERENCES email_campaigns(id)
    )
");

echo "Creating indexes...\n";

$db->exec("CREATE INDEX IF NOT EXISTS idx_subscriptions_newsletter ON subscriptions(newsletter_id)");
$db->exec("CREATE INDEX IF NOT EXISTS idx_subscriptions_email ON subscriptions(email)");
$db->exec("CREATE INDEX IF NOT EXISTS idx_subscriptions_status ON subscriptions(status)");
$db->exec("CREATE INDEX IF NOT EXISTS idx_history_newsletter ON subscription_history(newsletter_id)");
$db->exec("CREATE INDEX IF NOT EXISTS idx_history_email ON subscription_history(email)");
$db->exec("CREATE INDEX IF NOT EXISTS idx_queue_status ON email_queue(status)");
$db->exec("CREATE INDEX IF NOT EXISTS idx_queue_campaign ON email_queue(campaign_id)");
$db->exec("CREATE INDEX IF NOT EXISTS idx_queue_created ON email_queue(created_at)");
$db->exec("CREATE INDEX IF NOT EXISTS idx_queue_campaign_status ON email_queue(campaign_id, status)");
$db->exec("CREATE INDEX IF NOT EXISTS idx_campaigns_status ON email_campaigns(processing_status)");
$db->exec("CREATE INDEX IF NOT EXISTS idx_campaigns_newsletter ON email_campaigns(newsletter_id)");

echo "\nMigration complete.\n";
