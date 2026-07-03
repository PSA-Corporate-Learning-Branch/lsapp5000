<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';

requireAuth(true);

$output = null;
$exitCode = null;
$legacyDataDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'lsapp' . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR;
$legacyChangeDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'lsapp' . DIRECTORY_SEPARATOR . 'course-change' . DIRECTORY_SEPARATOR . 'requests' . DIRECTORY_SEPARATOR;
$legacyAvailable = is_dir($legacyDataDir) && is_dir($legacyChangeDir);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();

    if (!$legacyAvailable) {
        redirectWithFlash('/settings/data-import.php', 'Legacy data directories not found.', 'danger');
    }

    $script = dirname(__DIR__) . '/tools/import_csv_data.php';
    $skipPeople = !empty($_POST['skip_people']);
    $skipFunctions = !empty($_POST['skip_functions']);
    $cmd = escapeshellarg(PHP_CLI) . ' ' . escapeshellarg($script) . ' --live-legacy';
    if ($skipPeople) {
        $cmd .= ' --skip-people';
    }
    if ($skipFunctions) {
        $cmd .= ' --skip-functions';
    }
    $cmd .= ' 2>&1';
    exec($cmd, $lines, $exitCode);
    $output = implode("\n", $lines);

    // TEST-SITE — remove before go-live (see includes/test_site_banner.php).
    // Record a successful legacy reset so the site-wide banner can tell testers
    // when their data was last wiped back to production. app_settings is
    // deliberately preserved by the importer, so this record survives the reset.
    if ($exitCode === 0) {
        require_once __DIR__ . '/../includes/app_settings.php';
        require_once __DIR__ . '/../includes/audit_service.php';
        $resetActor = getCurrentUser()['idir'] ?? 'unknown';
        setAppSetting('last_legacy_reset_at', date('c'));
        setAppSetting('last_legacy_reset_by', $resetActor);
        appAuditEvent('system', null, 'legacy_import', [
            'actor' => $resetActor,
            'skip_people' => $skipPeople,
            'skip_functions' => $skipFunctions,
        ]);
    }
}

$page_title = 'Live Legacy Import';
include __DIR__ . '/../includes/header.php';
$base = APP_BASE_PATH;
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
                        <a class="nav-link" href="<?= $base ?>/settings/backup-status.php">Backup Status</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link active" href="<?= $base ?>/settings/data-import.php">Live Legacy Import</a>
                    </li>
                </ul>
            </div>

            <div class="col-md-9 p-4">
                <div class="bg-body-secondary-subtle p-4 mb-4 rounded">
                    <h1 class="mb-2">Live Legacy Import</h1>
                    <p class="text-body-secondary mb-0">Import data directly from the production legacy app (lsapp)</p>
                </div>

                <?php $flash = getFlash(); ?>
                <?php if ($flash) : ?>
                    <div class="alert alert-<?= htmlspecialchars($flash['type']) ?>" role="alert">
                        <?= htmlspecialchars($flash['message']) ?>
                    </div>
                <?php endif; ?>

                <div class="card mb-4">
                    <div class="card-body">
                        <h2 class="h5 card-title">Source Directories</h2>
                        <table class="table table-sm mb-0">
                            <tbody>
                                <tr>
                                    <td class="text-body-secondary" style="width:200px">Data directory</td>
                                    <td><code><?= htmlspecialchars(realpath($legacyDataDir) ?: $legacyDataDir) ?></code></td>
                                    <td class="text-end">
                                        <?php if (is_dir($legacyDataDir)) : ?>
                                            <span class="badge bg-success">Found</span>
                                        <?php else : ?>
                                            <span class="badge bg-danger">Not found</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <tr>
                                    <td class="text-body-secondary">Change requests</td>
                                    <td><code><?= htmlspecialchars(realpath($legacyChangeDir) ?: $legacyChangeDir) ?></code></td>
                                    <td class="text-end">
                                        <?php if (is_dir($legacyChangeDir)) : ?>
                                            <span class="badge bg-success">Found</span>
                                        <?php else : ?>
                                            <span class="badge bg-danger">Not found</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div class="card border-warning mb-4">
                    <div class="card-body">
                        <h2 class="h5 card-title text-warning-emphasis">Run Import</h2>
                        <p class="text-body-secondary">
                            This will <strong>delete and re-import</strong> legacy-sourced tables (venues, courses, classes, partners, etc.)
                            from the live production legacy app. Preserved tables (settings, emails, schedules, leave, etc.) are not touched.
                            Use the options below to also preserve tables that are now maintained on this side.
                        </p>
                        <?php if ($legacyAvailable) : ?>
                            <form method="post">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCSRFToken()) ?>">
                                <div class="form-check mb-2">
                                    <input class="form-check-input" type="checkbox" name="skip_people" value="1" id="skip_people" checked>
                                    <label class="form-check-label" for="skip_people">
                                        <strong>Skip the people table</strong> &mdash; preserve existing people records (keeps daily demographic-audit profile updates and role levels). Everything else is still re-imported.
                                    </label>
                                </div>
                                <div class="form-check mb-3">
                                    <input class="form-check-input" type="checkbox" name="skip_functions" value="1" id="skip_functions" checked>
                                    <label class="form-check-label" for="skip_functions">
                                        <strong>Skip the functional map</strong> &mdash; preserve <code>functions</code>, <code>functions_people</code>, and <code>functions_teams</code>. This data no longer changes in legacy production and is curated here, so re-importing would wipe local additions.
                                    </label>
                                </div>
                                <button type="submit" class="btn btn-warning">
                                    <i class="bi bi-arrow-repeat"></i> Import from Legacy
                                </button>
                            </form>
                        <?php else : ?>
                            <div class="alert alert-danger mb-0">
                                Legacy data directories are not accessible. This feature requires the legacy app to be available at <code>../lsapp/</code>.
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <?php if ($output !== null) : ?>
                    <div class="card mb-4">
                        <div class="card-header d-flex justify-content-between align-items-center">
                            <span>Import Output</span>
                            <?php if ($exitCode === 0) : ?>
                                <span class="badge bg-success">Success</span>
                            <?php else : ?>
                                <span class="badge bg-danger">Exit code: <?= $exitCode ?></span>
                            <?php endif; ?>
                        </div>
                        <div class="card-body">
                            <pre class="mb-0" style="max-height: 600px; overflow-y: auto; white-space: pre-wrap;"><code><?= htmlspecialchars($output) ?></code></pre>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
