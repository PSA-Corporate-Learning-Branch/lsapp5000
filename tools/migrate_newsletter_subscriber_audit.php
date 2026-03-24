<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();


/**
 * Migration: Add subscriber audit columns to the subscriptions table.
 *
 * Run once:  php tools/migrate_newsletter_subscriber_audit.php
 *
 * Adds columns used by the newsletter subscriber email audit tool
 * (tools/newsletter-subscriber-audit.php) to track when each subscription
 * was last verified against the demographic API and any resulting flag.
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/newsletter_db.php';

$nlDb = getNewsletterDb();

$columns = $nlDb->query("PRAGMA table_info(subscriptions)")->fetchAll(PDO::FETCH_ASSOC);
$columnNames = array_column($columns, 'name');

$added = 0;

if (!in_array('last_audited_at', $columnNames)) {
    echo "Adding last_audited_at column to subscriptions...\n";
    $nlDb->exec("ALTER TABLE subscriptions ADD COLUMN last_audited_at TEXT");
    $added++;
} else {
    echo "last_audited_at column already exists.\n";
}

if (!in_array('audit_flag', $columnNames)) {
    echo "Adding audit_flag column to subscriptions...\n";
    $nlDb->exec("ALTER TABLE subscriptions ADD COLUMN audit_flag TEXT");
    $added++;
} else {
    echo "audit_flag column already exists.\n";
}

if ($added > 0) {
    echo "Creating index on audit columns...\n";
    $nlDb->exec("CREATE INDEX IF NOT EXISTS idx_subscriptions_audit ON subscriptions(last_audited_at, audit_flag)");
}

echo "Migration complete.\n";
