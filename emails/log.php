<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';

requireAuth();
if (!isSuperUser()) {
    http_response_code(403);
    exit('Access denied');
}

$base = APP_BASE_PATH;

// Filters
$filterEvent  = $_GET['event'] ?? '';
$filterStatus = $_GET['status'] ?? '';
$filterFrom   = $_GET['from'] ?? '';
$filterTo     = $_GET['to'] ?? '';
$page         = max(1, (int)($_GET['page'] ?? 1));
$perPage      = 50;
$offset       = ($page - 1) * $perPage;

// Build query
$where = [];
$params = [];

if ($filterEvent) {
    $where[] = 'el.event_trigger = ?';
    $params[] = $filterEvent;
}
if ($filterStatus) {
    $where[] = 'el.status = ?';
    $params[] = $filterStatus;
}
if ($filterFrom) {
    $where[] = 'el.sent_at >= ?';
    $params[] = $filterFrom . ' 00:00:00';
}
if ($filterTo) {
    $where[] = 'el.sent_at <= ?';
    $params[] = $filterTo . ' 23:59:59';
}

$whereClause = $where ? 'WHERE ' . implode(' AND ', $where) : '';

// Total count
$countStmt = $db->prepare("SELECT COUNT(*) FROM email_log el $whereClause");
$countStmt->execute($params);
$totalRows = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($totalRows / $perPage));

