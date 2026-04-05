<?php

/**
 * Campaign API Controller
 *
 * JSON API for browser-based campaign sending, status polling, and control.
 * Called by campaign_monitor.php via fetch().
 *
 * JavaScript is required here because the campaign monitor needs to send
 * email batches progressively from the browser and update the UI in real-time
 * without full page reloads. This cannot be done server-side.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/newsletter_db.php';
require_once __DIR__ . '/../../includes/app_settings.php';
require_once __DIR__ . '/../../includes/db_connection.php';
require_once __DIR__ . '/../../includes/ches_client.php';
require_once __DIR__ . '/../../includes/auth.php';

header('Content-Type: application/json');

if (!isAuthenticated()) {
    http_response_code(401);
    echo json_encode(['error' => 'Not authenticated']);
    exit;
}
if (!isAdmin()) {
    http_response_code(403);
    echo json_encode(['error' => 'Insufficient privileges']);
    exit;
}

$nlDb = getNewsletterDb();
$action = $_POST['action'] ?? $_GET['action'] ?? '';
$campaignId = (int)($_POST['campaign_id'] ?? $_GET['campaign_id'] ?? 0);

$stateChangingActions = ['send_batch', 'pause', 'resume', 'cancel', 'retry_failed'];
if (in_array($action, $stateChangingActions, true)) {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['error' => 'Method not allowed']);
        exit;
    }
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        echo json_encode(['error' => 'Invalid security token']);
        exit;
    }
}

switch ($action) {
    case 'send_batch':
        handleSendBatch($nlDb, $campaignId);
        break;
    case 'get_status':
        handleGetStatus($nlDb, $campaignId);
        break;
    case 'pause':
        handlePause($nlDb, $campaignId);
        break;
    case 'resume':
        handleResume($nlDb, $campaignId);
        break;
    case 'cancel':
        handleCancel($nlDb, $campaignId);
        break;
    case 'retry_failed':
        handleRetryFailed($nlDb, $campaignId);
        break;
    default:
        http_response_code(400);
        echo json_encode(['error' => 'Invalid action']);
}

function handleSendBatch(PDO $db, int $campaignId): void
{
    if (!$campaignId) {
        http_response_code(400);
        echo json_encode(['error' => 'Campaign ID required']);
        return;
    }

    $campaign = $db->prepare("SELECT * FROM email_campaigns WHERE id = ?")->execute([$campaignId]) ? $db->prepare("SELECT * FROM email_campaigns WHERE id = ?") : null;
    $stmt = $db->prepare("SELECT * FROM email_campaigns WHERE id = ?");
    $stmt->execute([$campaignId]);
    $campaign = $stmt->fetch();

    if (!$campaign) {
        http_response_code(404);
        echo json_encode(['error' => 'Campaign not found']);
        return;
    }

    if ($campaign['processing_status'] === 'completed') {
        echo json_encode(['status' => 'completed', 'message' => 'Already completed']);
        return;
    }
    if ($campaign['processing_status'] === 'paused') {
        echo json_encode(['status' => 'paused', 'message' => 'Campaign is paused']);
        return;
    }

    if ($campaign['processing_status'] === 'pending') {
        $db->prepare("UPDATE email_campaigns SET processing_status = 'processing' WHERE id = ?")->execute([$campaignId]);
    }

    // Get batch
    $batchStmt = $db->prepare("SELECT * FROM email_queue WHERE campaign_id = ? AND status = 'pending' ORDER BY id LIMIT 30");
    $batchStmt->execute([$campaignId]);
    $emails = $batchStmt->fetchAll();

    if (empty($emails)) {
        $db->prepare("UPDATE email_campaigns SET processing_status = 'completed', completed_at = datetime('now', 'localtime') WHERE id = ?")->execute([$campaignId]);
        echo json_encode(['status' => 'completed', 'processed' => 0, 'message' => 'All emails sent']);
        return;
    }

    $chesClient = getCHESClient();
    if (!$chesClient) {
        http_response_code(503);
        echo json_encode(['error' => 'CHES not configured']);
        return;
    }

    $processed = 0;
    $failed = 0;
    $errors = [];

    foreach ($emails as $email) {
        try {
            $attachments = [];
            if (!empty($email['attachment_filename']) && !empty($email['attachment_base64'])) {
                $attachments[] = [
                    'content' => $email['attachment_base64'],
                    'contentType' => 'text/csv',
                    'encoding' => 'base64',
                    'filename' => $email['attachment_filename'],
                ];
            }

            $result = $chesClient->sendEmail(
                [$email['recipient_email']],
                $email['subject'],
                $email['text_body'] ?? strip_tags($email['html_body']),
                $email['html_body'],
                $email['from_email'],
                $attachments
            );

            $txId = $result['txId'] ?? $result['messages'][0]['txId'] ?? '';
            $db->prepare("UPDATE email_queue SET status = 'sent', sent_at = datetime('now', 'localtime'), ches_transaction_id = ? WHERE id = ?")
                ->execute([$txId, $email['id']]);
            $processed++;
        } catch (Exception $e) {
            $db->prepare("UPDATE email_queue SET status = 'failed', attempts = attempts + 1, error_message = ? WHERE id = ?")
                ->execute([$e->getMessage(), $email['id']]);
            $failed++;
            $errors[] = "Failed: {$email['recipient_email']}: {$e->getMessage()}";

            if ($failed >= 5) {
                $db->prepare("UPDATE email_campaigns SET processing_status = 'paused', paused_at = datetime('now', 'localtime') WHERE id = ?")->execute([$campaignId]);
                echo json_encode(['status' => 'paused', 'processed' => $processed, 'failed' => $failed, 'errors' => $errors, 'message' => 'Paused due to failures']);
                return;
            }
        }

        $db->prepare("UPDATE email_campaigns SET last_processed_id = ?, processed_count = processed_count + 1 WHERE id = ?")->execute([$email['id'], $campaignId]);
    }

    if ($failed > 0) {
        $db->prepare("UPDATE email_campaigns SET failed_count = failed_count + ? WHERE id = ?")->execute([$failed, $campaignId]);
    }

    $remaining = $db->prepare("SELECT COUNT(*) FROM email_queue WHERE campaign_id = ? AND status = 'pending'");
    $remaining->execute([$campaignId]);
    $pendingCount = (int)$remaining->fetchColumn();

    if ($pendingCount === 0) {
        $db->prepare("UPDATE email_campaigns SET processing_status = 'completed', completed_at = datetime('now', 'localtime') WHERE id = ?")->execute([$campaignId]);
        $status = 'completed';
    } else {
        $status = 'processing';
    }

    echo json_encode(['status' => $status, 'processed' => $processed, 'failed' => $failed, 'remaining' => $pendingCount, 'errors' => $errors]);
}

function handleGetStatus(PDO $db, int $campaignId): void
{
    if (!$campaignId) {
        http_response_code(400);
        echo json_encode(['error' => 'Campaign ID required']);
        return;
    }

    $stmt = $db->prepare("
        SELECT c.*,
            (SELECT COUNT(*) FROM email_queue WHERE campaign_id = c.id) as total_emails,
            (SELECT COUNT(*) FROM email_queue WHERE campaign_id = c.id AND status = 'sent') as sent_count,
            (SELECT COUNT(*) FROM email_queue WHERE campaign_id = c.id AND status = 'pending') as pending_count,
            (SELECT COUNT(*) FROM email_queue WHERE campaign_id = c.id AND status = 'failed') as failed_count
        FROM email_campaigns c WHERE c.id = ?
    ");
    $stmt->execute([$campaignId]);
    $campaign = $stmt->fetch();

    if (!$campaign) {
        http_response_code(404);
        echo json_encode(['error' => 'Campaign not found']);
        return;
    }

    $total = (int)$campaign['total_emails'];
    $progress = $total > 0 ? round(((int)$campaign['sent_count'] + (int)$campaign['failed_count']) / $total * 100, 1) : 0;
    $estimatedMinutes = (int)$campaign['pending_count'] > 0 ? (int)ceil((int)$campaign['pending_count'] / 30) : 0;

    echo json_encode([
        'campaign_id' => $campaign['id'],
        'subject' => $campaign['subject'],
        'status' => $campaign['processing_status'],
        'total' => $total,
        'sent' => (int)$campaign['sent_count'],
        'pending' => (int)$campaign['pending_count'],
        'failed' => (int)$campaign['failed_count'],
        'progress' => $progress,
        'estimated_minutes' => $estimatedMinutes,
    ]);
}

function handlePause(PDO $db, int $campaignId): void
{
    $stmt = $db->prepare("UPDATE email_campaigns SET processing_status = 'paused', paused_at = datetime('now', 'localtime') WHERE id = ? AND processing_status = 'processing'");
    $stmt->execute([$campaignId]);
    echo json_encode(['success' => $stmt->rowCount() > 0, 'message' => $stmt->rowCount() > 0 ? 'Paused' : 'Not in processing state']);
}

function handleResume(PDO $db, int $campaignId): void
{
    $stmt = $db->prepare("UPDATE email_campaigns SET processing_status = 'processing', paused_at = NULL WHERE id = ? AND processing_status IN ('paused', 'pending')");
    $stmt->execute([$campaignId]);
    echo json_encode(['success' => $stmt->rowCount() > 0, 'message' => $stmt->rowCount() > 0 ? 'Resumed' : 'Cannot resume']);
}

function handleCancel(PDO $db, int $campaignId): void
{
    $stmt = $db->prepare("UPDATE email_campaigns SET processing_status = 'cancelled', completed_at = datetime('now', 'localtime') WHERE id = ? AND processing_status IN ('pending', 'processing', 'paused')");
    $stmt->execute([$campaignId]);

    if ($stmt->rowCount() > 0) {
        $db->prepare("UPDATE email_queue SET status = 'cancelled' WHERE campaign_id = ? AND status = 'pending'")->execute([$campaignId]);
        echo json_encode(['success' => true, 'message' => 'Cancelled']);
    } else {
        echo json_encode(['success' => false, 'message' => 'Cannot cancel']);
    }
}

function handleRetryFailed(PDO $db, int $campaignId): void
{
    if (!$campaignId) {
        http_response_code(400);
        echo json_encode(['error' => 'Campaign ID required']);
        return;
    }

    // Reset failed emails back to pending
    $stmt = $db->prepare("UPDATE email_queue SET status = 'pending', error_message = NULL, attempts = 0 WHERE campaign_id = ? AND status = 'failed'");
    $stmt->execute([$campaignId]);
    $reset = $stmt->rowCount();

    if ($reset > 0) {
        // Re-open the campaign if it was completed or paused
        $db->prepare("UPDATE email_campaigns SET processing_status = 'pending', completed_at = NULL, failed_count = 0 WHERE id = ? AND processing_status IN ('completed', 'paused', 'failed')")
            ->execute([$campaignId]);
    }

    echo json_encode(['success' => true, 'reset' => $reset, 'message' => "$reset emails reset to pending"]);
}
