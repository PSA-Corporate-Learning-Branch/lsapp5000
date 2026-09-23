<?php

/**
 * Content Inventory Dashboard
 *
 * Provides an overview of the production /Learning folder contents
 * based on periodic filesystem scans stored in the database.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/content_inventory_db.php';
require_once __DIR__ . '/../includes/content_inventory_service.php';
require_once __DIR__ . '/../includes/analytics_content_feed_service.php';

requireAuth(false);

$base = APP_BASE_PATH;
$liDb = getContentInventoryDb();

// Source filter
$source = trim($_GET['source'] ?? '');
if ($source !== '' && getContentInventorySource($source) === null) {
    $source = ''; // invalid source, show all
}

// SQL helpers for source scoping
$sourceWhere = $source !== '' ? "WHERE source = :source" : "";
$sourceParams = $source !== '' ? [':source' => $source] : [];

// Single-pass summary — counts + conditional sums computed in ONE table scan. This
// previously ran six separate full-table scans (existence check, total, junk, dead-tech,
// stale-modified, stale-accessed); on the full ~318k-row dataset under load that could
// exceed the 30s execution limit. One scan costs a fraction of that.
$summaryStmt = $liDb->prepare(
    "SELECT
        COUNT(*) AS total_files,
        COALESCE(SUM(size_bytes), 0) AS total_bytes,
        COALESCE(SUM(is_junk), 0) AS junk_files,
        COALESCE(SUM(CASE WHEN is_junk = 1 THEN size_bytes ELSE 0 END), 0) AS junk_bytes,
        COALESCE(SUM(is_dead_tech), 0) AS dead_files,
        COALESCE(SUM(CASE WHEN is_dead_tech = 1 THEN size_bytes ELSE 0 END), 0) AS dead_bytes,
        COALESCE(SUM(CASE WHEN modified_at < '2020-01-01' THEN 1 ELSE 0 END), 0) AS stale_mod_files,
        COALESCE(SUM(CASE WHEN modified_at < '2020-01-01' THEN size_bytes ELSE 0 END), 0) AS stale_mod_bytes,
        COALESCE(SUM(CASE WHEN accessed_at < '2020-01-01' THEN 1 ELSE 0 END), 0) AS stale_acc_files,
        COALESCE(SUM(CASE WHEN accessed_at < '2020-01-01' THEN size_bytes ELSE 0 END), 0) AS stale_acc_bytes
     FROM files " . $sourceWhere
);
$summaryStmt->execute($sourceParams);
$summary = $summaryStmt->fetch();

// Real usage from the analytics feed (#424): pages/downloads with no hits in 12 months.
analyticsContentFeedEnsureSchema($liDb);
$hitSummary = analyticsFileHitsSummary($liDb, $source !== '' ? $source : null);
$totalFiles = (int)$summary['total_files'];

if ($totalFiles === 0) {
    $page_title = 'Content Inventory';
    include __DIR__ . '/../includes/header.php';
    ?>
    <div class="container py-5 text-center">
        <h1 class="mb-3">Content Inventory<?= docInfoIcon('docs/guides/content-inventory.md', 'About Content Inventory') ?></h1>
        <p class="text-body-secondary">No file data loaded yet. Run the migration and CSV import:</p>
        <pre class="text-start d-inline-block bg-body-tertiary p-3 rounded">php tools/migrate_learning_inventory.php
php tools/import_learning_inventory_csv.php</pre>
    </div>
    <?php
    include __DIR__ . '/../includes/footer.php';
    exit;
}

// Summary stat cards — assembled from the single-pass query above (no extra scans).
$totals            = ['files' => $summary['total_files'],     'bytes' => $summary['total_bytes']];
$junkTotals        = ['files' => $summary['junk_files'],      'bytes' => $summary['junk_bytes']];
$deadTechTotals    = ['files' => $summary['dead_files'],      'bytes' => $summary['dead_bytes']];
$staleTotals       = ['files' => $summary['stale_mod_files'], 'bytes' => $summary['stale_mod_bytes']];
$staleAccessTotals = ['files' => $summary['stale_acc_files'], 'bytes' => $summary['stale_acc_bytes']];

// Last scan
$stmt = $liDb->prepare("SELECT * FROM scan_runs " . ($source !== '' ? "WHERE source = :source " : "") . "ORDER BY started_at DESC LIMIT 1");
$stmt->execute($sourceParams);
$lastScan = $stmt->fetch();

// Change-log size stat (#282). Guarded: the table appears with the migration /
// the scanner's self-healing schema.
$changeLogStats = null;
if ($liDb->query("SELECT name FROM sqlite_master WHERE type='table' AND name='scan_changes'")->fetchColumn()) {
    $clStmt = $liDb->prepare("SELECT COUNT(*) AS n, MIN(logged_at) AS since FROM scan_changes" . ($source !== '' ? " WHERE source = :source" : ""));
    $clStmt->execute($sourceParams);
    $clRow = $clStmt->fetch();
    if ($clRow && (int)$clRow['n'] > 0) {
        $changeLogStats = ['n' => (int)$clRow['n'], 'since' => (string)$clRow['since']];
    }
}

// Folder table sort (?sort=name|files|size + ?dir=asc|desc; size descending is the default)
$folderSort = $_GET['sort'] ?? 'size';
if (!in_array($folderSort, ['name', 'files', 'size'], true)) {
    $folderSort = 'size';
}
$folderDir = $_GET['dir'] ?? ($folderSort === 'name' ? 'asc' : 'desc');
if (!in_array($folderDir, ['asc', 'desc'], true)) {
    $folderDir = $folderSort === 'name' ? 'asc' : 'desc';
}
$sqlDir = strtoupper($folderDir);
$folderOrderBy = match ($folderSort) {
    'name'  => "root_folder COLLATE NOCASE $sqlDir",
    'files' => "file_count $sqlDir, root_folder COLLATE NOCASE ASC",
    default => "total_size_bytes $sqlDir, root_folder COLLATE NOCASE ASC",
};

// Folder breakdown (summary tables have source in composite key — aggregate across sources when unfiltered)
if ($source !== '') {
    $stmt = $liDb->prepare("SELECT root_folder, file_count, total_size_bytes FROM summary_by_folder WHERE source = :source ORDER BY $folderOrderBy");
    $stmt->execute($sourceParams);
} else {
    $stmt = $liDb->prepare("SELECT source, root_folder, SUM(file_count) as file_count, SUM(total_size_bytes) as total_size_bytes FROM summary_by_folder GROUP BY source, root_folder ORDER BY $folderOrderBy");
    $stmt->execute();
}
$folders = $stmt->fetchAll();
$maxFolderSize = $folders ? max(array_column($folders, 'total_size_bytes')) : 1;

// Extension breakdown (top 20)
if ($source !== '') {
    $stmt = $liDb->prepare("SELECT extension, file_count, total_size_bytes FROM summary_by_extension WHERE source = :source ORDER BY total_size_bytes DESC LIMIT 20");
    $stmt->execute($sourceParams);
} else {
    $stmt = $liDb->prepare("SELECT source, extension, SUM(file_count) as file_count, SUM(total_size_bytes) as total_size_bytes FROM summary_by_extension GROUP BY source, extension ORDER BY total_size_bytes DESC LIMIT 20");
    $stmt->execute();
}
$extensions = $stmt->fetchAll();
$maxExtSize = $extensions ? max(array_column($extensions, 'total_size_bytes')) : 1;

// Modified year breakdown
if ($source !== '') {
    $stmt = $liDb->prepare("SELECT modified_year, file_count, total_size_bytes FROM summary_by_modified_year WHERE source = :source ORDER BY modified_year");
    $stmt->execute($sourceParams);
} else {
    $stmt = $liDb->prepare("SELECT modified_year, SUM(file_count) as file_count, SUM(total_size_bytes) as total_size_bytes FROM summary_by_modified_year GROUP BY modified_year ORDER BY modified_year");
    $stmt->execute();
}
$modifiedYears = $stmt->fetchAll();

// Accessed year breakdown
if ($source !== '') {
    $stmt = $liDb->prepare("SELECT accessed_year, file_count, total_size_bytes FROM summary_by_accessed_year WHERE source = :source ORDER BY accessed_year");
    $stmt->execute($sourceParams);
} else {
    $stmt = $liDb->prepare("SELECT accessed_year, SUM(file_count) as file_count, SUM(total_size_bytes) as total_size_bytes FROM summary_by_accessed_year GROUP BY accessed_year ORDER BY accessed_year");
    $stmt->execute();
}
$accessedYears = $stmt->fetchAll();

// Scan history (last 10)
$stmt = $liDb->prepare("SELECT * FROM scan_runs " . ($source !== '' ? "WHERE source = :source " : "") . "ORDER BY started_at DESC LIMIT 10");
$stmt->execute($sourceParams);
$scanHistory = $stmt->fetchAll();

// Friendly label for a scan run's source (the dashboard scans both the intranet
// Learning folder and the public NonSSO folder into one DB, so runs need to say
// which side they belong to).
$scanSourceLabel = static function (?string $src): string {
    if ($src === null || $src === '') {
        return 'Unknown source';
    }
    $cfg = getContentInventorySource($src);
    return $cfg['label'] ?? ucfirst($src);
};

// formatSizeHuman() is provided by content_inventory_service.php

$page_title = 'Content Inventory';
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
        <div class="col-md-3 bg-body-tertiary border-end p-4 collapse collapse-horizontal show" id="filterSidebar" style="min-height: 100vh;">

            <?php $activePage = 'dashboard';
            include __DIR__ . '/includes/sidebar_nav.php'; ?>

            <?php $sourceExtra = $source !== '' ? '&source=' . urlencode($source) : ''; ?>
            <div class="list-group mb-4">
                <a href="<?= $base ?>/content-inventory/files.php?min_size=104857600<?= htmlspecialchars($sourceExtra) ?>" class="list-group-item list-group-item-action">
                    <i class="bi bi-file-earmark-arrow-up me-1" aria-hidden="true"></i> Large Files (100MB+)
                </a>
                <a href="<?= $base ?>/content-inventory/files.php?filter=junk<?= htmlspecialchars($sourceExtra) ?>" class="list-group-item list-group-item-action">
                    <i class="bi bi-trash me-1" aria-hidden="true"></i> Junk Files
                </a>
                <a href="<?= $base ?>/content-inventory/files.php?filter=dead_tech<?= htmlspecialchars($sourceExtra) ?>" class="list-group-item list-group-item-action">
                    <i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i> Dead Technology
                </a>
            </div>

            <?php if ($lastScan) :
                // The scan runs resumably across many invocations: totals
                // (total_files/size) are only written at finalize, so for an
                // in-progress run show live progress (files_scanned + the
                // add/update/remove tallies) instead of the misleading 0s.
                $lsCompleted = $lastScan['status'] === 'completed';
                $lsScanned   = (int)($lastScan['files_scanned'] ?? 0);
                $lsPhase     = $lastScan['phase'] ?? null;
                ?>
            <h2 class="h6 mb-3">Last Scan</h2>
            <ul class="list-unstyled small text-body-secondary mb-4">
                <li class="mb-1">
                    <span class="badge bg-<?= $lsCompleted ? 'success-subtle text-success-emphasis' : 'warning-subtle text-warning-emphasis' ?>"><?= ucfirst($lastScan['status']) ?></span>
                    <?php if (!$lsCompleted && $lsPhase) :
                        ?><span class="text-body-secondary">(<?= htmlspecialchars($lsPhase) ?>)</span><?php
                    endif; ?>
                    <?= date('M j, Y g:i A', strtotime($lastScan['started_at'])) ?>
                </li>
                <li class="mb-1">Folder: <strong><?= htmlspecialchars($scanSourceLabel($lastScan['source'] ?? null)) ?></strong></li>
                <li class="mb-1">Type: <?= htmlspecialchars($lastScan['scan_type']) ?></li>
                <?php if ($lsCompleted) : ?>
                <li class="mb-1">Files: <?= number_format($lastScan['total_files']) ?></li>
                <li>Size: <?= formatSizeHuman($lastScan['total_size_bytes']) ?></li>
                    <?php if ($lastScan['files_added'] || $lastScan['files_updated'] || $lastScan['files_removed']) : ?>
                <li class="mt-1"><a href="<?= $base ?>/content-inventory/scan-changes.php?run=<?= (int)$lastScan['id'] ?>"><?= number_format((int)$lastScan['files_added']) ?> added / <?= number_format((int)$lastScan['files_updated']) ?> updated / <?= number_format((int)$lastScan['files_removed']) ?> removed</a></li>
                    <?php else : ?>
                <li class="mt-1 fst-italic">no changes detected</li>
                    <?php endif; ?>
                <?php else : ?>
                <li class="mb-1">Scanned so far: <?= number_format($lsScanned) ?></li>
                    <?php if ($lastScan['files_added'] || $lastScan['files_updated'] || $lastScan['files_removed']) : ?>
                <li><a href="<?= $base ?>/content-inventory/scan-changes.php?run=<?= (int)$lastScan['id'] ?>"><?= number_format((int)$lastScan['files_added']) ?> added / <?= number_format((int)$lastScan['files_updated']) ?> updated / <?= number_format((int)$lastScan['files_removed']) ?> removed</a></li>
                    <?php endif; ?>
                <?php endif; ?>
            </ul>
            <?php endif; ?>

            <?php if (!empty($scanHistory) && count($scanHistory) > 1) : ?>
            <h2 class="h6 mb-3">Scan History</h2>
            <ul class="list-unstyled small">
                <?php foreach ($scanHistory as $run) :
                    $runCompleted = $run['status'] === 'completed';
                    // For an in-progress run, total_files is still 0 — show the
                    // number scanned so far instead.
                    $runCount = $runCompleted ? (int)$run['total_files'] : (int)($run['files_scanned'] ?? 0);
                    ?>
                <li class="mb-2 text-body-secondary">
                    <span class="badge bg-<?= $runCompleted ? 'success-subtle text-success-emphasis' : 'warning-subtle text-warning-emphasis' ?>"><?= ucfirst($run['status']) ?></span>
                    <?= date('M j g:i A', strtotime($run['started_at'])) ?>
                    <span class="ms-1">&middot; <?= htmlspecialchars($scanSourceLabel($run['source'] ?? null)) ?></span>
                    <br><span class="ms-4"><?= number_format($runCount) ?> <?= $runCompleted ? 'files, ' . formatSizeHuman($run['total_size_bytes']) : 'scanned' ?></span>
                    <?php if ($run['files_added'] || $run['files_updated'] || $run['files_removed']) : ?>
                    <br><span class="ms-4"><a href="<?= $base ?>/content-inventory/scan-changes.php?run=<?= (int)$run['id'] ?>"><?= number_format((int)$run['files_added']) ?> added / <?= number_format((int)$run['files_updated']) ?> updated / <?= number_format((int)$run['files_removed']) ?> removed</a></span>
                    <?php elseif ($runCompleted) : ?>
                    <br><span class="ms-4 fst-italic">no changes detected</span>
                    <?php endif; ?>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>

            <?php if ($changeLogStats) : ?>
            <p class="small text-body-secondary">
                Change log: <a href="<?= $base ?>/content-inventory/scan-changes.php<?= $source !== '' ? '?source=' . urlencode($source) : '' ?>"><?= number_format($changeLogStats['n']) ?> entries</a>
                since <?= date('M j, Y', strtotime($changeLogStats['since'])) ?>
            </p>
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
                            <h1 class="mb-2">Content Inventory<?= docInfoIcon('docs/guides/content-inventory.md', 'About Content Inventory') ?></h1>
                            <p class="text-body-secondary mb-0">
                                <?= number_format($totals['files']) ?> files &middot;
                                <?= formatSizeHuman($totals['bytes']) ?> total
                                <?php if ($source !== '') : ?>
                                    <?php $srcCfg = getContentInventorySource($source); ?>
                                    &middot; <strong><?= htmlspecialchars($srcCfg['label']) ?></strong>
                                    <?php if ($srcCfg['scan_root']) : ?>
                                        &middot; <code><?= htmlspecialchars($srcCfg['scan_root']) ?></code>
                                    <?php endif; ?>
                                <?php else : ?>
                                    &middot; All Sources
                                <?php endif; ?>
                            </p>
                        </div>
                    </div>
                    <div>
                        <a href="<?= $base ?>/content-inventory/export.php<?= $source !== '' ? '?source=' . htmlspecialchars(urlencode($source)) : '' ?>" class="btn btn-outline-secondary btn-sm">
                            <i class="bi bi-download me-1" aria-hidden="true"></i> Export CSV
                        </a>
                    </div>
                </div>
            </div>

            <!-- About -->
            <details class="mt-3">
                <summary class="btn btn-sm btn-outline-secondary">About this dashboard</summary>
                <div class="card card-body mt-2">
                    <p>
                        This dashboard tracks the contents of the production web server's static file folders &mdash;
                        hundreds of thousands of files accumulated over more than a decade. It helps identify what's
                        still in use, what's outdated (like Flash content), and what can safely be removed to prepare
                        for the server migration to OpenShift.
                    </p>
                    <p class="fw-semibold mb-2">How the cleanup process works:</p>
                    <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                        <span class="badge text-bg-secondary px-3 py-2">1. Scan</span>
                        <i class="bi bi-arrow-right text-body-secondary" aria-hidden="true"></i>
                        <span class="badge text-bg-primary px-3 py-2">2. Flag</span>
                        <i class="bi bi-arrow-right text-body-secondary" aria-hidden="true"></i>
                        <span class="badge text-bg-warning px-3 py-2">3. Review</span>
                        <i class="bi bi-arrow-right text-body-secondary" aria-hidden="true"></i>
                        <span class="badge text-bg-info px-3 py-2">4. Trash</span>
                        <i class="bi bi-arrow-right text-body-secondary" aria-hidden="true"></i>
                        <span class="badge text-bg-danger px-3 py-2">5. Purge</span>
                    </div>
                    <ol class="mb-3">
                        <li><strong>Scan</strong> &mdash; A nightly scanner reads the file system and records every file's name, size, type, and dates into a database.</li>
                        <li><strong>Flag</strong> &mdash; Using the file browser, you select files or entire folders and flag them for deletion with a reason.</li>
                        <li><strong>Review</strong> &mdash; A reviewer approves or rejects each flagged batch on the Deletion Queue page. Nothing is touched until approved.</li>
                        <li><strong>Trash</strong> &mdash; Approved files are moved to a dated trash folder (not deleted). They can be restored by reversing the move.</li>
                        <li><strong>Purge</strong> &mdash; After 30 days in trash, files are permanently deleted and removed from the database.</li>
                    </ol>
                    <p class="mb-0 small text-body-secondary">
                        <a href="https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/main/docs/content-inventory.md" class="text-body-secondary">
                            <i class="bi bi-github me-1" aria-hidden="true"></i>Full documentation on GitHub
                        </a>
                    </p>
                </div>
            </details>

            <!-- Summary Cards -->
            <div class="row row-cols-2 row-cols-md-3 row-cols-xl-6 g-3 mt-3">
                <div class="col">
                    <div class="card h-100">
                        <div class="card-body text-center">
                            <div class="fs-3 fw-bold"><?= number_format($totals['files']) ?></div>
                            <div class="small text-body-secondary">Total Files</div>
                            <div class="fs-6 text-body-secondary"><?= formatSizeHuman($totals['bytes']) ?></div>
                        </div>
                    </div>
                </div>
                <div class="col">
                    <div class="card h-100 border-warning">
                        <div class="card-body text-center">
                            <div class="fs-3 fw-bold text-warning-emphasis"><?= number_format($deadTechTotals['files']) ?></div>
                            <div class="small text-body-secondary">Dead Technology</div>
                            <div class="fs-6 text-danger-emphasis"><?= formatSizeHuman($deadTechTotals['bytes']) ?></div>
                        </div>
                    </div>
                </div>
                <div class="col">
                    <div class="card h-100">
                        <div class="card-body text-center">
                            <div class="fs-3 fw-bold"><?= number_format($junkTotals['files']) ?></div>
                            <div class="small text-body-secondary">Junk Files</div>
                            <div class="fs-6 text-body-secondary"><?= formatSizeHuman($junkTotals['bytes']) ?></div>
                        </div>
                    </div>
                </div>
                <div class="col">
                    <div class="card h-100 border-info">
                        <div class="card-body text-center">
                            <div class="fs-3 fw-bold text-info-emphasis"><?= number_format($staleTotals['files']) ?></div>
                            <div class="small text-body-secondary">Not Modified Since 2020</div>
                            <div class="fs-6 text-body-secondary"><?= formatSizeHuman($staleTotals['bytes']) ?></div>
                        </div>
                    </div>
                </div>
                <div class="col">
                    <div class="card h-100 border-info">
                        <div class="card-body text-center">
                            <div class="fs-3 fw-bold text-info-emphasis"><?= number_format($staleAccessTotals['files']) ?></div>
                            <div class="small text-body-secondary">Not Accessed Since 2020</div>
                            <div class="fs-6 text-body-secondary"><?= formatSizeHuman($staleAccessTotals['bytes']) ?></div>
                        </div>
                    </div>
                </div>
                <div class="col">
                    <div class="card h-100 <?= $hitSummary['updated_at'] ? 'border-primary' : '' ?>">
                        <div class="card-body text-center">
                            <?php if ($hitSummary['updated_at']) : ?>
                            <a href="<?= $base ?>/content-inventory/files.php?filter=nohits<?= $source !== '' ? '&source=' . urlencode($source) : '' ?>" class="text-decoration-none">
                                <div class="fs-3 fw-bold text-primary-emphasis"><?= number_format($hitSummary['no_hit_files']) ?></div>
                                <div class="small text-body-secondary">No Hits in 12 Months</div>
                            </a>
                            <div class="fs-6 text-body-secondary"><?= formatSizeHuman($hitSummary['no_hit_bytes']) ?> · of <?= number_format($hitSummary['countable_files']) ?> pages/downloads</div>
                            <?php else : ?>
                            <div class="fs-3 fw-bold text-body-secondary">—</div>
                            <div class="small text-body-secondary">No Hits in 12 Months</div>
                            <div class="fs-6 text-body-secondary">traffic feed not run yet</div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
            <?php if ($hitSummary['updated_at']) : ?>
            <p class="small text-body-secondary mt-2 mb-0">
                <i class="bi bi-info-circle me-1" aria-hidden="true"></i>
                "No hits" comes from the web server access logs via <a href="<?= $base ?>/analytics/">front-end analytics</a> and is the reliable staleness signal —
                NTFS last-access times are usually not maintained on the server. Only pages and downloads are counted; assets never register hits.
                Updated <?= htmlspecialchars($hitSummary['updated_at']) ?> UTC.
            </p>
            <?php endif; ?>

            <!-- Content Index (#307; admin-level since #426) -->
            <?php if (isAdmin()) :
                require_once __DIR__ . '/../includes/content_index_service.php';
                $ciStats = contentIndexStats($liDb, $source);
                ?>
            <div class="card mt-4">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h2 class="h5 mb-0">Content Index</h2>
                    <div class="d-flex gap-2">
                        <a href="<?= $base ?>/content-inventory/search.php<?= $source !== '' ? '?source=' . urlencode($source) : '' ?>" class="btn btn-sm btn-outline-secondary">
                            <i class="bi bi-search me-1" aria-hidden="true"></i> Search content
                        </a>
                        <a href="<?= $base ?>/content-inventory/links.php<?= $source !== '' ? '?source=' . urlencode($source) : '' ?>" class="btn btn-sm btn-outline-secondary">
                            <i class="bi bi-link-45deg me-1" aria-hidden="true"></i> Link reports
                        </a>
                    </div>
                </div>
                <div class="card-body">
                    <?php if ($ciStats['indexed_files'] === 0) : ?>
                        <p class="text-body-secondary mb-0">
                            <i class="bi bi-hourglass me-1" aria-hidden="true"></i>
                            No content indexed<?= $source !== '' ? ' for this source' : '' ?> yet — the
                            <code>content_index</code> task fills the index after each completed scan.
                        </p>
                    <?php else : ?>
                        <div class="row row-cols-2 row-cols-md-4 g-3 text-center">
                            <div class="col">
                                <div class="fs-4 fw-bold"><?= number_format($ciStats['indexed_files']) ?></div>
                                <div class="small text-body-secondary">Files indexed &middot; <?= formatSizeHuman($ciStats['content_bytes']) ?></div>
                            </div>
                            <div class="col">
                                <div class="fs-4 fw-bold"><?= number_format($ciStats['links']) ?></div>
                                <div class="small text-body-secondary">Links extracted</div>
                            </div>
                            <div class="col">
                                <div class="fs-4 fw-bold <?= $ciStats['broken_urls'] > 0 ? 'text-danger-emphasis' : '' ?>"><?= number_format($ciStats['broken_urls']) ?></div>
                                <div class="small text-body-secondary">
                                    <?php if ($ciStats['broken_urls'] > 0) : ?>
                                        <a href="<?= $base ?>/content-inventory/links.php?view=urls<?= $source !== '' ? '&amp;source=' . urlencode($source) : '' ?>">Dead URLs</a>
                                    <?php else : ?>
                                        Dead URLs
                                    <?php endif; ?>
                                    <span class="d-block"><?= number_format($ciStats['broken_files']) ?> missing in-package files</span>
                                </div>
                            </div>
                            <div class="col">
                                <div class="fs-4 fw-bold"><?= number_format($ciStats['external']) ?></div>
                                <div class="small text-body-secondary">External links</div>
                            </div>
                        </div>
                        <?php if ($ciStats['last_run'] !== null) : ?>
                        <p class="small text-body-secondary text-center mb-0 mt-3">
                            Last index run: <?= htmlspecialchars((string)$ciStats['last_run']['started_at']) ?>
                            (<?= htmlspecialchars((string)$ciStats['last_run']['source']) ?>,
                            <?= number_format((int)$ciStats['last_run']['worklist_remaining']) ?> remaining)
                        </p>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>

            <!-- Folder Breakdown -->
            <div class="card mt-4" id="folders">
                <div class="card-header">
                    <h2 class="h5 mb-0">Folders</h2>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-sm table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <?php if ($source === '') :
                                        ?><th class="ps-3">Source</th><?php
                                    endif; ?>
                                    <th class="<?= $source !== '' ? 'ps-3' : '' ?>"><?= contentSortHeaderLink('Folder', 'name', $folderSort, $folderDir, 'sort', 'dir', 'folders') ?></th>
                                    <th class="text-end"><?= contentSortHeaderLink('Files', 'files', $folderSort, $folderDir, 'sort', 'dir', 'folders', 'desc') ?></th>
                                    <th class="text-end"><?= contentSortHeaderLink('Size', 'size', $folderSort, $folderDir, 'sort', 'dir', 'folders', 'desc') ?></th>
                                    <th style="width: 30%;">% of Total</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($folders as $folder) :
                                    $pct = $totals['bytes'] > 0 ? ($folder['total_size_bytes'] / $totals['bytes']) * 100 : 0;
                                    $barPct = $maxFolderSize > 0 ? ($folder['total_size_bytes'] / $maxFolderSize) * 100 : 0;
                                    ?>
                                <tr>
                                    <?php if ($source === '') :
                                        $srcCfg = getContentInventorySource($folder['source']);
                                        ?>
                                    <td class="ps-3">
                                        <a href="<?= $base ?>/content-inventory/?source=<?= urlencode($folder['source']) ?>" class="text-decoration-none small"><?= htmlspecialchars($srcCfg['label'] ?? $folder['source']) ?></a>
                                    </td>
                                    <?php endif; ?>
                                    <td class="<?= $source !== '' ? 'ps-3' : '' ?>">
                                        <a href="<?= $base ?>/content-inventory/folder-detail.php?path=<?= htmlspecialchars(urlencode($folder['root_folder'])) ?>&amp;source=<?= htmlspecialchars(urlencode($source !== '' ? $source : $folder['source'])) ?>" class="text-decoration-none">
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
                                    <?php if ($source === '') :
                                        ?><th class="ps-3">Source</th><?php
                                    endif; ?>
                                    <th class="<?= $source !== '' ? 'ps-3' : '' ?>">Extension</th>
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
                                    <?php if ($source === '') :
                                        $extSrcCfg = getContentInventorySource($ext['source']);
                                        ?>
                                    <td class="ps-3">
                                        <a href="<?= $base ?>/content-inventory/?source=<?= urlencode($ext['source']) ?>" class="text-decoration-none small"><?= htmlspecialchars($extSrcCfg['label'] ?? $ext['source']) ?></a>
                                    </td>
                                    <?php endif; ?>
                                    <td class="<?= $source !== '' ? 'ps-3' : '' ?>">
                                        <a href="<?= $base ?>/content-inventory/files.php?extension=<?= htmlspecialchars(urlencode($ext['extension'])) ?>&amp;source=<?= htmlspecialchars(urlencode($source !== '' ? $source : $ext['source'])) ?>" class="text-decoration-none">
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