// Fetch rows
$stmt = $db->prepare("
    SELECT el.* FROM email_log el
    $whereClause
    ORDER BY el.sent_at DESC
    LIMIT ? OFFSET ?
");
$queryParams = array_merge($params, [$perPage, $offset]);
$stmt->execute($queryParams);
$logs = $stmt->fetchAll();

// Distinct event triggers for filter dropdown
$events = $db->query("SELECT DISTINCT event_trigger FROM email_log ORDER BY event_trigger")->fetchAll(PDO::FETCH_COLUMN);

$page_title = 'Email Log';
include __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid py-4 px-4">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h1 class="h3 mb-0">Email Log</h1>
        <a href="<?= $base ?>/emails/" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-arrow-left"></i> Back to Templates
        </a>
    </div>

    <!-- Filters -->
    <form method="get" action="" class="row g-2 mb-4 align-items-end">
        <div class="col-auto">
            <label for="event" class="form-label small mb-1">Event</label>
            <select class="form-select form-select-sm" id="event" name="event">
                <option value="">All events</option>
                <?php foreach ($events as $ev) : ?>
                    <option value="<?= htmlspecialchars($ev) ?>" <?= $filterEvent === $ev ? 'selected' : '' ?>>
                        <?= htmlspecialchars($ev) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-auto">
            <label for="status" class="form-label small mb-1">Status</label>
            <select class="form-select form-select-sm" id="status" name="status">
                <option value="">All</option>
                <option value="sent" <?= $filterStatus === 'sent' ? 'selected' : '' ?>>Sent</option>
                <option value="failed" <?= $filterStatus === 'failed' ? 'selected' : '' ?>>Failed</option>
                <option value="skipped" <?= $filterStatus === 'skipped' ? 'selected' : '' ?>>Skipped</option>
            </select>
        </div>
        <div class="col-auto">
            <label for="from" class="form-label small mb-1">From date</label>
            <input type="date" class="form-control form-control-sm" id="from" name="from"
                   value="<?= htmlspecialchars($filterFrom) ?>">
        </div>
        <div class="col-auto">
            <label for="to" class="form-label small mb-1">To date</label>
            <input type="date" class="form-control form-control-sm" id="to" name="to"
                   value="<?= htmlspecialchars($filterTo) ?>">
        </div>
        <div class="col-auto">
            <button type="submit" class="btn btn-sm btn-primary">Filter</button>
            <a href="<?= $base ?>/emails/log.php" class="btn btn-sm btn-outline-secondary">Clear</a>
        </div>
    </form>

    <p class="text-body-secondary small mb-3"><?= $totalRows ?> email<?= $totalRows !== 1 ? 's' : '' ?> found.</p>

    <?php if (empty($logs)) : ?>
        <p class="text-body-secondary">No email log entries match your filters.</p>
    <?php else : ?>
        <div class="table-responsive">
            <table class="table table-sm align-middle">
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Event</th>
                        <th>Template</th>
                        <th>Subject</th>
                        <th>Recipients</th>
                        <th>Status</th>
                        <th>Details</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    $statusBadges = [
                        'sent'    => 'bg-success-subtle text-success-emphasis',
                        'failed'  => 'bg-danger-subtle text-danger-emphasis',
                        'skipped' => 'bg-warning-subtle text-warning-emphasis',
                    ];
                    ?>
                    <?php foreach ($logs as $log) : ?>
                        <?php $badgeClass = $statusBadges[$log['status']] ?? 'bg-secondary-subtle text-secondary-emphasis'; ?>
                        <tr>
                            <td class="text-nowrap small"><?= htmlspecialchars($log['sent_at'] ?? '') ?></td>
                            <td><code class="small"><?= htmlspecialchars($log['event_trigger'] ?? '') ?></code></td>
                            <td class="small"><?= htmlspecialchars($log['template_slug'] ?? '') ?></td>
                            <td class="small"><?= htmlspecialchars($log['subject'] ?? '') ?></td>
                            <td class="small"><?= htmlspecialchars($log['recipients'] ?? '') ?></td>
                            <td>
                                <span class="badge <?= $badgeClass ?>"><?= htmlspecialchars($log['status']) ?></span>
                            </td>
                            <td>
                                <details>
                                    <summary class="small">Expand</summary>
                                    <div class="mt-2 p-2 bg-body-tertiary rounded small">
                                        <?php if ($log['ches_tx_id']) : ?>
                                            <p class="mb-1"><strong>CHES TX:</strong> <?= htmlspecialchars($log['ches_tx_id']) ?></p>
                                        <?php endif; ?>
                                        <?php if ($log['error_message']) : ?>
                                            <p class="mb-1 text-danger"><strong>Error:</strong> <?= htmlspecialchars($log['error_message']) ?></p>
                                        <?php endif; ?>
                                        <?php if ($log['sent_by']) : ?>
                                            <p class="mb-1"><strong>Sent by:</strong> <?= htmlspecialchars($log['sent_by']) ?></p>
                                        <?php endif; ?>
                                        <?php if ($log['body_preview']) : ?>
                                            <p class="mb-1"><strong>Preview:</strong></p>
                                            <pre class="mb-1" style="white-space: pre-wrap;"><?= htmlspecialchars($log['body_preview']) ?></pre>
                                        <?php endif; ?>
                                        <?php if ($log['context_json']) : ?>
                                            <p class="mb-1"><strong>Context:</strong></p>
                                            <pre class="mb-0" style="white-space: pre-wrap;"><?= htmlspecialchars(json_encode(json_decode($log['context_json'], true), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) ?></pre>
                                        <?php endif; ?>
                                    </div>
                                </details>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <!-- Pagination -->
        <?php if ($totalPages > 1) : ?>
            <nav aria-label="Email log pagination">
                <ul class="pagination pagination-sm justify-content-center">
                    <?php if ($page > 1) : ?>
                        <li class="page-item">
                            <a class="page-link" href="?<?= htmlspecialchars(http_build_query(array_merge($_GET, ['page' => $page - 1]))) ?>">Previous</a>
                        </li>
                    <?php endif; ?>

                    <?php for ($p = max(1, $page - 3); $p <= min($totalPages, $page + 3); $p++) : ?>
                        <li class="page-item <?= $p === $page ? 'active' : '' ?>">
                            <a class="page-link" href="?<?= htmlspecialchars(http_build_query(array_merge($_GET, ['page' => $p]))) ?>"><?= htmlspecialchars((string)(int)$p) ?></a>
                        </li>
                    <?php endfor; ?>

                    <?php if ($page < $totalPages) : ?>
                        <li class="page-item">
                            <a class="page-link" href="?<?= htmlspecialchars(http_build_query(array_merge($_GET, ['page' => $page + 1]))) ?>">Next</a>
                        </li>
                    <?php endif; ?>
                </ul>
            </nav>
        <?php endif; ?>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
