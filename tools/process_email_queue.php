#!/usr/bin/env php
<?php

/**
 * Email Queue Processor
 *
 * Sends queued emails via CHES API, respecting the rate limit of 30 emails/minute.
 * This script should be run on a schedule (e.g., every minute via cron).
 *
 * Usage:
 *   php tools/process_email_queue.php               # Normal run (sends up to 30 emails)
 *   php tools/process_email_queue.php --batch=50     # Custom batch size
 *   php tools/process_email_queue.php --dry-run      # Preview without sending
 *
 * Cron example:
 *   * * * * * cd /path/to/lsapp5000 && php tools/process_email_queue.php >> storage/sync/logs/email-queue.log 2>&1
 */

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/email_service.php';

// Parse command line options
$options = getopt('', ['batch:', 'dry-run']);
$batchSize = isset($options['batch']) ? max(1, (int) $options['batch']) : 30;
$dryRun = isset($options['dry-run']);

// Open database
$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "[" . date('Y-m-d H:i:s') . "] ERROR: Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$db->exec('PRAGMA journal_mode = WAL');
$db->exec('PRAGMA foreign_keys = ON');
$db->exec('PRAGMA busy_timeout = 5000');

// Verify email_queue table exists
$check = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='email_queue'");
if (!$check->fetch()) {
    echo "[" . date('Y-m-d H:i:s') . "] ERROR: email_queue table does not exist. Run: php tools/migrate_email_queue.php\n";
    exit(1);
}

$prefix = $dryRun ? '[DRY RUN] ' : '';
echo "[" . date('Y-m-d H:i:s') . "] {$prefix}Processing email queue (batch size: $batchSize)...\n";

require_once __DIR__ . '/../includes/digest_service.php';
$bundles = processChangeNotificationBundles($db, null, $dryRun);
echo "{$prefix}Change request summaries: {$bundles['queued']} queued, {$bundles['digest']} for daily digest, {$bundles['skipped']} skipped, {$bundles['failed']} failed.\n";
foreach ($bundles['errors'] as $error) {
    echo "{$prefix}ERROR: $error\n";
}
$stats = processEmailQueue($db, $batchSize, $dryRun);

// Report results
$total = $stats['sent'] + $stats['failed'] + $stats['skipped'];
if ($total === 0) {
    echo "[" . date('Y-m-d H:i:s') . "] {$prefix}No pending emails in queue.\n";
} else {
    echo "[" . date('Y-m-d H:i:s') . "] {$prefix}Done. Sent: {$stats['sent']}, Failed: {$stats['failed']}, Retrying: {$stats['skipped']}\n";
}

if (!empty($stats['errors'])) {
    foreach ($stats['errors'] as $error) {
        echo "[" . date('Y-m-d H:i:s') . "] {$prefix}ERROR: $error\n";
    }
}

// Show remaining queue size
$remaining = $db->query("SELECT COUNT(*) FROM email_queue WHERE status = 'pending'")->fetchColumn();
if ($remaining > 0) {
    echo "[" . date('Y-m-d H:i:s') . "] {$prefix}Remaining in queue: $remaining emails\n";
}
