<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Add subscriber re-confirmation columns to the subscriptions table.
 *
 * Run once:  php tools/migrate_reconfirmation.php
 *
 * Adds columns for the rolling 6-month re-confirmation cycle that prompts
 * long-standing subscribers to confirm they still wish to receive emails.
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/newsletter_db.php';

$nlDb = getNewsletterDb();

$columns = $nlDb->query("PRAGMA table_info(subscriptions)")->fetchAll(PDO::FETCH_ASSOC);
$columnNames = array_column($columns, 'name');

$added = 0;

if (!in_array('confirmed_at', $columnNames)) {
    echo "Adding confirmed_at column to subscriptions...\n";
    $nlDb->exec("ALTER TABLE subscriptions ADD COLUMN confirmed_at TEXT");
    $added++;
} else {
    echo "confirmed_at column already exists.\n";
}

if (!in_array('reconfirm_stage', $columnNames)) {
    echo "Adding reconfirm_stage column to subscriptions...\n";
    $nlDb->exec("ALTER TABLE subscriptions ADD COLUMN reconfirm_stage INTEGER DEFAULT 0");
    $added++;
} else {
    echo "reconfirm_stage column already exists.\n";
}

if (!in_array('reconfirm_token', $columnNames)) {
    echo "Adding reconfirm_token column to subscriptions...\n";
    $nlDb->exec("ALTER TABLE subscriptions ADD COLUMN reconfirm_token TEXT");
    $added++;
} else {
    echo "reconfirm_token column already exists.\n";
}

if (!in_array('reconfirm_token_created_at', $columnNames)) {
    echo "Adding reconfirm_token_created_at column to subscriptions...\n";
    $nlDb->exec("ALTER TABLE subscriptions ADD COLUMN reconfirm_token_created_at TEXT");
    $added++;
} else {
    echo "reconfirm_token_created_at column already exists.\n";
}

// Seed confirmed_at for existing subscribers
$seeded = $nlDb->exec(
    "UPDATE subscriptions
     SET confirmed_at = created_at
     WHERE confirmed_at IS NULL AND created_at IS NOT NULL"
);
if ($seeded > 0) {
    echo "Seeded confirmed_at for $seeded existing subscribers.\n";
}

if ($added > 0) {
    echo "Creating indexes...\n";
    $nlDb->exec(
        "CREATE INDEX IF NOT EXISTS idx_subscriptions_reconfirm
         ON subscriptions(newsletter_id, status, reconfirm_stage)"
    );
    $nlDb->exec(
        "CREATE UNIQUE INDEX IF NOT EXISTS
         idx_subscriptions_reconfirm_token
         ON subscriptions(reconfirm_token)"
    );
}

echo "Migration complete.\n";
