<?php

/**
 * Content Inventory — Duplicate Files
 *
 * Two modes:
 *   - Group list (default): duplicate groups (identical source + name + size), ordered
 *     by reclaimable space, so the biggest space wins surface first.
 *   - Locations (?name=&size=&source=): every copy in one group, with a flag form so
 *     redundant copies can be sent to the deletion queue (keep at least one).
 *
 * Duplicates are keyed by (source, name, size_bytes) — see content_inventory_service.php.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/content_inventory_db.php';
require_once __DIR__ . '/../includes/content_inventory_service.php';

requireAuth(false);

$base = APP_BASE_PATH;
$liDb = getContentInventoryDb();

// ----- Source filter -----
$source = trim($_GET['source'] ?? '');
if ($source !== '' && getContentInventorySource($source) === null) {
    $source = '';
}

// ----- Shared params -----
$rootFolder = trim($_GET['root_folder'] ?? '');
$extension  = trim($_GET['extension'] ?? '');

// ----- Mode detection -----
// A group is per-source, so the locations view needs an explicit source to resolve.
$locName    = trim($_GET['name'] ?? '');
$locSizeRaw = $_GET['size'] ?? '';
$isLocations = ($locName !== '' && is_numeric($locSizeRaw) && $source !== '');

$sourceQsAmp = $source !== '' ? '&source=' . urlencode($source) : '';

/**
 * Build a query string from the current params with overrides (page added by callers).
 *
 * @param array<string,mixed> $overrides
 */
function dupQueryString(array $overrides = []): string
{
    $params = $_GET;
    foreach ($overrides as $k => $v) {
        if ($v === null || $v === '') {
            unset($params[$k]);
        } else {
            $params[$k] = $v;
        }
    }
    unset($params['page']);
    return http_build_query($params);
}

$flash = getFlash();
$flashMessage = $flash['message'] ?? '';
$flashType = $flash['type'] ?? 'info';

