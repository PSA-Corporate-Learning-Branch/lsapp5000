<?php

/**
 * Learning Folder Inventory Dashboard
 *
 * Provides an overview of the production /Learning folder contents
 * based on periodic filesystem scans stored in the database.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/learning_inventory_db.php';

requireAuth(true);

$base = APP_BASE_PATH;
$liDb = getLearningInventoryDb();

// Check if data exists
$totalFiles = (int)$liDb->query("SELECT COUNT(*) FROM files")->fetchColumn();

if ($totalFiles === 0) {
    $page_title = 'Learning Folder Inventory';
    include __DIR__ . '/../includes/header.php';
    ?>
    <div class="container py-5 text-center">
        <h1 class="mb-3">Learning Folder Inventory</h1>
        <p class="text-body-secondary">No file data loaded yet. Run the migration and CSV import:</p>
        <pre class="text-start d-inline-block bg-body-tertiary p-3 rounded">php tools/migrate_learning_inventory.php
php tools/import_learning_inventory_csv.php</pre>
    </div>
    <?php
    include __DIR__ . '/../includes/footer.php';
    exit;
}

// Summary stats
$totals = $liDb->query("SELECT COUNT(*) as files, SUM(size_bytes) as bytes FROM files")->fetch();
$junkTotals = $liDb->query("SELECT COUNT(*) as files, SUM(size_bytes) as bytes FROM files WHERE is_junk = 1")->fetch();
$deadTechTotals = $liDb->query("SELECT COUNT(*) as files, SUM(size_bytes) as bytes FROM files WHERE is_dead_tech = 1")->fetch();
$staleTotals = $liDb->query("SELECT COUNT(*) as files, SUM(size_bytes) as bytes FROM files WHERE modified_at < '2020-01-01'")->fetch();

// Last scan
$lastScan = $liDb->query("SELECT * FROM scan_runs ORDER BY started_at DESC LIMIT 1")->fetch();

// Folder breakdown
$folders = $liDb->query("SELECT * FROM summary_by_folder ORDER BY total_size_bytes DESC")->fetchAll();
$maxFolderSize = $folders ? max(array_column($folders, 'total_size_bytes')) : 1;

// Extension breakdown (top 20)
$extensions = $liDb->query("SELECT * FROM summary_by_extension ORDER BY total_size_bytes DESC LIMIT 20")->fetchAll();
$maxExtSize = $extensions ? max(array_column($extensions, 'total_size_bytes')) : 1;

// Modified year breakdown
$modifiedYears = $liDb->query("SELECT * FROM summary_by_modified_year ORDER BY modified_year")->fetchAll();

// Accessed year breakdown
$accessedYears = $liDb->query("SELECT * FROM summary_by_accessed_year ORDER BY accessed_year")->fetchAll();

// Scan history (last 10)
$scanHistory = $liDb->query("SELECT * FROM scan_runs ORDER BY started_at DESC LIMIT 10")->fetchAll();

/**
 * Format bytes to human-readable size.
 */
function formatSizeHuman(int $bytes): string
{
    if ($bytes >= 1073741824) {
        return number_format($bytes / 1073741824, 1) . ' GB';
    }
    if ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 1) . ' MB';
    }
    if ($bytes >= 1024) {
        return number_format($bytes / 1024, 1) . ' KB';
    }
    return $bytes . ' B';
}

$page_title = 'Learning Folder Inventory';
include __DIR__ . '/../includes/header.php';
?>

<style>
.collapse-horizontal { transition: none !important; }
#mainContent { transition: none !important; }
@media (max-width: 768px) {
    #filterSidebar { position: fixed; top: 0; left: 0; height: 100vh; z-index: 1050; width: 300px !important; }
    #mainContent { margin-left: 0 !important; width: 100% !important; }
}
.size-bar { display: inline-block; height: 10px; border-radius: 2px; vertical-align: middle; }
</style>

