<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/email_service.php';
require_once __DIR__ . '/../includes/sqlite_backup.php';

$now = new DateTimeImmutable();
$status = sqliteBackupLoadStatus();
$health = sqliteBackupEvaluateHealth($status, $now);

echo "SQLite Backup Health — " . $now->format('Y-m-d H:i:s') . "\n";
echo $health['reason'] . "\n";

$alert = $status['alert'] ?? [
    'active' => false,
    'last_alert_at' => null,
    'last_alert_reason' => null,
    'last_delivery_status' => null,
    'last_delivery_error' => null,
];

if ($health['healthy']) {
    if (!empty($alert['active'])) {
        $alert['active'] = false;
        $alert['last_resolved_at'] = $now->format('Y-m-d H:i:s');
        $status['alert'] = $alert;
        sqliteBackupWriteJson(sqliteBackupStatusPath(), $status);
    }
    exit(0);
}

$shouldSend = true;
if (
    !empty($alert['active']) && !empty($alert['last_alert_reason'])
    && $alert['last_alert_reason'] === $health['reason']
) {
    $lastAlertAt = !empty($alert['last_alert_at']) ? new DateTimeImmutable($alert['last_alert_at']) : null;
    if ($lastAlertAt !== null) {
        $hoursSinceAlert = ($now->getTimestamp() - $lastAlertAt->getTimestamp()) / 3600;
        $shouldSend = $hoursSinceAlert >= 12;
    }
}

if ($shouldSend) {
    $deliveryStatus = 'skipped';
    $deliveryError = null;
    $recipients = getActiveSuperuserEmails();
    $ches = getCHESClient();
    if ($recipients === []) {
        $deliveryError = 'No active superuser recipients available for backup alert.';
        echo $deliveryError . "\n";
    } elseif (!$ches) {
        $deliveryError = 'CHES is not configured for backup alerts.';
        echo $deliveryError . "\n";
    } else {
        $subject = 'LSApp SQLite Backup Alert';
        $bodyText = "LSApp backup monitoring detected a problem.\n\n"
            . "{$health['reason']}\n\nChecked at: " . $now->format('Y-m-d H:i:s');
        $bodyHtml = '<p>LSApp backup monitoring detected a problem.</p>'
            . '<p><strong>' . htmlspecialchars($health['reason']) . '</strong></p>'
            . '<p>Checked at: ' . htmlspecialchars($now->format('Y-m-d H:i:s')) . '</p>';

        $redirectList = getEmailRedirectList();
        $sendTo = $redirectList ?: $recipients;
        if ($redirectList) {
            $subject = '[TEST -> ' . implode(', ', $recipients) . '] ' . $subject;
        }

        try {
            $ches->sendEmail($sendTo, $subject, $bodyText, $bodyHtml, 'Corporate.Learning.NoReply@gov.bc.ca');
            $deliveryStatus = 'sent';
            echo "Backup alert email sent.\n";
        } catch (Throwable $e) {
            $deliveryStatus = 'failed';
            $deliveryError = $e->getMessage();
            app_log('error', 'SQLite backup health alert delivery failed', ['error' => $deliveryError]);
            echo "Backup alert email failed: {$deliveryError}\n";
        }
    }

    $alert['active'] = true;
    $alert['last_alert_at'] = $now->format('Y-m-d H:i:s');
    $alert['last_alert_reason'] = $health['reason'];
    $alert['last_delivery_status'] = $deliveryStatus;
    $alert['last_delivery_error'] = $deliveryError;
    $status['alert'] = $alert;
    sqliteBackupWriteJson(sqliteBackupStatusPath(), $status);
}

exit(1);
