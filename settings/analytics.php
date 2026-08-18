<?php

/**
 * Settings → Analytics (#424, super only): source status, ingest / resolver /
 * maintenance health, the tunables (de-identification horizon, retention,
 * ignore lists), and pepper rotation. Log sources themselves are deployment
 * config (ANALYTICS_LOG_SOURCES in config.local.php) and are shown read-only.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/app_settings.php';
require_once __DIR__ . '/../includes/analytics_db.php';
require_once __DIR__ . '/../includes/analytics_jobs_service.php';

requireAuth(true);

$base = APP_BASE_PATH;
$aDb = getAnalyticsDb();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();
    $action = $_POST['action'] ?? '';
    if ($action === 'save') {
        $r = analyticsSaveSettings($_POST);
        redirectWithFlash($base . '/settings/analytics.php', $r['message'], $r['type']);
    }
    if ($action === 'rotate_pepper') {
        if (trim((string)($_POST['confirm'] ?? '')) !== 'ROTATE') {
            redirectWithFlash($base . '/settings/analytics.php', 'Type ROTATE to confirm the pepper rotation.', 'warning');
        }
        $r = analyticsRotatePepper();
        redirectWithFlash($base . '/settings/analytics.php', $r['message'], $r['type']);
    }
    redirectWithFlash($base . '/settings/analytics.php', 'Unknown action.', 'danger');
}

$flash = getFlash();
$settings = analyticsLoadSettings();
$sources = analyticsLogSources();
$status = analyticsSourceStatus($aDb, $sources);
$ingestRuns = $aDb->query("SELECT * FROM ingest_runs ORDER BY id DESC LIMIT 15")->fetchAll(PDO::FETCH_ASSOC);
$resolver = analyticsResolverStatus($aDb);
$resolverLast = analyticsLastJobRun($aDb, 'resolver');
$maintLast = analyticsLastJobRun($aDb, 'maintenance');
$rollupCounts = $aDb->query("SELECT period_type, COUNT(DISTINCT period_key) AS periods FROM rollups GROUP BY period_type")->fetchAll(PDO::FETCH_KEY_PAIR);
$apiConfigured = (bool)getAppSetting('demographic_api_url') && (bool)getAppSetting('demographic_api_token_encrypted');
$pepperRotatedAt = getAppSetting('analytics_pepper_rotated_at');
$hitsTotal = (int)$aDb->query("SELECT COUNT(*) FROM hits")->fetchColumn();
$hitsKeyed = (int)$aDb->query("SELECT COUNT(*) FROM hits WHERE visitor_key IS NOT NULL")->fetchColumn();
$identifiableFrom = analyticsIdentifiableFrom(null, $settings['horizon_days']);

$page_title = 'Analytics Settings';
include __DIR__ . '/../includes/header.php';
?>
    <div class="container-fluid">
        <div class="row">
            <!-- Sidebar -->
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
                        <a class="nav-link active" href="<?= $base ?>/settings/analytics.php">Analytics</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="<?= $base ?>/settings/backup-status.php">Backup Status</a>
                    </li>
                </ul>
                <hr>
                <a href="<?= $base ?>/settings/" class="btn btn-sm btn-outline-secondary w-100">
                    <i class="bi bi-arrow-left"></i> All Settings
                </a>
            </div>

            <!-- Main Content -->
            <div class="col-md-9 p-4">
                <div class="bg-body-secondary-subtle p-4 mb-4 rounded">
                    <h1 class="mb-2">Analytics<?= docInfoIcon('docs/guides/analytics.md', 'About front-end analytics') ?></h1>
                    <p class="text-body-secondary mb-0">Front-end analytics health and privacy tunables. Reports live under <a href="<?= $base ?>/analytics/">Analytics</a>.</p>
                </div>

                <?php if ($flash) : ?>
                <div class="alert alert-<?= htmlspecialchars($flash['type']) ?> alert-dismissible fade show" role="alert">
                    <?= htmlspecialchars($flash['message']) ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
                <?php endif; ?>

                <div class="card mb-4">
                    <div class="card-header"><i class="bi bi-hdd-network me-1" aria-hidden="true"></i>Log sources</div>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead><tr><th scope="col">Source</th><th scope="col">Log folder</th><th scope="col">State</th><th scope="col">Newest file</th><th scope="col">Ingested to</th><th scope="col" class="text-end">Hits</th></tr></thead>
                            <tbody>
                            <?php foreach ($status as $key => $s) : ?>
                                <tr>
                                    <td><strong><?= htmlspecialchars($s['label']) ?></strong><br><span class="text-body-secondary small"><?= htmlspecialchars($s['host']) ?><?= !empty($sources[$key]['authenticated']) ? ' · IDIR' : ' · anonymous' ?></span></td>
                                    <td class="small"><code><?= $s['log_dir'] !== '' ? htmlspecialchars($s['log_dir']) : '—' ?></code></td>
                                    <td>
                                        <?php if (!$s['enabled']) :
                                            ?><span class="badge bg-secondary">Not configured</span>
                                        <?php elseif (!$s['readable']) :
                                            ?><span class="badge bg-danger">Folder not readable</span>
                                        <?php elseif (!empty($s['last_run']['error'])) :
                                            ?><span class="badge bg-warning text-dark">Error</span> <span class="small"><?= htmlspecialchars((string)$s['last_run']['error']) ?></span>
                                        <?php else :
                                            ?><span class="badge bg-success">OK</span> <span class="small text-body-secondary"><?= $s['file_count'] ?> file<?= $s['file_count'] === 1 ? '' : 's' ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="small"><?= $s['newest_file'] ? htmlspecialchars($s['newest_file']) . '<br><span class="text-body-secondary">' . htmlspecialchars((string)$s['newest_mtime']) . ' UTC</span>' : '—' ?></td>
                                    <td class="small"><?= $s['last_ingested_ts'] ? htmlspecialchars($s['last_ingested_ts']) . ' UTC' : '—' ?></td>
                                    <td class="text-end"><?= number_format($s['hits']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <div class="card-footer small text-body-secondary">
                        Sources are configured in <code>config.local.php</code> (<code>ANALYTICS_LOG_SOURCES</code>); see the deployment guide for enabling IIS logging and folder permissions.
                    </div>
                </div>

                <div class="row g-4 mb-4">
                    <div class="col-lg-6">
                        <div class="card h-100">
                            <div class="card-header"><i class="bi bi-person-badge me-1" aria-hidden="true"></i>Visitor resolver</div>
                            <div class="card-body">
                                <dl class="row small mb-0">
                                    <dt class="col-6">Demographic API</dt><dd class="col-6"><?= $apiConfigured ? '<span class="badge bg-success">configured</span>' : '<span class="badge bg-warning text-dark">not configured</span> <a href="' . $base . '/settings/demographic-api.php">set up</a>' ?></dd>
                                    <dt class="col-6">Visitors seen</dt><dd class="col-6"><?= number_format($resolver['total']) ?></dd>
                                    <dt class="col-6">Matched to a ministry</dt><dd class="col-6"><?= number_format($resolver['resolved']) ?></dd>
                                    <dt class="col-6">Not in directory</dt><dd class="col-6"><?= number_format($resolver['not_found']) ?></dd>
                                    <dt class="col-6">Pending lookup</dt><dd class="col-6"><?= number_format($resolver['pending']) ?><?= $resolver['oldest_pending'] ? ' <span class="text-body-secondary">(oldest ' . htmlspecialchars($resolver['oldest_pending']) . ' UTC)</span>' : '' ?></dd>
                                    <dt class="col-6">Expired unresolved</dt><dd class="col-6"><?= number_format($resolver['unresolved']) ?></dd>
                                    <dt class="col-6">Last run</dt><dd class="col-6"><?= $resolverLast ? htmlspecialchars($resolverLast['ran_at']) . ' UTC' . (!empty($resolverLast['summary']['simulated']) ? ' <span class="badge bg-warning text-dark">simulated</span>' : '') : '—' ?></dd>
                                </dl>
                            </div>
                            <div class="card-footer small text-body-secondary">The IDIR is held only while pending and deleted once matched, missed, or expired (7 days).</div>
                        </div>
                    </div>
                    <div class="col-lg-6">
                        <div class="card h-100">
                            <div class="card-header"><i class="bi bi-moon-stars me-1" aria-hidden="true"></i>Nightly maintenance</div>
                            <div class="card-body">
                                <dl class="row small mb-0">
                                    <dt class="col-6">Last run</dt><dd class="col-6"><?= $maintLast ? htmlspecialchars($maintLast['ran_at']) . ' UTC' : '—' ?></dd>
                                    <?php if ($maintLast) : ?>
                                    <dt class="col-6">Outcome</dt><dd class="col-6"><?= !empty($maintLast['summary']['skipped']) ? '<span class="badge bg-warning text-dark">skipped</span> ' . htmlspecialchars((string)($maintLast['summary']['skip_reason'] ?? '')) : 'rolled ' . (int)($maintLast['summary']['months_rolled'] ?? 0) . ' month(s), de-identified ' . number_format((int)($maintLast['summary']['deidentified'] ?? 0)) . ', pruned ' . number_format((int)($maintLast['summary']['pruned_hits'] ?? 0)) ?></dd>
                                    <?php endif; ?>
                                    <dt class="col-6">Rollups frozen</dt><dd class="col-6"><?= (int)($rollupCounts['month'] ?? 0) ?> month(s), <?= (int)($rollupCounts['day'] ?? 0) ?> day(s)</dd>
                                    <dt class="col-6">Hits stored</dt><dd class="col-6"><?= number_format($hitsTotal) ?> (<?= number_format($hitsKeyed) ?> still keyed)</dd>
                                    <dt class="col-6">Identifiable from</dt><dd class="col-6"><?= htmlspecialchars($identifiableFrom) ?></dd>
                                </dl>
                            </div>
                            <div class="card-footer small text-body-secondary">Runs at 03:30; skips rollups/de-identification while ingest is still catching up.</div>
                        </div>
                    </div>
                </div>

                <div class="card mb-4">
                    <div class="card-header"><i class="bi bi-sliders me-1" aria-hidden="true"></i>Privacy and filtering</div>
                    <div class="card-body">
                        <form method="post" action="<?= $base ?>/settings/analytics.php">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="save">
                            <div class="row g-3">
                                <div class="col-md-6">
                                    <label for="horizon_days" class="form-label">De-identification horizon (days)</label>
                                    <input type="number" id="horizon_days" name="horizon_days" class="form-control" min="1" max="3650" value="<?= (int)$settings['horizon_days'] ?>" required>
                                    <div class="form-text">Hits older than this lose their visitor key (ministry etc. stay). Unique-visitor figures for older periods come from frozen rollups and are marked ≈.</div>
                                </div>
                                <div class="col-md-6">
                                    <label for="retention_days" class="form-label">Raw hit retention (days)</label>
                                    <input type="number" id="retention_days" name="retention_days" class="form-control" min="30" max="36500" value="<?= (int)$settings['retention_days'] ?>" required>
                                    <div class="form-text">Hits older than this are deleted nightly; rollups are kept. Also caps how old a log file the ingester will read.</div>
                                </div>
                                <div class="col-md-6">
                                    <label for="ignore_usernames" class="form-label">Ignore usernames</label>
                                    <textarea id="ignore_usernames" name="ignore_usernames" class="form-control font-monospace" rows="4" placeholder="idir\svc-account&#10;bcgov\monitor"><?= htmlspecialchars(implode("\n", $settings['ignore_usernames'])) ?></textarea>
                                    <div class="form-text">One per line, <code>domain\user</code>. Service accounts and monitors whose requests should never count.</div>
                                </div>
                                <div class="col-md-6">
                                    <label for="ignore_paths" class="form-label">Ignore path prefixes</label>
                                    <textarea id="ignore_paths" name="ignore_paths" class="form-control font-monospace" rows="4" placeholder="/some-app/&#10;/tools/"><?= htmlspecialchars(implode("\n", $settings['ignore_paths'])) ?></textarea>
                                    <div class="form-text">One per line. LSApp's own pages (<code><?= htmlspecialchars(rtrim($base, '/') ?: '/lsapp') ?>/</code>) are always ignored.</div>
                                </div>
                            </div>
                            <button type="submit" class="btn btn-primary mt-3">Save settings</button>
                            <span class="small text-body-secondary ms-2">Ignore lists apply to hits ingested from now on.</span>
                        </form>
                    </div>
                </div>

                <div class="card border-danger-subtle">
                    <div class="card-header"><i class="bi bi-key me-1" aria-hidden="true"></i>Visitor-key pepper</div>
                    <div class="card-body">
                        <p class="small mb-2">
                            Visitor keys are an HMAC of the username with a secret pepper. Rotating the pepper means keys recorded from now on cannot be
                            linked to earlier ones — the "anonymize properly" lever. Unique-visitor counts restart at the rotation; nothing already
                            stored becomes more identifiable.
                            <?php if ($pepperRotatedAt) :
                                ?><br>Last rotated <?= htmlspecialchars($pepperRotatedAt) ?> UTC.<?php
                            endif; ?>
                        </p>
                        <form method="post" action="<?= $base ?>/settings/analytics.php" class="d-flex flex-wrap align-items-end gap-2">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="rotate_pepper">
                            <div>
                                <label for="confirm" class="form-label small mb-1">Type <code>ROTATE</code> to confirm</label>
                                <input type="text" id="confirm" name="confirm" class="form-control form-control-sm" autocomplete="off" required>
                            </div>
                            <button type="submit" class="btn btn-sm btn-outline-danger">Rotate pepper</button>
                        </form>
                    </div>
                </div>

                <?php if ($ingestRuns !== []) : ?>
                <div class="card mt-4">
                    <div class="card-header"><i class="bi bi-clock-history me-1" aria-hidden="true"></i>Recent ingest runs</div>
                    <div class="table-responsive">
                        <table class="table table-sm small align-middle mb-0">
                            <thead><tr><th scope="col">Finished (UTC)</th><th scope="col">Source</th><th scope="col" class="text-end">Lines</th><th scope="col" class="text-end">Hits</th><th scope="col" class="text-end">Assets</th><th scope="col" class="text-end">Bots</th><th scope="col" class="text-end">Ignored</th><th scope="col" class="text-end">Status/method</th><th scope="col">Note</th></tr></thead>
                            <tbody>
                            <?php foreach ($ingestRuns as $r) : ?>
                                <tr>
                                    <td class="text-nowrap"><?= htmlspecialchars((string)$r['finished_at']) ?></td>
                                    <td><?= htmlspecialchars((string)$r['source']) ?></td>
                                    <td class="text-end"><?= number_format((int)$r['lines_read']) ?></td>
                                    <td class="text-end"><?= number_format((int)$r['hits_stored']) ?></td>
                                    <td class="text-end"><?= number_format((int)$r['dropped_asset']) ?></td>
                                    <td class="text-end"><?= number_format((int)$r['dropped_bot']) ?></td>
                                    <td class="text-end"><?= number_format((int)$r['dropped_ignored']) ?></td>
                                    <td class="text-end"><?= number_format((int)$r['dropped_status'] + (int)$r['dropped_method']) ?></td>
                                    <td><?= $r['error'] ? '<span class="text-danger">' . htmlspecialchars((string)$r['error']) . '</span>' : ((int)$r['budget_exhausted'] === 1 ? 'budget reached' : '') ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
