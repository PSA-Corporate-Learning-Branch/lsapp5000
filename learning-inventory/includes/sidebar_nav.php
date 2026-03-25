<?php

/**
 * Shared sidebar navigation for learning inventory pages.
 *
 * Expects $base (APP_BASE_PATH), $liDb (PDO), and $activePage (string) to be set.
 */

$pendingQueueCount = (int)$liDb->query("SELECT COUNT(*) FROM deletion_queue WHERE status = 'pending'")->fetchColumn();
$approvedQueueCount = (int)$liDb->query("SELECT COUNT(*) FROM deletion_queue WHERE status = 'approved'")->fetchColumn();
?>
<h2 class="h5 mb-3">Navigation</h2>
<div class="list-group mb-4">
    <a href="<?= $base ?>/learning-inventory/" class="list-group-item list-group-item-action <?= $activePage === 'dashboard' ? 'active' : '' ?>">
        <i class="bi bi-speedometer2 me-1" aria-hidden="true"></i> Dashboard
    </a>
    <a href="<?= $base ?>/learning-inventory/files.php" class="list-group-item list-group-item-action <?= $activePage === 'files' ? 'active' : '' ?>">
        <i class="bi bi-file-earmark me-1" aria-hidden="true"></i> Browse Files
    </a>
    <a href="<?= $base ?>/learning-inventory/queue.php" class="list-group-item list-group-item-action d-flex justify-content-between align-items-center <?= $activePage === 'queue' ? 'active' : '' ?>">
        <span><i class="bi bi-inbox me-1" aria-hidden="true"></i> Deletion Queue</span>
        <?php if ($pendingQueueCount > 0) : ?>
            <span class="badge bg-danger-subtle text-danger-emphasis rounded-pill"><?= $pendingQueueCount ?></span>
        <?php elseif ($approvedQueueCount > 0) : ?>
            <span class="badge bg-warning-subtle text-warning-emphasis rounded-pill"><?= $approvedQueueCount ?></span>
        <?php endif; ?>
    </a>
</div>
