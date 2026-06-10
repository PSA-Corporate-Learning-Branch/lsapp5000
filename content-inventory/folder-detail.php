<?php

/**
 * Content Inventory — Folder Detail
 *
 * Drill-down view showing subdirectories and files within a specific folder.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/content_inventory_db.php';

requireAuth(false);

$base = APP_BASE_PATH;
$liDb = getContentInventoryDb();
$baseUrl = LEARNING_INVENTORY_BASE_URL;
$scanRoot = LEARNING_INVENTORY_SCAN_ROOT ?: 'E:\\WebSites\\Prod\\BCPSA\\Intranet\\wwwroot\\Learning';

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

$path = trim($_GET['path'] ?? '');
if ($path === '') {
    header('Location: ' . $base . '/content-inventory/' . ($source !== '' ? '?source=' . urlencode($source) : ''));
    exit;
}

// Normalize scan root for matching
$normalizedRoot = rtrim(str_replace('\\', '/', $scanRoot), '/');

// Build the full directory path pattern for this folder
// If path is just a root folder name (e.g., "learning"), match on root_folder
// If path contains slashes, it's a deeper directory path
$isRootFolder = (strpos($path, '/') === false && strpos($path, '\\') === false);

if ($isRootFolder) {
    // Top-level folder view — show subdirectories and files

    // Get total stats for this folder
    $sourceCondition = $source !== '' ? ' AND source = ?' : '';
    $sourceParams = $source !== '' ? [$path, $source] : [$path];

    $totals = $liDb->prepare("SELECT COUNT(*) as files, COALESCE(SUM(size_bytes), 0) as bytes FROM files WHERE root_folder = ?$sourceCondition");
    $totals->execute($sourceParams);
    $totals = $totals->fetch();

    if ((int) $totals['files'] === 0) {
        $page_title = 'Folder Not Found — Content Inventory';
        include __DIR__ . '/../includes/header.php';
        echo '<div class="container py-5 text-center">';
        echo '<h1>Folder Not Found</h1>';
        echo '<p class="text-body-secondary">No files found for folder <code>' . htmlspecialchars($path) . '</code>.</p>';
        echo '<a href="' . $base . '/content-inventory/' . ($source !== '' ? '?source=' . htmlspecialchars(urlencode($source)) : '') . '" class="btn btn-primary">Back to Inventory</a>';
        echo '</div>';
        include __DIR__ . '/../includes/footer.php';
        exit;
    }

    // Derive the directory prefix from actual DB data (handles both dev CSV import and production scan)
    $sampleDir = $liDb->prepare("SELECT directory FROM files WHERE root_folder = ?$sourceCondition LIMIT 1");
    $sampleDir->execute($sourceParams);
    $sampleDirVal = $sampleDir->fetchColumn();
    // The directory for root-level files will be the prefix itself; for deeper files, strip after root_folder
    $sep = str_contains($sampleDirVal ?: '', '\\') ? '\\' : '/';
    $prefixEnd = strpos($sampleDirVal ?: '', $sep . $path . $sep);
    $dirPrefixBS = $prefixEnd !== false
        ? substr($sampleDirVal, 0, $prefixEnd + strlen($sep . $path . $sep))
        : $sampleDirVal . $sep;
    $prefixLen = strlen($dirPrefixBS);
    $substrStart = $prefixLen + 1; // SQLite substr is 1-based

    // char(92) = backslash — avoids PDO escaping issues with literal backslash in SQL
    // Use positional params — named params don't bind reliably in complex SQLite expressions
    $subdirSourceCondition = $source !== '' ? 'AND source = ?' : '';
    $subdirsStmt = $liDb->prepare("
        SELECT
            CASE
                WHEN instr(substr(directory, ?), char(92)) > 0
                THEN substr(directory, ?, instr(substr(directory, ?), char(92)) - 1)
                ELSE substr(directory, ?)
            END AS subfolder,
            COUNT(*) AS file_count,
            SUM(size_bytes) AS total_size_bytes
        FROM files
        WHERE root_folder = ?
          AND length(directory) > ?
          $subdirSourceCondition
        GROUP BY subfolder
        HAVING subfolder != ''
        ORDER BY total_size_bytes DESC
    ");
    $paramIdx = 1;
    $subdirsStmt->bindValue($paramIdx++, $substrStart, PDO::PARAM_INT);
    $subdirsStmt->bindValue($paramIdx++, $substrStart, PDO::PARAM_INT);
    $subdirsStmt->bindValue($paramIdx++, $substrStart, PDO::PARAM_INT);
    $subdirsStmt->bindValue($paramIdx++, $substrStart, PDO::PARAM_INT);
    $subdirsStmt->bindValue($paramIdx++, $path, PDO::PARAM_STR);
    $subdirsStmt->bindValue($paramIdx++, $prefixLen, PDO::PARAM_INT);
    if ($source !== '') {
        $subdirsStmt->bindValue($paramIdx++, $source, PDO::PARAM_STR);
    }
    $subdirsStmt->execute();
    $subdirs = $subdirsStmt->fetchAll();

    // Get files directly in this folder (not in subdirectories)
    // Match directory = prefix without trailing separator
    $dirPrefixNoTrail = rtrim($dirPrefixBS, '\\/');
    $filesStmt = $liDb->prepare("
        SELECT * FROM files
        WHERE root_folder = ?
          AND directory = ?
          $subdirSourceCondition
        ORDER BY size_bytes DESC
        LIMIT 200
    ");
    $directFilesParams = [$path, $dirPrefixNoTrail];
    if ($source !== '') {
        $directFilesParams[] = $source;
    }
    $filesStmt->execute($directFilesParams);
    $directFiles = $filesStmt->fetchAll();

    // Extension breakdown for this folder
    $extBreakdown = $liDb->prepare("
        SELECT extension, COUNT(*) as file_count, SUM(size_bytes) as total_size_bytes
        FROM files WHERE root_folder = ?$sourceCondition
        GROUP BY extension ORDER BY total_size_bytes DESC LIMIT 15
    ");
    $extBreakdown->execute($sourceParams);
    $extensions = $extBreakdown->fetchAll();

    // Dead tech count for this folder
    $deadTech = $liDb->prepare("SELECT COUNT(*) as files, SUM(size_bytes) as bytes FROM files WHERE root_folder = ? AND is_dead_tech = 1$sourceCondition");
    $deadTech->execute($sourceParams);
    $deadTech = $deadTech->fetch();
} else {
    // Deeper folder — redirect to files.php with folder filter for now
    header('Location: ' . $base . '/content-inventory/files.php?folder=' . htmlspecialchars(urlencode($path)) . ($source !== '' ? '&source=' . urlencode($source) : ''));
    exit;
}

// Flash message from controller
$flash = getFlash();
$flashMessage = $flash['message'] ?? '';
$flashType = $flash['type'] ?? 'info';

$page_title = htmlspecialchars($path) . ' — Content Inventory';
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
                <li class="mb-1"><strong><?= number_format($totals['files']) ?></strong> files</li>
                <li class="mb-1"><strong><?= formatSizeHuman($totals['bytes']) ?></strong> total size</li>
                <li class="mb-1"><strong><?= count($subdirs) ?></strong> subdirectories</li>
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
                        <a href="<?= $base ?>/content-inventory/files.php?folder=<?= htmlspecialchars(urlencode($path)) ?>&amp;extension=<?= urlencode($ext['extension']) ?><?= htmlspecialchars($sourceQsAmp) ?>" class="text-decoration-none">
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
                                <li class="breadcrumb-item active" aria-current="page"><?= htmlspecialchars($path) ?></li>
                            </ol>
                        </nav>
                        <h1 class="mb-0"><i class="bi bi-folder me-2" aria-hidden="true"></i><?= htmlspecialchars($path) ?></h1>
                        <p class="text-body-secondary mb-0 mt-1">
                            <?= number_format($totals['files']) ?> files &middot; <?= formatSizeHuman($totals['bytes']) ?>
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
            $assignFolder = $path;
            $assignReturnUrl = $_SERVER['REQUEST_URI'];
            include __DIR__ . '/includes/course_assign_card.php';
            ?>

            <!-- Flag entire folder -->
            <form method="post" action="<?= $base ?>/content-inventory/controller.php" class="card mt-3">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="flag_folder">
                <input type="hidden" name="folder_paths[]" value="<?= htmlspecialchars($path) ?>">
                <input type="hidden" name="source" value="<?= htmlspecialchars($source) ?>">
                <input type="hidden" name="return_url" value="<?= htmlspecialchars($_SERVER['REQUEST_URI']) ?>">
                <div class="card-body d-flex align-items-center gap-3">
                    <i class="bi bi-folder-x text-danger fs-5" aria-hidden="true"></i>
                    <span>Flag all <strong><?= number_format($totals['files']) ?> files</strong> (<?= formatSizeHuman($totals['bytes']) ?>) in <strong><?= htmlspecialchars($path) ?></strong> for deletion</span>
                    <label for="folder-reason" class="form-label mb-0 text-nowrap fw-semibold ms-auto">Reason:</label>
                    <input type="text" id="folder-reason" name="reason" class="form-control form-control-sm" style="max-width: 300px;"
                           placeholder="e.g., Obsolete test folder">
                    <button type="submit" class="btn btn-outline-danger btn-sm text-nowrap">
                        <i class="bi bi-flag me-1" aria-hidden="true"></i> Flag Folder
                    </button>
                </div>
            </form>

            <!-- Subdirectories -->
            <?php if (!empty($subdirs)) : ?>
            <div class="card mt-3">
                <div class="card-header">
                    <h2 class="h5 mb-0">Subdirectories (<?= count($subdirs) ?>)</h2>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-sm table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <th class="ps-3">Folder</th>
                                    <th class="text-end">Files</th>
                                    <th class="text-end">Size</th>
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
                                        <a href="<?= $base ?>/content-inventory/files.php?folder=<?= htmlspecialchars(urlencode($path)) ?>&amp;dir=<?= htmlspecialchars(urlencode($dirPrefixBS . $sub['subfolder'])) ?><?= htmlspecialchars($sourceQsAmp) ?>" class="text-decoration-none">
                                            <i class="bi bi-folder me-1" aria-hidden="true"></i><?= htmlspecialchars($sub['subfolder']) ?>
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

            <!-- Direct files in this folder -->
            <?php if (!empty($directFiles)) : ?>
            <form method="post" action="<?= $base ?>/content-inventory/controller.php">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="flag_files">
                <input type="hidden" name="source" value="<?= htmlspecialchars($source) ?>">
                <input type="hidden" name="return_url" value="<?= htmlspecialchars($_SERVER['REQUEST_URI']) ?>">

            <div class="card mt-3">
                <div class="card-header">
                    <h2 class="h5 mb-0">Files in Root (<?= count($directFiles) ?>)</h2>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-sm table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <th class="ps-3" style="width: 2rem;"><span class="visually-hidden">Select</span></th>
                                    <th>Name</th>
                                    <th class="text-end">Size</th>
                                    <th>Modified</th>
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
                                        <?= htmlspecialchars($file['name']) ?>
                                        <code class="small text-body-secondary ms-1"><?= htmlspecialchars($file['extension']) ?></code>
                                    </td>
                                    <td class="text-end text-nowrap"><?= formatSizeHuman($file['size_bytes']) ?></td>
                                    <td class="small text-nowrap"><?= $file['modified_at'] ? date('M j, Y', strtotime($file['modified_at'])) : '—' ?></td>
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

            <!-- Link to full file list -->
            <div class="mt-3 text-center">
                <a href="<?= $base ?>/content-inventory/files.php?folder=<?= htmlspecialchars(urlencode($path)) ?><?= htmlspecialchars($sourceQsAmp) ?>" class="btn btn-outline-primary">
                    <i class="bi bi-list me-1" aria-hidden="true"></i> View all <?= number_format($totals['files']) ?> files in <?= htmlspecialchars($path) ?>
                </a>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
