<?php

/**
 * Campaign Dashboard
 *
 * Detailed post-send statistics for a specific email campaign.
 * Shows delivery stats, progress breakdown, failed emails, and content preview.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/newsletter_db.php';

requireAuth();

$base = APP_BASE_PATH;
$nlDb = getNewsletterDb();

$campaignId = (int)($_GET['campaign_id'] ?? 0);
if (!$campaignId) {
    header('Location: ' . $base . '/newsletters/');
    exit;
}

// Campaign with aggregated stats
$stmt = $nlDb->prepare("
    SELECT c.*, n.name as newsletter_name, n.tracking_url,
        (SELECT COUNT(*) FROM email_queue WHERE campaign_id = c.id) as total_queued,
        (SELECT COUNT(*) FROM email_queue WHERE campaign_id = c.id AND status = 'sent') as sent_count,
        (SELECT COUNT(*) FROM email_queue WHERE campaign_id = c.id AND status = 'pending') as pending_count,
        (SELECT COUNT(*) FROM email_queue WHERE campaign_id = c.id AND status = 'failed') as failed_count,
        (SELECT COUNT(*) FROM email_queue WHERE campaign_id = c.id AND status = 'cancelled') as cancelled_count,
        (SELECT MIN(sent_at) FROM email_queue WHERE campaign_id = c.id AND status = 'sent') as first_sent_at,
        (SELECT MAX(sent_at) FROM email_queue WHERE campaign_id = c.id AND status = 'sent') as last_sent_at
    FROM email_campaigns c
    LEFT JOIN newsletters n ON c.newsletter_id = n.id
    WHERE c.id = ?
");
$stmt->execute([$campaignId]);
$campaign = $stmt->fetch();

if (!$campaign) {
    header('Location: ' . $base . '/newsletters/');
    exit;
}

// Progress calculation
$totalQueued = (int)$campaign['total_queued'];
$sentCount = (int)$campaign['sent_count'];
$failedCount = (int)$campaign['failed_count'];
$pendingCount = (int)$campaign['pending_count'];
$cancelledCount = (int)$campaign['cancelled_count'];

$sentPct = $totalQueued > 0 ? round(($sentCount / $totalQueued) * 100, 1) : 0;
$failedPct = $totalQueued > 0 ? round(($failedCount / $totalQueued) * 100, 1) : 0;
$pendingPct = $totalQueued > 0 ? round(($pendingCount / $totalQueued) * 100, 1) : 0;
$cancelledPct = $totalQueued > 0 ? round(($cancelledCount / $totalQueued) * 100, 1) : 0;

// Sending duration
$duration = null;
if ($campaign['first_sent_at'] && $campaign['last_sent_at']) {
    $start = strtotime($campaign['first_sent_at']);
    $end = strtotime($campaign['last_sent_at']);
    $diff = $end - $start;
    if ($diff < 60) {
        $duration = $diff . ' seconds';
    } elseif ($diff < 3600) {
        $duration = round($diff / 60) . ' minutes';
    } else {
        $duration = round($diff / 3600, 1) . ' hours';
    }
}

// Failed emails
$failedStmt = $nlDb->prepare("
    SELECT recipient_email, error_message, sent_at, attempts
    FROM email_queue
    WHERE campaign_id = ? AND status = 'failed'
    ORDER BY id
    LIMIT 50
");
$failedStmt->execute([$campaignId]);
$failedEmails = $failedStmt->fetchAll();

// Sent emails by hour (for activity timeline)
$hourlyStmt = $nlDb->prepare("
    SELECT strftime('%Y-%m-%d %H:00', sent_at) as hour, COUNT(*) as count
    FROM email_queue
    WHERE campaign_id = ? AND status = 'sent' AND sent_at IS NOT NULL
    GROUP BY hour
    ORDER BY hour
");
$hourlyStmt->execute([$campaignId]);
$hourlyData = $hourlyStmt->fetchAll();

// Status badge
$statusBg = match ($campaign['processing_status']) {
    'completed' => 'success',
    'processing' => 'info',
    'pending' => 'secondary',
    'paused' => 'warning',
    'failed', 'cancelled' => 'danger',
    default => 'secondary',
};

$page_title = 'Campaign: ' . htmlspecialchars($campaign['subject']);
include __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid mt-4">
    <div class="row justify-content-center">
        <div class="col-lg-10">

            <nav aria-label="breadcrumb" class="mb-3">
                <ol class="breadcrumb">
                    <li class="breadcrumb-item"><a href="<?= $base ?>/newsletters/">Emailer</a></li>
                    <li class="breadcrumb-item"><a href="<?= $base ?>/newsletters/newsletter_dashboard.php?newsletter_id=<?= (int)$campaign['newsletter_id'] ?>"><?= htmlspecialchars($campaign['newsletter_name'] ?? 'Newsletter') ?></a></li>
                    <li class="breadcrumb-item active">Campaign</li>
                </ol>
            </nav>

            <!-- Header -->
            <div class="bg-body-secondary-subtle p-4 rounded mb-4">
                <div class="d-flex justify-content-between align-items-start">
                    <div>
                        <h1 class="mb-1"><?= htmlspecialchars($campaign['subject']) ?></h1>
                        <p class="text-body-secondary mb-0">
                            <?= htmlspecialchars($campaign['newsletter_name'] ?? '') ?>
                            &middot; <?= $campaign['sent_at'] ? date('M j, Y g:i A', strtotime($campaign['sent_at'])) : '—' ?>
                            &middot; From: <?= htmlspecialchars($campaign['from_email']) ?>
                        </p>
                    </div>
                    <div class="d-flex gap-2 align-items-center">
                        <span class="badge bg-<?= $statusBg ?>-subtle text-<?= $statusBg ?>-emphasis fs-6"><?= ucfirst($campaign['processing_status']) ?></span>
                        <?php if (in_array($campaign['processing_status'], ['pending', 'processing', 'paused'], true)) : ?>
                            <a href="<?= $base ?>/newsletters/campaign_monitor.php?campaign_id=<?= $campaignId ?>" class="btn btn-sm btn-outline-primary">
                                <i class="bi bi-play-circle me-1" aria-hidden="true"></i> Monitor
                            </a>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Delivery Stats Cards -->
            <div class="row g-3 mb-4">
                <div class="col-md-3">
                    <div class="card h-100 border-success">
                        <div class="card-body text-center">
                            <div class="fs-2 fw-bold text-success-emphasis"><?= number_format($sentCount) ?></div>
                            <div class="small text-body-secondary">Sent</div>
                        </div>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="card h-100">
                        <div class="card-body text-center">
                            <div class="fs-2 fw-bold text-warning-emphasis"><?= number_format($pendingCount) ?></div>
                            <div class="small text-body-secondary">Pending</div>
                        </div>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="card h-100 <?= $failedCount > 0 ? 'border-danger' : '' ?>">
                        <div class="card-body text-center">
                            <div class="fs-2 fw-bold text-danger-emphasis"><?= number_format($failedCount) ?></div>
                            <div class="small text-body-secondary">Failed</div>
                        </div>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="card h-100">
                        <div class="card-body text-center">
                            <div class="fs-2 fw-bold"><?= number_format($totalQueued) ?></div>
                            <div class="small text-body-secondary">Total Queued</div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Progress Bar -->
            <?php if ($totalQueued > 0) : ?>
            <div class="card mb-4">
                <div class="card-header"><h2 class="h6 mb-0">Delivery Progress</h2></div>
                <div class="card-body">
                    <div class="progress mb-2" style="height: 28px;" role="progressbar" aria-label="Delivery progress">
                        <?php if ($sentPct > 0) : ?>
                        <div class="progress-bar bg-success" style="width: <?= $sentPct ?>%">
                            <?= $sentPct > 5 ? $sentPct . '% sent' : '' ?>
                        </div>
                        <?php endif; ?>
                        <?php if ($failedPct > 0) : ?>
                        <div class="progress-bar bg-danger" style="width: <?= $failedPct ?>%">
                            <?= $failedPct > 5 ? $failedPct . '% failed' : '' ?>
                        </div>
                        <?php endif; ?>
                        <?php if ($pendingPct > 0) : ?>
                        <div class="progress-bar bg-warning-subtle text-warning-emphasis" style="width: <?= $pendingPct ?>%">
                            <?= $pendingPct > 5 ? $pendingPct . '% pending' : '' ?>
                        </div>
                        <?php endif; ?>
                        <?php if ($cancelledPct > 0) : ?>
                        <div class="progress-bar bg-secondary-subtle text-body-secondary" style="width: <?= $cancelledPct ?>%">
                            <?= $cancelledPct > 5 ? 'cancelled' : '' ?>
                        </div>
                        <?php endif; ?>
                    </div>
                    <div class="text-center small text-body-secondary">
                        <?= number_format($sentCount) ?> sent
                        / <?= number_format($pendingCount) ?> pending
                        / <?= number_format($failedCount) ?> failed
                        / <?= number_format($totalQueued) ?> total
                        <?php if ($duration) : ?>
                            &middot; Duration: <?= htmlspecialchars($duration) ?>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <div class="row g-4 mb-4">
                <!-- Campaign Info -->
                <div class="col-md-6">
                    <div class="card h-100">
                        <div class="card-header"><h2 class="h6 mb-0">Campaign Details</h2></div>
                        <div class="card-body">
                            <dl class="row mb-0">
                                <dt class="col-sm-4">Newsletter</dt>
                                <dd class="col-sm-8"><?= htmlspecialchars($campaign['newsletter_name'] ?? '—') ?></dd>

                                <dt class="col-sm-4">Subject</dt>
                                <dd class="col-sm-8"><?= htmlspecialchars($campaign['subject']) ?></dd>

                                <dt class="col-sm-4">From</dt>
                                <dd class="col-sm-8"><?= htmlspecialchars($campaign['from_email']) ?></dd>

                                <dt class="col-sm-4">Created</dt>
                                <dd class="col-sm-8"><?= $campaign['created_at'] ? date('M j, Y g:i A', strtotime($campaign['created_at'])) : '—' ?></dd>

                                <dt class="col-sm-4">Completed</dt>
                                <dd class="col-sm-8"><?= $campaign['completed_at'] ? date('M j, Y g:i A', strtotime($campaign['completed_at'])) : '—' ?></dd>

                                <?php if ($campaign['attachment_filename']) : ?>
                                <dt class="col-sm-4">Attachment</dt>
                                <dd class="col-sm-8"><i class="bi bi-paperclip me-1" aria-hidden="true"></i><?= htmlspecialchars($campaign['attachment_filename']) ?></dd>
                                <?php endif; ?>
                            </dl>
                        </div>
                    </div>
                </div>

                <!-- Sending Timeline -->
                <div class="col-md-6">
                    <div class="card h-100">
                        <div class="card-header"><h2 class="h6 mb-0">Sending Timeline</h2></div>
                        <div class="card-body p-0">
                            <?php if (empty($hourlyData)) : ?>
                                <div class="text-center text-body-secondary py-4">No send data recorded.</div>
                            <?php else : ?>
                            <div class="table-responsive">
                                <table class="table table-sm align-middle mb-0">
                                    <thead>
                                        <tr>
                                            <th class="ps-3">Time</th>
                                            <th class="text-end">Sent</th>
                                            <th style="width: 50%;"><span class="visually-hidden">Activity</span></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php
                                        $maxHourly = max(array_column($hourlyData, 'count'));
                                        foreach ($hourlyData as $h) :
                                            $barPct = $maxHourly > 0 ? ($h['count'] / $maxHourly) * 100 : 0;
                                            ?>
                                        <tr>
                                            <td class="ps-3 small text-nowrap"><?= date('M j, g A', strtotime($h['hour'])) ?></td>
                                            <td class="text-end"><?= $h['count'] ?></td>
                                            <td>
                                                <div class="progress" style="height: 16px;">
                                                    <div class="progress-bar bg-success-subtle" style="width: <?= $barPct ?>%" role="progressbar"></div>
                                                </div>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Failed Emails -->
            <?php if (!empty($failedEmails)) : ?>
            <div class="card mb-4 border-danger">
                <div class="card-header">
                    <h2 class="h6 mb-0 text-danger-emphasis">Failed Emails (<?= count($failedEmails) ?>)</h2>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead>
                                <tr>
                                    <th class="ps-3">Email</th>
                                    <th>Error</th>
                                    <th>Attempts</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($failedEmails as $f) : ?>
                                <tr>
                                    <td class="ps-3"><?= htmlspecialchars($f['recipient_email']) ?></td>
                                    <td class="small text-danger-emphasis"><?= htmlspecialchars($f['error_message'] ?? 'Unknown error') ?></td>
                                    <td><?= (int)$f['attempts'] ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if (count($failedEmails) >= 50) : ?>
                    <div class="card-footer small text-body-secondary">Showing first 50 failed emails.</div>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>

            <!-- Email Content Preview -->
            <div class="card mb-4">
                <div class="card-header"><h2 class="h6 mb-0">Email Content</h2></div>
                <div class="card-body">
                    <details>
                        <summary class="fw-semibold mb-2">HTML Preview</summary>
                        <div class="border rounded bg-white mt-2" style="max-height: 500px; overflow-y: auto;">
                            <iframe srcdoc="<?= htmlspecialchars($campaign['html_body']) ?>" style="width: 100%; height: 450px; border: none;" title="Email HTML preview"></iframe>
                        </div>
                    </details>

                    <details class="mt-3">
                        <summary class="fw-semibold mb-2">Plain Text Version</summary>
                        <pre class="bg-body-tertiary p-3 mt-2 rounded small"><?= htmlspecialchars($campaign['text_body'] ?? '') ?></pre>
                    </details>
                </div>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