if ($isLocations) {
    // =========================================================================
    // LOCATIONS MODE — every copy of one duplicate group
    // =========================================================================
    $locSize = (int) $locSizeRaw;
    $page = max(1, (int) ($_GET['page'] ?? 1));
    $perPage = 200;

    $loc = duplicateLocations($liDb, $locName, $locSize, $source, [
        'root_folder' => $rootFolder,
        'limit' => $perPage,
        'offset' => ($page - 1) * $perPage,
    ]);
    $totalCopies = $loc['total'];
    $totalPages = max(1, (int) ceil($totalCopies / $perPage));
    if ($page > $totalPages) {
        $page = $totalPages;
        $loc = duplicateLocations($liDb, $locName, $locSize, $source, [
            'root_folder' => $rootFolder,
            'limit' => $perPage,
            'offset' => ($page - 1) * $perPage,
        ]);
    }
    $copies = $loc['files'];
    $reclaimable = $totalCopies > 1 ? ($totalCopies - 1) * $locSize : 0;

    $srcCfg = getContentInventorySource($source);
    $fileScanRoot = $srcCfg['scan_root'] ?? '';
    $fileBaseUrl  = $srcCfg['base_url'] ?? '';

    $page_title = htmlspecialchars($locName) . ' — Duplicate Files';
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
                <?php $activePage = 'duplicates';
                include __DIR__ . '/includes/sidebar_nav.php'; ?>

                <h2 class="h6 mb-3">This duplicate</h2>
                <ul class="list-unstyled small text-body-secondary mb-4">
                    <li class="mb-1"><strong><?= number_format($totalCopies) ?></strong> copies</li>
                    <li class="mb-1"><strong><?= formatSizeHuman($locSize) ?></strong> each</li>
                    <li class="mb-1"><span class="badge bg-success-subtle text-success-emphasis"><?= formatSizeHuman($reclaimable) ?></span> reclaimable</li>
                </ul>

                <a href="<?= $base ?>/content-inventory/duplicates.php?<?= htmlspecialchars(dupQueryString(['name' => null, 'size' => null])) ?>" class="btn btn-outline-secondary btn-sm w-100">
                    <i class="bi bi-arrow-left me-1" aria-hidden="true"></i> Back to all duplicates
                </a>
            </div>

            <!-- Main Content -->
            <div class="col p-4" id="mainContent">
                <div class="bg-body-secondary-subtle p-4 rounded-top mb-0">
                    <div class="d-flex align-items-center">
                        <button class="btn btn-outline-secondary me-3" type="button"
                                data-bs-toggle="collapse" data-bs-target="#filterSidebar"
                                aria-expanded="true" aria-controls="filterSidebar" aria-label="Toggle sidebar">
                            <i class="bi bi-layout-sidebar" aria-hidden="true"></i>
                        </button>
                        <div>
                            <nav aria-label="Breadcrumb">
                                <ol class="breadcrumb mb-1">
                                    <li class="breadcrumb-item"><a href="<?= $base ?>/content-inventory/<?= $source !== '' ? '?source=' . urlencode($source) : '' ?>">Inventory</a></li>
                                    <li class="breadcrumb-item"><a href="<?= $base ?>/content-inventory/duplicates.php?<?= htmlspecialchars(dupQueryString(['name' => null, 'size' => null])) ?>">Duplicates</a></li>
                                    <li class="breadcrumb-item active" aria-current="page"><?= htmlspecialchars($locName) ?></li>
                                </ol>
                            </nav>
                            <h1 class="mb-2"><i class="bi bi-files me-2" aria-hidden="true"></i><?= htmlspecialchars($locName) ?></h1>
                            <p class="text-body-secondary mb-0">
                                <?= number_format($totalCopies) ?> identical cop<?= $totalCopies !== 1 ? 'ies' : 'y' ?>
                                &middot; <?= formatSizeHuman($locSize) ?> each
                                &middot; <span class="text-success-emphasis"><?= formatSizeHuman($reclaimable) ?> reclaimable</span>
                                <?php if ($rootFolder !== '') :
                                    ?> &middot; in <code><?= htmlspecialchars($rootFolder) ?></code><?php
                                endif; ?>
                            </p>
                        </div>
                    </div>
                </div>

                <?php if ($flashMessage) : ?>
                    <div class="alert alert-<?= htmlspecialchars($flashType) ?> mt-3" role="alert"><?= htmlspecialchars($flashMessage) ?></div>
                <?php endif; ?>

                <?php if ($totalCopies === 0) : ?>
                    <div class="card mt-3"><div class="card-body text-center text-body-secondary py-5">
                        <i class="bi bi-check2-circle fs-1 d-block mb-3" aria-hidden="true"></i>
                        <p class="mb-0">No copies of <code><?= htmlspecialchars($locName) ?></code> at <?= formatSizeHuman($locSize) ?> were found.</p>
                    </div></div>
                <?php else : ?>
                <div class="border rounded p-3 mt-3 mb-0 bg-info-subtle text-info-emphasis small" role="note">
                    <i class="bi bi-info-circle me-1" aria-hidden="true"></i>
                    These files share an identical name and byte size, so they are almost certainly the same content.
                    Leave at least one copy <strong>unchecked</strong> to keep a canonical version.
                </div>

                <form method="post" action="<?= $base ?>/content-inventory/controller.php">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="flag_files">
                    <input type="hidden" name="source" value="<?= htmlspecialchars($source) ?>">
                    <input type="hidden" name="return_url" value="<?= htmlspecialchars($_SERVER['REQUEST_URI']) ?>">

                    <div class="card mt-3">
                        <div class="card-header">
                            <h2 class="h5 mb-0">Locations (<?= number_format($totalCopies) ?>)</h2>
                        </div>
                        <div class="card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-sm table-hover align-middle mb-0">
                                    <thead>
                                        <tr>
                                            <th class="ps-3" style="width: 2rem;"><span class="visually-hidden">Select</span></th>
                                            <th>Folder</th>
                                            <th>Full path</th>
                                            <th>Modified</th>
                                            <th>Status</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($copies as $file) :
                                            $queued = $file['queue_status'] ?? null;
                                            $url = fileToUrl($file['full_path'], $fileScanRoot, $fileBaseUrl);
                                            ?>
                                        <tr>
                                            <td class="ps-3">
                                                <input type="checkbox" name="file_ids[]" value="<?= $file['id'] ?>"
                                                       class="form-check-input" <?= $queued ? 'disabled' : '' ?>
                                                       aria-label="Select copy in <?= htmlspecialchars($file['directory']) ?>">
                                            </td>
                                            <td class="small">
                                                <a href="<?= $base ?>/content-inventory/folder-detail.php?path=<?= urlencode($file['root_folder']) ?><?= htmlspecialchars($sourceQsAmp) ?>" class="text-decoration-none text-body-secondary">
                                                    <?= htmlspecialchars($file['root_folder']) ?>
                                                </a>
                                            </td>
                                            <td class="small">
                                                <?php if ($url !== '#') : ?>
                                                <a href="<?= htmlspecialchars($url) ?>" target="_blank" rel="noopener" class="text-decoration-none" title="<?= htmlspecialchars($file['full_path']) ?>"><?= htmlspecialchars($file['directory']) ?></a>
                                                <?php else : ?>
                                                <span title="<?= htmlspecialchars($file['full_path']) ?>"><?= htmlspecialchars($file['directory']) ?></span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="small text-nowrap"><?= $file['modified_at'] ? date('M j, Y', strtotime($file['modified_at'])) : '—' ?></td>
                                            <td>
                                                <?php if ($queued === 'pending') : ?>
                                                    <span class="badge bg-info-subtle text-info-emphasis">queued</span>
                                                <?php elseif ($queued === 'approved') : ?>
                                                    <span class="badge bg-danger-subtle text-danger-emphasis">approved</span>
                                                <?php elseif ($queued === 'completed') : ?>
                                                    <span class="badge bg-secondary-subtle text-body-emphasis">trashed</span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <?php if ($totalPages > 1) : ?>
                        <div class="card-footer">
                            <nav aria-label="Copy list pagination">
                                <ul class="pagination pagination-sm justify-content-center mb-0">
                                    <?php if ($page > 1) : ?>
                                    <li class="page-item"><a class="page-link" href="?<?= dupQueryString() ?>&page=<?= $page - 1 ?>">Previous</a></li>
                                    <?php endif; ?>
                                    <li class="page-item disabled"><span class="page-link">Page <?= $page ?> of <?= number_format($totalPages) ?></span></li>
                                    <?php if ($page < $totalPages) : ?>
                                    <li class="page-item"><a class="page-link" href="?<?= dupQueryString() ?>&page=<?= $page + 1 ?>">Next</a></li>
                                    <?php endif; ?>
                                </ul>
                            </nav>
                        </div>
                        <?php endif; ?>

                        <div class="card-footer d-flex align-items-center gap-3">
                            <label for="flag-reason" class="form-label mb-0 text-nowrap fw-semibold">Reason:</label>
                            <input type="text" id="flag-reason" name="reason" class="form-control form-control-sm" placeholder="e.g., Redundant duplicate copy">
                            <button type="submit" class="btn btn-outline-danger btn-sm text-nowrap">
                                <i class="bi bi-flag me-1" aria-hidden="true"></i> Flag Selected
                            </button>
                        </div>
                    </div>
                </form>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php
    include __DIR__ . '/../includes/footer.php';
    exit;
}

