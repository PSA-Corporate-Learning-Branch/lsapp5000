<?php

/**
 * Newsletter Subscription Dashboard
 * View subscribers, manage subscriptions, and export data.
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

$isOneOff = ($newsletter['type'] ?? 'newsletter') === 'one-off';

// Handle CSV export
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

    $q = "SELECT email, status, created_at, updated_at FROM subscriptions WHERE newsletter_id = :nid";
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
    fputcsv($out, ['Email', 'Status', 'Subscribed Date', 'Last Updated'], ',', '"', '');
    while ($row = $rows->fetch()) {
        fputcsv($out, [$row['email'], $row['status'], $row['created_at'], $row['updated_at']], ',', '"', '');
    }
    fclose($out);
    exit;
}

$message = '';
$messageType = '';

// Handle POST actions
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
                $nlDb->prepare("UPDATE subscriptions SET status = 'active', updated_at = ? WHERE email = ? AND newsletter_id = ?")
                    ->execute([$now, $email, $newsletterId]);
                $message = 'Email reactivated.';
            } else {
                $nlDb->prepare("INSERT INTO subscriptions (email, status, source, newsletter_id, created_at, updated_at) VALUES (?, 'active', 'manual', ?, ?, ?)")
                    ->execute([$email, $newsletterId, $now, $now]);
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
        } elseif ($action === 'delete' && isSuperUser()) {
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

// Filters
$statusFilter = $_GET['status'] ?? 'active';
$searchQuery = $_GET['search'] ?? '';
$allowedStatuses = ['active', 'unsubscribed', 'all'];
if (!in_array($statusFilter, $allowedStatuses, true)) {
    $statusFilter = 'active';
}
if (!empty($searchQuery)) {
    $searchQuery = preg_replace('/[^a-zA-Z0-9@._\-+]/', '', substr($searchQuery, 0, 100));
    $searchQuery = str_replace(['%', '_'], ['\\%', '\\_'], $searchQuery);
}

// Build query
$q = "SELECT email, status, created_at, updated_at FROM subscriptions WHERE newsletter_id = :nid";
$p = [':nid' => $newsletterId];
if ($statusFilter !== 'all') {
    $q .= " AND status = :status";
    $p[':status'] = $statusFilter;
}
if ($searchQuery) {
    $q .= " AND email LIKE :search ESCAPE '\\'";
    $p[':search'] = "%$searchQuery%";
}
$q .= " ORDER BY created_at DESC";
$subsStmt = $nlDb->prepare($q);
$subsStmt->execute($p);
$subscriptions = $subsStmt->fetchAll();

// Stats
$statsStmt = $nlDb->prepare("SELECT status, COUNT(*) as count FROM subscriptions WHERE newsletter_id = ? GROUP BY status");
$statsStmt->execute([$newsletterId]);
$stats = [];
$totalCount = 0;
while ($row = $statsStmt->fetch()) {
    $stats[$row['status']] = $row['count'];
    $totalCount += $row['count'];
}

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

$page_title = htmlspecialchars($newsletter['name']) . ($isOneOff ? ' — Recipients' : ' — Subscriptions');
include __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid mt-4">
    <nav aria-label="breadcrumb">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= $base ?>/newsletters/">Newsletters</a></li>
            <li class="breadcrumb-item active"><?= htmlspecialchars($newsletter['name']) ?></li>
        </ol>
    </nav>

    <div class="d-flex justify-content-between align-items-center mb-2">
        <h1 class="h4 mb-0"><?= htmlspecialchars($newsletter['name']) ?></h1>
        <div class="d-flex gap-2">
            <?php if (!$isOneOff && !empty($newsletter['form_id'])) : ?>
                <a href="<?= $base ?>/newsletters/sync_subscriptions.php?newsletter_id=<?= $newsletterId ?>" class="btn btn-sm btn-outline-primary"><i class="bi bi-arrow-repeat"></i> Sync</a>
            <?php endif; ?>
            <a href="<?= $base ?>/newsletters/send_newsletter.php?newsletter_id=<?= $newsletterId ?>" class="btn btn-sm btn-primary"><i class="bi bi-envelope"></i> Send</a>
        </div>
    </div>

    <?php if (!$isOneOff && $lastSync) : ?>
        <p class="text-body-secondary small">Last sync: <?= date('M j, Y H:i', strtotime($lastSync['created_at'])) ?> (<?= $lastSync['records_processed'] ?> records)</p>
    <?php elseif (!$isOneOff && !empty($newsletter['form_id'])) : ?>
        <p class="text-body-secondary small">No sync history — <a href="<?= $base ?>/newsletters/sync_subscriptions.php?newsletter_id=<?= $newsletterId ?>">run your first sync</a></p>
    <?php endif; ?>

    <?php if ($message) : ?>
        <div class="alert alert-<?= htmlspecialchars($messageType) ?> alert-dismissible" role="alert">
            <?= htmlspecialchars($message) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <!-- Stats -->
    <div class="row g-3 mb-4">
        <div class="col-md-3">
            <div class="card bg-body-tertiary-subtle"><div class="card-body text-center">
                <p class="h3 mb-0"><?= $totalCount ?></p><p class="small text-body-secondary mb-0">Total</p>
            </div></div>
        </div>
        <div class="col-md-3">
            <div class="card bg-success-subtle"><div class="card-body text-center">
                <p class="h3 mb-0"><?= $stats['active'] ?? 0 ?></p><p class="small text-body-secondary mb-0">Active</p>
            </div></div>
        </div>
        <div class="col-md-3">
            <div class="card bg-danger-subtle"><div class="card-body text-center">
                <p class="h3 mb-0"><?= $stats['unsubscribed'] ?? 0 ?></p><p class="small text-body-secondary mb-0">Unsubscribed</p>
            </div></div>
        </div>
        <div class="col-md-3">
            <div class="card bg-info-subtle"><div class="card-body text-center">
                <p class="h3 mb-0"><?= $totalCount > 0 ? round((($stats['active'] ?? 0) / $totalCount) * 100, 1) : 0 ?>%</p><p class="small text-body-secondary mb-0">Active Rate</p>
            </div></div>
        </div>
    </div>

    <!-- Filters & Export -->
    <div class="card mb-4">
        <div class="card-body">
            <form method="get" class="row g-3 align-items-end">
                <input type="hidden" name="newsletter_id" value="<?= $newsletterId ?>">
                <div class="col-md-3">
                    <label for="status" class="form-label small">Status</label>
                    <select name="status" id="status" class="form-select">
                        <option value="active" <?= $statusFilter === 'active' ? 'selected' : '' ?>>Active</option>
                        <option value="all" <?= $statusFilter === 'all' ? 'selected' : '' ?>>All</option>
                        <option value="unsubscribed" <?= $statusFilter === 'unsubscribed' ? 'selected' : '' ?>>Unsubscribed</option>
                    </select>
                </div>
                <div class="col-md-4">
                    <label for="search" class="form-label small">Search Email</label>
                    <input type="search" name="search" id="search" class="form-control" placeholder="Search..." value="<?= htmlspecialchars($searchQuery) ?>">
                </div>
                <div class="col-md-5">
                    <button type="submit" class="btn btn-primary">Filter</button>
                    <?php if ($statusFilter !== 'active' || $searchQuery) : ?>
                        <a href="?newsletter_id=<?= $newsletterId ?>" class="btn btn-outline-secondary">Clear</a>
                    <?php endif; ?>
                    <a href="?newsletter_id=<?= $newsletterId ?>&amp;export=csv&amp;status=<?= urlencode($statusFilter) ?>&amp;search=<?= urlencode($searchQuery) ?>"
                       class="btn btn-outline-success"><i class="bi bi-download"></i> Export CSV (<?= count($subscriptions) ?>)</a>
                </div>
            </form>
        </div>
    </div>

    <div class="row g-4">
        <!-- Subscribers Table -->
        <div class="col-lg-7">
            <div class="card">
                <div class="card-header"><h2 class="h5 mb-0">Subscriptions</h2></div>
                <div class="card-body p-0">
                    <div class="table-responsive" style="max-height: 600px; overflow-y: auto;">
                        <table class="table table-hover mb-0">
                            <thead>
                                <tr>
                                    <th scope="col">Email</th>
                                    <th scope="col">Status</th>
                                    <th scope="col">Subscribed</th>
                                    <th scope="col">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($subscriptions)) : ?>
                                    <tr><td colspan="4" class="text-center text-body-secondary py-4">No subscriptions found</td></tr>
                                <?php else : ?>
                                    <?php foreach ($subscriptions as $sub) : ?>
                                    <tr>
                                        <td><?= htmlspecialchars($sub['email']) ?></td>
                                        <td><span class="badge bg-<?= $sub['status'] === 'active' ? 'success' : 'secondary' ?>"><?= ucfirst($sub['status']) ?></span></td>
                                        <td class="small"><?= date('M j, Y', strtotime($sub['created_at'])) ?></td>
                                        <td>
                                            <?php if ($sub['status'] === 'active') : ?>
                                                <form method="post" class="d-inline">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="action" value="unsubscribe">
                                                    <input type="hidden" name="email" value="<?= htmlspecialchars($sub['email']) ?>">
                                                    <button type="submit" class="btn btn-sm btn-outline-secondary">Unsub</button>
                                                </form>
                                            <?php else : ?>
                                                <form method="post" class="d-inline">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="action" value="add_subscriber">
                                                    <input type="hidden" name="email" value="<?= htmlspecialchars($sub['email']) ?>">
                                                    <button type="submit" class="btn btn-sm btn-outline-primary">Reactivate</button>
                                                </form>
                                            <?php endif; ?>
                                            <?php if (isSuperUser()) : ?>
                                                <form method="post" class="d-inline ms-1">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="action" value="delete">
                                                    <input type="hidden" name="email" value="<?= htmlspecialchars($sub['email']) ?>">
                                                    <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-1" aria-label="Delete"><i class="bi bi-trash"></i></button>
                                                </form>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <!-- Right column: campaigns + manual management -->
        <div class="col-lg-5">
            <?php if (!empty($recentCampaigns)) : ?>
            <div class="card mb-4">
                <div class="card-header"><h2 class="h5 mb-0">Recent Campaigns</h2></div>
                <div class="list-group list-group-flush">
                    <?php foreach ($recentCampaigns as $c) : ?>
                    <div class="list-group-item">
                        <div class="d-flex justify-content-between align-items-start">
                            <strong class="small"><?= htmlspecialchars($c['subject']) ?></strong>
                            <?php
                            $pStatus = $c['processing_status'] ?? $c['status'];
                            $bg = match ($pStatus) {
                                'completed', 'sent' => 'success',
                                'failed' => 'danger',
                                'paused' => 'warning',
                                default => 'secondary',
                            };
    ?>
                            <span class="badge bg-<?= $bg ?>-subtle text-<?= $bg ?>-emphasis"><?= ucfirst($pStatus) ?></span>
                        </div>
                        <div class="d-flex justify-content-between align-items-center">
                            <small class="text-body-secondary">
                                <?= $c['sent_at'] ? date('M j, Y', strtotime($c['sent_at'])) : '' ?>
                                &bull; <?= $c['sent_to_count'] ?> recipients
                                <?php if ($c['failed_count'] > 0) : ?>
                                    &bull; <span class="text-danger"><?= $c['failed_count'] ?> failed</span>
                                <?php endif; ?>
                            </small>
                            <a href="<?= $base ?>/newsletters/campaign_monitor.php?campaign_id=<?= $c['id'] ?>" class="btn btn-sm btn-outline-primary">
                                <?= in_array($pStatus, ['pending', 'processing', 'paused']) ? '<i class="bi bi-play-circle"></i> Monitor' : '<i class="bi bi-bar-chart"></i> Details' ?>
                            </a>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>

            <div class="card">
                <div class="card-header"><h2 class="h5 mb-0">Add Subscribers</h2></div>
                <div class="card-body">
                    <form method="post" class="mb-3">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="add_subscriber">
                        <label for="add-email" class="form-label small">Add individually</label>
                        <div class="input-group">
                            <input type="email" id="add-email" name="email" class="form-control" placeholder="subscriber@example.com" required>
                            <button type="submit" class="btn btn-primary">Add</button>
                        </div>
                    </form>
                    <hr>
                    <label class="form-label small">Bulk import</label>
                    <div>
                        <a href="<?= $base ?>/newsletters/import_csv.php?newsletter_id=<?= $newsletterId ?>" class="btn btn-outline-success w-100">
                            <i class="bi bi-upload"></i> Import from CSV
                        </a>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
