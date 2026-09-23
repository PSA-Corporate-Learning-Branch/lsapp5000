<?php

/**
 * Content Inventory — Deletion Queue
 *
 * Review, approve, and reject files flagged for deletion.
 * Grouped by batch for easier review.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/content_inventory_db.php';
require_once __DIR__ . '/../includes/analytics_content_feed_service.php';

requireAuth(1);

$base = APP_BASE_PATH;
$liDb = getContentInventoryDb();
// Real usage per file from the analytics feed (#424): a reviewer should see
// "this file had traffic last month" before approving a purge.
analyticsContentFeedEnsureSchema($liDb);
$feedUpdatedAt = analyticsContentFeedUpdatedAt($liDb);
$feedStatus = analyticsContentFeedStatus($liDb);
$recentHitSince = gmdate('Y-m-d H:i:s', strtotime('-90 days'));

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

// Flash message from controller
$flash = getFlash();
$flashMessage = $flash['message'] ?? '';
$flashType = $flash['type'] ?? 'info';

// Source filter
$source = trim($_GET['source'] ?? '');
if ($source !== '' && getContentInventorySource($source) === null) {
    $source = '';
}
$sourceQsAmp = $source !== '' ? '&source=' . urlencode($source) : '';

// Filter
$statusFilter = $_GET['status'] ?? 'pending';
$validStatuses = ['pending', 'approved', 'rejected', 'completed', 'failed', 'all'];
if (!in_array($statusFilter, $validStatuses, true)) {
    $statusFilter = 'pending';
}

// Summary stats
$statsCondition = $source !== '' ? 'WHERE source = :source' : '';
$statsStmt = $liDb->prepare("
    SELECT
        SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending,
        SUM(CASE WHEN status = 'pending' THEN size_bytes ELSE 0 END) as pending_bytes,
        SUM(CASE WHEN status = 'approved' THEN 1 ELSE 0 END) as approved,
        SUM(CASE WHEN status = 'approved' THEN size_bytes ELSE 0 END) as approved_bytes,
        SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as completed,
        SUM(CASE WHEN status = 'completed' THEN size_bytes ELSE 0 END) as completed_bytes,
        SUM(CASE WHEN status = 'rejected' THEN 1 ELSE 0 END) as rejected,
        SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as failed,
        COUNT(*) as total
    FROM deletion_queue
    $statsCondition
");
if ($source !== '') {
    $statsStmt->bindValue(':source', $source);
}
$statsStmt->execute();
$stats = $statsStmt->fetch();

// Get batches for the current status filter
$batchConditions = [];
if ($statusFilter !== 'all') {
    $batchConditions[] = 'dq.status = :status';
}
if ($source !== '') {
    $batchConditions[] = 'dq.source = :batch_source';
}
$batchCondition = $batchConditions ? 'WHERE ' . implode(' AND ', $batchConditions) : '';
$batchQuery = "
    SELECT
        dq.batch_id,
        dq.status,
        dq.reason,
        dq.flagged_by,
        dq.flagged_at,
        dq.reviewed_by,
        dq.reviewed_at,
        COUNT(*) as file_count,
        SUM(dq.size_bytes) as total_size,
        MIN(dq.source) as source,
        COALESCE(SUM(fh.hits_365d), 0) as hits_365d,
        SUM(CASE WHEN fh.last_hit_at >= :recent_since THEN 1 ELSE 0 END) as recently_hit_files,
        MAX(fh.last_hit_at) as last_hit_at
    FROM deletion_queue dq
    LEFT JOIN file_hits fh ON fh.file_id = dq.file_id
    $batchCondition
    GROUP BY dq.batch_id
    ORDER BY dq.flagged_at DESC
";
$batchStmt = $liDb->prepare($batchQuery);
$batchStmt->bindValue(':recent_since', $recentHitSince);
if ($statusFilter !== 'all') {
    $batchStmt->bindValue(':status', $statusFilter);
}
if ($source !== '') {
    $batchStmt->bindValue(':batch_source', $source);
}
$batchStmt->execute();
$batches = $batchStmt->fetchAll();

// If viewing a specific batch, load its files
$viewBatch = trim($_GET['batch'] ?? '');
$batchFiles = [];
if ($viewBatch !== '') {
    $batchFilesStmt = $liDb->prepare("
        SELECT dq.*, f.name, f.extension, f.root_folder, f.is_dead_tech, f.is_junk,
               fh.hits_365d, fh.hits_30d, fh.last_hit_at
        FROM deletion_queue dq
        JOIN files f ON f.id = dq.file_id
        LEFT JOIN file_hits fh ON fh.file_id = f.id
        WHERE dq.batch_id = ?
        ORDER BY dq.size_bytes DESC
    ");
    $batchFilesStmt->execute([$viewBatch]);
    $batchFiles = $batchFilesStmt->fetchAll();
}

// Confirmation mode
$confirmAction = $_GET['confirm'] ?? '';
$confirmBatch = $_GET['confirm_batch'] ?? '';

$page_title = 'Deletion Queue — Content Inventory';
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

            <?php $activePage = 'queue';
            include __DIR__ . '/includes/sidebar_nav.php'; ?>

            <h2 class="h6 mb-3">Queue Summary</h2>
            <ul class="list-group list-group-flush small mb-4">
                <li class="list-group-item d-flex justify-content-between align-items-center px-0">
                    <a href="?status=pending<?= $sourceQsAmp ?>" class="text-decoration-none">Pending review</a>
                    <span>
                        <span class="badge bg-info-subtle text-info-emphasis rounded-pill"><?= (int)$stats['pending'] ?></span>
                        <span class="text-body-secondary"><?= formatSizeHuman((int)$stats['pending_bytes']) ?></span>
                    </span>
                </li>
                <li class="list-group-item d-flex justify-content-between align-items-center px-0">
                    <a href="?status=approved<?= $sourceQsAmp ?>" class="text-decoration-none">Approved</a>
                    <span>
                        <span class="badge bg-danger-subtle text-danger-emphasis rounded-pill"><?= (int)$stats['approved'] ?></span>
                        <span class="text-body-secondary"><?= formatSizeHuman((int)$stats['approved_bytes']) ?></span>
                    </span>
                </li>
                <li class="list-group-item d-flex justify-content-between align-items-center px-0">
                    <a href="?status=completed<?= $sourceQsAmp ?>" class="text-decoration-none">Trashed</a>
                    <span class="badge bg-secondary-subtle text-body-emphasis rounded-pill"><?= (int)$stats['completed'] ?></span>
                </li>
                <li class="list-group-item d-flex justify-content-between align-items-center px-0">
                    <a href="?status=rejected<?= $sourceQsAmp ?>" class="text-decoration-none">Rejected</a>
                    <span class="badge bg-secondary-subtle text-body-emphasis rounded-pill"><?= (int)$stats['rejected'] ?></span>
                </li>
                <?php if ((int)$stats['failed'] > 0) : ?>
                <li class="list-group-item d-flex justify-content-between align-items-center px-0">
                    <a href="?status=failed<?= $sourceQsAmp ?>" class="text-decoration-none text-danger">Failed</a>
                    <span class="badge bg-danger rounded-pill"><?= (int)$stats['failed'] ?></span>
                </li>
                <?php endif; ?>
                <li class="list-group-item d-flex justify-content-between align-items-center px-0">
                    <a href="?status=all<?= $sourceQsAmp ?>" class="text-decoration-none">All</a>
                    <span class="badge bg-secondary-subtle text-body-emphasis rounded-pill"><?= (int)$stats['total'] ?></span>
                </li>
            </ul>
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
                        <h1 class="mb-2">Deletion Queue</h1>
                        <p class="text-body-secondary mb-0">
                            Showing <strong><?= $statusFilter ?></strong> items
                            &middot; <?= count($batches) ?> batch<?= count($batches) !== 1 ? 'es' : '' ?>
                        </p>
                    </div>
                </div>
            </div>

            <?php if ($flashMessage) : ?>
                <div class="alert alert-<?= htmlspecialchars($flashType) ?> mt-3" role="alert">
                    <?= htmlspecialchars($flashMessage) ?>
                </div>
            <?php endif; ?>

            <?php if (!$feedStatus['complete']) : ?>
                <div class="alert alert-warning mt-3" role="alert">
                    <i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>
                    <strong>Traffic figures below are not current.</strong>
                    The analytics feed was last rebuilt from complete data
                    <?= $feedStatus['generated_at'] !== null
                        ? 'on ' . htmlspecialchars(date('M j, Y', strtotime($feedStatus['generated_at'] . ' UTC')))
                        : '(never)' ?>.
                    Anything showing &ldquo;no recorded traffic&rdquo; may simply not have been counted yet, so treat it as
                    unknown rather than unused before approving a deletion.
                    <?php if ($feedStatus['note'] !== '') : ?>
                        <span class="d-block small mt-1 text-body-secondary"><?= htmlspecialchars($feedStatus['note']) ?></span>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <!-- Confirmation dialog -->
            <?php if ($confirmAction && $confirmBatch) :
                $confirmStmt = $liDb->prepare("
                    SELECT COUNT(*) as cnt, SUM(size_bytes) as bytes
                    FROM deletion_queue WHERE batch_id = ? AND status = 'pending'
                ");
                $confirmStmt->execute([$confirmBatch]);
                $confirmData = $confirmStmt->fetch();
                ?>
                <div class="alert alert-warning mt-3">
                    <h5 class="alert-heading">
                        <i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>
                        Confirm <?= $confirmAction === 'approve' ? 'Approval' : 'Rejection' ?>
                    </h5>
                    <p>
                        You are about to <strong><?= $confirmAction ?></strong>
                        <strong><?= number_format($confirmData['cnt']) ?></strong> files
                        (<?= formatSizeHuman((int)$confirmData['bytes']) ?>)
                        in batch <code><?= htmlspecialchars($confirmBatch) ?></code>.
                        <?php if ($confirmAction === 'approve') : ?>
                            Approved files will be moved to the trash folder by the next scheduled run.
                        <?php else : ?>
                            Rejected files will be removed from the queue and restored to normal status.
                        <?php endif; ?>
                    </p>
                    <form method="post" action="<?= $base ?>/content-inventory/controller.php" class="d-inline">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="<?= $confirmAction ?>_batch">
                        <input type="hidden" name="batch_id" value="<?= htmlspecialchars($confirmBatch) ?>">
                        <input type="hidden" name="source" value="<?= htmlspecialchars($source) ?>">
                        <button type="submit" class="btn btn-<?= $confirmAction === 'approve' ? 'danger' : 'secondary' ?> me-2">
                            Yes, <?= ucfirst($confirmAction) ?>
                        </button>
                        <a href="<?= $base ?>/content-inventory/queue.php<?= $source !== '' ? '?source=' . urlencode($source) : '' ?>" class="btn btn-outline-secondary">Cancel</a>
                    </form>
                </div>
            <?php endif; ?>

            <!-- Batch detail view -->
            <?php if ($viewBatch !== '' && !empty($batchFiles)) :
                $batchInfo = $batchFiles[0];
                $batchTotalSize = array_sum(array_column($batchFiles, 'size_bytes'));
                ?>
                <div class="card mt-3">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <div>
                            <h2 class="h5 mb-0">Batch <?= htmlspecialchars($viewBatch) ?></h2>
                            <small class="text-body-secondary">
                                <?= count($batchFiles) ?> files &middot;
                                <?= formatSizeHuman($batchTotalSize) ?> &middot;
                                Flagged by <?= htmlspecialchars($batchInfo['flagged_by']) ?>
                                on <?= date('M j, Y g:i A', strtotime($batchInfo['flagged_at'])) ?>
                            </small>
                        </div>
                        <div>
                            <?php if ($batchInfo['status'] === 'pending') : ?>
                                <a href="?confirm=approve&confirm_batch=<?= urlencode($viewBatch) ?><?= $sourceQsAmp ?>" class="btn btn-outline-danger btn-sm">
                                    <i class="bi bi-check-lg me-1" aria-hidden="true"></i> Approve Batch
                                </a>
                                <a href="?confirm=reject&confirm_batch=<?= urlencode($viewBatch) ?><?= $sourceQsAmp ?>" class="btn btn-outline-secondary btn-sm">
                                    <i class="bi bi-x-lg me-1" aria-hidden="true"></i> Reject Batch
                                </a>
                            <?php endif; ?>
                            <a href="?status=<?= urlencode($statusFilter) ?><?= $sourceQsAmp ?>" class="btn btn-outline-secondary btn-sm ms-1">
                                <i class="bi bi-arrow-left me-1" aria-hidden="true"></i> Back
                            </a>
                        </div>
                    </div>
                    <div class="card-body p-1">
                        <p class="px-3 pt-2 mb-2"><strong>Reason:</strong> <?= htmlspecialchars($batchInfo['reason'] ?? '—') ?></p>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-sm table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th class="ps-3">Name</th>
                                        <th>Folder</th>
                                        <th class="text-end">Size</th>
                                        <th class="text-end"><abbr title="Requests recorded by front-end analytics in the last 12 months (pages and downloads only)" class="text-decoration-none">Hits (12 mo)</abbr></th>
                                        <th>Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($batchFiles as $bf) : ?>
                                    <tr>
                                        <td class="ps-3">
                                            <?= htmlspecialchars($bf['name']) ?>
                                            <code class="small text-body-secondary ms-1"><?= htmlspecialchars($bf['extension']) ?></code>
                                        </td>
                                        <td class="small text-body-secondary"><?= htmlspecialchars($bf['root_folder']) ?></td>
                                        <td class="text-end text-nowrap"><?= formatSizeHuman($bf['size_bytes']) ?></td>
                                        <?php if (analyticsIsCountableExtension($bf['extension'])) : ?>
                                        <td class="text-end small text-nowrap <?= !empty($bf['last_hit_at']) && $bf['last_hit_at'] >= $recentHitSince ? 'text-warning-emphasis fw-semibold' : '' ?>">
                                            <?= number_format((int)($bf['hits_365d'] ?? 0)) ?>
                                            <?php if (!empty($bf['last_hit_at'])) :
                                                ?><br><span class="text-body-secondary fw-normal">last <?= htmlspecialchars(date('M j', strtotime($bf['last_hit_at'] . ' UTC'))) ?></span><?php
                                            endif; ?>
                                        </td>
                                        <?php else : ?>
                                        <td class="text-end small text-body-secondary" title="Assets are not counted (only pages and downloads)">—</td>
                                        <?php endif; ?>
                                        <td>
                                            <?php
                                            $badgeClass = match ($bf['status']) {
                                                'pending' => 'bg-info-subtle text-info-emphasis',
                                                'approved' => 'bg-danger-subtle text-danger-emphasis',
                                                'completed' => 'bg-success-subtle text-success-emphasis',
                                                'rejected' => 'bg-secondary-subtle text-body-emphasis',
                                                'failed' => 'bg-danger',
                                                default => 'bg-secondary-subtle text-body-emphasis',
                                            };
    ?>
                                            <span class="badge <?= $badgeClass ?>"><?= $bf['status'] ?></span>
                                            <?php if ($bf['error_message']) : ?>
                                                <br><small class="text-danger"><?= htmlspecialchars($bf['error_message']) ?></small>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

            <?php else : ?>
            <!-- Batch list -->
                <?php if (empty($batches)) : ?>
                <div class="card mt-3">
                    <div class="card-body text-center text-body-secondary py-5">
                        <i class="bi bi-inbox fs-1 d-block mb-3" aria-hidden="true"></i>
                        <p class="mb-0">No <?= $statusFilter === 'all' ? '' : $statusFilter . ' ' ?>items in the deletion queue.</p>
                    </div>
                </div>
                <?php else : ?>
                    <?php foreach ($batches as $batch) :
                        $badgeClass = match ($batch['status']) {
                            'pending' => 'bg-info-subtle text-info-emphasis',
                            'approved' => 'bg-danger-subtle text-danger-emphasis',
                            'completed' => 'bg-success-subtle text-success-emphasis',
                            'rejected' => 'bg-secondary-subtle text-body-emphasis',
                            'failed' => 'bg-danger',
                            default => 'bg-secondary-subtle text-body-emphasis',
                        };
    ?>
                <div class="card mt-3">
                    <div class="card-body d-flex justify-content-between align-items-start">
                        <div>
                            <h2 class="h6 mb-1">
                                <a href="?batch=<?= urlencode($batch['batch_id']) ?>&status=<?= urlencode($statusFilter) ?><?= $sourceQsAmp ?>" class="text-decoration-none">
                                    <?= htmlspecialchars($batch['batch_id']) ?>
                                </a>
                                <span class="badge <?= $badgeClass ?> ms-2"><?= $batch['status'] ?></span>
                                <span class="badge bg-secondary-subtle text-secondary-emphasis ms-1"><?= htmlspecialchars(ucfirst($batch['source'] ?? 'learning')) ?></span>
                            </h2>
                            <p class="small text-body-secondary mb-1">
                                <?= number_format($batch['file_count']) ?> files &middot;
                                <?= formatSizeHuman($batch['total_size']) ?> &middot;
                                <?= htmlspecialchars($batch['reason'] ?? '(no reason)') ?>
                            </p>
                            <?php if ((int)($batch['recently_hit_files'] ?? 0) > 0) : ?>
                            <p class="small mb-1">
                                <span class="badge bg-warning-subtle text-warning-emphasis"><i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i><?= number_format((int)$batch['recently_hit_files']) ?> file<?= (int)$batch['recently_hit_files'] === 1 ? '' : 's' ?> with traffic in the last 90 days</span>
                                <span class="text-body-secondary"><?= number_format((int)$batch['hits_365d']) ?> hits in 12 months; last <?= htmlspecialchars(date('M j, Y', strtotime((string)$batch['last_hit_at'] . ' UTC'))) ?></span>
                            </p>
                            <?php elseif ((int)($batch['hits_365d'] ?? 0) > 0) : ?>
                            <p class="small text-body-secondary mb-1"><?= number_format((int)$batch['hits_365d']) ?> hits in 12 months, none in the last 90 days</p>
                            <?php elseif ($feedUpdatedAt !== null) : ?>
                            <p class="small text-body-secondary mb-1">No recorded traffic in 12 months<?= $feedStatus['complete'] ? '' : ' (as of the last complete feed — see the notice above)' ?></p>
                            <?php endif; ?>
                            <p class="small text-body-secondary mb-0">
                                Flagged by <strong><?= htmlspecialchars($batch['flagged_by']) ?></strong>
                                on <?= date('M j, Y g:i A', strtotime($batch['flagged_at'])) ?>
                                <?php if ($batch['reviewed_by']) : ?>
                                    &middot; Reviewed by <strong><?= htmlspecialchars($batch['reviewed_by']) ?></strong>
                                    on <?= date('M j, Y g:i A', strtotime($batch['reviewed_at'])) ?>
                                <?php endif; ?>
                            </p>
                        </div>
                        <div class="text-nowrap">
                            <a href="?batch=<?= urlencode($batch['batch_id']) ?>&status=<?= urlencode($statusFilter) ?><?= $sourceQsAmp ?>" class="btn btn-outline-secondary btn-sm">
                                <i class="bi bi-eye me-1" aria-hidden="true"></i> View
                            </a>
                            <?php if ($batch['status'] === 'pending') : ?>
                                <a href="?confirm=approve&confirm_batch=<?= urlencode($batch['batch_id']) ?><?= $sourceQsAmp ?>" class="btn btn-outline-danger btn-sm">
                                    Approve
                                </a>
                                <a href="?confirm=reject&confirm_batch=<?= urlencode($batch['batch_id']) ?><?= $sourceQsAmp ?>" class="btn btn-outline-secondary btn-sm">
                                    Reject
                                </a>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                    <?php endforeach; ?>
                <?php endif; ?>

            <?php endif; ?>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
