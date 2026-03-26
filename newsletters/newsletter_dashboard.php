<?php

/**
 * Newsletter/One-off Email Dashboard
 * View subscribers, manage subscriptions, and export data.
 * Uses the standard sidebar + main content layout.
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
        fputcsv($out, [$row['email'], $row['status'], $row['created_at'], $row['updated_at'], $row['last_audited_at'] ?? '', $row['audit_flag'] ?? ''], ',', '"', '');
    }
    fclose($out);
    exit;
}

$message = '';
$messageType = '';

// Pick up flash message
if (isset($_SESSION['settings_message'])) {
    $message = $_SESSION['settings_message'];
    $messageType = $_SESSION['settings_message_type'] ?? 'info';
    unset($_SESSION['settings_message'], $_SESSION['settings_message_type']);
}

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

// Pagination
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 50;

// Build query
$baseWhere = "WHERE newsletter_id = :nid";
$p = [':nid' => $newsletterId];
if ($statusFilter !== 'all') {
    $baseWhere .= " AND status = :status";
    $p[':status'] = $statusFilter;
}
if ($searchQuery) {
    $baseWhere .= " AND email LIKE :search ESCAPE '\\'";
    $p[':search'] = "%$searchQuery%";
}

// Count total matching
$countStmt = $nlDb->prepare("SELECT COUNT(*) FROM subscriptions $baseWhere");
$countStmt->execute($p);
$totalResults = (int)$countStmt->fetchColumn();

$totalPages = max(1, (int)ceil($totalResults / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

// Fetch page of results
$q = "SELECT email, status, created_at, updated_at, last_audited_at, audit_flag FROM subscriptions $baseWhere ORDER BY created_at DESC LIMIT :limit OFFSET :offset";
$subsStmt = $nlDb->prepare($q);
foreach ($p as $k => $v) {
    $subsStmt->bindValue($k, $v);
}
$subsStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
$subsStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$subsStmt->execute();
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

$recipientLabel = $isOneOff ? 'Recipients' : 'Subscribers';
$page_title = htmlspecialchars($newsletter['name']) . ' — ' . $recipientLabel;
include __DIR__ . '/../includes/header.php';
?>
    <div class="container-fluid">
        <div class="row">
            <!-- Sidebar -->
            <div class="col-md-3 bg-body-tertiary-subtle border-end p-4" style="min-height: 100vh;">
                <h2 class="h5 mb-4">Filters</h2>

                <form method="get">
                    <input type="hidden" name="newsletter_id" value="<?= $newsletterId ?>">

                    <div class="mb-4">
                        <label for="search" class="form-label">Search Email</label>
                        <input type="search" class="form-control" id="search" name="search"
                               value="<?= htmlspecialchars($searchQuery) ?>" placeholder="Search...">
                    </div>

                    <div class="mb-4">
                        <label for="status" class="form-label">Status</label>
                        <select class="form-select" id="status" name="status">
                            <option value="active" <?= $statusFilter === 'active' ? 'selected' : '' ?>>Active</option>
                            <option value="all" <?= $statusFilter === 'all' ? 'selected' : '' ?>>All</option>
                            <option value="unsubscribed" <?= $statusFilter === 'unsubscribed' ? 'selected' : '' ?>>Unsubscribed</option>
                        </select>
                    </div>

                    <div class="d-grid gap-2 mb-4">
                        <button type="submit" class="btn btn-primary">Apply Filters</button>
                        <a href="?newsletter_id=<?= $newsletterId ?>" class="btn btn-outline-secondary">Clear All</a>
                    </div>
                </form>

                <hr>

                <!-- Stats -->
                <h2 class="h6 mb-3">Statistics</h2>
                <ul class="list-group list-group-flush mb-4">
                    <li class="list-group-item d-flex justify-content-between align-items-center px-0">
                        Active <span class="badge bg-success rounded-pill"><?= $stats['active'] ?? 0 ?></span>
                    </li>
                    <li class="list-group-item d-flex justify-content-between align-items-center px-0">
                        Unsubscribed <span class="badge bg-secondary rounded-pill"><?= $stats['unsubscribed'] ?? 0 ?></span>
                    </li>
                    <li class="list-group-item d-flex justify-content-between align-items-center px-0">
                        Total <span class="badge bg-primary rounded-pill"><?= $totalCount ?></span>
                    </li>
                </ul>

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
                <a href="<?= $base ?>/newsletters/import_csv.php?newsletter_id=<?= $newsletterId ?>" class="btn btn-outline-success btn-sm w-100 mb-3">
                    <i class="bi bi-upload"></i> Import CSV
                </a>
                <a href="?newsletter_id=<?= $newsletterId ?>&amp;export=csv&amp;status=<?= urlencode($statusFilter) ?>&amp;search=<?= urlencode($searchQuery) ?>"
                   class="btn btn-outline-secondary btn-sm w-100">
                    <i class="bi bi-download"></i> Export CSV (<?= count($subscriptions) ?>)
                </a>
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
                                    &bull; Last sync: <?= date('M j H:i', strtotime($lastSync['created_at'])) ?>
                                <?php endif; ?>
                            </p>
                        </div>
                        <div class="d-flex gap-2">
                            <?php if (!$isOneOff && !empty($newsletter['form_id'])) : ?>
                                <a href="<?= $base ?>/newsletters/sync_subscriptions.php?newsletter_id=<?= $newsletterId ?>" class="btn btn-sm btn-outline-primary"><i class="bi bi-arrow-repeat"></i> Sync</a>
                            <?php endif; ?>
                            <a href="<?= $base ?>/newsletters/send_newsletter.php?newsletter_id=<?= $newsletterId ?>" class="btn btn-sm btn-primary"><i class="bi bi-envelope"></i> <?= $isOneOff ? 'Compose & Send' : 'Send' ?></a>
                            <?php if (isSuperUser()) : ?>
                                <a href="<?= $base ?>/newsletters/newsletter_edit.php?id=<?= $newsletterId ?>" class="btn btn-sm btn-outline-secondary"><i class="bi bi-pencil"></i> Edit</a>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <?php if ($message) : ?>
                    <div class="alert alert-<?= htmlspecialchars($messageType) ?> alert-dismissible" role="alert">
                        <?= htmlspecialchars($message) ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                    </div>
                <?php endif; ?>

                <!-- Recent Campaigns -->
                <?php if (!empty($recentCampaigns)) : ?>
                <div class="card mb-4" style="overflow: visible;">
                    <div class="card-header"><h2 class="h5 mb-0"><?= $isOneOff ? 'Send History' : 'Recent Campaigns' ?></h2></div>
                    <div class="card-body p-0" style="overflow: visible;">
                        <div class="table-responsive" style="overflow: visible;">
                            <table class="table table-hover mb-0">
                                <thead>
                                    <tr>
                                        <th scope="col">Subject</th>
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
                                        <td><strong><?= htmlspecialchars($c['subject']) ?></strong></td>
                                        <td>
                                            <span class="badge bg-<?= $bg ?>-subtle text-<?= $bg ?>-emphasis"><?= ucfirst($pStatus) ?></span>
                                            <?php if ($c['failed_count'] > 0) : ?>
                                                <span class="badge bg-danger"><?= $c['failed_count'] ?> failed</span>
                                            <?php endif; ?>
                                        </td>
                                        <td><?= $c['sent_to_count'] ?></td>
                                        <td><?= $c['sent_at'] ? date('M j, Y', strtotime($c['sent_at'])) : '—' ?></td>
                                        <td>
                                            <a href="<?= $base ?>/newsletters/campaign_monitor.php?campaign_id=<?= $c['id'] ?>" class="btn btn-sm btn-outline-primary">
                                                <?= in_array($pStatus, ['pending', 'processing', 'paused']) ? 'Monitor' : 'Details' ?>
                                            </a>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
                <?php endif; ?>

                <!-- Subscribers Table -->
                <div class="card bg-body-tertiary-subtle" style="overflow: visible;">
                    <div class="card-header">
                        <h2 class="h5 mb-0"><?= $recipientLabel ?> <span class="text-body-secondary fw-normal">(<?= count($subscriptions) ?>)</span></h2>
                    </div>
                    <div class="card-body p-0" style="overflow: visible;">
                        <div class="table-responsive" style="overflow: visible;">
                            <table class="table table-hover mb-0">
                                <thead>
                                    <tr>
                                        <th scope="col">Email</th>
                                        <th scope="col">Status</th>
                                        <th scope="col">Added</th>
                                        <?php if (!$isOneOff) : ?>
                                        <th scope="col">Audit</th>
                                        <?php endif; ?>
                                        <th scope="col">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($subscriptions)) : ?>
                                        <tr><td colspan="<?= $isOneOff ? 4 : 5 ?>" class="text-center text-body-secondary py-4">No <?= strtolower($recipientLabel) ?> found</td></tr>
                                    <?php else : ?>
                                        <?php foreach ($subscriptions as $sub) : ?>
                                        <tr>
                                            <td><?= htmlspecialchars($sub['email']) ?></td>
                                            <td>
                                                <span class="badge bg-<?= $sub['status'] === 'active' ? 'success' : 'secondary' ?>"><?= ucfirst($sub['status']) ?></span>
                                                <?php if ($sub['audit_flag'] ?? null) : ?>
                                                    <?php
                                                    $flagLabel = match ($sub['audit_flag']) {
                                                        'not_found' => 'Not found',
                                                        'I' => 'Inactive',
                                                        'T' => 'Terminated',
                                                        'D' => 'Deceased',
                                                        'R' => 'Retired',
                                                        'L' => 'Leave',
                                                        'S' => 'Suspended',
                                                        default => $sub['audit_flag'],
                                                    };
                                                    // phpcs:ignore -- closing tag aligns with template HTML
                                                    ?>
                                                    <span class="badge bg-warning-subtle text-warning-emphasis"><?= htmlspecialchars($flagLabel) ?></span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="small"><?= date('M j, Y', strtotime($sub['created_at'])) ?></td>
                                            <?php if (!$isOneOff) : ?>
                                            <td class="small text-body-secondary"><?= ($sub['last_audited_at'] ?? null) ? date('M j', strtotime($sub['last_audited_at'])) : '—' ?></td>
                                            <?php endif; ?>
                                            <td>
                                                <?php if ($sub['status'] === 'active') : ?>
                                                    <form method="post" class="d-inline">
                                                        <?= csrfField() ?>
                                                        <input type="hidden" name="action" value="unsubscribe">
                                                        <input type="hidden" name="email" value="<?= htmlspecialchars($sub['email']) ?>">
                                                        <button type="submit" class="btn btn-sm btn-outline-secondary">Remove</button>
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
                    <?php if ($totalPages > 1) : ?>
                    <div class="card-footer">
                        <nav aria-label="Subscriber list pagination">
                            <ul class="pagination pagination-sm justify-content-center mb-0">
                                <?php if ($page > 1) : ?>
                                <li class="page-item">
                                    <a class="page-link" href="?newsletter_id=<?= $newsletterId ?>&status=<?= urlencode($statusFilter) ?>&search=<?= urlencode($searchQuery) ?>&page=<?= $page - 1 ?>">Previous</a>
                                </li>
                                <?php endif; ?>

                                <?php
                                $startPage = max(1, $page - 3);
                                $endPage = min($totalPages, $page + 3);
                                if ($startPage > 1) : ?>
                                    <li class="page-item"><a class="page-link" href="?newsletter_id=<?= $newsletterId ?>&status=<?= urlencode($statusFilter) ?>&search=<?= urlencode($searchQuery) ?>&page=1">1</a></li>
                                    <?php if ($startPage > 2) : ?>
                                    <li class="page-item disabled"><span class="page-link">&hellip;</span></li>
                                    <?php endif; ?>
                                <?php endif; ?>

                                <?php for ($i = $startPage; $i <= $endPage; $i++) : ?>
                                <li class="page-item <?= $i === $page ? 'active' : '' ?>">
                                    <a class="page-link" href="?newsletter_id=<?= $newsletterId ?>&status=<?= urlencode($statusFilter) ?>&search=<?= urlencode($searchQuery) ?>&page=<?= $i ?>"><?= $i ?></a>
                                </li>
                                <?php endfor; ?>

                                <?php if ($endPage < $totalPages) : ?>
                                    <?php if ($endPage < $totalPages - 1) : ?>
                                    <li class="page-item disabled"><span class="page-link">&hellip;</span></li>
                                    <?php endif; ?>
                                    <li class="page-item"><a class="page-link" href="?newsletter_id=<?= $newsletterId ?>&status=<?= urlencode($statusFilter) ?>&search=<?= urlencode($searchQuery) ?>&page=<?= $totalPages ?>"><?= $totalPages ?></a></li>
                                <?php endif; ?>

                                <?php if ($page < $totalPages) : ?>
                                <li class="page-item">
                                    <a class="page-link" href="?newsletter_id=<?= $newsletterId ?>&status=<?= urlencode($statusFilter) ?>&search=<?= urlencode($searchQuery) ?>&page=<?= $page + 1 ?>">Next</a>
                                </li>
                                <?php endif; ?>
                            </ul>
                        </nav>
                        <p class="text-center text-body-secondary small mt-2 mb-0">
                            Page <?= $page ?> of <?= number_format($totalPages) ?> (<?= number_format($totalResults) ?> <?= strtolower($recipientLabel) ?>)
                        </p>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
