<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Add scheduling columns to email_campaigns in the newsletter database.
 *
 * Run once:  php tools/migrate_scheduled_campaigns.php
 *
 * Adds:
 *   scheduled_for       — datetime when the campaign should be sent (null = send immediately)
 *   schedule_frequency  — null (one-time), 'weekly', 'biweekly', 'monthly'
 *   schedule_day        — day of week (0-6) or day of month (1-28)
 *   schedule_time       — HH:MM for recurring sends
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/newsletter_db.php';

$nlDb = getNewsletterDb();

$columns = $nlDb->query("PRAGMA table_info(email_campaigns)")->fetchAll(PDO::FETCH_ASSOC);
$columnNames = array_column($columns, 'name');

if (!in_array('scheduled_for', $columnNames)) {
    echo "Adding scheduled_for column...\n";
    $nlDb->exec("ALTER TABLE email_campaigns ADD COLUMN scheduled_for TEXT");
} else {
    echo "scheduled_for already exists.\n";
}

if (!in_array('schedule_frequency', $columnNames)) {
    echo "Adding schedule_frequency column...\n";
    $nlDb->exec("ALTER TABLE email_campaigns ADD COLUMN schedule_frequency TEXT");
} else {
    echo "schedule_frequency already exists.\n";
}

if (!in_array('schedule_day', $columnNames)) {
    echo "Adding schedule_day column...\n";
    $nlDb->exec("ALTER TABLE email_campaigns ADD COLUMN schedule_day INTEGER");
} else {
    echo "schedule_day already exists.\n";
}

if (!in_array('schedule_time', $columnNames)) {
    echo "Adding schedule_time column...\n";
    $nlDb->exec("ALTER TABLE email_campaigns ADD COLUMN schedule_time TEXT");
} else {
    echo "schedule_time already exists.\n";
}

echo "\nMigration complete.\n";
