<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/app_settings.php';

// Super-admin only
requireAuth(true);

require_once __DIR__ . '/../includes/page_feedback_service.php';
require_once __DIR__ . '/../includes/scheduling_gate.php';

// Check configuration status for each integration
$demographicUrl = getAppSetting('demographic_api_url') ?? '';
$demographicHasToken = getAppSetting('demographic_api_token_encrypted') !== null;
$demographicConfigured = $demographicUrl && $demographicHasToken;

$feedbackAccepting = pageFeedbackIsAcceptingNew();
$feedbackCloseAt = pageFeedbackCloseAt();

$schedulingEnabled = schedulingIsEnabled();

$chesClientId = getAppSetting('ches_client_id') ?? '';
$chesHasSecret = getAppSetting('ches_client_secret_encrypted') !== null;
$chesTokenEndpoint = getAppSetting('ches_token_endpoint') ?? '';
$chesConfigured = $chesClientId && $chesHasSecret && $chesTokenEndpoint;

$githubHasToken = getAppSetting('github_api_token_encrypted') !== null;
$githubOrg = getAppSetting('github_org') ?? '';

$page_title = 'Settings';
include __DIR__ . '/../includes/header.php';
$base = APP_BASE_PATH;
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
                        <a class="nav-link" href="<?= $base ?>/settings/survey-course-sync.php">Course Survey Sync</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="<?= $base ?>/settings/scheduler.php">Scheduled Tasks</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="<?= $base ?>/settings/backup-status.php">Backup Status</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="<?= $base ?>/settings/data-import.php">Live Legacy Import</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="<?= $base ?>/settings/sitemap.php">Site Map &amp; Access</a>
                    </li>
                </ul>
            </div>

            <!-- Main Content -->
            <div class="col-md-9 p-4">
                <div class="bg-body-secondary-subtle p-4 mb-4 rounded">
                    <h1 class="mb-2">Application Settings<?= docInfoIcon('docs/guides/admin/settings.md', 'About application settings') ?></h1>
                    <p class="text-body-secondary mb-0">Configure system integrations and API connections</p>
                </div>

                <?php if (!isEncryptionConfigured()) : ?>
                    <div class="alert alert-warning" role="alert">
                        <strong>Encryption not configured.</strong> Set the <code>LSAPP_ENCRYPTION_KEY</code> environment variable. Generate a key with:
                        <pre class="mt-2 mb-0"><code>php -r "echo base64_encode(random_bytes(32));"</code></pre>
                    </div>
                <?php endif; ?>

                <div class="row">
                    <!-- Demographic API Card -->
                    <div class="col-md-6 mb-4">
                        <div class="card h-100">
                            <div class="card-body">
                                <h2 class="h5 card-title"><i class="bi bi-person-vcard"></i> Demographic API</h2>
                                <p class="card-text text-body-secondary">
                                    PSA Analytics employee directory lookup for onboarding and people audit.
                                </p>
                                <div class="mb-3">
                                    <?php if ($demographicConfigured) : ?>
                                        <span class="badge bg-success">Configured</span>
                                    <?php elseif ($demographicUrl || $demographicHasToken) : ?>
                                        <span class="badge bg-warning text-dark">Partially Configured</span>
                                    <?php else : ?>
                                        <span class="badge bg-secondary">Not Configured</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div class="card-footer">
                                <a href="<?= $base ?>/settings/demographic-api.php" class="btn btn-sm btn-outline-primary">
                                    Configure
                                </a>
                            </div>
                        </div>
                    </div>

                    <!-- Email Notifications Card -->
                    <div class="col-md-6 mb-4">
                        <div class="card h-100">
                            <div class="card-body">
                                <h2 class="h5 card-title"><i class="bi bi-envelope"></i> Email Notifications</h2>
                                <p class="card-text text-body-secondary">
                                    CHES credentials, outbound diversion, daily digest, templates, and the send log.
                                </p>
                                <div class="mb-3">
                                    <?php if ($chesConfigured) : ?>
                                        <span class="badge bg-success">CHES Configured</span>
                                    <?php elseif ($chesClientId || $chesHasSecret || $chesTokenEndpoint) : ?>
                                        <span class="badge bg-warning text-dark">CHES Partially Configured</span>
                                    <?php else : ?>
                                        <span class="badge bg-secondary">CHES Not Configured</span>
                                    <?php endif; ?>
                                    <?php $digestTime = getAppSetting('digest_send_time') ?: '16:30'; ?>
                                    <span class="badge bg-info-subtle text-info-emphasis">Digest at <?= htmlspecialchars($digestTime) ?></span>
                                </div>
                            </div>
                            <div class="card-footer">
                                <a href="<?= $base ?>/settings/email-notifications.php" class="btn btn-sm btn-outline-primary">
                                    Configure
                                </a>
                            </div>
                        </div>
                    </div>
                    <!-- GitHub Card -->
                    <div class="col-md-6 mb-4">
                        <div class="card h-100">
                            <div class="card-body">
                                <h2 class="h5 card-title"><i class="bi bi-github"></i> GitHub</h2>
                                <p class="card-text text-body-secondary">
                                    GitHub API for repository stats and profile linking.
                                </p>
                                <div class="mb-3">
                                    <?php if ($githubHasToken) : ?>
                                        <span class="badge bg-success">Configured</span>
                                        <?php if ($githubOrg) : ?>
                                            <span class="text-body-secondary small ms-1"><?= htmlspecialchars($githubOrg) ?></span>
                                        <?php endif; ?>
                                    <?php else : ?>
                                        <span class="badge bg-secondary">Not Configured</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div class="card-footer">
                                <a href="<?= $base ?>/settings/github.php" class="btn btn-sm btn-outline-primary">
                                    Configure
                                </a>
                            </div>
                        </div>
                    </div>
                    <!-- Page Feedback Card -->
                    <div class="col-md-6 mb-4">
                        <div class="card h-100">
                            <div class="card-body">
                                <h2 class="h5 card-title"><i class="bi bi-chat-square-text"></i> Page Feedback<?= docInfoIcon('docs/guides/page-feedback.md', 'About page feedback') ?></h2>
                                <p class="card-text text-body-secondary">
                                    Pause new feedback during triage windows. Existing threads stay open.
                                </p>
                                <div class="mb-3">
                                    <?php if ($feedbackAccepting) : ?>
                                        <span class="badge bg-success">Accepting</span>
                                    <?php else : ?>
                                        <span class="badge bg-secondary">Paused</span>
                                    <?php endif; ?>
                                    <?php if ($feedbackCloseAt !== null && $feedbackAccepting) : ?>
                                        <span class="badge bg-info-subtle text-info-emphasis">
                                            Auto-close <?= htmlspecialchars($feedbackCloseAt) ?>
                                        </span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div class="card-footer">
                                <a href="<?= $base ?>/settings/page-feedback.php" class="btn btn-sm btn-outline-primary">
                                    Configure
                                </a>
                            </div>
                        </div>
                    </div>
                    <!-- Class Scheduling Card -->
                    <div class="col-md-6 mb-4">
                        <div class="card h-100">
                            <div class="card-body">
                                <h2 class="h5 card-title"><i class="bi bi-calendar-week"></i> Class Scheduling<?= docInfoIcon('docs/guides/class-scheduling.md', 'About class scheduling') ?></h2>
                                <p class="card-text text-body-secondary">
                                    Show or hide the tentative class scheduling sub-app, navbar link, and course tab.
                                </p>
                                <div class="mb-3">
                                    <?php if ($schedulingEnabled) : ?>
                                        <span class="badge bg-success">Live</span>
                                    <?php else : ?>
                                        <span class="badge bg-secondary">Hidden</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div class="card-footer">
                                <a href="<?= $base ?>/settings/scheduling.php" class="btn btn-sm btn-outline-primary">
                                    Configure
                                </a>
                            </div>
                        </div>
                    </div>
                    <!-- Course Survey Sync Card -->
                    <div class="col-md-6 mb-4">
                        <div class="card h-100">
                            <div class="card-body">
                                <h2 class="h5 card-title"><i class="bi bi-clipboard-check"></i> Course Survey Sync<?= docInfoIcon('docs/guides/surveys.md', 'About surveys') ?></h2>
                                <p class="card-text text-body-secondary">
                                    Add a pending survey for each Active course's CHEFS form ID.
                                </p>
                                <div class="mb-3">
                                    <?php
                                    require_once __DIR__ . '/../includes/surveys_db.php';
                                    $pendingSurveyCount = (int) getSurveysDb()->query("SELECT COUNT(*) FROM surveys WHERE status = 'pending'")->fetchColumn();
                                    ?>
                                    <?php if ($pendingSurveyCount > 0) : ?>
                                        <span class="badge bg-warning-subtle text-warning-emphasis"><?= $pendingSurveyCount ?> pending</span>
                                    <?php else : ?>
                                        <span class="badge bg-success">None pending</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div class="card-footer">
                                <a href="<?= $base ?>/settings/survey-course-sync.php" class="btn btn-sm btn-outline-primary">
                                    Manage
                                </a>
                            </div>
                        </div>
                    </div>
                    <!-- Scheduled Tasks Card -->
                    <div class="col-md-6 mb-4">
                        <div class="card h-100">
                            <div class="card-body">
                                <h2 class="h5 card-title"><i class="bi bi-clock-history"></i> Scheduled Tasks</h2>
                                <p class="card-text text-body-secondary">
                                    Automated background tasks running on a schedule.
                                </p>
                                <div class="mb-3">
                                    <?php
                                    $taskCount = $db->query("SELECT COUNT(*) FROM scheduled_tasks WHERE enabled = 1")->fetchColumn();
                                    $failedCount = $db->query("SELECT COUNT(*) FROM scheduled_tasks WHERE enabled = 1 AND last_exit_code > 0")->fetchColumn();
                                    ?>
                                    <span class="badge bg-success"><?= $taskCount ?> active</span>
                                    <?php if ($failedCount > 0) : ?>
                                        <span class="badge bg-danger"><?= $failedCount ?> failed</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div class="card-footer">
                                <a href="<?= $base ?>/settings/scheduler.php" class="btn btn-sm btn-outline-primary">
                                    Manage
                                </a>
                            </div>
                        </div>
                    </div>
                    <!-- Live Legacy Import Card -->
                    <div class="col-md-6 mb-4">
                        <div class="card h-100">
                            <div class="card-body">
                                <h2 class="h5 card-title"><i class="bi bi-arrow-repeat"></i> Live Legacy Import</h2>
                                <p class="card-text text-body-secondary">
                                    Import data directly from the production legacy app (lsapp).
                                </p>
                                <div class="mb-3">
                                    <?php
                                    $legacyDir = dirname(__DIR__) . '/../lsapp/data/';
                                    if (is_dir($legacyDir)) : ?>
                                        <span class="badge bg-success">Legacy Available</span>
                                    <?php else : ?>
                                        <span class="badge bg-secondary">Legacy Not Found</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div class="card-footer">
                                <a href="<?= $base ?>/settings/data-import.php" class="btn btn-sm btn-outline-warning">
                                    Import
                                </a>
                            </div>
                        </div>
                    </div>
                    <!-- Backup Status Card -->
                    <div class="col-md-6 mb-4">
                        <div class="card h-100">
                            <div class="card-body">
                                <h2 class="h5 card-title"><i class="bi bi-database-check"></i> Backup Status</h2>
                                <p class="card-text text-body-secondary">
                                    Verified SQLite backup health, retention, and alert status.
                                </p>
                                <div class="mb-3">
                                    <?php
                                    require_once __DIR__ . '/../includes/sqlite_backup.php';
                                    $backupStatus = sqliteBackupLoadStatus();
                                    $backupHealth = sqliteBackupEvaluateHealth($backupStatus, new DateTimeImmutable());
                                    ?>
                                    <?php if ($backupHealth['healthy']) : ?>
                                        <span class="badge bg-success">Healthy</span>
                                    <?php else : ?>
                                        <span class="badge bg-danger">Attention Required</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div class="card-footer">
                                <a href="<?= $base ?>/settings/backup-status.php" class="btn btn-sm btn-outline-primary">
                                    View Status
                                </a>
                            </div>
                        </div>
                    </div>
                    <!-- Site Map & Access Audit Card -->
                    <div class="col-md-6 mb-4">
                        <div class="card h-100">
                            <div class="card-body">
                                <h2 class="h5 card-title"><i class="bi bi-diagram-3"></i> Site Map &amp; Access</h2>
                                <p class="card-text text-body-secondary">
                                    Every page grouped by area, with the access level each one enforces — derived live from the code.
                                </p>
                            </div>
                            <div class="card-footer">
                                <a href="<?= $base ?>/settings/sitemap.php" class="btn btn-sm btn-outline-primary">
                                    View Site Map
                                </a>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
