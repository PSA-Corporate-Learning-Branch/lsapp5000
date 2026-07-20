<?php

/**
 * Content Inventory — Scan Changes
 *
 * Per-run change report: exactly which files a scan added, updated, or removed
 * (#282). The drill-down behind the dashboard's aggregate run tallies, backed
 * by the scan_changes log the scanner writes as it works. Removed rows render
 * from their logged snapshot — the files row itself is gone.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/content_inventory_db.php';
require_once __DIR__ . '/../includes/content_inventory_service.php';

requireAuth(false);

$base = APP_BASE_PATH;
$liDb = getContentInventoryDb();

// The log ships with #282; degrade gracefully on a database the migration (or
// the scanner's self-healing schema) has not reached yet.
$hasChangeLog = (bool)$liDb->query("SELECT name FROM sqlite_master WHERE type='table' AND name='scan_changes'")->fetchColumn();

$source = trim($_GET['source'] ?? '');
if ($source !== '' && getContentInventorySource($source) === null) {
    $source = '';
}

$requestedRunId = validateInt($_GET['run'] ?? '', 1);
$type = $_GET['type'] ?? '';
if (!in_array($type, ['added', 'updated', 'removed'], true)) {
    $type = '';
}
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 100;

// ----- Resolve the run to show -----

$run = null;
if ($hasChangeLog && $requestedRunId !== null) {
    $stmt = $liDb->prepare("SELECT * FROM scan_runs WHERE id = ?");
    $stmt->execute([$requestedRunId]);
    $run = $stmt->fetch() ?: null;
} elseif ($hasChangeLog) {
    // Default: the latest completed run that recorded changes (respecting the
    // source filter), falling back to the latest completed run at all.
    $srcCond = $source !== '' ? " AND r.source = :source" : '';
    foreach (["AND EXISTS (SELECT 1 FROM scan_changes c WHERE c.run_id = r.id)", ''] as $withChanges) {
        $stmt = $liDb->prepare("SELECT r.* FROM scan_runs r WHERE r.status = 'completed'{$srcCond} {$withChanges} ORDER BY r.id DESC LIMIT 1");
        if ($source !== '') {
            $stmt->bindValue(':source', $source);
        }
        $stmt->execute();
        $run = $stmt->fetch() ?: null;
        if ($run) {
            break;
        }
    }
}

// ----- Summary, rows, and navigation data -----

$summary = ['added' => 0, 'updated' => 0, 'removed' => 0, 'total' => 0, 'top_folders' => []];
$rows = [];
$totalRows = 0;
$totalPages = 1;
$runSourceCfg = null;

if ($run) {
    $summary = contentScanChangeSummary($liDb, (int)$run['id']);
    $runSourceCfg = getContentInventorySource((string)$run['source']);

    $where = "run_id = :run";
    $params = [':run' => (int)$run['id']];
    if ($type !== '') {
        $where .= " AND change_type = :type";
        $params[':type'] = $type;
    }

    $countStmt = $liDb->prepare("SELECT COUNT(*) FROM scan_changes WHERE $where");
    $countStmt->execute($params);
    $totalRows = (int)$countStmt->fetchColumn();
    $totalPages = max(1, (int)ceil($totalRows / $perPage));
    $page = min($page, $totalPages);

    $stmt = $liDb->prepare(
        "SELECT * FROM scan_changes WHERE $where
         ORDER BY CASE change_type WHEN 'added' THEN 0 WHEN 'updated' THEN 1 ELSE 2 END, full_path
         LIMIT :limit OFFSET :offset"
    );
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v);
    }
    $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':offset', ($page - 1) * $perPage, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll();
}

// Recent completed runs with changes — the sidebar run picker.
$recentRuns = [];
if ($hasChangeLog) {
    $srcCond = $source !== '' ? " AND r.source = :source" : '';
    $stmt = $liDb->prepare(
        "SELECT r.id, r.started_at, r.source, COUNT(c.id) AS changes
         FROM scan_runs r JOIN scan_changes c ON c.run_id = r.id
         WHERE r.status = 'completed'{$srcCond}
         GROUP BY r.id, r.started_at, r.source
         ORDER BY r.id DESC LIMIT 15"
    );
    if ($source !== '') {
        $stmt->bindValue(':source', $source);
    }
    $stmt->execute();
    $recentRuns = $stmt->fetchAll();
}

/**
 * Current query string with overrides; page is re-added by pagination links.
 *
 * @param array<string, string|int|null> $overrides
 */
