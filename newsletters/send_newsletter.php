<?php

/**
 * Newsletter Sending Interface
 * Compose, preview, and queue newsletters for delivery via CHES.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/newsletter_db.php';

requireAuth();

$base = APP_BASE_PATH;
$nlDb = getNewsletterDb();

$newsletterId = (int)($_GET['newsletter_id'] ?? 0);
if (!$newsletterId) {
    header('Location: ' . $base . '/newsletters/');
    exit;
}

$stmt = $nlDb->prepare("SELECT * FROM newsletters WHERE id = ?");
$stmt->execute([$newsletterId]);
$newsletter = $stmt->fetch();

if (!$newsletter) {
    header('Location: ' . $base . '/newsletters/');
    exit;
}

$message = '';
$messageType = '';
$isPreview = false;
$previewData = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();

    try {
        $action = $_POST['action'] ?? '';
        $subject = sanitizeText($_POST['subject'] ?? '');
        $htmlBody = trim($_POST['html_body'] ?? '');
        $fromEmail = trim($_POST['from_email'] ?? 'LearningHUB.Notification@gov.bc.ca');

        if (empty($subject)) {
            throw new Exception('Subject is required.');
        }
        if (empty($htmlBody)) {
            throw new Exception('Message content is required.');
        }

        $textBody = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($htmlBody))));

        // Get active subscribers
        $subStmt = $nlDb->prepare("SELECT email FROM subscriptions WHERE status = 'active' AND newsletter_id = ? ORDER BY email");
        $subStmt->execute([$newsletterId]);
        $activeSubscribers = $subStmt->fetchAll(PDO::FETCH_COLUMN);

        if ($action === 'preview') {
            $isPreview = true;
            $previewData = [
                'subject' => $subject,
                'html_body' => $htmlBody,
                'text_body' => $textBody,
                'from_email' => $fromEmail,
                'recipient_count' => count($activeSubscribers),
                'recipients' => $activeSubscribers,
            ];
            $message = count($activeSubscribers) . ' active subscribers will receive this email.';
            $messageType = 'success';
        } elseif ($action === 'send') {
            if (empty($activeSubscribers)) {
                throw new Exception('No active subscribers found.');
            }

            $now = date('Y-m-d H:i:s');

            // Create campaign
            $campStmt = $nlDb->prepare("
                INSERT INTO email_campaigns (newsletter_id, subject, html_body, text_body, from_email, sent_to_count, sent_at, processing_status, status, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, 'pending', 'queued', ?)
            ");
            $campStmt->execute([$newsletterId, $subject, $htmlBody, $textBody, $fromEmail, count($activeSubscribers), $now, $now]);
            $campaignId = $nlDb->lastInsertId();

            // Queue individual emails
            $nlDb->beginTransaction();
            try {
                $qStmt = $nlDb->prepare("
                    INSERT INTO email_queue (campaign_id, recipient_email, subject, html_body, text_body, from_email, status, created_at)
                    VALUES (?, ?, ?, ?, ?, ?, 'pending', ?)
                ");

                $trackingUrl = $newsletter['tracking_url'] ?? '';

                foreach ($activeSubscribers as $email) {
                    $bodyForRecipient = $htmlBody;
                    if ($trackingUrl) {
                        $hash = md5($email . $newsletterId . $campaignId);
                        $pixel = '<img src="' . htmlspecialchars($trackingUrl) . '?id=' . $hash . '&amp;e=' . urlencode($email) . '&amp;n=' . $newsletterId . '&amp;c=' . $campaignId . '" width="1" height="1" alt="">';
                        $bodyForRecipient = str_replace('</body>', $pixel . '</body>', $bodyForRecipient);
                        if (!str_contains($bodyForRecipient, $pixel)) {
                            $bodyForRecipient .= $pixel;
                        }
                    }

                    $qStmt->execute([$campaignId, $email, $subject, $bodyForRecipient, $textBody, $fromEmail, $now]);
                }

                $nlDb->commit();

                // Redirect to campaign monitor with auto-start
                header('Location: ' . $base . '/newsletters/campaign_monitor.php?campaign_id=' . $campaignId . '&start=1');
                exit;
            } catch (Exception $e) {
                $nlDb->rollBack();
                $nlDb->prepare("UPDATE email_campaigns SET status = 'failed', error_message = ? WHERE id = ?")->execute([$e->getMessage(), $campaignId]);
                throw $e;
            }
        }
    } catch (Exception $e) {
        $message = $e->getMessage();
        $messageType = 'danger';
    }
}

// Get subscriber count
$subCountStmt = $nlDb->prepare("SELECT COUNT(*) FROM subscriptions WHERE status = 'active' AND newsletter_id = ?");
$subCountStmt->execute([$newsletterId]);
$subscriberCount = (int)$subCountStmt->fetchColumn();

// Get incomplete campaigns
$incompleteStmt = $nlDb->prepare("
    SELECT c.*,
        (SELECT COUNT(*) FROM email_queue WHERE campaign_id = c.id) as total_count,
        (SELECT COUNT(*) FROM email_queue WHERE campaign_id = c.id AND status = 'sent') as sent_count,
        (SELECT COUNT(*) FROM email_queue WHERE campaign_id = c.id AND status = 'pending') as pending_count
    FROM email_campaigns c
    WHERE c.newsletter_id = ? AND c.processing_status IN ('pending', 'processing', 'paused')
    ORDER BY c.created_at DESC
");
$incompleteStmt->execute([$newsletterId]);
$incompleteCampaigns = $incompleteStmt->fetchAll();

$page_title = 'Send ' . htmlspecialchars($newsletter['name']);
include __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid mt-4">
    <nav aria-label="breadcrumb">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= $base ?>/newsletters/">Newsletters</a></li>
            <li class="breadcrumb-item"><a href="<?= $base ?>/newsletters/newsletter_dashboard.php?newsletter_id=<?= htmlspecialchars((string)(int)$newsletterId) ?>"><?= htmlspecialchars($newsletter['name']) ?></a></li>
            <li class="breadcrumb-item active">Send</li>
        </ol>
    </nav>

    <h1 class="h4 mb-4">Send <?= htmlspecialchars($newsletter['name']) ?></h1>

    <?php if ($message) : ?>
        <div class="alert alert-<?= htmlspecialchars($messageType) ?>" role="alert">
            <?= htmlspecialchars($message) ?>
        </div>
    <?php endif; ?>

    <?php if ($isPreview && $previewData) : ?>
        <div class="card border-warning-subtle mb-4">
            <div class="card-header bg-warning-subtle">
                <h2 class="h5 mb-0">Email Preview</h2>
            </div>
            <div class="card-body">
                <div class="alert alert-info-subtle">
                    Will be sent to <strong><?= htmlspecialchars((string)(int)$previewData['recipient_count']) ?></strong> subscribers individually.
                    <?php
                    $batches = ceil($previewData['recipient_count'] / 30);
                    if ($batches > 1) :
                        $mins = floor(($batches - 1) * 60 / 60);
                        ?>
                        Estimated sending time: ~<?= htmlspecialchars((string)(int)$mins) ?> minute<?= $mins !== 1 ? 's' : '' ?> (30 emails/minute).
                    <?php endif; ?>
                </div>

                <dl class="row mb-3">
                    <dt class="col-sm-2">Subject</dt>
                    <dd class="col-sm-10"><?= htmlspecialchars($previewData['subject']) ?></dd>
                    <dt class="col-sm-2">From</dt>
                    <dd class="col-sm-10"><?= htmlspecialchars($previewData['from_email']) ?></dd>
                </dl>

                <h3 class="h6">HTML Content</h3>
                <pre class="border p-3 mb-3 bg-body-secondary rounded" style="white-space: pre-wrap;"><?= htmlspecialchars($previewData['html_body']) ?></pre>

                <details>
                    <summary class="text-body-secondary small">View recipients (<?= htmlspecialchars((string)(int)count($previewData['recipients'])) ?>)</summary>
                    <div class="bg-body-tertiary-subtle p-3 mt-2 rounded font-monospace small" style="max-height: 200px; overflow-y: auto;">
                        <?php foreach ($previewData['recipients'] as $email) : ?>
                            <?= htmlspecialchars($email) ?><br>
                        <?php endforeach; ?>
                    </div>
                </details>

                <form method="post" class="mt-4">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="send">
                    <input type="hidden" name="subject" value="<?= htmlspecialchars($previewData['subject']) ?>">
                    <input type="hidden" name="html_body" value="<?= htmlspecialchars($previewData['html_body']) ?>">
                    <input type="hidden" name="from_email" value="<?= htmlspecialchars($previewData['from_email']) ?>">
                    <button type="submit" class="btn btn-success me-2"><i class="bi bi-send"></i> Send Newsletter Now</button>
                    <a href="<?= $base ?>/newsletters/send_newsletter.php?newsletter_id=<?= htmlspecialchars((string)(int)$newsletterId) ?>" class="btn btn-outline-secondary">Cancel</a>
                </form>
            </div>
        </div>
    <?php endif; ?>

    <?php if (!empty($incompleteCampaigns)) : ?>
        <div class="alert alert-warning-subtle border-warning-subtle mb-4">
            <h2 class="h6">Incomplete Campaigns</h2>
            <?php foreach ($incompleteCampaigns as $c) : ?>
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <div>
                        <strong><?= htmlspecialchars($c['subject']) ?></strong>
                        <small class="text-body-secondary ms-2"><?= $c['sent_count'] ?>/<?= $c['total_count'] ?> sent</small>
                    </div>
                    <span class="badge bg-warning text-dark"><?= ucfirst($c['processing_status']) ?></span>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <div class="card">
        <div class="card-header">
            <h2 class="h5 mb-0">Compose Newsletter</h2>
        </div>
        <div class="card-body">
            <div class="alert alert-info-subtle border-info-subtle">
                <strong><?= $subscriberCount ?></strong> active subscribers
                <?php
                $batches = ceil($subscriberCount / 30);
                if ($batches > 1) :
                    $mins = floor(($batches - 1) * 60 / 60);
                    ?>
                    &bull; ~<?= $mins ?> minute<?= $mins !== 1 ? 's' : '' ?> sending time (30/minute)
                <?php endif; ?>
            </div>

            <form method="post">
                <?= csrfField() ?>

                <div class="mb-3">
                    <label for="from_email" class="form-label">From</label>
                    <input type="email" class="form-control" id="from_email" name="from_email"
                           value="<?= htmlspecialchars($fromEmail ?? 'donotreply_psa@gov.bc.ca') ?>" required>
                </div>

                <div class="mb-3">
                    <label for="subject" class="form-label">Subject <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" id="subject" name="subject"
                           value="<?= htmlspecialchars($subject ?? '') ?>" required>
                </div>

                <div class="mb-3">
                    <label for="html_body" class="form-label">HTML Content <span class="text-danger">*</span></label>
                    <textarea class="form-control font-monospace" id="html_body" name="html_body"
                              rows="15" required><?= htmlspecialchars($htmlBody ?? '') ?></textarea>
                    <div class="form-text">Enter HTML markup. A plain text version is generated automatically.</div>
                </div>

                <div class="d-flex gap-2">
                    <button type="submit" name="action" value="preview" class="btn btn-primary">
                        <i class="bi bi-eye"></i> Preview
                    </button>
                    <?php if ($subscriberCount > 0) : ?>
                        <button type="submit" name="action" value="send" class="btn btn-success">
                            <i class="bi bi-send"></i> Send Immediately
                        </button>
                    <?php else : ?>
                        <button type="button" class="btn btn-secondary" disabled>No Active Subscribers</button>
                    <?php endif; ?>
                </div>
            </form>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
