<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();


/**
 * Newsletter Email Queue Processor
 *
 * Processes pending emails from the queue via CHES API.
 * Designed to run as a cron job every minute.
 *
 * Usage:
 *   php newsletters/process_email_queue.php
 *
 * Cron example (every minute):
 *   * * * * * cd /path/to/lsapp5000 && php newsletters/process_email_queue.php >> storage/sync/logs/newsletter-queue.log 2>&1
 *
 * Respects CHES rate limit of 30 emails per minute.
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/email_service.php';
require_once __DIR__ . '/../includes/newsletter_db.php';
require_once __DIR__ . '/../includes/app_settings.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/ches_client.php';

$nlDb = getNewsletterDb();
$batchSize = 30; // CHES rate limit

echo date('Y-m-d H:i:s') . " — Queue processor started\n";

// Get pending emails (oldest first, max 30)
$stmt = $nlDb->prepare("
    SELECT eq.*, ec.newsletter_id
    FROM email_queue eq
    JOIN email_campaigns ec ON eq.campaign_id = ec.id
    WHERE eq.status = 'pending'
    ORDER BY eq.created_at ASC
    LIMIT :limit
");
$stmt->bindValue(':limit', $batchSize, PDO::PARAM_INT);
$stmt->execute();
$pending = $stmt->fetchAll();

if (empty($pending)) {
    echo "No pending emails.\n";

    // Mark any campaigns with no pending emails as completed
    $nlDb->exec("
        UPDATE email_campaigns
        SET processing_status = 'completed', completed_at = datetime('now', 'localtime')
        WHERE processing_status IN ('pending', 'processing')
        AND id NOT IN (SELECT DISTINCT campaign_id FROM email_queue WHERE status = 'pending')
    ");

    exit(0);
}

echo count($pending) . " pending emails to process.\n";

// Get CHES client
$chesClient = getCHESClient();
if (!$chesClient) {
    echo "ERROR: CHES not configured.\n";
    exit(1);
}

$sent = 0;
$failed = 0;

foreach ($pending as $email) {
    try {
        $attachments = [];
        if (!empty($email['attachment_filename']) && !empty($email['attachment_base64'])) {
            $contentType = str_ends_with($email['attachment_filename'], '.xlsx')
                ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
                : 'text/csv';
            $attachments[] = [
                'content' => $email['attachment_base64'],
                'contentType' => $contentType,
                'encoding' => 'base64',
                'filename' => $email['attachment_filename'],
            ];
        }

        // Redirect: swap recipients with test addresses in dev/testing
        $sendTo = [$email['recipient_email']];
        $subject = $email['subject'];
        $redirectList = getEmailRedirectList();
        if ($redirectList) {
            $subject = '[TEST → ' . $email['recipient_email'] . '] ' . $subject;
            $sendTo = $redirectList;
        }

        $result = $chesClient->sendEmail(
            $sendTo,
            $subject,
            $email['text_body'] ?? '',
            $email['html_body'],
            $email['from_email'],
            $attachments
        );

        $txId = $result['txId'] ?? $result['messages'][0]['txId'] ?? '';

        $nlDb->prepare("UPDATE email_queue SET status = 'sent', ches_transaction_id = ?, sent_at = datetime('now', 'localtime'), attempts = attempts + 1 WHERE id = ?")
            ->execute([$txId, $email['id']]);

        $sent++;
    } catch (Exception $e) {
        $nlDb->prepare("UPDATE email_queue SET status = 'failed', error_message = ?, attempts = attempts + 1 WHERE id = ?")
            ->execute([$e->getMessage(), $email['id']]);

        $failed++;
        app_log('error', 'Newsletter queue: failed to send', ['recipient' => $email['recipient_email'], 'error' => $e->getMessage()]);
    }

    // Update campaign progress
    $nlDb->prepare("UPDATE email_campaigns SET processing_status = 'processing', processed_count = processed_count + 1 WHERE id = ?")
        ->execute([$email['campaign_id']]);
}

// Update failed counts on campaigns
$nlDb->exec("
    UPDATE email_campaigns
    SET failed_count = (SELECT COUNT(*) FROM email_queue WHERE campaign_id = email_campaigns.id AND status = 'failed')
    WHERE processing_status = 'processing'
");

// Mark completed campaigns
$nlDb->exec("
    UPDATE email_campaigns
    SET processing_status = 'completed', completed_at = datetime('now', 'localtime')
    WHERE processing_status = 'processing'
    AND id NOT IN (SELECT DISTINCT campaign_id FROM email_queue WHERE status = 'pending')
");

echo "Done: $sent sent, $failed failed.\n";