function scanChangesQueryString(array $overrides = []): string
{
    $params = $_GET;
    foreach ($overrides as $k => $v) {
        if ($v === null || $v === '') {
            unset($params[$k]);
        } else {
            $params[$k] = (string)$v;
        }
    }
    unset($params['page']);
    return http_build_query($params);
}

$typeBadges = [
    'added'   => 'bg-success-subtle text-success-emphasis',
    'updated' => 'bg-warning-subtle text-warning-emphasis',
    'removed' => 'bg-danger-subtle text-danger-emphasis',
];

$sourceLabel = static function (?string $key): string {
    if ($key === null || $key === '') {
        return '(unknown)';
    }
    $cfg = getContentInventorySource($key);
    return $cfg['label'] ?? $key;
};

$page_title = 'Scan Changes — Content Inventory';
include __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid">
    <div class="row">
        <!-- Sidebar -->
        <div class="col-md-3 bg-body-tertiary border-end p-4" style="min-height: 100vh;">

            <?php $activePage = 'scan-changes';
            include __DIR__ . '/includes/sidebar_nav.php'; ?>

            <?php if ($recentRuns) : ?>
            <h2 class="h5 mb-3">Recent Runs with Changes</h2>
            <div class="list-group mb-4">
                <?php foreach ($recentRuns as $recent) : ?>
                <a href="<?= $base ?>/content-inventory/scan-changes.php?<?= scanChangesQueryString(['run' => (int)$recent['id'], 'type' => null]) ?>"
                   class="list-group-item list-group-item-action <?= $run && (int)$run['id'] === (int)$recent['id'] ? 'active' : '' ?>">
                    <div class="d-flex justify-content-between align-items-center">
                        <span><?= date('M j, Y', strtotime((string)$recent['started_at'])) ?></span>
                        <span class="badge bg-secondary-subtle text-secondary-emphasis rounded-pill"><?= number_format((int)$recent['changes']) ?></span>
                    </div>
                    <small class="text-body-secondary"><?= htmlspecialchars($sourceLabel($recent['source'])) ?></small>
                </a>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>

        <!-- Main Content -->
        <div class="col p-4">
            <div class="d-flex justify-content-between align-items-center mb-1">
                <h1 class="h3 mb-0">Scan Changes</h1>
                <a class="btn btn-sm btn-outline-secondary" href="<?= $base ?>/content-inventory/<?= $source !== '' ? '?source=' . urlencode($source) : '' ?>">Back to Dashboard</a>
            </div>

            <?php if (!$hasChangeLog) : ?>
                <div class="alert alert-info mt-3">The scan change log has not been created yet — it appears after the next content scan (or after running <code>tools/migrate_scan_change_log.php</code>).</div>
            <?php elseif (!$run) : ?>
                <div class="alert alert-info mt-3">No completed scan runs recorded yet<?= $source !== '' ? ' for this source' : '' ?>.</div>
            <?php else : ?>
                <p class="text-body-secondary mb-3">
                    Run #<?= (int)$run['id'] ?> &middot; <?= htmlspecialchars($sourceLabel($run['source'])) ?>
                    &middot; started <?= date('M j, Y g:i A', strtotime((string)$run['started_at'])) ?>
                    <?php if (!empty($run['completed_at'])) : ?>
                        &middot; completed <?= date('g:i A', strtotime((string)$run['completed_at'])) ?>
                    <?php endif; ?>
                </p>

                <!-- Type filter -->
                <div class="btn-group mb-4" role="group" aria-label="Change type filter">
                    <a href="?<?= scanChangesQueryString(['type' => null]) ?>" class="btn btn-sm <?= $type === '' ? 'btn-secondary' : 'btn-outline-secondary' ?>">
                        All <span class="badge text-bg-light ms-1"><?= number_format($summary['total']) ?></span>
                    </a>
                    <?php foreach (['added', 'updated', 'removed'] as $t) : ?>
                    <a href="?<?= scanChangesQueryString(['type' => $t]) ?>" class="btn btn-sm <?= $type === $t ? 'btn-secondary' : 'btn-outline-secondary' ?>">
                        <?= ucfirst($t) ?> <span class="badge text-bg-light ms-1"><?= number_format($summary[$t]) ?></span>
                    </a>
                    <?php endforeach; ?>
                </div>

                <?php if (count($summary['top_folders']) > 1 && $type === '') : ?>
                <div class="card mb-4" style="max-width: 480px;">
                    <div class="card-header py-2"><strong>Most affected folders</strong></div>
                    <ul class="list-group list-group-flush small">
                        <?php foreach ($summary['top_folders'] as $folder) : ?>
                        <li class="list-group-item d-flex justify-content-between py-1">
                            <span class="text-truncate me-2"><?= htmlspecialchars($folder['root_folder']) ?></span>
                            <span class="text-body-secondary"><?= number_format($folder['changes']) ?></span>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
                <?php endif; ?>

                <?php if (!$rows) : ?>
                    <div class="alert alert-secondary">This run recorded no <?= $type !== '' ? htmlspecialchars($type) . ' ' : '' ?>changes.</div>
                <?php else : ?>
                <div class="table-responsive">
                    <table class="table table-sm table-hover align-middle">
                        <thead>
                            <tr>
                                <th style="width: 90px;">Type</th>
                                <th>File</th>
                                <th style="width: 170px;">Size</th>
                                <th style="width: 200px;">Modified</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($rows as $row) :
                                $rowType = (string)$row['change_type'];
                                $liveUrl = '#';
                                if ($rowType !== 'removed' && $runSourceCfg) {
                                    $liveUrl = fileToUrl((string)$row['full_path'], (string)($runSourceCfg['scan_root'] ?? ''), (string)($runSourceCfg['base_url'] ?? ''));
                                }
                                ?>
                            <tr<?= $rowType === 'removed' ? ' class="text-body-secondary"' : '' ?>>
                                <td><span class="badge <?= $typeBadges[$rowType] ?? 'bg-secondary-subtle text-secondary-emphasis' ?>"><?= htmlspecialchars($rowType) ?></span></td>
                                <td>
                                    <?php if ($liveUrl !== '#') : ?>
                                        <a href="<?= htmlspecialchars($liveUrl) ?>" target="_blank" rel="noopener"><?= htmlspecialchars(basename((string)$row['full_path'])) ?></a>
                                    <?php else : ?>
                                        <?= htmlspecialchars(basename((string)$row['full_path'])) ?>
                                    <?php endif; ?>
                                    <br><small class="text-body-secondary text-break"><?= htmlspecialchars((string)$row['full_path']) ?></small>
                                </td>
                                <td class="small">
                                    <?php if ($rowType === 'updated' && $row['old_size_bytes'] !== null && (int)$row['old_size_bytes'] !== (int)$row['size_bytes']) : ?>
                                        <?= formatSizeHuman((int)$row['old_size_bytes']) ?> &rarr; <?= formatSizeHuman((int)$row['size_bytes']) ?>
                                    <?php elseif ($row['size_bytes'] !== null) : ?>
                                        <?= formatSizeHuman((int)$row['size_bytes']) ?>
                                    <?php endif; ?>
                                </td>
                                <td class="small">
                                    <?php if ($rowType === 'updated' && !empty($row['old_modified_at']) && $row['old_modified_at'] !== $row['modified_at']) : ?>
                                        <?= htmlspecialchars((string)$row['old_modified_at']) ?><br>&rarr; <?= htmlspecialchars((string)$row['modified_at']) ?>
                                    <?php else : ?>
                                        <?= htmlspecialchars((string)($row['modified_at'] ?? '')) ?>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                    <?php if ($totalPages > 1) : ?>
                <nav aria-label="Change pages">
                    <ul class="pagination pagination-sm">
                        <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>">
                            <a class="page-link" href="?<?= scanChangesQueryString() ?>&page=<?= $page - 1 ?>">Previous</a>
                        </li>
                        <li class="page-item disabled"><span class="page-link">Page <?= $page ?> of <?= number_format($totalPages) ?> (<?= number_format($totalRows) ?> rows)</span></li>
                        <li class="page-item <?= $page >= $totalPages ? 'disabled' : '' ?>">
                            <a class="page-link" href="?<?= scanChangesQueryString() ?>&page=<?= $page + 1 ?>">Next</a>
                        </li>
                    </ul>
                </nav>
                    <?php endif; ?>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
