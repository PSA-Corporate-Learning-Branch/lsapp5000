<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';

requireAuth(true);

$base = APP_BASE_PATH;

// Handle audit log reset
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'reset_audit_log') {
    requireCSRFToken($_POST['csrf_token'] ?? '');
    $db->exec('DELETE FROM audit_log');
    header('Location: ' . $base . '/audit/?reset=1');
    exit;
}

// Filters
$filterEntity = $_GET['entity_type'] ?? '';
$filterActor  = $_GET['actor'] ?? '';
$filterFrom   = $_GET['from'] ?? '';
$filterTo     = $_GET['to'] ?? '';
$filterSearch = $_GET['q'] ?? '';
$page         = max(1, (int)($_GET['page'] ?? 1));
$perPage      = 50;
$offset       = ($page - 1) * $perPage;

// Build query
$where = [];
$params = [];

if ($filterEntity) {
    $where[] = 'entity_type = ?';
    $params[] = $filterEntity;
}
if ($filterActor) {
    $where[] = 'actor = ?';
    $params[] = $filterActor;
}
if ($filterFrom) {
    $where[] = 'created_at >= ?';
    $params[] = $filterFrom . ' 00:00:00';
}
if ($filterTo) {
    $where[] = 'created_at <= ?';
    $params[] = $filterTo . ' 23:59:59';
}
if ($filterSearch) {
    $where[] = '(changes_json LIKE ? OR event_type LIKE ? OR entity_id LIKE ?)';
    $searchTerm = '%' . $filterSearch . '%';
    $params[] = $searchTerm;
    $params[] = $searchTerm;
    $params[] = $searchTerm;
}

$whereClause = $where ? 'WHERE ' . implode(' AND ', $where) : '';

// CSV export — runs the same filtered query without pagination
if (($_GET['export'] ?? '') === 'csv') {
    $exportStmt = $db->prepare("SELECT * FROM audit_log $whereClause ORDER BY created_at DESC");
    $exportStmt->execute($params);

    $filename = 'audit-log-' . date('Y-m-d') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');

    $out = fopen('php://output', 'w');
    fputcsv($out, ['id', 'timestamp', 'event_type', 'entity_type', 'entity_id', 'action', 'actor', 'ip_address', 'changes', 'context'], escape: '');
    while ($row = $exportStmt->fetch()) {
        fputcsv($out, [
            $row['id'],
            $row['created_at'],
            $row['event_type'],
            $row['entity_type'],
            $row['entity_id'],
            $row['action'],
            $row['actor'],
            $row['ip_address'],
            $row['changes_json'],
            $row['context_json'],
        ], escape: '');
    }
    fclose($out);
    exit;
}

// Total count
$countStmt = $db->prepare("SELECT COUNT(*) FROM audit_log $whereClause");
$countStmt->execute($params);
$totalRows = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($totalRows / $perPage));

