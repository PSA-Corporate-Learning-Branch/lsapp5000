<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: seed the daily-notification-digest email template and
 * register the daily_notification_digest scheduled task.
 *
 * Idempotent. Safe to re-run.
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';

$subject  = 'Your LSApp daily digest — {{item_count}} update{{plural_s}}';
$bodyHtml = '<h2>Your LSApp daily digest for {{digest_date_display}}</h2>'
    . '<p>Here are the internal LSApp notifications from today, grouped by type. '
    . "You're receiving this as a digest because your profile is set to <strong>Daily digest</strong>.</p>"
    . '{{digest_body}}'
    . '<hr><p style="font-size:smaller;color:#666;">To return to immediate delivery, '
    . 'update your profile at <a href="{{profile_url}}">{{profile_url}}</a>.</p>';
$bodyText = "Your LSApp daily digest for {{digest_date_display}}\n\n{{digest_body}}\n\n"
    . "To return to immediate delivery, update your profile at {{profile_url}}.";

$stmt = $db->prepare("
    INSERT OR IGNORE INTO email_templates
        (slug, event_trigger, name, description, subject, body_html, body_text, recipient_type, from_email, is_active, allow_daily_digest)
    VALUES
        ('daily-notification-digest', 'notifications.daily_digest',
         'Daily Notification Digest',
         'Rolls up opted-in internal notifications into one daily email per person.',
         ?, ?, ?, 'dynamic', 'Corporate.Learning.NoReply@gov.bc.ca', 1, 0)
");
$stmt->execute([$subject, $bodyHtml, $bodyText]);
if ($stmt->rowCount() > 0) {
    echo "  + seeded daily-notification-digest template\n";
} else {
    echo "  – daily-notification-digest template already present\n";
}

// Register the scheduled task row (metadata is refreshed via syncScheduledTaskDefinitions())
$taskStmt = $db->prepare("
    INSERT OR IGNORE INTO scheduled_tasks (key, label, command, schedule, platform, sort_order)
    VALUES ('daily_notification_digest', 'Daily Notification Digest',
            'tools/process_daily_notification_digests.php', '* * * * *', 'any', 14)
");
$taskStmt->execute();
if ($taskStmt->rowCount() > 0) {
    echo "  + registered daily_notification_digest scheduled task\n";
} else {
    echo "  – daily_notification_digest scheduled task already present\n";
}

// Force-correct the schedule. This task must fire every minute because the
// processor itself gates on app_settings.digest_send_time. Older versions of
// this migration seeded '30 16 * * *' which would only ever fire once a day.
$fix = $db->prepare("
    UPDATE scheduled_tasks
    SET schedule = '* * * * *'
    WHERE key = 'daily_notification_digest' AND schedule != '* * * * *'
");
$fix->execute();
if ($fix->rowCount() > 0) {
    echo "  + corrected daily_notification_digest schedule to '* * * * *'\n";
}

echo "\nDone.\n";
