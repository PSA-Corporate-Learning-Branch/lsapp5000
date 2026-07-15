#!/usr/bin/env php
<?php

/**
 * Daily Notification Digest Processor
 *
 * Bundles pending notification_digest_items into one digest email per person
 * and queues the digest into email_queue for delivery via the standard CHES
 * transport path.
 *
 * Sweeps everything still pending on or before the target date, not just items
 * stamped with that exact date — anything staged after the send minute belongs
 * to a day whose run has already happened, and would otherwise never go out.
 *
 * Usage:
 *   php tools/process_daily_notification_digests.php
 *   php tools/process_daily_notification_digests.php --date=2026-04-23  # and earlier
 *   php tools/process_daily_notification_digests.php --dry-run
 */

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/app_settings.php';
require_once __DIR__ . '/../includes/digest_service.php';

$options = getopt('', ['date:', 'dry-run', 'force']);
$date = $options['date'] ?? date('Y-m-d');
$dryRun = isset($options['dry-run']);
$force = isset($options['force']);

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

$check = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='notification_digest_items'");
if (!$check->fetch()) {
    echo "[" . date('Y-m-d H:i:s') . "] ERROR: notification_digest_items table missing. "
        . "Run: php tools/migrate_notification_digest_items_table.php\n";
    exit(1);
}

// Gate on configured send time unless --force was passed. Scheduler runs every
// minute; the processor only does work when the clock matches the target HH:MM.
$sendTime = getAppSetting('digest_send_time') ?: '16:30';
$sendTime = preg_match('/^\d{2}:\d{2}$/', $sendTime) ? $sendTime : '16:30';
$currentTime = date('H:i');

if (!$force && $currentTime !== $sendTime) {
    // Silent short-circuit — this runs every minute and should be quiet.
    exit(0);
}

$prefix = $dryRun ? '[DRY RUN] ' : ($force ? '[FORCED] ' : '');
echo "[" . date('Y-m-d H:i:s') . "] {$prefix}Processing daily notification digests for $date (target send time: $sendTime)...\n";

$stats = processDailyDigests($db, $date, $dryRun);

echo "[" . date('Y-m-d H:i:s') . "] {$prefix}Done. "
    . "Digests queued: {$stats['sent']}, Failed: {$stats['failed']}\n";

if (!empty($stats['errors'])) {
    foreach ($stats['errors'] as $error) {
        echo "[" . date('Y-m-d H:i:s') . "] {$prefix}ERROR: $error\n";
    }
}

$pending = (int)$db->query("
    SELECT COUNT(*) FROM notification_digest_items WHERE status = 'pending'
")->fetchColumn();
if ($pending > 0) {
    echo "[" . date('Y-m-d H:i:s') . "] {$prefix}Remaining pending items (all dates): $pending\n";
}
