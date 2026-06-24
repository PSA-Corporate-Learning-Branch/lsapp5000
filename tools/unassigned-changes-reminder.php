<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Weekly Unassigned Change Request Reminder
 *
 * Sends an email to leadership (superusers) listing all open change requests
 * that have no assignee. Supports Pathway 3 from the process doc where LST
 * creates requests and leadership reviews weekly.
 *
 * Usage:
 *   php tools/unassigned-changes-reminder.php
 *   php tools/unassigned-changes-reminder.php --dry-run
 *
 * Cron example (Monday 9am):
 *   0 9 * * 1 cd /path/to/lsapp5000 && php tools/unassigned-changes-reminder.php >> storage/sync/logs/unassigned-reminder.log 2>&1
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/email_service.php';

$dryRun = in_array('--dry-run', $argv ?? []);

echo "=== Unassigned Change Requests Reminder — " . date('Y-m-d H:i:s') . " ===\n";
if ($dryRun) {
    echo "DRY RUN — no emails will be sent\n";
}

// Find open, unassigned change requests
$stmt = $db->query("
    SELECT cc.changeid, cc.courseid, cc.category, cc.scope, cc.urgent, cc.date_created,
           creator.name AS created_by_name,
           c.course_name
    FROM courses_changes cc
    LEFT JOIN courses c ON cc.courseid = c.course_id
    LEFT JOIN people creator ON creator.id = cc.created_by_id
    WHERE cc.progress NOT IN ('Closed', 'Ready to Publish')
      AND (cc.assign_to IS NULL OR cc.assign_to = '')
    ORDER BY cc.urgent DESC, cc.date_created ASC
");
$unassigned = $stmt->fetchAll();

if (empty($unassigned)) {
    echo "No unassigned open change requests. Nothing to send.\n";
    exit(0);
}

echo count($unassigned) . " unassigned request(s) found.\n";

// Build the email body
$lines = [];
foreach ($unassigned as $req) {
    $age = round((time() - (int)$req['date_created']) / 86400);
    $urgentTag = $req['urgent'] ? ' [URGENT]' : '';
    $lines[] = sprintf(
        "- %s — %s (%s, %s scope, %d days old%s) by %s",
        $req['changeid'],
        $req['course_name'] ?? $req['courseid'],
        $req['category'],
        $req['scope'] ?? 'Unknown',
        $age,
        $urgentTag,
        $req['created_by_name'] ?? 'Unknown'
    );
}

$bodyText = "The following " . count($unassigned) . " course change request(s) are open but have no one assigned:\n\n"
    . implode("\n", $lines) . "\n\n"
    . "Please review and assign these requests in LSApp.\n";

$bodyHtml = "<h2>Unassigned Course Change Requests</h2>"
    . "<p>The following <strong>" . count($unassigned) . "</strong> request(s) are open but have no one assigned:</p>"
    . "<ul>";
foreach ($unassigned as $req) {
    $age = round((time() - (int)$req['date_created']) / 86400);
    $urgentTag = $req['urgent'] ? ' <span style="color:red;">[URGENT]</span>' : '';
    $viewUrl = APP_BASE_PATH . '/course-changes/view.php?id=' . urlencode($req['changeid']);
    $bodyHtml .= sprintf(
        '<li><a href="%s">%s</a> — %s (%s, %s scope, %d days old%s) by %s</li>',
        htmlspecialchars($viewUrl),
        htmlspecialchars($req['changeid']),
        htmlspecialchars($req['course_name'] ?? $req['courseid']),
        htmlspecialchars($req['category']),
        htmlspecialchars($req['scope'] ?? 'Unknown'),
        $age,
        $urgentTag,
        htmlspecialchars($req['created_by_name'] ?? 'Unknown')
    );
}
$bodyHtml .= "</ul><p>Please review and assign these requests in LSApp.</p>";

if ($dryRun) {
    echo "\nWould send to superusers:\n";
    echo "Subject: " . count($unassigned) . " Unassigned Course Change Request(s) Awaiting Review\n";
    echo $bodyText;
    exit(0);
}

// Send via CHES to superusers
$recipients = getActiveSuperuserEmails();
if (empty($recipients)) {
    echo "WARNING: No superuser emails found. Cannot send reminder.\n";
    exit(1);
}

$ches = getCHESClient();
if (!$ches) {
    echo "WARNING: CHES not configured. Cannot send reminder.\n";
    exit(1);
}

try {
    $result = $ches->sendEmail(
        $recipients,
        count($unassigned) . ' Unassigned Course Change Request(s) Awaiting Review',
        $bodyText,
        $bodyHtml
    );
    $txId = $result['txId'] ?? $result['messages'][0]['txId'] ?? 'unknown';
    echo "Email sent to " . count($recipients) . " superuser(s). CHES txId: $txId\n";

    // Log the send
    logEmailSend(
        ['id' => null, 'slug' => 'unassigned-reminder', 'event_trigger' => 'system.reminder'],
        $recipients,
        ['unassigned_count' => count($unassigned)],
        'sent',
        $txId,
        ''
    );
} catch (Exception $e) {
    echo "ERROR sending email: " . $e->getMessage() . "\n";
    exit(1);
}

echo "Done.\n";
