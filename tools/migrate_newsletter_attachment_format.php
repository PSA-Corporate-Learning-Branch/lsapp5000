<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Add attachment_format column to email_campaigns.
 *
 * Stores the user's choice of 'csv' or 'xlsx' so that scheduled campaign
 * processing can regenerate attachments in the correct format.
 *
 * Run once:  php tools/migrate_newsletter_attachment_format.php
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/newsletter_db.php';

$nlDb = getNewsletterDb();

$columns = $nlDb->query("PRAGMA table_info(email_campaigns)")->fetchAll(PDO::FETCH_ASSOC);
$columnNames = array_column($columns, 'name');

if (!in_array('attachment_format', $columnNames)) {
    echo "Adding attachment_format column...\n";
    $nlDb->exec("ALTER TABLE email_campaigns ADD COLUMN attachment_format TEXT DEFAULT 'csv'");
    echo "Done.\n";
} else {
    echo "attachment_format already exists.\n";
}

echo "\nMigration complete.\n";
