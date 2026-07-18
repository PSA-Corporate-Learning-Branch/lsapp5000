<?php

/**
 * Newsletter/One-off Email Dashboard
 * Overview of list health, subscriber lookup, recent campaigns, and audit activity.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/newsletter_db.php';

requireAuth(1);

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

$isOneOff = ($newsletter['type'] ?? 'newsletter') === 'one-off';

// Handle CSV export (keep existing functionality)
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $exportStatus = $_GET['status'] ?? 'active';
    $exportSearch = $_GET['search'] ?? '';

    $allowedStatuses = ['active', 'unsubscribed', 'all'];
    if (!in_array($exportStatus, $allowedStatuses, true)) {
        $exportStatus = 'active';
    }
    if (!empty($exportSearch)) {
        $exportSearch = preg_replace('/[^a-zA-Z0-9@._\-+]/', '', substr($exportSearch, 0, 100));
        $exportSearch = str_replace(['%', '_'], ['\\%', '\\_'], $exportSearch);
    }

    $q = "SELECT email, status, created_at, updated_at, last_audited_at, audit_flag FROM subscriptions WHERE newsletter_id = :nid";
    $p = [':nid' => $newsletterId];
    if ($exportStatus !== 'all') {
        $q .= " AND status = :status";
        $p[':status'] = $exportStatus;
    }
    if ($exportSearch) {
        $q .= " AND email LIKE :search ESCAPE '\\'";
        $p[':search'] = "%$exportSearch%";
    }
    $q .= " ORDER BY created_at DESC";

    $rows = $nlDb->prepare($q);
    $rows->execute($p);

    $filename = preg_replace('/[^a-z0-9]/i', '_', $newsletter['name']) . '_subscribers_' . date('Y-m-d') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');

    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, ['Email', 'Status', 'Subscribed Date', 'Last Updated', 'Last Audited', 'Audit Flag'], ',', '"', '');
    while ($row = $rows->fetch()) {
        fputcsv($out, csvSafeRow([$row['email'], $row['status'], $row['created_at'], $row['updated_at'], $row['last_audited_at'] ?? '', $row['audit_flag'] ?? '']), ',', '"', '');
    }
    fclose($out);
    exit;
}

$message = '';
$messageType = '';

// Pick up flash message
$flash = getFlash();
if ($flash) {
    $message = $flash['message'];
    $messageType = $flash['type'];
}

// Handle POST actions (add, unsubscribe, delete)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();

    $action = $_POST['action'] ?? '';
    $email = strtolower(trim($_POST['email'] ?? ''));
    $now = date('Y-m-d H:i:s');

    try {
        if (empty($email)) {
            throw new Exception('Email address is required.');
        }

        if ($action === 'add_subscriber') {
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new Exception('Invalid email address format.');
            }

            $check = $nlDb->prepare("SELECT status FROM subscriptions WHERE email = ? AND newsletter_id = ?");
            $check->execute([$email, $newsletterId]);
            $existing = $check->fetch();

            if ($existing && $existing['status'] === 'active') {
                throw new Exception('Email is already subscribed.');
            } elseif ($existing) {
                $nlDb->prepare("UPDATE subscriptions SET status = 'active', confirmed_at = ?, reconfirm_stage = 0, reconfirm_token = NULL, reconfirm_token_created_at = NULL, updated_at = ? WHERE email = ? AND newsletter_id = ?")
                    ->execute([$now, $now, $email, $newsletterId]);
                $message = 'Email reactivated.';
            } else {
                $nlDb->prepare("INSERT INTO subscriptions (email, status, source, newsletter_id, confirmed_at, created_at, updated_at) VALUES (?, 'active', 'manual', ?, ?, ?, ?)")
                    ->execute([$email, $newsletterId, $now, $now, $now]);
                $message = 'Subscriber added.';
            }

            $nlDb->prepare("INSERT INTO subscription_history (email, newsletter_id, action, timestamp, submission_id, raw_data) VALUES (?, ?, 'subscribe', ?, 'manual-web-ui', ?)")
                ->execute([$email, $newsletterId, $now, json_encode(['source' => 'manual', 'user' => getAuthenticatedUser()])]);
            $messageType = 'success';
        } elseif ($action === 'unsubscribe') {
            $nlDb->prepare("UPDATE subscriptions SET status = 'unsubscribed', updated_at = ? WHERE email = ? AND newsletter_id = ?")
                ->execute([$now, $email, $newsletterId]);
            $nlDb->prepare("INSERT INTO subscription_history (email, newsletter_id, action, timestamp, submission_id, raw_data) VALUES (?, ?, 'unsubscribe', ?, 'manual-web-ui', ?)")
                ->execute([$email, $newsletterId, $now, json_encode(['source' => 'manual', 'user' => getAuthenticatedUser()])]);
            $message = 'Email unsubscribed.';
            $messageType = 'success';
        } elseif ($action === 'delete' && isAdmin()) {
            $nlDb->prepare("INSERT INTO subscription_history (email, newsletter_id, action, timestamp, submission_id, raw_data) VALUES (?, ?, 'deleted', ?, 'admin-delete', ?)")
                ->execute([$email, $newsletterId, $now, json_encode(['admin' => getAuthenticatedUser()])]);
            $nlDb->prepare("DELETE FROM subscriptions WHERE email = ? AND newsletter_id = ?")
                ->execute([$email, $newsletterId]);
            $message = 'Subscriber permanently deleted.';
            $messageType = 'success';
        }
    } catch (Exception $e) {
        $message = $e->getMessage();
        $messageType = 'danger';
    }
}

// ----- Dashboard Data -----

// Stats
$statsStmt = $nlDb->prepare("SELECT status, COUNT(*) as count FROM subscriptions WHERE newsletter_id = ? GROUP BY status");
$statsStmt->execute([$newsletterId]);
$stats = [];
$totalCount = 0;
while ($row = $statsStmt->fetch()) {
    $stats[$row['status']] = $row['count'];
    $totalCount += $row['count'];
}

// Email lookup
$searchQuery = trim($_GET['search'] ?? '');
$lookupResult = null;
if ($searchQuery !== '') {
    $sanitizedSearch = preg_replace('/[^a-zA-Z0-9@._\-+]/', '', substr($searchQuery, 0, 100));
    $sanitizedSearch = str_replace(['%', '_'], ['\\%', '\\_'], $sanitizedSearch);
    $lookupStmt = $nlDb->prepare("
        SELECT email, status, created_at, updated_at, last_audited_at, audit_flag, confirmed_at, reconfirm_stage
        FROM subscriptions
        WHERE newsletter_id = ? AND email LIKE ? ESCAPE '\\'
        ORDER BY email
        LIMIT 10
    ");
    $lookupStmt->execute([$newsletterId, "%$sanitizedSearch%"]);
    $lookupResult = $lookupStmt->fetchAll();
}

// Subscriber history by month (last 12 months for the health chart)
$historyStmt = $nlDb->prepare("
    SELECT
        strftime('%Y-%m', timestamp) as month,
        action,
        COUNT(*) as count
    FROM subscription_history
    WHERE newsletter_id = ?
      AND timestamp >= date('now', '-12 months')
    GROUP BY month, action
    ORDER BY month
");
$historyStmt->execute([$newsletterId]);
$historyRaw = $historyStmt->fetchAll();

// Build monthly data
$months = [];
foreach ($historyRaw as $row) {
    $months[$row['month']][$row['action']] = (int)$row['count'];
}

// Reconfirmation stats
$reconfirmStmt = $nlDb->prepare("
    SELECT reconfirm_stage, COUNT(*) as count
    FROM subscriptions
    WHERE newsletter_id = ? AND status = 'active' AND reconfirm_stage > 0
    GROUP BY reconfirm_stage
");
$reconfirmStmt->execute([$newsletterId]);
$reconfirmCounts = [];
while ($row = $reconfirmStmt->fetch()) {
    $reconfirmCounts[(int) $row['reconfirm_stage']] = (int) $row['count'];
}
$pendingReconfirm = array_sum($reconfirmCounts);

// Recent audit removals
$auditRemovalsStmt = $nlDb->prepare("
    SELECT sh.email, sh.timestamp, sh.raw_data
    FROM subscription_history sh
    WHERE sh.newsletter_id = ?
      AND sh.submission_id = 'email-audit'
    ORDER BY sh.timestamp DESC
    LIMIT 15
");
$auditRemovalsStmt->execute([$newsletterId]);
$auditRemovals = $auditRemovalsStmt->fetchAll();

// Recent campaigns
$campaignsStmt = $nlDb->prepare("
    SELECT c.*,
        (SELECT COUNT(*) FROM email_queue WHERE campaign_id = c.id AND status = 'sent') as sent_count,
        (SELECT COUNT(*) FROM email_queue WHERE campaign_id = c.id AND status = 'pending') as pending_count,
        (SELECT COUNT(*) FROM email_queue WHERE campaign_id = c.id AND status = 'failed') as failed_count
    FROM email_campaigns c
    WHERE c.newsletter_id = ?
    ORDER BY c.created_at DESC
    LIMIT 10
");
$campaignsStmt->execute([$newsletterId]);
$recentCampaigns = $campaignsStmt->fetchAll();

// Last sync
$syncStmt = $nlDb->prepare("SELECT created_at, records_processed FROM last_sync WHERE newsletter_id = ? AND sync_type = 'submissions' ORDER BY created_at DESC LIMIT 1");
$syncStmt->execute([$newsletterId]);
$lastSync = $syncStmt->fetch();

$recipientLabel = $isOneOff ? 'Recipients' : 'Subscribers';
$page_title = htmlspecialchars($newsletter['name']);
include __DIR__ . '/../includes/header.php';
?>
    <div class="container-fluid">
        <div class="row">
            <!-- Sidebar -->
            <div class="col-md-3 bg-body-tertiary border-end p-4" style="min-height: 100vh;">

                <!-- Actions (top-of-sidebar, matching course.php — #60) -->
                <?php if (isAdmin()) : ?>
                <div class="d-grid gap-2 mb-3" data-pf-anchor="newsletter-actions">
                    <a href="<?= $base ?>/newsletters/newsletter_edit.php?id=<?= $newsletterId ?>" class="btn btn-outline-primary">
                        <i class="bi bi-pencil me-1" aria-hidden="true"></i> Edit Newsletter
                    </a>
                </div>
                <?php endif; ?>

                <!-- Lookup -->
                <h2 class="h5 mb-3">Lookup Email</h2>
                <form method="get" class="mb-4">
                    <input type="hidden" name="newsletter_id" value="<?= $newsletterId ?>">
                    <div class="input-group">
                        <label for="search" class="visually-hidden">Search email</label>
                        <input type="search" class="form-control form-control-sm" id="search" name="search"
                               value="<?= htmlspecialchars($searchQuery) ?>" placeholder="Search email...">
                        <button type="submit" class="btn btn-sm btn-outline-primary" aria-label="Search">
                            <i class="bi bi-search" aria-hidden="true"></i>
                        </button>
                    </div>
                </form>

                <?php if ($lookupResult !== null) : ?>
                <div class="mb-4">
                    <?php if (empty($lookupResult)) : ?>
                        <p class="small text-body-secondary">No matches for "<?= htmlspecialchars($searchQuery) ?>"</p>
                    <?php else : ?>
                        <?php foreach ($lookupResult as $sub) : ?>
                        <div class="border-bottom pb-2 mb-2">
                            <div class="small fw-semibold"><?= htmlspecialchars($sub['email']) ?></div>
                            <div class="small">
                                <span class="badge bg-<?= $sub['status'] === 'active' ? 'success' : 'secondary' ?>-subtle text-<?= $sub['status'] === 'active' ? 'success' : 'secondary' ?>-emphasis"><?= ucfirst($sub['status']) ?></span>
                                <?php if ($sub['audit_flag'] ?? null) : ?>
                                    <?php
                                    $flagLabel = match ($sub['audit_flag']) {
                                        'not_found' => 'Not found',
                                        'I' => 'Inactive', 'T' => 'Terminated',
                                        'D' => 'Deceased', 'R' => 'Retired',
                                        'L' => 'Leave', 'S' => 'Suspended',
                                        default => $sub['audit_flag'],
                                    };
    ?>
                                    <span class="badge bg-warning-subtle text-warning-emphasis"><?= htmlspecialchars($flagLabel) ?></span>
                                <?php endif; ?>
                                <?php if (($sub['reconfirm_stage'] ?? 0) > 0) : ?>
                                    <span class="badge bg-<?= (int) $sub['reconfirm_stage'] === 2 ? 'warning' : 'info' ?>-subtle text-<?= (int) $sub['reconfirm_stage'] === 2 ? 'warning' : 'info' ?>-emphasis"><?= (int) $sub['reconfirm_stage'] === 1 ? 'Reconfirm: Asked' : 'Reconfirm: Final Warning' ?></span>
                                <?php endif; ?>
                                <span class="text-body-secondary">since <?= date('M j, Y', strtotime($sub['created_at'])) ?></span>
                            </div>
                            <div class="mt-1">
                                <?php if ($sub['status'] === 'active') : ?>
                                    <form method="post" class="d-inline">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="unsubscribe">
                                        <input type="hidden" name="email" value="<?= htmlspecialchars($sub['email']) ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-secondary py-0 px-2">Remove</button>
                                    </form>
                                <?php else : ?>
                                    <form method="post" class="d-inline">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="add_subscriber">
                                        <input type="hidden" name="email" value="<?= htmlspecialchars($sub['email']) ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-primary py-0 px-2">Reactivate</button>
                                    </form>
                                <?php endif; ?>
                                <?php if (isAdmin()) : ?>
                                    <form method="post" class="d-inline ms-1">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="email" value="<?= htmlspecialchars($sub['email']) ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-1" aria-label="Delete"><i class="bi bi-trash"></i></button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
                <?php endif; ?>

                <hr>

                <!-- Add subscriber -->
                <h2 class="h6 mb-3">Add <?= $isOneOff ? 'Recipient' : 'Subscriber' ?></h2>
                <form method="post" class="mb-3">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="add_subscriber">
                    <div class="input-group mb-2">
                        <label for="add-email" class="visually-hidden">Email</label>
                        <input type="email" id="add-email" name="email" class="form-control form-control-sm" placeholder="email@example.com" required>
                        <button type="submit" class="btn btn-sm btn-primary">Add</button>
                    </div>
                </form>

                <div class="d-grid gap-2">
                    <a href="<?= $base ?>/newsletters/import_csv.php?newsletter_id=<?= $newsletterId ?>" class="btn btn-outline-success btn-sm">
                        <i class="bi bi-upload me-1" aria-hidden="true"></i> Import CSV
                    </a>
                    <a href="?newsletter_id=<?= $newsletterId ?>&amp;export=csv&amp;status=active"
                       class="btn btn-outline-secondary btn-sm">
                        <i class="bi bi-download me-1" aria-hidden="true"></i> Export Active (CSV)
                    </a>
                </div>
            </div>

            <!-- Main Content -->
            <div class="col-md-9 p-4">
                <div class="bg-body-secondary-subtle p-4 mb-4 rounded">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <nav aria-label="breadcrumb" class="mb-1">
                                <ol class="breadcrumb mb-0 small">
                                    <li class="breadcrumb-item"><a href="<?= $base ?>/newsletters/">Emailer</a></li>
                                    <li class="breadcrumb-item active"><?= htmlspecialchars($newsletter['name']) ?></li>
                                </ol>
                            </nav>
                            <h1 class="mb-1"><?= htmlspecialchars($newsletter['name']) ?></h1>
                            <p class="text-body-secondary mb-0">
                                <?= $recipientLabel ?>
                                <?php if (!$isOneOff && $lastSync) : ?>
                                    &middot; Last sync: <?= date('M j H:i', strtotime($lastSync['created_at'])) ?>
                                <?php endif; ?>
                            </p>
                        </div>
                        <div class="d-flex gap-2">
                            <?php if (!$isOneOff && !empty($newsletter['form_id'])) : ?>
                                <a href="<?= $base ?>/newsletters/sync_subscriptions.php?newsletter_id=<?= $newsletterId ?>" class="btn btn-sm btn-outline-primary"><i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i> Sync</a>
                            <?php endif; ?>
                            <a href="<?= $base ?>/newsletters/send_newsletter.php?newsletter_id=<?= $newsletterId ?>" class="btn btn-sm btn-primary"><i class="bi bi-envelope me-1" aria-hidden="true"></i> <?= $isOneOff ? 'Compose & Send' : 'Send' ?></a>
                        </div>
                    </div>
                </div>

                <?php if ($message) : ?>
                    <div class="alert alert-<?= htmlspecialchars($messageType) ?>" role="alert">
                        <?= htmlspecialchars($message) ?>
                    </div>
                <?php endif; ?>

                <!-- Summary Cards -->
                <div class="row g-3 mb-4">
                    <div class="col-md-3">
                        <div class="card h-100">
                            <div class="card-body text-center">
                                <div class="fs-2 fw-bold text-success-emphasis"><?= number_format($stats['active'] ?? 0) ?></div>
                                <div class="small text-body-secondary">Active <?= $recipientLabel ?></div>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="card h-100">
                            <div class="card-body text-center">
                                <div class="fs-2 fw-bold text-body-secondary"><?= number_format($stats['unsubscribed'] ?? 0) ?></div>
                                <div class="small text-body-secondary">Unsubscribed</div>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="card h-100">
                            <div class="card-body text-center">
                                <div class="fs-2 fw-bold"><?= number_format($totalCount) ?></div>
                                <div class="small text-body-secondary">Total All Time</div>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="card h-100">
                            <div class="card-body text-center">
                                <div class="fs-2 fw-bold"><?= count($recentCampaigns) ?></div>
                                <div class="small text-body-secondary">Campaigns Sent</div>
                            </div>
                        </div>
                    </div>
                    <?php if (!$isOneOff && $pendingReconfirm > 0) : ?>
                    <div class="col-md-3">
                        <div class="card h-100 border-warning">
                            <div class="card-body text-center">
                                <div class="fs-2 fw-bold text-warning-emphasis"><?= number_format($pendingReconfirm) ?></div>
                                <div class="small text-body-secondary">Pending Reconfirmation</div>
                                <?php if (!empty($reconfirmCounts[1])) : ?>
                                    <div class="small text-body-secondary"><?= $reconfirmCounts[1] ?> asked</div>
                                <?php endif; ?>
                                <?php if (!empty($reconfirmCounts[2])) : ?>
                                    <div class="small text-warning-emphasis"><?= $reconfirmCounts[2] ?> final warning</div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>

                <!-- List Health & Audit Removals -->
                <div class="row g-3 mb-4">
                    <!-- Subscriber Activity (last 12 months) -->
                    <div class="col-md-7">
                        <div class="card h-100">
                            <div class="card-header">
                                <h2 class="h6 mb-0">List Activity (Last 12 Months)</h2>
                            </div>
                            <div class="card-body p-0">
                                <?php if (empty($months)) : ?>
                                    <div class="text-center text-body-secondary py-4">No subscription activity recorded yet.</div>
                                <?php else : ?>
                                <div class="table-responsive">
                                    <table class="table table-sm align-middle mb-0">
                                        <thead>
                                            <tr>
                                                <th class="ps-3">Month</th>
                                                <th class="text-end text-success-emphasis">Subscribed</th>
                                                <th class="text-end text-danger-emphasis">Removed</th>
                                                <th class="text-end pe-3">Net</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach (array_reverse($months, true) as $month => $actions) :
                                                $subs = $actions['subscribe'] ?? 0;
                                                $unsubs = ($actions['unsubscribe'] ?? 0) + ($actions['deleted'] ?? 0);
                                                $net = $subs - $unsubs;
                                                $netClass = $net > 0 ? 'text-success-emphasis' : ($net < 0 ? 'text-danger-emphasis' : 'text-body-secondary');
                                                ?>
                                            <tr>
                                                <td class="ps-3"><?= htmlspecialchars($month) ?></td>
                                                <td class="text-end"><span class="text-success-emphasis">+<?= $subs ?></span></td>
                                                <td class="text-end"><span class="text-danger-emphasis"><?= $unsubs > 0 ? "-$unsubs" : '0' ?></span></td>
                                                <td class="text-end pe-3 fw-semibold <?= $netClass ?>"><?= $net > 0 ? "+$net" : $net ?></td>
                                            </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <!-- Audit Removals -->
                    <div class="col-md-5">
                        <div class="card h-100">
                            <div class="card-header">
                                <h2 class="h6 mb-0">Recent Audit Removals</h2>
                            </div>
                            <div class="card-body p-0">
                                <?php if (empty($auditRemovals)) : ?>
                                    <div class="text-center text-body-secondary py-4">No audit removals recorded.</div>
                                <?php else : ?>
                                <ul class="list-group list-group-flush">
                                    <?php foreach ($auditRemovals as $removal) :
                                        $rawData = json_decode($removal['raw_data'] ?? '{}', true);
                                        $reason = $rawData['reason'] ?? '';
                                        ?>
                                    <li class="list-group-item px-3 py-2">
                                        <div class="small fw-semibold"><?= htmlspecialchars($removal['email']) ?></div>
                                        <div class="small text-body-secondary">
                                            <?= date('M j, Y', strtotime($removal['timestamp'])) ?>
                                            <?php if ($reason) : ?>
                                                &middot; <span class="text-danger-emphasis"><?= htmlspecialchars($reason) ?></span>
                                            <?php endif; ?>
                                        </div>
                                    </li>
                                    <?php endforeach; ?>
                                </ul>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Recent Campaigns -->
                <?php if (!empty($recentCampaigns)) : ?>
                <div class="card">
                    <div class="card-header"><h2 class="h6 mb-0"><?= $isOneOff ? 'Send History' : 'Recent Campaigns' ?></h2></div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-hover mb-0">
                                <thead>
                                    <tr>
                                        <th scope="col" class="ps-3">Subject</th>
                                        <th scope="col">Status</th>
                                        <th scope="col">Recipients</th>
                                        <th scope="col">Sent</th>
                                        <th scope="col">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($recentCampaigns as $c) :
                                        $pStatus = $c['processing_status'] ?? $c['status'];
                                        $bg = match ($pStatus) {
                                            'completed', 'sent' => 'success',
                                            'failed' => 'danger',
                                            'paused' => 'warning',
                                            default => 'secondary',
                                        };
    ?>
                                    <tr>
                                        <td class="ps-3"><strong><?= htmlspecialchars($c['subject']) ?></strong></td>
                                        <td>
                                            <span class="badge bg-<?= $bg ?>-subtle text-<?= $bg ?>-emphasis"><?= ucfirst($pStatus) ?></span>
                                            <?php if ($c['failed_count'] > 0) : ?>
                                                <span class="badge bg-danger"><?= $c['failed_count'] ?> failed</span>
                                            <?php endif; ?>
                                        </td>
                                        <td><?= $c['sent_to_count'] ?></td>
                                        <td>
                                            <?php if ($c['sent_at']) : ?>
                                                <?= date('M j, Y', strtotime($c['sent_at'])) ?>
                                            <?php elseif ($pStatus === 'scheduled' && $c['scheduled_for']) : ?>
                                                <i class="bi bi-clock me-1" aria-hidden="true"></i><?= date('M j, g:ia', strtotime($c['scheduled_for'])) ?>
                                            <?php else : ?>
                                                —
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if (in_array($pStatus, ['pending', 'processing', 'paused'], true)) : ?>
                                            <a href="<?= $base ?>/newsletters/campaign_monitor.php?campaign_id=<?= $c['id'] ?>" class="btn btn-sm btn-outline-primary">Monitor</a>
                                            <?php else : ?>
                                            <a href="<?= $base ?>/newsletters/campaign_view.php?campaign_id=<?= $c['id'] ?>" class="btn btn-sm btn-outline-primary">Details</a>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