// =============================================================================
// GROUP LIST MODE — duplicate groups ranked by reclaimable space
// =============================================================================
$sort = $_GET['sort'] ?? 'wasted_desc';
$minCopies = max(2, (int) ($_GET['min_copies'] ?? 2));
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 50;

$queryOpts = [
    'source' => $source,
    'root_folder' => $rootFolder,
    'extension' => $extension,
    'min_copies' => $minCopies,
    'sort' => $sort,
    'limit' => $perPage,
    'offset' => ($page - 1) * $perPage,
];
$result = findDuplicateGroups($liDb, $queryOpts);
$totalGroups = $result['total_groups'];
$totalWasted = $result['total_wasted_bytes'];
$totalPages = max(1, (int) ceil($totalGroups / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
    $queryOpts['offset'] = ($page - 1) * $perPage;
    $result = findDuplicateGroups($liDb, $queryOpts);
}
$groups = $result['groups'];

// Dropdown data
$allExtensions = $liDb->query("SELECT DISTINCT extension FROM summary_by_extension ORDER BY extension")->fetchAll(PDO::FETCH_COLUMN);
$allFolders = $liDb->query("SELECT DISTINCT root_folder FROM summary_by_folder ORDER BY root_folder")->fetchAll(PDO::FETCH_COLUMN);

$minCopyPresets = [2 => '2+ copies', 3 => '3+ copies', 5 => '5+ copies', 10 => '10+ copies', 25 => '25+ copies'];

$page_title = 'Duplicate Files — Content Inventory';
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
            <?php $activePage = 'duplicates';
            include __DIR__ . '/includes/sidebar_nav.php'; ?>

            <h2 class="h5 mb-3">Filters</h2>
            <form method="get">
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

                <!-- Root folder -->
                <div class="mb-3">
                    <label for="root_folder" class="form-label fw-semibold">Root folder</label>
                    <select class="form-select" id="root_folder" name="root_folder">
                        <option value="">All folders</option>
                        <?php foreach ($allFolders as $f) : ?>
                        <option value="<?= htmlspecialchars($f) ?>" <?= $rootFolder === $f ? 'selected' : '' ?>><?= htmlspecialchars($f) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div class="form-text">Scopes duplicate counts to within one folder.</div>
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

                <!-- Minimum copies -->
                <div class="mb-3">
                    <label for="min_copies" class="form-label fw-semibold">Minimum copies</label>
                    <select class="form-select" id="min_copies" name="min_copies">
                        <?php foreach ($minCopyPresets as $val => $label) : ?>
                        <option value="<?= $val ?>" <?= $minCopies === $val ? 'selected' : '' ?>><?= $label ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <!-- Sort -->
                <div class="mb-3">
                    <label for="sort" class="form-label fw-semibold">Sort by</label>
                    <select class="form-select" id="sort" name="sort">
                        <option value="wasted_desc" <?= $sort === 'wasted_desc' ? 'selected' : '' ?>>Most reclaimable</option>
                        <option value="copies_desc" <?= $sort === 'copies_desc' ? 'selected' : '' ?>>Most copies</option>
                        <option value="size_desc" <?= $sort === 'size_desc' ? 'selected' : '' ?>>Largest size</option>
                        <option value="name_asc" <?= $sort === 'name_asc' ? 'selected' : '' ?>>Name A-Z</option>
                    </select>
                </div>

                <button type="submit" class="btn btn-primary w-100 mb-2">Apply Filters</button>
                <a href="<?= $base ?>/content-inventory/duplicates.php<?= $source !== '' ? '?source=' . urlencode($source) : '' ?>" class="btn btn-secondary w-100">Clear All</a>
            </form>
        </div>

        <!-- Main Content -->
        <div class="col p-4" id="mainContent">
            <div class="bg-body-secondary-subtle p-4 rounded-top mb-0">
                <div class="d-flex align-items-center">
                    <button class="btn btn-outline-secondary me-3" type="button"
                            data-bs-toggle="collapse" data-bs-target="#filterSidebar"
                            aria-expanded="true" aria-controls="filterSidebar" aria-label="Toggle sidebar">
                        <i class="bi bi-layout-sidebar" aria-hidden="true"></i>
                    </button>
                    <div>
                        <nav aria-label="Breadcrumb">
                            <ol class="breadcrumb mb-1">
                                <li class="breadcrumb-item"><a href="<?= $base ?>/content-inventory/<?= $source !== '' ? '?source=' . urlencode($source) : '' ?>">Inventory</a></li>
                                <?php if ($rootFolder !== '') : ?>
                                <li class="breadcrumb-item"><a href="<?= $base ?>/content-inventory/folder-detail.php?path=<?= urlencode($rootFolder) ?><?= htmlspecialchars($sourceQsAmp) ?>"><?= htmlspecialchars($rootFolder) ?></a></li>
                                <?php endif; ?>
                                <li class="breadcrumb-item active" aria-current="page">Duplicates</li>
                            </ol>
                        </nav>
                        <h1 class="mb-2"><i class="bi bi-files me-2" aria-hidden="true"></i>Duplicate files</h1>
                        <p class="text-body-secondary mb-0">
                            <?= number_format($totalGroups) ?> duplicate group<?= $totalGroups !== 1 ? 's' : '' ?>
                            &middot; <span class="text-success-emphasis"><?= formatSizeHuman($totalWasted) ?> reclaimable</span>
                            <?php if ($rootFolder !== '') :
                                ?> &middot; in <code><?= htmlspecialchars($rootFolder) ?></code><?php
                            endif; ?>
                            <?php if ($extension !== '') :
                                ?> &middot; <code><?= htmlspecialchars($extension) ?></code><?php
                            endif; ?>
                        </p>
                    </div>
                </div>
            </div>

            <?php if ($flashMessage) : ?>
                <div class="alert alert-<?= htmlspecialchars($flashType) ?> mt-3" role="alert"><?= htmlspecialchars($flashMessage) ?></div>
            <?php endif; ?>

            <div class="card mt-3">
                <div class="card-body p-0">
                    <?php if (empty($groups)) : ?>
                        <div class="text-center text-body-secondary py-5">
                            <i class="bi bi-check2-circle fs-1 d-block mb-3" aria-hidden="true"></i>
                            <p class="mb-0">No duplicate files match the current filters.</p>
                        </div>
                    <?php else :
                        $maxWasted = max(array_map('intval', array_column($groups, 'wasted_bytes'))) ?: 1; ?>
                    <div class="table-responsive">
                        <table class="table table-sm table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <th class="ps-3">File name</th>
                                    <?php if ($source === '') :
                                        ?><th>Source</th><?php
                                    endif; ?>
                                    <th class="text-end">Size each</th>
                                    <th class="text-end">Copies</th>
                                    <th class="text-end">Folders</th>
                                    <th class="text-end">Reclaimable</th>
                                    <th style="width: 18%;"><span class="visually-hidden">Reclaimable bar</span></th>
                                    <th class="text-end pe-3"><span class="visually-hidden">Actions</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($groups as $g) :
                                    $locUrl = $base . '/content-inventory/duplicates.php?name=' . urlencode($g['name'])
                                        . '&size=' . (int) $g['size_bytes']
                                        . '&source=' . urlencode($g['source'])
                                        . ($rootFolder !== '' ? '&root_folder=' . urlencode($rootFolder) : '');
                                    $barPct = ((int) $g['wasted_bytes'] / $maxWasted) * 100;
                                    ?>
                                <tr>
                                    <td class="ps-3">
                                        <a href="<?= htmlspecialchars($locUrl) ?>" class="text-decoration-none fw-semibold"><?= htmlspecialchars($g['name']) ?></a>
                                        <?php if ($g['extension']) :
                                            ?><code class="small text-body-secondary ms-1"><?= htmlspecialchars($g['extension']) ?></code><?php
                                        endif; ?>
                                    </td>
                                    <?php if ($source === '') : ?>
                                    <td><span class="badge bg-secondary-subtle text-body-emphasis"><?= htmlspecialchars($g['source']) ?></span></td>
                                    <?php endif; ?>
                                    <td class="text-end text-nowrap"><?= formatSizeHuman((int) $g['size_bytes']) ?></td>
                                    <td class="text-end"><span class="badge bg-info-subtle text-info-emphasis"><?= number_format($g['copies']) ?></span></td>
                                    <td class="text-end"><?= number_format($g['folder_count']) ?></td>
                                    <td class="text-end text-nowrap fw-semibold"><?= formatSizeHuman((int) $g['wasted_bytes']) ?></td>
                                    <td><span class="size-bar bg-success" style="width: <?= number_format($barPct, 1) ?>%;"></span></td>
                                    <td class="text-end pe-3">
                                        <a href="<?= htmlspecialchars($locUrl) ?>" class="btn btn-outline-primary btn-sm text-nowrap">
                                            <i class="bi bi-list-ul me-1" aria-hidden="true"></i> Locations
                                        </a>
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
                    <nav aria-label="Duplicate group pagination">
                        <ul class="pagination pagination-sm justify-content-center mb-0">
                            <?php if ($page > 1) : ?>
                            <li class="page-item"><a class="page-link" href="?<?= dupQueryString() ?>&page=<?= $page - 1 ?>">Previous</a></li>
                            <?php endif; ?>
                            <?php
                            $startPage = max(1, $page - 3);
                            $endPage = min($totalPages, $page + 3);
                            for ($i = $startPage; $i <= $endPage; $i++) : ?>
                            <li class="page-item <?= $i === $page ? 'active' : '' ?>"><a class="page-link" href="?<?= dupQueryString() ?>&page=<?= $i ?>"><?= $i ?></a></li>
                            <?php endfor; ?>
                            <?php if ($page < $totalPages) : ?>
                            <li class="page-item"><a class="page-link" href="?<?= dupQueryString() ?>&page=<?= $page + 1 ?>">Next</a></li>
                            <?php endif; ?>
                        </ul>
                    </nav>
                    <p class="text-center text-body-secondary small mt-2 mb-0">
                        Page <?= $page ?> of <?= number_format($totalPages) ?> (<?= number_format($totalGroups) ?> groups)
                    </p>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
