<?php

/**
 * Shared sidebar navigation for content inventory pages.
 *
 * Expects $base (APP_BASE_PATH), $liDb (PDO), $activePage (string),
 * and $source (string, current source filter or '' for all) to be set.
 */

if (!isset($source)) {
    $source = '';
}

// Build source query string fragment for carrying filter through nav links
$sourceQs = $source !== '' ? '?source=' . urlencode($source) : '';

// Queue counts scoped by source
if ($source !== '') {
    $pqStmt = $liDb->prepare("SELECT COUNT(*) FROM deletion_queue WHERE status = 'pending' AND source = :source");
    $pqStmt->execute([':source' => $source]);
    $pendingQueueCount = (int)$pqStmt->fetchColumn();

    $aqStmt = $liDb->prepare("SELECT COUNT(*) FROM deletion_queue WHERE status = 'approved' AND source = :source");
    $aqStmt->execute([':source' => $source]);
    $approvedQueueCount = (int)$aqStmt->fetchColumn();
} else {
    $pendingQueueCount = (int)$liDb->query("SELECT COUNT(*) FROM deletion_queue WHERE status = 'pending'")->fetchColumn();
    $approvedQueueCount = (int)$liDb->query("SELECT COUNT(*) FROM deletion_queue WHERE status = 'approved'")->fetchColumn();
}

$sourceKeys = getContentInventorySourceKeys();
$sources = CONTENT_INVENTORY_SOURCES;
?>
<h2 class="h5 mb-3">Content Source</h2>
<div class="list-group mb-4">
    <?php
    // Build page fragment for links (dashboard = '', others = 'files.php' etc.).
    // Only list pages can switch source in place; detail views (e.g. folder-detail's
    // 'folders') fall back to the dashboard — their path is source-specific and
    // '<activePage>.php' is not a real file for them.
    $pageSlug = in_array($activePage, ['files', 'duplicates', 'queue', 'scan-changes', 'search', 'links'], true) ? ($activePage . '.php') : '';
    ?>
    <a href="<?= $base ?>/content-inventory/<?= $pageSlug ?>"
       class="list-group-item list-group-item-action <?= $source === '' ? 'active' : '' ?>">
        <i class="bi bi-collection me-1" aria-hidden="true"></i> All Sources
    </a>
    <?php foreach ($sources as $key => $cfg) : ?>
    <a href="<?= $base ?>/content-inventory/<?= $pageSlug ?>?source=<?= urlencode($key) ?>"
       class="list-group-item list-group-item-action <?= $source === $key ? 'active' : '' ?>">
        <?= htmlspecialchars($cfg['label']) ?>
    </a>
    <?php endforeach; ?>
</div>

<h2 class="h5 mb-3">Navigation</h2>
<div class="list-group mb-4">
    <a href="<?= $base ?>/content-inventory/<?= $sourceQs ?>" class="list-group-item list-group-item-action <?= $activePage === 'dashboard' ? 'active' : '' ?>">
        <i class="bi bi-speedometer2 me-1" aria-hidden="true"></i> Dashboard
    </a>
    <a href="<?= $base ?>/content-inventory/files.php<?= $sourceQs ?>" class="list-group-item list-group-item-action <?= $activePage === 'files' ? 'active' : '' ?>">
        <i class="bi bi-file-earmark me-1" aria-hidden="true"></i> Browse Files
    </a>
    <a href="<?= $base ?>/content-inventory/duplicates.php<?= $sourceQs ?>" class="list-group-item list-group-item-action <?= $activePage === 'duplicates' ? 'active' : '' ?>">
        <i class="bi bi-files me-1" aria-hidden="true"></i> Duplicates
    </a>
    <a href="<?= $base ?>/content-inventory/scan-changes.php<?= $sourceQs ?>" class="list-group-item list-group-item-action <?= $activePage === 'scan-changes' ? 'active' : '' ?>">
        <i class="bi bi-clock-history me-1" aria-hidden="true"></i> Scan Changes
    </a>
    <?php if (isSuperUser()) : ?>
    <a href="<?= $base ?>/content-inventory/search.php<?= $sourceQs ?>" class="list-group-item list-group-item-action <?= $activePage === 'search' ? 'active' : '' ?>">
        <i class="bi bi-search me-1" aria-hidden="true"></i> Search Content
    </a>
    <a href="<?= $base ?>/content-inventory/links.php<?= $sourceQs ?>" class="list-group-item list-group-item-action <?= $activePage === 'links' ? 'active' : '' ?>">
        <i class="bi bi-link-45deg me-1" aria-hidden="true"></i> Link Reports
    </a>
    <a href="<?= $base ?>/content-inventory/queue.php<?= $sourceQs ?>" class="list-group-item list-group-item-action d-flex justify-content-between align-items-center <?= $activePage === 'queue' ? 'active' : '' ?>">
        <span><i class="bi bi-inbox me-1" aria-hidden="true"></i> Deletion Queue</span>
        <?php if ($pendingQueueCount > 0) : ?>
            <span class="badge bg-danger-subtle text-danger-emphasis rounded-pill"><?= $pendingQueueCount ?></span>
        <?php elseif ($approvedQueueCount > 0) : ?>
            <span class="badge bg-warning-subtle text-warning-emphasis rounded-pill"><?= $approvedQueueCount ?></span>
        <?php endif; ?>
    </a>
    <?php endif; ?>
</div>