// Fetch rows
$stmt = $db->prepare("
    SELECT * FROM audit_log
    $whereClause
    ORDER BY created_at DESC
    LIMIT ? OFFSET ?
");
$queryParams = array_merge($params, [$perPage, $offset]);
$stmt->execute($queryParams);
$events = $stmt->fetchAll();

// Distinct values for filter dropdowns
$entityTypes = $db->query("SELECT DISTINCT entity_type FROM audit_log ORDER BY entity_type")->fetchAll(PDO::FETCH_COLUMN);
$actors = $db->query("SELECT DISTINCT actor FROM audit_log ORDER BY actor")->fetchAll(PDO::FETCH_COLUMN);

// Active filter count
$activeFilters = ($filterEntity ? 1 : 0) + ($filterActor ? 1 : 0)
    + ($filterFrom ? 1 : 0) + ($filterTo ? 1 : 0) + ($filterSearch ? 1 : 0);

$page_title = 'Audit Log';
include __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid">
    <div class="row">
        <!-- Sidebar -->
        <div class="col-md-3 bg-body-tertiary-subtle border-end p-4" style="min-height: 100vh;">
            <h2 class="h5 mb-3">Audit Log</h2>
            <p class="text-body-secondary small mb-4">Event stream of every change made in the system.</p>

            <form method="get" action="<?= $base ?>/audit/">
                <div class="mb-3">
                    <label for="entity_type" class="form-label small mb-1">Entity Type</label>
                    <select class="form-select form-select-sm" id="entity_type" name="entity_type">
                        <option value="">All types</option>
                        <?php foreach ($entityTypes as $et) : ?>
                            <option value="<?= htmlspecialchars($et) ?>" <?= $filterEntity === $et ? 'selected' : '' ?>>
                                <?= htmlspecialchars($et) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="mb-3">
                    <label for="actor" class="form-label small mb-1">Actor</label>
                    <select class="form-select form-select-sm" id="actor" name="actor">
                        <option value="">All actors</option>
                        <?php foreach ($actors as $a) : ?>
                            <option value="<?= htmlspecialchars($a) ?>" <?= $filterActor === $a ? 'selected' : '' ?>>
                                <?= htmlspecialchars($a) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="mb-3">
                    <label for="from" class="form-label small mb-1">Date from</label>
                    <input type="date" class="form-control form-control-sm" id="from" name="from"
                           value="<?= htmlspecialchars($filterFrom) ?>">
                </div>

                <div class="mb-3">
                    <label for="to" class="form-label small mb-1">Date to</label>
                    <input type="date" class="form-control form-control-sm" id="to" name="to"
                           value="<?= htmlspecialchars($filterTo) ?>">
                </div>

                <div class="mb-3">
                    <label for="q" class="form-label small mb-1">Search</label>
                    <input type="text" class="form-control form-control-sm" id="q" name="q"
                           placeholder="Search changes, events, IDs..."
                           value="<?= htmlspecialchars($filterSearch) ?>">
                </div>

                <div class="d-flex gap-2">
                    <button type="submit" class="btn btn-sm btn-primary flex-grow-1">Filter</button>
                    <a href="<?= $base ?>/audit/" class="btn btn-sm btn-outline-secondary">Clear</a>
                </div>
            </form>

            <hr>
            <a href="?<?= htmlspecialchars(http_build_query(array_merge($_GET, ['export' => 'csv']))) ?>" class="btn btn-sm btn-outline-secondary w-100">
                Export CSV
            </a>

            <hr>
            <p class="text-body-secondary text-uppercase small fw-semibold mb-2">Danger Zone</p>
            <form method="post" action="<?= $base ?>/audit/">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="reset_audit_log">
                <button type="submit" class="btn btn-sm btn-outline-danger w-100"
                        onclick="return confirm('This will permanently delete all audit log entries. This cannot be undone. Continue?')">
                    Reset Audit Log
                </button>
            </form>
        </div>

        <!-- Main Content -->
        <div class="col p-4">
            <h1 class="h3 mb-3">Audit Log</h1>

            <?php if (($_GET['reset'] ?? '') === '1') : ?>
                <div class="alert alert-success alert-dismissible fade show" role="alert">
                    Audit log has been reset.
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
            <?php endif; ?>

            <p class="text-body-secondary small mb-3">
                <?= $totalRows ?> event<?= $totalRows !== 1 ? 's' : '' ?>
                <?php if ($activeFilters > 0) : ?>
                    (<?= $activeFilters ?> filter<?= $activeFilters !== 1 ? 's' : '' ?> active)
                <?php endif; ?>
            </p>

            <?php if (empty($events)) : ?>
                <p class="text-body-secondary">No audit events match your filters.</p>
            <?php else : ?>
                <div class="table-responsive">
                    <table class="table table-sm align-middle">
                        <thead>
                            <tr>
                                <th>Timestamp</th>
                                <th>Event</th>
                                <th>Entity</th>
                                <th>Actor</th>
                                <th>Summary</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($events as $event) : ?>
                                <tr>
                                    <td class="text-nowrap small"><?= htmlspecialchars($event['created_at'] ?? '') ?></td>
                                    <td>
                                        <code class="small"><?= htmlspecialchars($event['event_type']) ?></code>
                                        <br><span class="badge bg-secondary-subtle text-secondary-emphasis"><?= htmlspecialchars($event['action']) ?></span>
                                    </td>
                                    <td class="small">
                                        <?= htmlspecialchars($event['entity_type']) ?>
                                        <?php if ($event['entity_id']) : ?>
                                            <br><code><?= htmlspecialchars($event['entity_id']) ?></code>
                                        <?php endif; ?>
                                    </td>
                                    <td class="small"><?= htmlspecialchars($event['actor'] ?? '') ?></td>
                                    <td>
                                        <?php
                                        $hasChanges = !empty($event['changes_json']);
                                        $hasContext = !empty($event['context_json']);
                                        $changes = $hasChanges ? json_decode($event['changes_json'], true) : null;
                                        ?>
                                        <?php if ($hasChanges || $hasContext) : ?>
                                            <details>
                                                <summary class="small">
                                                    <?php if ($hasChanges) : ?>
                                                        <?php
                                                        $fieldCount = is_array($changes) ? count($changes) : 0;
                                                        ?>
                                                        <?= $fieldCount ?> field<?= $fieldCount !== 1 ? 's' : '' ?> changed
                                                    <?php else : ?>
                                                        <?= ucfirst(htmlspecialchars($event['action'])) ?> details
                                                    <?php endif; ?>
                                                </summary>
                                                <div class="mt-2 p-2 bg-body-tertiary rounded small">
                                                    <?php if ($hasChanges && is_array($changes)) : ?>
                                                        <dl class="mb-0">
                                                            <?php foreach ($changes as $field => $vals) : ?>
                                                                <dt><?= htmlspecialchars($field) ?></dt>
                                                                <dd class="mb-2">
                                                                    <span class="text-danger"><?= htmlspecialchars((string)($vals['old'] ?? '(empty)')) ?></span>
                                                                    &rarr;
                                                                    <span class="text-success"><?= htmlspecialchars((string)($vals['new'] ?? '(empty)')) ?></span>
                                                                </dd>
                                                            <?php endforeach; ?>
                                                        </dl>
                                                    <?php endif; ?>
                                                    <?php if ($hasContext) : ?>
                                                        <p class="mb-1"><strong>Context:</strong></p>
                                                        <pre class="mb-0" style="white-space: pre-wrap;"><?= htmlspecialchars(json_encode(json_decode($event['context_json'], true), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) ?></pre>
                                                    <?php endif; ?>
                                                    <?php if ($event['ip_address']) : ?>
                                                        <p class="mb-0 mt-1 text-body-secondary">IP: <?= htmlspecialchars($event['ip_address']) ?></p>
                                                    <?php endif; ?>
                                                </div>
                                            </details>
                                        <?php else : ?>
                                            <span class="small text-body-secondary">&mdash;</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <!-- Pagination -->
                <?php if ($totalPages > 1) : ?>
                    <nav aria-label="Audit log pagination">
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
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
