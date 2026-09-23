<?php

/**
 * Content Inventory — Folder Detail
 *
 * Recursive folder navigator: at any depth, shows the current folder's immediate
 * subfolders (sized over their whole subtree) and the files that live directly in it —
 * never descendant files merged into one flat list. The folder is identified by a
 * forward-slash relative path beginning at the root folder (e.g. "fin_mgmt/courses/excel").
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/content_inventory_db.php';
require_once __DIR__ . '/../includes/content_inventory_service.php';
require_once __DIR__ . '/../includes/analytics_content_feed_service.php';

requireAuth(false);

$base = APP_BASE_PATH;
$liDb = getContentInventoryDb();
$baseUrl = LEARNING_INVENTORY_BASE_URL;
$scanRoot = LEARNING_INVENTORY_SCAN_ROOT ?: 'E:\\WebSites\\Prod\\BCPSA\\Intranet\\wwwroot\\Learning';
// formatSizeHuman() / folderListing() are provided by content_inventory_service.php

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
$sourceQsAmp = $source !== '' ? '&source=' . urlencode($source) : '';

// Relative path (forward-slash), e.g. "fin_mgmt" or "fin_mgmt/courses/excel".
$relPath = trim(str_replace('\\', '/', trim($_GET['path'] ?? '')), '/');
if ($relPath === '') {
    header('Location: ' . $base . '/content-inventory/' . ($source !== '' ? '?source=' . urlencode($source) : ''));
    exit;
}

// Table sorts (?sub_sort/?sub_dir for Subfolders, ?file_sort/?file_dir for the
// direct-files table; size descending is the default for both). folderListing()
// whitelists the values; parsing them here too keeps the header links honest.
$subSort = in_array($_GET['sub_sort'] ?? '', ['name', 'files', 'size'], true) ? $_GET['sub_sort'] : 'size';
$subDir  = in_array($_GET['sub_dir'] ?? '', ['asc', 'desc'], true) ? $_GET['sub_dir'] : ($subSort === 'name' ? 'asc' : 'desc');
$fileSort = in_array($_GET['file_sort'] ?? '', ['name', 'modified', 'size'], true) ? $_GET['file_sort'] : 'size';
$fileDir  = in_array($_GET['file_dir'] ?? '', ['asc', 'desc'], true) ? $_GET['file_dir'] : ($fileSort === 'name' ? 'asc' : 'desc');

$listing = folderListing($liDb, $relPath, $source, [
    'subdir_sort' => $subSort,
    'subdir_dir' => $subDir,
    'file_sort' => $fileSort,
    'file_dir' => $fileDir,
]);
if ($listing === null) {
    $page_title = 'Folder Not Found — Content Inventory';
    include __DIR__ . '/../includes/header.php';
    echo '<div class="container py-5 text-center">';
    echo '<h1>Folder Not Found</h1>';
    echo '<p class="text-body-secondary">No files found for folder <code>' . htmlspecialchars($relPath) . '</code>.</p>';
    echo '<a href="' . $base . '/content-inventory/' . ($source !== '' ? '?source=' . htmlspecialchars(urlencode($source)) : '') . '" class="btn btn-primary">Back to Inventory</a>';
    echo '</div>';
    include __DIR__ . '/../includes/footer.php';
    exit;
}

$relPath     = $listing['rel_path']; // canonical (DB) casing
$rootFolder  = $listing['root_folder'];
$segments    = $listing['segments'];
$currentDir  = $listing['current_dir'];
$sep         = $listing['sep'];
$subdirs     = $listing['subdirs'];
$directFiles = $listing['direct_files'];
$directTotal = $listing['direct_total'];
$totalFiles  = $listing['total_files'];
$totalBytes  = $listing['total_bytes'];
$folderName  = $segments[count($segments) - 1];

// Subtree predicate shared by the extension / dead-tech rollups.
$curWithSep = $currentDir . $sep;
$plen = strlen($curWithSep);
$subtreeSql = 'root_folder = :root AND (directory = :cur OR substr(directory, 1, :plen) = :curws)'
    . ($source !== '' ? ' AND source = :source' : '');
$bindSubtree = static function (PDOStatement $stmt) use ($rootFolder, $currentDir, $plen, $curWithSep, $source): void {
    $stmt->bindValue(':root', $rootFolder);
    $stmt->bindValue(':cur', $currentDir);
    $stmt->bindValue(':plen', $plen, PDO::PARAM_INT);
    $stmt->bindValue(':curws', $curWithSep);
    if ($source !== '') {
        $stmt->bindValue(':source', $source);
    }
};

// Extension breakdown (this folder + below)
$extStmt = $liDb->prepare("SELECT extension, COUNT(*) AS file_count, SUM(size_bytes) AS total_size_bytes
    FROM files WHERE $subtreeSql GROUP BY extension ORDER BY total_size_bytes DESC LIMIT 15");
$bindSubtree($extStmt);
$extStmt->execute();
$extensions = $extStmt->fetchAll();

// Dead-tech rollup (this folder + below)
$deadStmt = $liDb->prepare("SELECT COUNT(*) AS files, COALESCE(SUM(size_bytes), 0) AS bytes
    FROM files WHERE $subtreeSql AND is_dead_tech = 1");
$bindSubtree($deadStmt);
$deadStmt->execute();
$deadTech = $deadStmt->fetch();

// Real usage from the analytics feed (#424): subtree totals + per-file rows.
analyticsContentFeedEnsureSchema($liDb);
$traffic = analyticsFileHitsSubtreeTotals($liDb, $subtreeSql, $bindSubtree);
$fileHits = analyticsFileHitsFor($liDb, array_map(fn($f) => (int)$f['id'], $directFiles));
$feedUpdatedAt = analyticsContentFeedUpdatedAt($liDb);

// Breadcrumb trail: cumulative relative paths.
$crumbs = [];
$cum = '';
foreach ($segments as $seg) {
    $cum = $cum === '' ? $seg : $cum . '/' . $seg;
    $crumbs[] = ['label' => $seg, 'rel' => $cum];
}

// Link helpers
$folderUrl = static function (string $rel) use ($base, $sourceQsAmp): string {
    return $base . '/content-inventory/folder-detail.php?path=' . urlencode($rel) . $sourceQsAmp;
};
$filesUnderHereUrl = $base . '/content-inventory/files.php?folder=' . urlencode($rootFolder)
    . '&dir=' . urlencode($currentDir) . $sourceQsAmp;
// Direct-files-only flat view (this folder, not its subfolders) — for when the direct list is capped.
$filesDirectUrl = $base . '/content-inventory/files.php?folder=' . urlencode($rootFolder)
    . '&dir=' . urlencode($currentDir) . '&dir_exact=1' . $sourceQsAmp;

// Flash message from controller
$flash = getFlash();
$flashMessage = $flash['message'] ?? '';
$flashType = $flash['type'] ?? 'info';

$page_title = htmlspecialchars($folderName) . ' — Content Inventory';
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

            <?php $activePage = 'folders';
            include __DIR__ . '/includes/sidebar_nav.php'; ?>

            <!-- Folder stats -->
            <h2 class="h6 mb-3">Folder Summary</h2>
            <ul class="list-unstyled small text-body-secondary mb-4">
                <li class="mb-1"><strong><?= number_format($totalFiles) ?></strong> files (incl. subfolders)</li>
                <li class="mb-1"><strong><?= formatSizeHuman($totalBytes) ?></strong> total size</li>
                <li class="mb-1"><strong><?= count($subdirs) ?></strong> subfolders</li>
                <li class="mb-1 mt-2">
                    <strong><?= number_format($traffic['hits_365d']) ?></strong> hits in 12 months
                    <?php if ($traffic['hits_30d'] > 0) :
                        ?>(<?= number_format($traffic['hits_30d']) ?> in 30 days)<?php
                    endif; ?>
                    <?php if ($traffic['last_hit_at']) :
                        ?><br>last hit <?= htmlspecialchars(date('M j, Y', strtotime($traffic['last_hit_at'] . ' UTC'))) ?><?php
                    endif; ?>
                    <?php if ($feedUpdatedAt === null) :
                        ?><br><span class="fst-italic">traffic feed has not run yet</span><?php
                    endif; ?>
                </li>
                <?php if ($traffic['countable_files'] > 0) : ?>
                <li class="mb-1">
                    <a href="<?= $base ?>/content-inventory/files.php?folder=<?= urlencode($rootFolder) ?>&dir=<?= urlencode($currentDir) ?>&filter=nohits<?= $sourceQsAmp ?>" class="text-decoration-none">
                        <strong><?= number_format($traffic['countable_no_hits']) ?></strong> of <?= number_format($traffic['countable_files']) ?> pages/downloads with no hits
                    </a>
                </li>
                <?php endif; ?>
                <?php if ($deadTech['files'] > 0) : ?>
                <li class="mb-1">
                    <span class="badge bg-warning-subtle text-warning-emphasis"><?= number_format($deadTech['files']) ?> dead tech files</span>
                    (<?= formatSizeHuman($deadTech['bytes']) ?>)
                </li>
                <?php endif; ?>
            </ul>

            <!-- Extension breakdown -->
            <?php if (!empty($extensions)) : ?>
            <h2 class="h6 mb-3">File Types</h2>
            <ul class="list-unstyled small">
                <?php foreach ($extensions as $ext) : ?>
                <li class="d-flex justify-content-between mb-1">
                    <span>
                        <a href="<?= htmlspecialchars($filesUnderHereUrl) ?>&amp;extension=<?= urlencode($ext['extension']) ?>" class="text-decoration-none">
                            <code><?= htmlspecialchars($ext['extension'] ?: '(none)') ?></code>
                        </a>
                        <span class="text-body-secondary">(<?= $ext['file_count'] ?>)</span>
                    </span>
                    <span class="text-body-secondary"><?= formatSizeHuman($ext['total_size_bytes']) ?></span>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>
        </div>

        <!-- Main Content -->
        <div class="col p-4" id="mainContent">
            <!-- Header -->
            <div class="bg-body-secondary-subtle p-4 rounded-top mb-0">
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
                                <li class="breadcrumb-item"><a href="<?= $base ?>/content-inventory/<?= $source !== '' ? '?source=' . htmlspecialchars(urlencode($source)) : '' ?>">Inventory</a></li>
                                <?php foreach ($crumbs as $i => $bc) :
                                    $isLast = ($i === count($crumbs) - 1); ?>
                                <li class="breadcrumb-item<?= $isLast ? ' active' : '' ?>"<?= $isLast ? ' aria-current="page"' : '' ?>>
                                    <?php if (!$isLast) :
                                        ?><a href="<?= htmlspecialchars($folderUrl($bc['rel'])) ?>"><?= htmlspecialchars($bc['label']) ?></a><?php
                                    else :
                                        ?><?= htmlspecialchars($bc['label']) ?><?php
                                    endif; ?>
                                </li>
                                <?php endforeach; ?>
                            </ol>
                        </nav>
                        <h1 class="mb-0"><i class="bi bi-folder me-2" aria-hidden="true"></i><?= htmlspecialchars($folderName) ?></h1>
                        <p class="text-body-secondary mb-0 mt-1">
                            <?= number_format($totalFiles) ?> files (incl. subfolders) &middot; <?= formatSizeHuman($totalBytes) ?>
                        </p>
                    </div>
                </div>
            </div>

            <?php if ($flashMessage) : ?>
                <div class="alert alert-<?= htmlspecialchars($flashType) ?> mt-3" role="alert">
                    <?= htmlspecialchars($flashMessage) ?>
                </div>
            <?php endif; ?>

            <!-- Course content folder -->
            <?php
            $assignFolder = $relPath;
            $assignReturnUrl = $_SERVER['REQUEST_URI'];
            include __DIR__ . '/includes/course_assign_card.php';
            ?>

            <!-- Flag this folder (and everything under it) -->
            <form method="post" action="<?= $base ?>/content-inventory/controller.php" class="card mt-3">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="flag_folder">
                <input type="hidden" name="flag_root" value="<?= htmlspecialchars($rootFolder) ?>">
                <input type="hidden" name="flag_dir" value="<?= htmlspecialchars($currentDir) ?>">
                <input type="hidden" name="flag_label" value="<?= htmlspecialchars($relPath) ?>">
                <input type="hidden" name="source" value="<?= htmlspecialchars($source) ?>">
                <input type="hidden" name="return_url" value="<?= htmlspecialchars($_SERVER['REQUEST_URI']) ?>">
                <div class="card-body d-flex align-items-center gap-3 flex-wrap">
                    <i class="bi bi-folder-x text-danger fs-5" aria-hidden="true"></i>
                    <span>Flag all <strong><?= number_format($totalFiles) ?> files</strong> (<?= formatSizeHuman($totalBytes) ?>) in <strong><?= htmlspecialchars($folderName) ?></strong> and its subfolders for deletion</span>
                    <label for="folder-reason" class="form-label mb-0 text-nowrap fw-semibold ms-auto">Reason:</label>
                    <input type="text" id="folder-reason" name="reason" class="form-control form-control-sm" style="max-width: 300px;"
                           placeholder="e.g., Obsolete test folder">
                    <button type="submit" class="btn btn-outline-danger btn-sm text-nowrap">
                        <i class="bi bi-flag me-1" aria-hidden="true"></i> Flag Folder
                    </button>
                </div>
            </form>

            <!-- Subfolders -->
            <?php if (!empty($subdirs)) : ?>
            <div class="card mt-3" id="subfolders">
                <div class="card-header">
                    <h2 class="h5 mb-0">Subfolders (<?= count($subdirs) ?>)</h2>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-sm table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <th class="ps-3"><?= contentSortHeaderLink('Folder', 'name', $subSort, $subDir, 'sub_sort', 'sub_dir', 'subfolders') ?></th>
                                    <th class="text-end"><?= contentSortHeaderLink('Files', 'files', $subSort, $subDir, 'sub_sort', 'sub_dir', 'subfolders', 'desc') ?></th>
                                    <th class="text-end"><?= contentSortHeaderLink('Size', 'size', $subSort, $subDir, 'sub_sort', 'sub_dir', 'subfolders', 'desc') ?></th>
                                    <th style="width: 25%;"><span class="visually-hidden">Size bar</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php
                                $maxSubdirSize = $subdirs ? max(array_column($subdirs, 'total_size_bytes')) : 1;
                                foreach ($subdirs as $sub) :
                                    $barPct = $maxSubdirSize > 0 ? ($sub['total_size_bytes'] / $maxSubdirSize) * 100 : 0;
                                    ?>
                                <tr>
                                    <td class="ps-3">
                                        <a href="<?= htmlspecialchars($folderUrl($relPath . '/' . $sub['name'])) ?>" class="text-decoration-none">
                                            <i class="bi bi-folder me-1" aria-hidden="true"></i><?= htmlspecialchars($sub['name']) ?>
                                        </a>
                                    </td>
                                    <td class="text-end"><?= number_format($sub['file_count']) ?></td>
                                    <td class="text-end text-nowrap"><?= formatSizeHuman($sub['total_size_bytes']) ?></td>
                                    <td>
                                        <span class="size-bar bg-primary-subtle" style="width: <?= number_format($barPct, 1) ?>%;"></span>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <!-- Files directly in this folder -->
            <?php if (!empty($directFiles)) : ?>
            <form method="post" action="<?= $base ?>/content-inventory/controller.php">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="flag_files">
                <input type="hidden" name="source" value="<?= htmlspecialchars($source) ?>">
                <input type="hidden" name="return_url" value="<?= htmlspecialchars($_SERVER['REQUEST_URI']) ?>">

                <?php
            // The list is capped at 200 rows; say which 200 the current sort keeps.
                $fileCapDesc = ($fileSort === 'size' && $fileDir === 'desc')
                ? 'the ' . count($directFiles) . ' largest'
                : 'the first ' . count($directFiles) . ' in this order';
                ?>
            <div class="card mt-3" id="files">
                <div class="card-header">
                    <h2 class="h5 mb-0">Files in this folder
                        <?php if ($directTotal > count($directFiles)) : ?>
                            <span class="fw-normal fs-6 text-body-secondary">(showing <?= count($directFiles) ?> of <?= number_format($directTotal) ?>)</span>
                        <?php else : ?>
                            (<?= count($directFiles) ?>)
                        <?php endif; ?>
                    </h2>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-sm table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <th class="ps-3" style="width: 2rem;"><span class="visually-hidden">Select</span></th>
                                    <th><?= contentSortHeaderLink('Name', 'name', $fileSort, $fileDir, 'file_sort', 'file_dir', 'files') ?></th>
                                    <th class="text-end"><?= contentSortHeaderLink('Size', 'size', $fileSort, $fileDir, 'file_sort', 'file_dir', 'files', 'desc') ?></th>
                                    <th><?= contentSortHeaderLink('Modified', 'modified', $fileSort, $fileDir, 'file_sort', 'file_dir', 'files', 'desc') ?></th>
                                    <th class="text-end"><abbr title="Requests recorded by front-end analytics in the last 12 months (pages and downloads only)" class="text-decoration-none">Hits (12 mo)</abbr></th>
                                    <th>Flags</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($directFiles as $file) :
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
                                        <?php $liveUrl = fileToUrl($file['full_path'], $scanRoot, $baseUrl); ?>
                                        <?php if ($liveUrl !== '#') : ?>
                                        <a href="<?= htmlspecialchars($liveUrl) ?>" target="_blank" rel="noopener" class="text-decoration-none" title="<?= htmlspecialchars($file['full_path']) ?>">
                                            <?= htmlspecialchars($file['name']) ?>
                                        </a>
                                        <?php else : ?>
                                            <?= htmlspecialchars($file['name']) ?>
                                        <?php endif; ?>
                                        <code class="small text-body-secondary ms-1"><?= htmlspecialchars($file['extension']) ?></code>
                                    </td>
                                    <td class="text-end text-nowrap"><?= formatSizeHuman($file['size_bytes']) ?></td>
                                    <td class="small text-nowrap"><?= $file['modified_at'] ? date('M j, Y', strtotime($file['modified_at'])) : '—' ?></td>
                                    <?php $fhRow = $fileHits[(int)$file['id']] ?? null; ?>
                                    <?php if (analyticsIsCountableExtension($file['extension'])) : ?>
                                    <td class="text-end small text-nowrap"><?= number_format($fhRow['hits_365d'] ?? 0) ?><?php if ($fhRow && $fhRow['last_hit_at']) :
                                        ?><br><span class="text-body-secondary">last <?= htmlspecialchars(date('M j', strtotime($fhRow['last_hit_at'] . ' UTC'))) ?></span><?php
                                                                           endif; ?></td>
                                    <?php else : ?>
                                    <td class="text-end small text-body-secondary" title="Assets are not counted (only pages and downloads)">—</td>
                                    <?php endif; ?>
                                    <td>
                                        <?php if ($queued) : ?>
                                            <span class="badge bg-<?= $queued === 'pending' ? 'info' : 'danger' ?>-subtle text-<?= $queued === 'pending' ? 'info' : 'danger' ?>-emphasis"><?= $queued ?></span>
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
                </div>
                <?php if ($directTotal > count($directFiles)) : ?>
                <div class="card-footer small text-body-secondary">
                    Showing <?= $fileCapDesc ?> of <?= number_format($directTotal) ?> files directly in this folder.
                    <a href="<?= htmlspecialchars($filesDirectUrl) ?>">View all <?= number_format($directTotal) ?> files in this folder &rarr;</a>
                </div>
                <?php endif; ?>
                <div class="card-footer d-flex align-items-center gap-3">
                    <label for="file-reason" class="form-label mb-0 text-nowrap fw-semibold">Reason:</label>
                    <input type="text" id="file-reason" name="reason" class="form-control form-control-sm"
                           placeholder="e.g., Obsolete content">
                    <button type="submit" class="btn btn-outline-danger btn-sm text-nowrap">
                        <i class="bi bi-flag me-1" aria-hidden="true"></i> Flag Selected
                    </button>
                </div>
            </div>
            </form>
            <?php endif; ?>

            <!-- Link to the flat file list under here -->
            <div class="mt-3 text-center">
                <a href="<?= htmlspecialchars($filesUnderHereUrl) ?>" class="btn btn-outline-primary">
                    <i class="bi bi-list me-1" aria-hidden="true"></i> View all <?= number_format($totalFiles) ?> files under <?= htmlspecialchars($folderName) ?>
                </a>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
