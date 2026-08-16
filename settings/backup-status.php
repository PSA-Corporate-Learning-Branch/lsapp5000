<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/sqlite_backup.php';
require_once __DIR__ . '/../includes/scheduler.php';

requireAuth(true);

$base = APP_BASE_PATH;
$message = '';
$messageType = 'success';
$backupRoot = sqliteBackupRootDir();
$status = sqliteBackupLoadStatus();
$health = sqliteBackupEvaluateHealth($status, new DateTimeImmutable());
$registry = sqliteBackupRegistry();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();
    $action = $_POST['action'] ?? '';

    if ($action === 'run_backup_now') {
        $taskKey = 'sqlite_backup';
        $taskDefinition = scheduledTaskDefinition($taskKey);
        if ($taskDefinition === null) {
            redirectWithFlash($base . '/settings/backup-status.php', 'The SQLite backup task is not present in the trusted scheduler registry.', 'danger');
        } else {
            launchTrustedScheduledTaskInBackground($taskKey);
            redirectWithFlash($base . '/settings/backup-status.php', 'Started SQLite backup task. Refresh this page shortly to see the updated status.', 'info');
        }
    }
}

$flash = getFlash();
if ($flash) {
    $message = $flash['message'];
    $messageType = $flash['type'];
}

$latestRunCompleted = $status['completed_at'] ?? null;
$lastSuccess = $status['last_successful_completed_at'] ?? null;
$mirrorConfigured = !empty($status['mirror_configured']) || SQLITE_BACKUP_MIRROR_DIR !== '';
$alertState = $status['alert'] ?? [
    'active' => false,
    'last_alert_at' => null,
    'last_alert_reason' => null,
    'last_delivery_status' => null,
    'last_delivery_error' => null,
];

$overallBadge = 'success';
$overallLabel = 'Healthy';
if (($status['overall_status'] ?? '') === 'failed' || !$health['healthy']) {
    $overallBadge = 'danger';
    $overallLabel = 'Failed';
} elseif (($status['overall_status'] ?? '') === 'warning') {
    $overallBadge = 'warning';
    $overallLabel = 'Warning';
}

$databaseCards = [];
foreach ($registry as $dbKey => $database) {
    $result = $status['results'][$dbKey] ?? [];
    $artifacts = sqliteBackupListRecentArtifacts($dbKey, 10, $backupRoot);
    $latestArtifact = $artifacts[0] ?? null;
    $dbStatus = $result['status'] ?? 'unknown';
    $badge = match ($dbStatus) {
        'success' => 'success',
        'skipped_missing' => 'secondary',
        'dry_run' => 'info',
        'failed' => 'danger',
        default => 'secondary',
    };

    $databaseCards[$dbKey] = [
        'meta' => $database,
        'result' => $result,
        'artifacts' => $artifacts,
        'latest_artifact' => $latestArtifact,
        'badge' => $badge,
    ];
}