<div class="container-fluid">
    <div class="row">
        <!-- Sidebar -->
        <div class="col-md-3 bg-body-tertiary-subtle border-end p-4 collapse collapse-horizontal show" id="filterSidebar" style="min-height: 100vh;">

            <h2 class="h5 mb-3">Navigation</h2>
            <div class="list-group mb-4">
                <a href="<?= $base ?>/learning-inventory/" class="list-group-item list-group-item-action active">
                    <i class="bi bi-speedometer2 me-1" aria-hidden="true"></i> Dashboard
                </a>
                <a href="<?= $base ?>/learning-inventory/files.php" class="list-group-item list-group-item-action">
                    <i class="bi bi-file-earmark me-1" aria-hidden="true"></i> Browse Files
                </a>
                <a href="<?= $base ?>/learning-inventory/files.php?min_size=104857600" class="list-group-item list-group-item-action">
                    <i class="bi bi-file-earmark-arrow-up me-1" aria-hidden="true"></i> Large Files (100MB+)
                </a>
                <a href="<?= $base ?>/learning-inventory/files.php?filter=junk" class="list-group-item list-group-item-action">
                    <i class="bi bi-trash me-1" aria-hidden="true"></i> Junk Files
                </a>
                <a href="<?= $base ?>/learning-inventory/files.php?filter=dead_tech" class="list-group-item list-group-item-action">
                    <i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i> Dead Technology
                </a>
            </div>

            <?php if ($lastScan) : ?>
            <h2 class="h6 mb-3">Last Scan</h2>
            <ul class="list-unstyled small text-body-secondary mb-4">
                <li class="mb-1">
                    <span class="badge bg-<?= $lastScan['status'] === 'completed' ? 'success-subtle text-success-emphasis' : 'warning-subtle text-warning-emphasis' ?>"><?= ucfirst($lastScan['status']) ?></span>
                    <?= date('M j, Y g:i A', strtotime($lastScan['started_at'])) ?>
                </li>
                <li class="mb-1">Type: <?= htmlspecialchars($lastScan['scan_type']) ?></li>
                <li class="mb-1">Files: <?= number_format($lastScan['total_files']) ?></li>
                <li>Size: <?= formatSizeHuman($lastScan['total_size_bytes']) ?></li>
            </ul>
            <?php endif; ?>

            <?php if (!empty($scanHistory) && count($scanHistory) > 1) : ?>
            <h2 class="h6 mb-3">Scan History</h2>
            <ul class="list-unstyled small">
                <?php foreach ($scanHistory as $run) : ?>
                <li class="mb-2 text-body-secondary">
                    <span class="badge bg-<?= $run['status'] === 'completed' ? 'success-subtle text-success-emphasis' : 'warning-subtle text-warning-emphasis' ?>"><?= ucfirst($run['status']) ?></span>
                    <?= date('M j g:i A', strtotime($run['started_at'])) ?>
                    <br><span class="ms-4"><?= number_format($run['total_files']) ?> files, <?= formatSizeHuman($run['total_size_bytes']) ?></span>
                    <?php if ($run['files_added'] || $run['files_updated'] || $run['files_removed']) : ?>
                    <br><span class="ms-4">+<?= $run['files_added'] ?> / ~<?= $run['files_updated'] ?> / -<?= $run['files_removed'] ?></span>
                    <?php endif; ?>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>
        </div>

        <!-- Main Content -->
        <div class="col p-4" id="mainContent">
            <!-- Header -->
            <div class="bg-body-secondary-subtle p-4 rounded-top mb-0">
                <div class="d-flex align-items-center justify-content-between">
                    <div class="d-flex align-items-center">
                        <button class="btn btn-outline-secondary me-3" type="button"
                                data-bs-toggle="collapse" data-bs-target="#filterSidebar"
                                aria-expanded="true" aria-controls="filterSidebar"
                                aria-label="Toggle sidebar">
                            <i class="bi bi-layout-sidebar" aria-hidden="true"></i>
                        </button>
                        <div>
                            <h1 class="mb-2">Learning Folder Inventory</h1>
                            <p class="text-body-secondary mb-0">
                                <?= number_format($totals['files']) ?> files &middot;
                                <?= formatSizeHuman($totals['bytes']) ?> total
                                &middot; <code><?= htmlspecialchars(LEARNING_INVENTORY_SCAN_ROOT ?: '(scan root not configured)') ?></code>
                            </p>
                        </div>
                    </div>
                    <div>
                        <a href="<?= $base ?>/learning-inventory/export.php" class="btn btn-outline-secondary btn-sm">
                            <i class="bi bi-download me-1" aria-hidden="true"></i> Export CSV
                        </a>
                    </div>
                </div>
            </div>

            <!-- Summary Cards -->
            <div class="row g-3 mt-3">
                <div class="col-md-3">
                    <div class="card h-100">
                        <div class="card-body text-center">
                            <div class="fs-3 fw-bold"><?= number_format($totals['files']) ?></div>
                            <div class="small text-body-secondary">Total Files</div>
                            <div class="fs-6 text-body-secondary"><?= formatSizeHuman($totals['bytes']) ?></div>
                        </div>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="card h-100 border-warning">
                        <div class="card-body text-center">
                            <div class="fs-3 fw-bold text-warning-emphasis"><?= number_format($deadTechTotals['files']) ?></div>
                            <div class="small text-body-secondary">Dead Technology</div>
                            <div class="fs-6 text-danger-emphasis"><?= formatSizeHuman($deadTechTotals['bytes']) ?></div>
                        </div>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="card h-100">
                        <div class="card-body text-center">
                            <div class="fs-3 fw-bold"><?= number_format($junkTotals['files']) ?></div>
                            <div class="small text-body-secondary">Junk Files</div>
                            <div class="fs-6 text-body-secondary"><?= formatSizeHuman($junkTotals['bytes']) ?></div>
                        </div>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="card h-100 border-info">
                        <div class="card-body text-center">
                            <div class="fs-3 fw-bold text-info-emphasis"><?= number_format($staleTotals['files']) ?></div>
                            <div class="small text-body-secondary">Not Modified Since 2020</div>
                            <div class="fs-6 text-body-secondary"><?= formatSizeHuman($staleTotals['bytes']) ?></div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Folder Breakdown -->
            <div class="card mt-4">
                <div class="card-header">
                    <h2 class="h5 mb-0">Folders by Size</h2>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-sm table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <th class="ps-3">Folder</th>
                                    <th class="text-end">Files</th>
                                    <th class="text-end">Size</th>
                                    <th style="width: 30%;">% of Total</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($folders as $folder) :
                                    $pct = $totals['bytes'] > 0 ? ($folder['total_size_bytes'] / $totals['bytes']) * 100 : 0;
                                    $barPct = $maxFolderSize > 0 ? ($folder['total_size_bytes'] / $maxFolderSize) * 100 : 0;
                                    ?>
                                <tr>
                                    <td class="ps-3">
                                        <a href="<?= $base ?>/learning-inventory/folder-detail.php?path=<?= urlencode($folder['root_folder']) ?>" class="text-decoration-none">
                                            <i class="bi bi-folder me-1" aria-hidden="true"></i><?= htmlspecialchars($folder['root_folder']) ?>
                                        </a>
                                    </td>
                                    <td class="text-end"><?= number_format($folder['file_count']) ?></td>
                                    <td class="text-end text-nowrap"><?= formatSizeHuman($folder['total_size_bytes']) ?></td>
                                    <td>
                                        <span class="size-bar bg-primary-subtle" style="width: <?= number_format($barPct, 1) ?>%;"></span>
                                        <span class="small text-body-secondary"><?= number_format($pct, 1) ?>%</span>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- File Types -->
            <div class="card mt-4">
                <div class="card-header">
                    <h2 class="h5 mb-0">File Types by Size</h2>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-sm table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <th class="ps-3">Extension</th>
                                    <th class="text-end">Files</th>
                                    <th class="text-end">Size</th>
                                    <th style="width: 30%;">% of Total</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($extensions as $ext) :
                                    $pct = $totals['bytes'] > 0 ? ($ext['total_size_bytes'] / $totals['bytes']) * 100 : 0;
                                    $barPct = $maxExtSize > 0 ? ($ext['total_size_bytes'] / $maxExtSize) * 100 : 0;
                                    $isDeadTech = in_array($ext['extension'], ['.swf', '.flv', '.fla', '.dcr', '.dir']);
                                    ?>
                                <tr>
                                    <td class="ps-3">
                                        <a href="<?= $base ?>/learning-inventory/files.php?extension=<?= urlencode($ext['extension']) ?>" class="text-decoration-none">
                                            <code><?= htmlspecialchars($ext['extension']) ?></code>
                                        </a>
                                        <?php if ($isDeadTech) : ?>
                                            <span class="badge bg-warning-subtle text-warning-emphasis ms-1">dead tech</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end"><?= number_format($ext['file_count']) ?></td>
                                    <td class="text-end text-nowrap"><?= formatSizeHuman($ext['total_size_bytes']) ?></td>
                                    <td>
                                        <span class="size-bar bg-<?= $isDeadTech ? 'warning' : 'primary' ?>-subtle" style="width: <?= number_format($barPct, 1) ?>%;"></span>
                                        <span class="small text-body-secondary"><?= number_format($pct, 1) ?>%</span>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- Two-column: Modified Year + Accessed Year -->
            <div class="row mt-4">
                <div class="col-md-6">
                    <div class="card h-100">
                        <div class="card-header">
                            <h2 class="h5 mb-0">Files by Year Modified</h2>
                        </div>
                        <div class="card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-sm align-middle mb-0">
                                    <thead>
                                        <tr>
                                            <th class="ps-3">Year</th>
                                            <th class="text-end">Files</th>
                                            <th class="text-end pe-3">Size</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach (array_reverse($modifiedYears) as $row) : ?>
                                        <tr>
                                            <td class="ps-3"><?= htmlspecialchars($row['modified_year']) ?></td>
                                            <td class="text-end"><?= number_format($row['file_count']) ?></td>
                                            <td class="text-end pe-3"><?= formatSizeHuman($row['total_size_bytes']) ?></td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="card h-100">
                        <div class="card-header">
                            <h2 class="h5 mb-0">Files by Year Last Accessed</h2>
                        </div>
                        <div class="card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-sm align-middle mb-0">
                                    <thead>
                                        <tr>
                                            <th class="ps-3">Year</th>
                                            <th class="text-end">Files</th>
                                            <th class="text-end pe-3">Size</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach (array_reverse($accessedYears) as $row) : ?>
                                        <tr>
                                            <td class="ps-3"><?= htmlspecialchars($row['accessed_year']) ?></td>
                                            <td class="text-end"><?= number_format($row['file_count']) ?></td>
                                            <td class="text-end pe-3"><?= formatSizeHuman($row['total_size_bytes']) ?></td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
