<?php

/**
 * Content Inventory — File Browser
 *
 * Filterable, paginated file listing. Replaces the old kepler-large-file-finder.php.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/content_inventory_db.php';
require_once __DIR__ . '/../includes/content_inventory_service.php';
require_once __DIR__ . '/../includes/analytics_content_feed_service.php';

requireAuth(false);

$base = APP_BASE_PATH;
$liDb = getContentInventoryDb();
// Real usage per file from the analytics feed (#424); the table is created
// lazily so the browser works before the first nightly feed run.
analyticsContentFeedEnsureSchema($liDb);
$feedUpdatedAt = analyticsContentFeedUpdatedAt($liDb);
$baseUrl = LEARNING_INVENTORY_BASE_URL;
$scanRoot = LEARNING_INVENTORY_SCAN_ROOT ?: 'E:\\WebSites\\Prod\\BCPSA\\Intranet\\wwwroot\\Learning';

// Source filter
$source = trim($_GET['source'] ?? '');
if ($source !== '' && getContentInventorySource($source) === null) {
    $source = '';
}
if ($source !== '') {
    $srcCfg = getContentInventorySource($source);
    $baseUrl = $srcCfg['base_url'] ?? LEARNING_INVENTORY_BASE_URL;
    $scanRoot = $srcCfg['scan_root'] ?: $scanRoot;
}

// formatSizeHuman() is provided by includes/content_inventory_service.php

// ----- Filter parameters -----
$minSize = isset($_GET['min_size']) ? max(0, (int)$_GET['min_size']) : 0;
$extension = trim($_GET['extension'] ?? '');
$folder = trim($_GET['folder'] ?? '');
$filter = trim($_GET['filter'] ?? ''); // 'junk' or 'dead_tech'
$search = trim($_GET['search'] ?? '');
$dir = trim($_GET['dir'] ?? ''); // full directory prefix filter (Windows path)
$dirExact = ($_GET['dir_exact'] ?? '') === '1'; // match this directory exactly (direct files only)
$duplicatesOnly = ($_GET['duplicates'] ?? '') === '1'; // restrict to files that have duplicates
$sort = $_GET['sort'] ?? 'size_desc';
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 50;

// Preset size thresholds
$sizePresets = [
    0 => 'Any size',
    1048576 => '1 MB+',
    10485760 => '10 MB+',
    52428800 => '50 MB+',
    104857600 => '100 MB+',
    524288000 => '500 MB+',
    1073741824 => '1 GB+',
];

// Build query
$conditions = [];
$params = [];

if ($minSize > 0) {
    $conditions[] = 'f.size_bytes >= :min_size';
    $params[':min_size'] = $minSize;
}
if ($extension !== '') {
    $conditions[] = 'f.extension = :extension';
    $params[':extension'] = $extension;
}
if ($folder !== '') {
    $conditions[] = 'f.root_folder = :folder';
    $params[':folder'] = $folder;
}
if ($filter === 'junk') {
    $conditions[] = 'f.is_junk = 1';
} elseif ($filter === 'dead_tech') {
    $conditions[] = 'f.is_dead_tech = 1';
} elseif ($filter === 'nohits') {
    // Pages/downloads with no recorded traffic in 12 months — the honest
    // version of "not accessed since…", from the access logs.
    $conditions[] = '(fh.file_id IS NULL OR fh.hits_365d = 0) AND ' . analyticsCountableExtensionSql('f.extension');
}
if ($search !== '') {
    $conditions[] = 'f.name LIKE :search';
    $params[':search'] = '%' . $search . '%';
}
if ($dir !== '' && $dirExact) {
    // Direct files of exactly this directory (no descendants).
    $conditions[] = 'f.directory = :dir';
    $params[':dir'] = $dir;
} elseif ($dir !== '') {
    // Match files whose directory starts with this prefix (supports any depth)
    $conditions[] = 'f.directory LIKE :dir';
    $params[':dir'] = $dir . '%';
}
if ($source !== '') {
    $conditions[] = 'f.source = :source';
    $params[':source'] = $source;
}
if ($duplicatesOnly) {
    // Keep only files that share name + size + source with at least one other *live* file
    // (ignore already-trashed siblings, matching the duplicate badge/report counts).
    $conditions[] = "EXISTS (SELECT 1 FROM files d WHERE d.name = f.name AND d.size_bytes = f.size_bytes AND d.source = f.source AND d.id <> f.id AND (d.queue_status IS NULL OR d.queue_status != 'completed'))";
}

$whereClause = $conditions ? 'WHERE ' . implode(' AND ', $conditions) : '';

$orderBy = match ($sort) {
    'name_asc' => 'f.name ASC',
    'modified_desc' => 'f.modified_at DESC',
    'modified_asc' => 'f.modified_at ASC',
    'size_asc' => 'f.size_bytes ASC',
    'hits_desc' => 'COALESCE(fh.hits_365d, 0) DESC, f.size_bytes DESC',
    'lasthit_desc' => 'fh.last_hit_at DESC NULLS LAST, f.size_bytes DESC',
    default => 'f.size_bytes DESC',
};
$fromClause = 'files f LEFT JOIN file_hits fh ON fh.file_id = f.id';

// Count total matching
$countStmt = $liDb->prepare("SELECT COUNT(*) FROM $fromClause $whereClause");
$countStmt->execute($params);
$totalResults = (int)$countStmt->fetchColumn();

// Sum total size of matching
$sumStmt = $liDb->prepare("SELECT COALESCE(SUM(f.size_bytes), 0) FROM $fromClause $whereClause");
$sumStmt->execute($params);
$totalMatchingSize = (int)$sumStmt->fetchColumn();

$totalPages = max(1, (int)ceil($totalResults / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$stmt = $liDb->prepare("SELECT f.*, fh.hits_30d, fh.hits_365d, fh.last_hit_at FROM $fromClause $whereClause ORDER BY $orderBy LIMIT :limit OFFSET :offset");
foreach ($params as $k => $v) {
    $stmt->bindValue($k, $v);
}
$stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->execute();
$files = $stmt->fetchAll();

// Copy counts for the files on this page — drives the "N copies" duplicate badges.
$dupCounts = duplicateCountsForFiles($liDb, $files);

// Flash message from controller
$flash = getFlash();
$flashMessage = $flash['message'] ?? '';
$flashType = $flash['type'] ?? 'info';

// ----- Folder-aware navigation context -----
// Make this view a continuation of folder-detail.php: when we arrive with a folder
// (and optionally a deeper dir) render the same breadcrumb trail + folder title rather
// than a context-free "Browse Files" screen. Each crumb carries a ready-built URL; the
// last crumb is rendered as the active (unlinked) page.
// Each folder crumb links into the recursive folder view (folder-detail.php); the flat file
// list itself is the final, active crumb. The path is the directory relative to the root
// folder (e.g. "fin_mgmt/courses/excel_advanced").
$crumbs = [];
if ($folder !== '') {
    $relForCrumbs = $dir !== '' ? directoryToRelPath($dir, $folder) : $folder;
    $cum = '';
    foreach (explode('/', $relForCrumbs) as $segment) {
        if ($segment === '') {
            continue;
        }
        $cum = $cum === '' ? $segment : $cum . '/' . $segment;
        $crumbs[] = [
            'label' => $segment,
            'url' => $base . '/content-inventory/folder-detail.php?path=' . urlencode($cum)
                . ($source !== '' ? '&source=' . urlencode($source) : ''),
        ];
    }
}
$folderContext = $crumbs !== [];
$pageHeading = $folderContext ? $crumbs[array_key_last($crumbs)]['label'] : 'Browse Files';

// Contextual link to the duplicates report, scoped to the current source/folder/type.
$dupReportParams = [];
if ($source !== '') {
    $dupReportParams['source'] = $source;
}
if ($folder !== '') {
    $dupReportParams['root_folder'] = $folder;
}
if ($extension !== '') {
    $dupReportParams['extension'] = $extension;
}
$dupReportUrl = $base . '/content-inventory/duplicates.php'
    . ($dupReportParams !== [] ? '?' . http_build_query($dupReportParams) : '');

// Dropdown data
$allExtensions = $liDb->query("SELECT extension FROM summary_by_extension ORDER BY total_size_bytes DESC")->fetchAll(PDO::FETCH_COLUMN);
$allFolders = $liDb->query("SELECT root_folder FROM summary_by_folder ORDER BY total_size_bytes DESC")->fetchAll(PDO::FETCH_COLUMN);

// Build current query string for pagination
function buildQueryString(array $overrides = []): string
{
    $params = $_GET;
    foreach ($overrides as $k => $v) {
        if ($v === null || $v === '' || $v === 0) {
            unset($params[$k]);
        } else {
            $params[$k] = $v;
        }
    }
    unset($params['page']); // page is added by pagination links
    return http_build_query($params);
}

// fileToUrl() is provided by includes/content_inventory_service.php

$page_title = 'Browse Files — Content Inventory';
include __DIR__ . '/../includes/header.php';
?>

<style>
.collapse-horizontal { transition: none !important; }
#mainContent { transition: none !important; }
@media (max-width: 768px) {
    #filterSidebar { position: fixed; top: 0; left: 0; height: 100vh; z-index: 1050; width: 300px !important; }
    #mainContent { margin-left: 0 !important; width: 100% !important; }
}
</style>

<div class="container-fluid">
    <div class="row">
        <!-- Sidebar -->
        <div class="col-md-3 bg-body-tertiary border-end p-4 collapse collapse-horizontal show" id="filterSidebar" style="min-height: 100vh;">

            <?php $activePage = 'files';
            include __DIR__ . '/includes/sidebar_nav.php'; ?>

            <h2 class="h5 mb-3">Filters</h2>
            <form method="get">
                <!-- Search -->
                <div class="mb-3">
                    <label for="search" class="form-label fw-semibold">File name</label>
                    <input type="text" class="form-control" id="search" name="search"
                           value="<?= htmlspecialchars($search) ?>" placeholder="Search filenames...">
                </div>

                <!-- Source -->
                <div class="mb-3">
                    <label for="source" class="form-label fw-semibold">Source</label>
                    <select class="form-select" id="source" name="source">
                        <option value="">All sources</option>
                        <?php foreach (CONTENT_INVENTORY_SOURCES as $srcKey => $srcCfgItem) : ?>
                        <option value="<?= htmlspecialchars($srcKey) ?>" <?= $source === $srcKey ? 'selected' : '' ?>><?= htmlspecialchars($srcCfgItem['label']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <!-- Size threshold -->
                <div class="mb-3">
                    <label for="min_size" class="form-label fw-semibold">Minimum size</label>
                    <select class="form-select" id="min_size" name="min_size">
                        <?php foreach ($sizePresets as $val => $label) : ?>
                        <option value="<?= $val ?>" <?= $minSize === $val ? 'selected' : '' ?>><?= $label ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <!-- Extension -->
                <div class="mb-3">
                    <label for="extension" class="form-label fw-semibold">File type</label>
                    <select class="form-select" id="extension" name="extension">
                        <option value="">All types</option>
                        <?php foreach ($allExtensions as $ext) : ?>
                        <option value="<?= htmlspecialchars($ext) ?>" <?= $extension === $ext ? 'selected' : '' ?>><?= htmlspecialchars($ext) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <!-- Folder -->
                <div class="mb-3">
                    <label for="folder" class="form-label fw-semibold">Root folder</label>
                    <select class="form-select" id="folder" name="folder">
                        <option value="">All folders</option>
                        <?php foreach ($allFolders as $f) : ?>
                        <option value="<?= htmlspecialchars($f) ?>" <?= $folder === $f ? 'selected' : '' ?>><?= htmlspecialchars($f) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <!-- Quick filters -->
                <div class="mb-3">
                    <label for="filter" class="form-label fw-semibold">Category</label>
                    <select class="form-select" id="filter" name="filter">
                        <option value="">All files</option>
                        <option value="junk" <?= $filter === 'junk' ? 'selected' : '' ?>>Junk files only</option>
                        <option value="dead_tech" <?= $filter === 'dead_tech' ? 'selected' : '' ?>>Dead technology only</option>
                        <option value="nohits" <?= $filter === 'nohits' ? 'selected' : '' ?>>No hits in 12 months (pages &amp; downloads)</option>
                    </select>
                </div>

                <!-- Duplicates -->
                <div class="mb-3 form-check">
                    <input type="checkbox" class="form-check-input" id="duplicates" name="duplicates" value="1" <?= $duplicatesOnly ? 'checked' : '' ?>>
                    <label class="form-check-label fw-semibold" for="duplicates">Only files with duplicates</label>
                    <div class="form-text">Files that share a name and exact size with another file.</div>
                </div>

                <!-- Sort -->
                <div class="mb-3">
                    <label for="sort" class="form-label fw-semibold">Sort by</label>
                    <select class="form-select" id="sort" name="sort">
                        <option value="size_desc" <?= $sort === 'size_desc' ? 'selected' : '' ?>>Largest first</option>
                        <option value="size_asc" <?= $sort === 'size_asc' ? 'selected' : '' ?>>Smallest first</option>
                        <option value="modified_desc" <?= $sort === 'modified_desc' ? 'selected' : '' ?>>Newest modified</option>
                        <option value="modified_asc" <?= $sort === 'modified_asc' ? 'selected' : '' ?>>Oldest modified</option>
                        <option value="name_asc" <?= $sort === 'name_asc' ? 'selected' : '' ?>>Name A-Z</option>
                        <option value="hits_desc" <?= $sort === 'hits_desc' ? 'selected' : '' ?>>Most hits (12 mo)</option>
                        <option value="lasthit_desc" <?= $sort === 'lasthit_desc' ? 'selected' : '' ?>>Most recently hit</option>
                    </select>
                </div>

                <button type="submit" class="btn btn-primary w-100 mb-2">Apply Filters</button>
                <a href="<?= $base ?>/content-inventory/files.php<?= $source !== '' ? '?source=' . urlencode($source) : '' ?>" class="btn btn-secondary w-100">Clear All</a>
            </form>
        </div>

        <!-- Main Content -->
        <div class="col p-4" id="mainContent">
            <!-- Header -->
            <div class="bg-body-secondary-subtle p-4 rounded-top mb-0">
                <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
                    <div class="d-flex align-items-center">
                        <button class="btn btn-outline-secondary me-3" type="button"
                                data-bs-toggle="collapse" data-bs-target="#filterSidebar"
                                aria-expanded="true" aria-controls="filterSidebar"
                                aria-label="Toggle sidebar">
                            <i class="bi bi-layout-sidebar" aria-hidden="true"></i>
                        </button>
                        <div>
                            <nav aria-label="Breadcrumb">
                                <ol class="breadcrumb mb-1">
                                    <li class="breadcrumb-item"><a href="<?= $base ?>/content-inventory/<?= $source !== '' ? '?source=' . urlencode($source) : '' ?>">Inventory</a></li>
                                    <?php foreach ($crumbs as $bc) : ?>
                                    <li class="breadcrumb-item"><a href="<?= htmlspecialchars($bc['url']) ?>"><?= htmlspecialchars($bc['label']) ?></a></li>
                                    <?php endforeach; ?>
                                    <li class="breadcrumb-item active" aria-current="page"><?= $folderContext ? 'Files' : 'Browse files' ?></li>
                                </ol>
                            </nav>
                            <h1 class="mb-2">
                                <?php if ($folderContext) :
                                    ?><i class="bi bi-folder2-open me-2" aria-hidden="true"></i><?php
                                endif; ?><?= htmlspecialchars($pageHeading) ?>
                            </h1>
                            <p class="text-body-secondary mb-0">
                                <?php if ($folderContext) :
                                    ?><span class="me-1">Files &middot;</span><?php
                                endif; ?>
                                <?= number_format($totalResults) ?> file<?= $totalResults !== 1 ? 's' : '' ?>
                                &middot; <?= formatSizeHuman($totalMatchingSize) ?> total
                                <?php if ($duplicatesOnly) :
                                    ?> &middot; <span class="badge bg-info-subtle text-info-emphasis">Duplicates only</span><?php
                                endif; ?>
                                <?php if ($filter === 'junk') :
                                    ?> &middot; <span class="badge bg-secondary-subtle text-body-emphasis">Junk files</span><?php
                                endif; ?>
                                <?php if ($filter === 'dead_tech') :
                                    ?> &middot; <span class="badge bg-warning-subtle text-warning-emphasis">Dead technology</span><?php
                                endif; ?>
                                <?php if ($extension) :
                                    ?> &middot; <code><?= htmlspecialchars($extension) ?></code><?php
                                endif; ?>
                            </p>
                        </div>
                    </div>
                    <div class="d-flex align-items-center gap-2">
                        <?php if ($folderContext) : ?>
                        <a href="<?= htmlspecialchars($crumbs[0]['url']) ?>" class="btn btn-outline-secondary btn-sm" title="Back to the folder overview">
                            <i class="bi bi-folder2-open me-1" aria-hidden="true"></i> Folder overview
                        </a>
                        <?php endif; ?>
                        <a href="<?= htmlspecialchars($dupReportUrl) ?>" class="btn btn-outline-secondary btn-sm" title="Find duplicate files<?= $folderContext ? ' in this folder' : '' ?>">
                            <i class="bi bi-files me-1" aria-hidden="true"></i> Find duplicates
                        </a>
                        <a href="<?= $base ?>/content-inventory/export.php?<?= buildQueryString() ?>" class="btn btn-outline-secondary btn-sm">
                            <i class="bi bi-download me-1" aria-hidden="true"></i> Export CSV
                        </a>
                    </div>
                </div>
            </div>

            <?php if ($flashMessage) : ?>
                <div class="alert alert-<?= htmlspecialchars($flashType) ?> alert-dismissible mt-3" role="alert">
                    <?= htmlspecialchars($flashMessage) ?>
                </div>
            <?php endif; ?>

            <!-- Course content folder (root-folder context only) -->
            <?php if ($folder !== '') :
                $assignFolder = $folder;
                $assignReturnUrl = $_SERVER['REQUEST_URI'];
                include __DIR__ . '/includes/course_assign_card.php';
            endif; ?>

            <!-- Results Table -->
            <form id="flag-form" method="post" action="<?= $base ?>/content-inventory/controller.php">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="flag_files">
                <input type="hidden" name="source" value="<?= htmlspecialchars($source) ?>">
                <input type="hidden" name="return_url" value="<?= htmlspecialchars($_SERVER['REQUEST_URI']) ?>">

            <div class="card mt-3">
                <div class="card-body p-0">
                    <?php if (empty($files)) : ?>
                        <div class="text-center text-body-secondary py-5">
                            <i class="bi bi-search fs-1 d-block mb-3" aria-hidden="true"></i>
                            <p class="mb-0">No files match the current filters.</p>
                        </div>
                    <?php else : ?>
                    <div class="table-responsive">
                        <table class="table table-sm table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <th class="ps-3" style="width: 2rem;"><span class="visually-hidden">Select</span></th>
                                    <th>Name</th>
                                    <th>Folder</th>
                                    <th class="text-end">Size</th>
                                    <th>Copies</th>
                                    <th>Modified</th>
                                    <th class="text-end"><abbr title="Requests recorded by front-end analytics in the last 12 months (pages and downloads only)<?= $feedUpdatedAt ? '; updated ' . htmlspecialchars($feedUpdatedAt) . ' UTC' : '' ?>" class="text-decoration-none">Hits (12 mo)</abbr></th>
                                    <th>Last hit</th>
                                    <th>Flags</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($files as $file) :
                                    $fileSrcCfg = getContentInventorySource($file['source'] ?? 'learning');
                                    $fileBaseUrl = $fileSrcCfg['base_url'] ?? '';
                                    $fileScanRoot = $fileSrcCfg['scan_root'] ?: $scanRoot;
                                    $url = fileToUrl($file['full_path'], $fileScanRoot, $fileBaseUrl);
                                    $queued = $file['queue_status'] ?? null;
                                    ?>
                                <tr>
                                    <td class="ps-3">
                                        <input type="checkbox" name="file_ids[]" value="<?= $file['id'] ?>"
                                               class="form-check-input"
                                               <?= $queued ? 'disabled' : '' ?>
                                               aria-label="Select <?= htmlspecialchars($file['name']) ?>">
                                    </td>
                                    <td>
                                        <a href="<?= htmlspecialchars($url) ?>" target="_blank" rel="noopener" class="text-decoration-none" title="<?= htmlspecialchars($file['full_path']) ?>">
                                            <?= htmlspecialchars($file['name']) ?>
                                        </a>
                                        <br><code class="small text-body-secondary"><?= htmlspecialchars($file['extension']) ?></code>
                                    </td>
                                    <td class="small">
                                        <?php $fileRel = directoryToRelPath($file['directory'], $file['root_folder']); ?>
                                        <a href="<?= $base ?>/content-inventory/folder-detail.php?path=<?= urlencode($fileRel) ?><?= $source !== '' ? '&source=' . urlencode($source) : '' ?>"
                                           class="text-decoration-none text-body-secondary" title="<?= htmlspecialchars($file['directory']) ?>">
                                            <?= htmlspecialchars($fileRel) ?>
                                        </a>
                                    </td>
                                    <td class="text-end text-nowrap"><?= formatSizeHuman($file['size_bytes']) ?></td>
                                    <td>
                                        <?php
                                        $dupKey = duplicateGroupKey((string)$file['name'], (int)$file['size_bytes'], (string)($file['source'] ?? 'learning'));
                                        $copies = $dupCounts[$dupKey] ?? 1;
                                        if ($copies > 1) :
                                            $locUrl = $base . '/content-inventory/duplicates.php?name=' . urlencode($file['name'])
                                                . '&size=' . (int)$file['size_bytes']
                                                . '&source=' . urlencode($file['source'] ?? 'learning');
                                            ?>
                                        <a href="<?= htmlspecialchars($locUrl) ?>" class="badge bg-info-subtle text-info-emphasis text-decoration-none"
                                           title="<?= number_format($copies) ?> identical copies (same name &amp; size) — view all locations">
                                            <i class="bi bi-files me-1" aria-hidden="true"></i><?= number_format($copies) ?>
                                        </a>
                                        <?php else : ?>
                                        <span class="text-body-secondary">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="small text-nowrap"><?= $file['modified_at'] ? date('M j, Y', strtotime($file['modified_at'])) : '—' ?></td>
                                    <?php if (analyticsIsCountableExtension($file['extension'])) : ?>
                                    <td class="text-end small text-nowrap"><?= number_format((int)($file['hits_365d'] ?? 0)) ?><?php if ((int)($file['hits_30d'] ?? 0) > 0) :
                                        ?> <span class="text-body-secondary">(<?= number_format((int)$file['hits_30d']) ?> · 30d)</span><?php
                                                                           endif; ?></td>
                                    <td class="small text-nowrap"><?= !empty($file['last_hit_at']) ? date('M j, Y', strtotime($file['last_hit_at'] . ' UTC')) : '<span class="text-body-secondary">none</span>' ?></td>
                                    <?php else : ?>
                                    <td class="text-end small text-body-secondary" title="Assets are not counted (only pages and downloads)">—</td>
                                    <td class="small text-body-secondary">—</td>
                                    <?php endif; ?>
                                    <td>
                                        <?php if ($queued === 'pending') : ?>
                                            <span class="badge bg-info-subtle text-info-emphasis">queued</span>
                                        <?php elseif ($queued === 'approved') : ?>
                                            <span class="badge bg-danger-subtle text-danger-emphasis">approved</span>
                                        <?php elseif ($queued === 'completed') : ?>
                                            <span class="badge bg-secondary-subtle text-body-emphasis">trashed</span>
                                        <?php endif; ?>
                                        <?php if ($file['is_dead_tech']) : ?>
                                            <span class="badge bg-warning-subtle text-warning-emphasis">dead tech</span>
                                        <?php endif; ?>
                                        <?php if ($file['is_junk']) : ?>
                                            <span class="badge bg-secondary-subtle text-body-emphasis">junk</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>
                </div>

                <?php if ($totalPages > 1) : ?>
                <div class="card-footer">
                    <nav aria-label="File list pagination">
                        <ul class="pagination pagination-sm justify-content-center mb-0">
                            <?php if ($page > 1) : ?>
                            <li class="page-item">
                                <a class="page-link" href="?<?= buildQueryString() ?>&page=<?= $page - 1 ?>">Previous</a>
                            </li>
                            <?php endif; ?>

                            <?php
                            $startPage = max(1, $page - 3);
                            $endPage = min($totalPages, $page + 3);
                            if ($startPage > 1) : ?>
                                <li class="page-item"><a class="page-link" href="?<?= buildQueryString() ?>&page=1">1</a></li>
                                <?php if ($startPage > 2) :
                                    ?><li class="page-item disabled"><span class="page-link">&hellip;</span></li><?php
                                endif; ?>
                            <?php endif; ?>

                            <?php for ($i = $startPage; $i <= $endPage; $i++) : ?>
                            <li class="page-item <?= $i === $page ? 'active' : '' ?>">
                                <a class="page-link" href="?<?= buildQueryString() ?>&page=<?= $i ?>"><?= $i ?></a>
                            </li>
                            <?php endfor; ?>

                            <?php if ($endPage < $totalPages) : ?>
                                <?php if ($endPage < $totalPages - 1) :
                                    ?><li class="page-item disabled"><span class="page-link">&hellip;</span></li><?php
                                endif; ?>
                                <li class="page-item"><a class="page-link" href="?<?= buildQueryString() ?>&page=<?= $totalPages ?>"><?= $totalPages ?></a></li>
                            <?php endif; ?>

                            <?php if ($page < $totalPages) : ?>
                            <li class="page-item">
                                <a class="page-link" href="?<?= buildQueryString() ?>&page=<?= $page + 1 ?>">Next</a>
                            </li>
                            <?php endif; ?>
                        </ul>
                    </nav>
                    <p class="text-center text-body-secondary small mt-2 mb-0">
                        Page <?= $page ?> of <?= number_format($totalPages) ?> (<?= number_format($totalResults) ?> files)
                    </p>
                </div>
                <?php endif; ?>

                <?php if (!empty($files)) : ?>
                <div class="card-footer d-flex align-items-center gap-3">
                    <label for="flag-reason" class="form-label mb-0 text-nowrap fw-semibold">Reason:</label>
                    <input type="text" id="flag-reason" name="reason" class="form-control form-control-sm"
                           placeholder="e.g., Obsolete Flash content">
                    <button type="submit" class="btn btn-outline-danger btn-sm text-nowrap">
                        <i class="bi bi-flag me-1" aria-hidden="true"></i> Flag Selected
                    </button>
                </div>
                <?php endif; ?>
            </div>
            </form>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