$page_title = 'Backup Status';
include __DIR__ . '/../includes/header.php';
?>
<div class="container-fluid">
    <div class="row">
        <div class="col-md-3 bg-body-tertiary border-end p-4" style="min-height: 100vh;">
            <h2 class="h5 mb-4">Settings</h2>
            <ul class="nav flex-column">
                <li class="nav-item">
                    <a class="nav-link" href="<?= $base ?>/settings/demographic-api.php">Demographic API</a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="<?= $base ?>/settings/email-notifications.php">Email Notifications</a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="<?= $base ?>/settings/github.php">GitHub</a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="<?= $base ?>/settings/page-feedback.php">Page Feedback</a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="<?= $base ?>/settings/scheduling.php">Class Scheduling</a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="<?= $base ?>/settings/scheduler.php">Scheduled Tasks</a>
                </li>
                    <li class="nav-item">
                        <a class="nav-link" href="<?= $base ?>/settings/analytics.php">Analytics</a>
                    </li>
                <li class="nav-item">
                    <a class="nav-link active" href="<?= $base ?>/settings/backup-status.php">Backup Status</a>
                </li>
            </ul>
            <hr>
            <a href="<?= $base ?>/settings/" class="btn btn-sm btn-outline-secondary w-100">
                <i class="bi bi-arrow-left"></i> All Settings
            </a>
        </div>

        <div class="col-md-9 p-4">
            <div class="bg-body-secondary-subtle p-4 mb-4 rounded">
                <div class="d-flex justify-content-between align-items-center gap-3 flex-wrap">
                    <div>
                        <h1 class="mb-2">Backup Status</h1>
                        <p class="text-body-secondary mb-0">Verified SQLite backup health for all app-managed databases.</p>
                    </div>
                    <form method="post" class="m-0">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="run_backup_now">
                        <button type="submit" class="btn btn-primary">Run Backup Now</button>
                    </form>
                </div>
            </div>

            <?php if ($message) : ?>
                <div class="alert alert-<?= htmlspecialchars($messageType) ?>"><?= htmlspecialchars($message) ?></div>
            <?php endif; ?>

            <div class="row g-3 mb-4">
                <div class="col-md-4">
                    <div class="card h-100 bg-body-tertiary-subtle">
                        <div class="card-body">
                            <div class="d-flex justify-content-between align-items-start mb-2">
                                <h2 class="h6 mb-0">Overall Health</h2>
                                <span class="badge bg-<?= $overallBadge ?>"><?= htmlspecialchars($overallLabel) ?></span>
                            </div>
                            <p class="text-body-secondary small mb-0"><?= htmlspecialchars($health['reason']) ?></p>
                        </div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="card h-100 bg-body-tertiary-subtle">
                        <div class="card-body">
                            <h2 class="h6 mb-2">Last Verified Backup</h2>
                            <p class="mb-1"><?= htmlspecialchars($lastSuccess ?: 'None yet') ?></p>
                            <div class="small text-body-secondary">Threshold: <?= (int)SQLITE_BACKUP_ALERT_AFTER_HOURS ?> hours</div>
                        </div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="card h-100 bg-body-tertiary-subtle">
                        <div class="card-body">
                            <h2 class="h6 mb-2">Mirror + Alerts</h2>
                            <div class="mb-1">Mirror: <strong><?= $mirrorConfigured ? 'Configured' : 'Not configured' ?></strong></div>
                            <div class="mb-1">Alert state: <strong><?= !empty($alertState['active']) ? 'Active' : 'Clear' ?></strong></div>
                            <?php if (!empty($alertState['last_alert_at'])) : ?>
                                <div class="small text-body-secondary">Last alert: <?= htmlspecialchars($alertState['last_alert_at']) ?></div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

            <?php if (($status['overall_status'] ?? '') === 'failed' || !$health['healthy']) : ?>
                <div class="alert alert-danger mb-4">
                    <strong>Attention required.</strong> <?= htmlspecialchars($health['reason']) ?>
                </div>
            <?php endif; ?>

            <?php foreach ($databaseCards as $dbKey => $card) : ?>
                <?php
                $meta = $card['meta'];
                $result = $card['result'];
                $artifact = $card['latest_artifact'];
                $verification = $artifact['verification'] ?? [];
                $restoreProbe = $artifact['restore_probe'] ?? [];
                $source = $artifact['manifest']['source'] ?? [];
                ?>
                <div class="card bg-body-tertiary-subtle mb-4">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <div>
                            <h2 class="h5 mb-1"><?= htmlspecialchars($meta['label']) ?></h2>
                            <div class="small text-body-secondary">
                                <?= $meta['required'] ? 'Required database' : 'Optional database' ?>
                            </div>
                        </div>
                        <span class="badge bg-<?= htmlspecialchars($card['badge']) ?>">
                            <?= htmlspecialchars(strtoupper((string)($result['status'] ?? 'unknown'))) ?>
                        </span>
                    </div>
                    <div class="card-body">
                        <div class="row g-3 mb-3">
                            <div class="col-md-3">
                                <div class="small text-body-secondary">Last success</div>
                                <div><?= htmlspecialchars($result['completed_at'] ?? 'None yet') ?></div>
                            </div>
                            <div class="col-md-3">
                                <div class="small text-body-secondary">Integrity</div>
                                <div><?= htmlspecialchars((string)($verification['integrity_check'] ?? 'n/a')) ?></div>
                            </div>
                            <div class="col-md-3">
                                <div class="small text-body-secondary">Restore probe</div>
                                <div><?= htmlspecialchars((string)($restoreProbe['integrity_check'] ?? 'n/a')) ?></div>
                            </div>
                            <div class="col-md-3">
                                <div class="small text-body-secondary">Latest backup size</div>
                                <div><?= htmlspecialchars(sqliteBackupFormatBytes($artifact['backup_bytes'] ?? 0)) ?></div>
                            </div>
                        </div>

                        <div class="row g-3 mb-3">
                            <div class="col-md-3">
                                <div class="small text-body-secondary">Live DB size</div>
                                <div><?= htmlspecialchars(sqliteBackupFormatBytes($source['bytes'] ?? 0)) ?></div>
                            </div>
                            <div class="col-md-3">
                                <div class="small text-body-secondary">Live WAL size</div>
                                <div><?= htmlspecialchars(sqliteBackupFormatBytes($source['wal_bytes'] ?? 0)) ?></div>
                            </div>
                            <div class="col-md-3">
                                <div class="small text-body-secondary">Live page/freelist</div>
                                <div><?= htmlspecialchars((string)($source['page_count'] ?? 0)) ?> / <?= htmlspecialchars((string)($source['freelist_count'] ?? 0)) ?></div>
                            </div>
                            <div class="col-md-3">
                                <div class="small text-body-secondary">Backup page/freelist</div>
                                <div><?= htmlspecialchars((string)($verification['page_count'] ?? 0)) ?> / <?= htmlspecialchars((string)($verification['freelist_count'] ?? 0)) ?></div>
                            </div>
                        </div>

                        <?php if (!empty($result['message'])) : ?>
                            <div class="alert alert-warning py-2 mb-3"><?= htmlspecialchars($result['message']) ?></div>
                        <?php endif; ?>

                        <div class="table-responsive">
                            <table class="table table-sm align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th>Period</th>
                                        <th>Created</th>
                                        <th>Size</th>
                                        <th>Integrity</th>
                                        <th>Restore Probe</th>
                                        <th>Mirror</th>
                                        <th>Artifact</th>
                                    </tr>
                                </thead>
                                <tbody>
                                <?php if ($card['artifacts'] === []) : ?>
                                    <tr>
                                        <td colspan="7" class="text-body-secondary">No backup manifests found for this database yet.</td>
                                    </tr>
                                <?php else : ?>
                                    <?php foreach ($card['artifacts'] as $entry) : ?>
                                        <tr>
                                            <td><?= htmlspecialchars((string)$entry['period']) ?></td>
                                            <td><?= htmlspecialchars((string)($entry['created_at'] ?? '')) ?></td>
                                            <td><?= htmlspecialchars(sqliteBackupFormatBytes($entry['backup_bytes'] ?? 0)) ?></td>
                                            <td><?= htmlspecialchars((string)($entry['verification']['integrity_check'] ?? 'n/a')) ?></td>
                                            <td><?= htmlspecialchars((string)($entry['restore_probe']['integrity_check'] ?? 'n/a')) ?></td>
                                            <td><?= !empty($entry['mirror_path']) ? 'Present' : ($mirrorConfigured ? 'Not copied' : 'Not configured') ?></td>
                                            <td><code class="small"><?= htmlspecialchars(sqliteBackupDisplayPath($entry['backup_path'] ?? '', $backupRoot)) ?></code></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                                </tbody>
                            </table>
                        </div>

                        <details class="mt-3">
                            <summary class="fw-semibold">Technical Details</summary>
                            <div class="mt-3">
                                <?php if ($artifact !== null) : ?>
                                    <div class="small text-body-secondary mb-1">Latest backup SHA-256</div>
                                    <code class="small d-block mb-3"><?= htmlspecialchars((string)($artifact['backup_sha256'] ?? '')) ?></code>
                                    <?php if (!empty($artifact['mirror_path'])) : ?>
                                        <div class="small text-body-secondary mb-1">Mirror artifact</div>
                                        <code class="small d-block mb-3"><?= htmlspecialchars(sqliteBackupDisplayPath((string)$artifact['mirror_path'], rtrim(SQLITE_BACKUP_MIRROR_DIR, '/\\') . DIRECTORY_SEPARATOR)) ?></code>
                                    <?php endif; ?>
                                <?php endif; ?>
                                <div class="small text-body-secondary mb-1">Backup root</div>
                                <code class="small"><?= htmlspecialchars(basename(rtrim($backupRoot, '/\\'))) ?></code>
                            </div>
                        </details>
                    </div>
                </div>
            <?php endforeach; ?>

            <div class="row g-3">
                <div class="col-md-6">
                    <div class="card bg-body-tertiary-subtle h-100">
                        <div class="card-body">
                            <h2 class="h5 mb-3">Alert History</h2>
                            <div class="mb-1">Current alert: <strong><?= !empty($alertState['active']) ? 'Active' : 'Clear' ?></strong></div>
                            <div class="mb-1">Last alert time: <strong><?= htmlspecialchars((string)($alertState['last_alert_at'] ?? 'Never')) ?></strong></div>
                            <div class="mb-1">Last delivery: <strong><?= htmlspecialchars((string)($alertState['last_delivery_status'] ?? 'n/a')) ?></strong></div>
                            <?php if (!empty($alertState['last_delivery_error'])) : ?>
                                <div class="small text-body-secondary mt-2"><?= htmlspecialchars((string)$alertState['last_delivery_error']) ?></div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="card bg-body-tertiary-subtle h-100">
                        <div class="card-body">
                            <h2 class="h5 mb-3">Configuration Summary</h2>
                            <div class="mb-1">Daily retention: <strong><?= (int)SQLITE_BACKUP_DAILY_RETENTION ?></strong></div>
                            <div class="mb-1">Weekly retention: <strong><?= (int)SQLITE_BACKUP_WEEKLY_RETENTION ?></strong></div>
                            <div class="mb-1">Monthly retention: <strong><?= (int)SQLITE_BACKUP_MONTHLY_RETENTION ?></strong></div>
                            <div class="mb-1">Alert threshold: <strong><?= (int)SQLITE_BACKUP_ALERT_AFTER_HOURS ?> hours</strong></div>
                            <div class="mb-1">Mirror target: <strong><?= $mirrorConfigured ? 'Configured' : 'Not configured' ?></strong></div>
                            <div class="small text-body-secondary mt-2">This page is intentionally read-mostly. Backup files are not downloadable or restorable from the browser.</div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
