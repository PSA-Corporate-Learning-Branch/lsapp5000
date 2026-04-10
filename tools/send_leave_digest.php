<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Weekly Leave Digest — sends an email to all branch-team staff showing
 * who's off next week (Monday-Friday).
 *
 * Usage:
 *   php tools/send_leave_digest.php              # next week from today
 *   php tools/send_leave_digest.php --date=2026-04-20   # specific Monday
 *   php tools/send_leave_digest.php --dry-run    # preview without sending
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/vacation_service.php';
require_once __DIR__ . '/../includes/email_service.php';

$options = getopt('', ['date:', 'dry-run']);
$dryRun = isset($options['dry-run']);

// Determine the target week's Monday
if (!empty($options['date'])) {
    $weekStart = $options['date'];
} else {
    // Next Monday from today
    $now = new DateTime();
    if ((int) $now->format('N') === 1) {
        $now->modify('+7 days');
    } else {
        $now->modify('next monday');
    }
    $weekStart = $now->format('Y-m-d');
}

echo "[" . date('Y-m-d H:i:s') . "] Weekly Leave Digest\n";
echo "Target week: $weekStart\n";
echo "Mode: " . ($dryRun ? 'DRY RUN' : 'LIVE') . "\n\n";

// Build the digest data
$data = buildWeeklyDigestData($db, $weekStart);

echo "Week: {$data['week_start']} to {$data['week_end']}\n";
echo "People away: {$data['total_away']}\n";
echo "Recipients: " . count($data['recipients']) . "\n\n";

// Show per-day breakdown
foreach ($data['days'] as $day) {
    $label = $day['day_name'] . ', ' . date('M j', strtotime($day['date']));
    if ($day['holiday']) {
        $label .= ' — ' . $day['holiday'] . ' (Stat)';
    }
    echo "$label: {$day['total']} away\n";

    foreach ($day['people_away'] as $pa) {
        $portion = $pa['portion'] !== 'full' ? ' (' . strtoupper($pa['portion']) . ')' : '';
        echo "  - {$pa['name']} [{$pa['code']}]{$portion}\n";
    }
    foreach ($day['flex_people'] as $fp) {
        echo "  - {$fp['name']} [EDO]\n";
    }
}

if ($dryRun) {
    echo "\n[DRY RUN] No emails sent.\n";
    echo "\nRecipients:\n";
    foreach ($data['recipients'] as $r) {
        echo "  $r\n";
    }
    exit(0);
}

// Render the digest content
$digestHtml = renderDigestHtml($data);
$digestText = renderDigestText($data);

$weekStartFormatted = date('F j, Y', strtotime($data['week_start']));
$weekEndFormatted = date('F j, Y', strtotime($data['week_end']));
$monthParam = date('Y', strtotime($data['week_start'])) . '&month=' . date('n', strtotime($data['week_start']));

$calendarUrl = (defined('APP_PUBLIC_URL') ? APP_PUBLIC_URL : '') . APP_BASE_PATH . '/timeoff/?year=' . $monthParam;

$context = [
    'week_start_formatted' => $weekStartFormatted,
    'week_end_formatted' => $weekEndFormatted,
    'digest_html' => $digestHtml,
    'digest_text' => $digestText,
    'total_away' => (string) $data['total_away'],
    'calendar_url' => $calendarUrl,
];

// Trigger the email event
$results = triggerEmailEvent('leave.weekly_digest', $context, $data['recipients']);

foreach ($results as $r) {
    echo "\nTemplate: {$r['slug']} — {$r['status']}";
    if (isset($r['queued'])) {
        echo " ({$r['queued']} emails queued)";
    }
    if (isset($r['error'])) {
        echo " — {$r['error']}";
    }
    echo "\n";
}

echo "\n[" . date('Y-m-d H:i:s') . "] Done.\n";
exit(0);
