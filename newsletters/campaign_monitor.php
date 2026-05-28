<?php

/**
 * Campaign Monitor
 *
 * Browser-based progressive email sending with real-time status updates.
 * JavaScript is required here because emails are sent in batches from the
 * browser via fetch() calls to the API controller, with live progress
 * updates. This cannot be done with server-side rendering alone.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/newsletter_db.php';

requireAuth(1);

$base = APP_BASE_PATH;
$nlDb = getNewsletterDb();

$campaignId = (int)($_GET['campaign_id'] ?? 0);
$autoStart = isset($_GET['start']) && $_GET['start'] === '1';

if (!$campaignId) {
    header('Location: ' . $base . '/newsletters/');
    exit;
}

$stmt = $nlDb->prepare("
    SELECT c.*, n.name as newsletter_name,
        (SELECT COUNT(*) FROM email_queue WHERE campaign_id = c.id) as total_emails,
        (SELECT COUNT(*) FROM email_queue WHERE campaign_id = c.id AND status = 'sent') as sent_count,
        (SELECT COUNT(*) FROM email_queue WHERE campaign_id = c.id AND status = 'pending') as pending_count,
        (SELECT COUNT(*) FROM email_queue WHERE campaign_id = c.id AND status = 'failed') as failed_count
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

$progress = $campaign['total_emails'] > 0
    ? round(($campaign['sent_count'] + $campaign['failed_count']) / $campaign['total_emails'] * 100, 1)
    : 0;

$page_title = 'Campaign Monitor — ' . htmlspecialchars($campaign['subject']);
include __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid mt-4">
    <nav aria-label="breadcrumb">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= $base ?>/newsletters/">Newsletters</a></li>
            <li class="breadcrumb-item"><a href="<?= $base ?>/newsletters/newsletter_dashboard.php?newsletter_id=<?= $campaign['newsletter_id'] ?>"><?= htmlspecialchars($campaign['newsletter_name'] ?? 'Newsletter') ?></a></li>
            <li class="breadcrumb-item active">Campaign Monitor</li>
        </ol>
    </nav>

    <h1 class="h4 mb-1">Campaign Monitor</h1>
    <p class="text-body-secondary mb-4">
        <strong>Subject:</strong> <?= htmlspecialchars($campaign['subject']) ?>
    </p>

    <!-- Status -->
    <div class="d-flex align-items-center gap-3 mb-3">
        <span id="campaign-status" class="badge bg-secondary-subtle text-secondary-emphasis fs-6"><?= htmlspecialchars($campaign['processing_status']) ?></span>
        <span id="processing-indicator" class="text-body-secondary small" style="display: none;">Processing batch...</span>
    </div>

    <!-- Progress -->
    <div class="mb-4">
        <div class="progress mb-2" style="height: 24px;" role="progressbar"
             aria-label="Campaign progress" aria-valuenow="<?= $progress ?>" aria-valuemin="0" aria-valuemax="100">
            <div id="progress-bar" class="progress-bar progress-bar-striped" style="width: <?= $progress ?>%"></div>
        </div>
        <div class="text-body-secondary">
            <span id="progress-text"><?= $progress ?>%</span> complete
            &mdash; <span id="sent-display"><?= $campaign['sent_count'] ?></span> sent,
            <span id="pending-display"><?= $campaign['pending_count'] ?></span> remaining
            <?php if ($campaign['failed_count'] > 0) : ?>
                , <span id="failed-display" class="text-danger"><?= $campaign['failed_count'] ?> failed</span>
            <?php else : ?>
                <span id="failed-display"></span>
            <?php endif; ?>
        </div>
    </div>

    <!-- Stats -->
    <div class="row g-3 mb-4">
        <div class="col-3"><div class="card bg-body-tertiary-subtle"><div class="card-body text-center">
            <p class="h3 mb-0" id="stat-total"><?= $campaign['total_emails'] ?></p><p class="small text-body-secondary mb-0">Total</p>
        </div></div></div>
        <div class="col-3"><div class="card bg-success-subtle"><div class="card-body text-center">
            <p class="h3 mb-0" id="stat-sent"><?= $campaign['sent_count'] ?></p><p class="small text-body-secondary mb-0">Sent</p>
        </div></div></div>
        <div class="col-3"><div class="card bg-warning-subtle"><div class="card-body text-center">
            <p class="h3 mb-0" id="stat-pending"><?= $campaign['pending_count'] ?></p><p class="small text-body-secondary mb-0">Pending</p>
        </div></div></div>
        <div class="col-3"><div class="card bg-danger-subtle"><div class="card-body text-center">
            <p class="h3 mb-0" id="stat-failed"><?= $campaign['failed_count'] ?></p><p class="small text-body-secondary mb-0">Failed</p>
        </div></div></div>
    </div>

    <!-- Controls -->
    <div class="d-flex gap-2 mb-4" id="campaign-controls">
        <button id="btn-start" class="btn btn-success" style="display: none;"><i class="bi bi-play-fill"></i> Start Sending</button>
        <button id="btn-pause" class="btn btn-warning" style="display: none;"><i class="bi bi-pause-fill"></i> Pause</button>
        <button id="btn-resume" class="btn btn-success" style="display: none;"><i class="bi bi-play-fill"></i> Resume</button>
        <button id="btn-retry" class="btn btn-outline-warning" style="display: none;"><i class="bi bi-arrow-counterclockwise"></i> Retry Failed</button>
        <button id="btn-cancel" class="btn btn-outline-danger" style="display: none;"><i class="bi bi-x-lg"></i> Cancel</button>
        <button id="btn-refresh" class="btn btn-outline-secondary"><i class="bi bi-arrow-clockwise"></i> Refresh</button>
        <a href="<?= $base ?>/newsletters/campaign_view.php?campaign_id=<?= htmlspecialchars((string)(int)$campaignId) ?>" class="btn btn-outline-secondary">Campaign Details</a>
        <a href="<?= $base ?>/newsletters/newsletter_dashboard.php?newsletter_id=<?= $campaign['newsletter_id'] ?>" class="btn btn-outline-secondary">Back to Dashboard</a>
    </div>

    <!-- Activity Log -->
    <div class="card">
        <div class="card-header"><h2 class="h6 mb-0">Activity Log</h2></div>
        <div class="card-body p-0">
            <div id="activity-log" class="font-monospace small p-3 bg-body-tertiary" style="max-height: 300px; overflow-y: auto;" role="log" aria-live="polite">
                <div>Campaign initialized. <?= $campaign['total_emails'] ?> emails queued.</div>
            </div>
        </div>
    </div>
</div>

<!--
    JavaScript is required here for progressive browser-based email sending.
    The campaign monitor sends batches via fetch() to the API controller,
    polls for status updates, and provides pause/resume/cancel controls.
    This is an interactive real-time tool that cannot work without JS.
-->
<script>
(function () {
    // nosemgrep: php.lang.security.injection.echoed-request.echoed-request
    var campaignId = <?= json_encode((int)$campaignId) ?>;
    var autoStart = <?= $autoStart ? 'true' : 'false' ?>;
    var apiBase = '<?= $base ?>/newsletters/api/campaign_controller.php';
    var isProcessing = false;
    var batchInterval = null;
    var statusInterval = null;
    var currentStatus = '<?= $campaign['processing_status'] ?>';

    function addLog(msg, type) {
        var log = document.getElementById('activity-log');
        var entry = document.createElement('div');
        var time = new Date().toLocaleTimeString();
        entry.textContent = '[' + time + '] ' + msg;
        if (type === 'error') entry.style.color = 'var(--bs-danger)';
        if (type === 'success') entry.style.color = 'var(--bs-success)';
        log.insertBefore(entry, log.firstChild);
        while (log.children.length > 50) log.removeChild(log.lastChild);
    }

    function updateUI(data) {
        document.getElementById('stat-total').textContent = data.total || 0;
        document.getElementById('stat-sent').textContent = data.sent || 0;
        document.getElementById('stat-pending').textContent = data.pending || 0;
        document.getElementById('stat-failed').textContent = data.failed || 0;
        document.getElementById('sent-display').textContent = data.sent || 0;
        document.getElementById('pending-display').textContent = data.pending || 0;

        var failedEl = document.getElementById('failed-display');
        if (data.failed > 0) {
            failedEl.textContent = ', ' + data.failed + ' failed';
            failedEl.className = 'text-danger';
        } else {
            failedEl.textContent = '';
        }

        var pct = data.progress || 0;
        document.getElementById('progress-bar').style.width = pct + '%';
        document.getElementById('progress-text').textContent = pct.toFixed(1) + '%';

        var statusEl = document.getElementById('campaign-status');
        statusEl.textContent = data.status || 'unknown';
        var bgMap = { completed: 'success', processing: 'info', paused: 'warning', failed: 'danger', pending: 'secondary', cancelled: 'secondary' };
        var bg = bgMap[data.status] || 'secondary';
        statusEl.className = 'badge bg-' + bg + '-subtle text-' + bg + '-emphasis fs-6';

        var btnStart = document.getElementById('btn-start');
        var btnPause = document.getElementById('btn-pause');
        var btnResume = document.getElementById('btn-resume');
        var btnCancel = document.getElementById('btn-cancel');
        btnStart.style.display = 'none';
        btnPause.style.display = 'none';
        btnResume.style.display = 'none';
        btnCancel.style.display = 'none';

        var btnRetry = document.getElementById('btn-retry');
        btnRetry.style.display = 'none';

        if (data.status === 'pending') { btnStart.style.display = ''; btnCancel.style.display = ''; }
        else if (data.status === 'processing') { btnPause.style.display = ''; btnCancel.style.display = ''; }
        else if (data.status === 'paused') { btnResume.style.display = ''; btnCancel.style.display = ''; }

        if (data.failed > 0) { btnRetry.style.display = ''; }

        currentStatus = data.status;
    }

    function fetchStatus() {
        return fetch(apiBase + '?action=get_status&campaign_id=' + campaignId)
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (data.error) { addLog('Error: ' + data.error, 'error'); return data; }
                updateUI(data);
                if (data.status === 'completed' || data.status === 'cancelled') {
                    stopProcessing();
                    if (data.status === 'completed') addLog('Campaign completed.', 'success');
                }
                return data;
            })
            .catch(function (e) { addLog('Status fetch error: ' + e.message, 'error'); });
    }

    function sendBatch() {
        if (isProcessing) return;
        isProcessing = true;
        document.getElementById('processing-indicator').style.display = '';

        fetchWithCSRF(apiBase, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: 'action=send_batch&campaign_id=' + encodeURIComponent(campaignId)
        })
            .then(function (r) {
                if (!r.ok) addLog('Server error: HTTP ' + r.status, 'error');
                return r.json();
            })
            .then(function (data) {
                if (data.error) {
                    addLog('Error: ' + data.error, 'error');
                    stopProcessing();
                    return;
                }
                if (data.processed > 0) addLog('Batch: ' + data.processed + ' sent', 'success');
                if (data.failed > 0) addLog('Batch: ' + data.failed + ' failed', 'error');
                if (data.errors) data.errors.forEach(function (e) { addLog(e, 'error'); });
                fetchStatus();
                if (data.status === 'completed' || data.status === 'paused') stopProcessing();
            })
            .catch(function (e) { addLog('Batch error: ' + e.message, 'error'); stopProcessing(); })
            .finally(function () {
                isProcessing = false;
                document.getElementById('processing-indicator').style.display = 'none';
            });
    }

    function startProcessing() {
        addLog('Starting...', 'info');
        sendBatch();
        batchInterval = setInterval(sendBatch, 60000);
        statusInterval = setInterval(fetchStatus, 5000);
    }

    function stopProcessing() {
        if (batchInterval) { clearInterval(batchInterval); batchInterval = null; }
        if (statusInterval) { clearInterval(statusInterval); statusInterval = null; }
        document.getElementById('processing-indicator').style.display = 'none';
    }

    document.getElementById('btn-start').addEventListener('click', function () {
        fetchWithCSRF(apiBase, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: 'action=resume&campaign_id=' + encodeURIComponent(campaignId)
        }).then(function () { startProcessing(); });
    });
    document.getElementById('btn-pause').addEventListener('click', function () {
        fetchWithCSRF(apiBase, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: 'action=pause&campaign_id=' + encodeURIComponent(campaignId)
        }).then(function () { stopProcessing(); addLog('Paused', 'info'); fetchStatus(); });
    });
    document.getElementById('btn-resume').addEventListener('click', function () {
        fetchWithCSRF(apiBase, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: 'action=resume&campaign_id=' + encodeURIComponent(campaignId)
        }).then(function () { startProcessing(); });
    });
    document.getElementById('btn-cancel').addEventListener('click', function () {
        if (!confirm('Cancel this campaign? Unsent emails will not be sent.')) return;
        fetchWithCSRF(apiBase, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: 'action=cancel&campaign_id=' + encodeURIComponent(campaignId)
        }).then(function () { stopProcessing(); addLog('Cancelled', 'info'); fetchStatus(); });
    });
    document.getElementById('btn-retry').addEventListener('click', function () {
        addLog('Retrying failed emails...', 'info');
        fetchWithCSRF(apiBase, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: 'action=retry_failed&campaign_id=' + encodeURIComponent(campaignId)
        })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (data.reset > 0) {
                    addLog(data.reset + ' failed emails reset to pending.', 'success');
                    fetchStatus();
                    startProcessing();
                } else {
                    addLog('No failed emails to retry.', 'info');
                }
            })
            .catch(function (e) { addLog('Retry error: ' + e.message, 'error'); });
    });
    document.getElementById('btn-refresh').addEventListener('click', function () { fetchStatus(); });

    // Initialize
    fetchStatus().then(function (data) {
        if (!data) return;
        if (autoStart && data.status === 'pending') startProcessing();
        else if (data.status === 'processing') startProcessing();
    });
})();
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
