<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/app_settings.php';
require_once __DIR__ . '/../includes/documentation_import_service.php';

requireAuth(true);

$message = '';
$messageType = '';
$base = APP_BASE_PATH;

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();

    $action = $_POST['action'] ?? '';

    if ($action === 'save_github') {
        $org = trim($_POST['github_org'] ?? '');
        $token = trim($_POST['github_token'] ?? '');

        if (!isEncryptionConfigured()) {
            $message = 'Cannot save API token: LSAPP_ENCRYPTION_KEY environment variable is not set.';
            $messageType = 'danger';
        } else {
            if ($org) {
                setAppSetting('github_org', $org);
            }
            if ($token) {
                setAppSetting('github_api_token_encrypted', $token);
            }
            $message = 'GitHub settings saved.';
            $messageType = 'success';
        }
    } elseif ($action === 'clear_token') {
        deleteAppSetting('github_api_token_encrypted');
        $message = 'GitHub token has been cleared.';
        $messageType = 'info';
    } elseif ($action === 'test_connection') {
        require_once __DIR__ . '/../includes/github_client.php';
        $testResult = testGitHubConnection();
        $message = $testResult['message'];
        $messageType = $testResult['success'] ? 'success' : 'danger';
    } elseif ($action === 'save_page_feedback') {
        $enabled = isset($_POST['page_feedback_enabled']) ? '1' : '0';
        $owner = trim($_POST['page_feedback_github_owner'] ?? '');
        $repo = trim($_POST['page_feedback_github_repo'] ?? '');
        $labels = trim($_POST['page_feedback_github_labels_default'] ?? '');
        $publicBaseUrl = trim($_POST['page_feedback_public_base_url'] ?? '');
        $projectOwner = trim($_POST['page_feedback_github_project_owner'] ?? '');
        $projectNumberRaw = trim($_POST['page_feedback_github_project_number'] ?? '');
        $projectNumber = $projectNumberRaw === '' ? '' : (string)max(0, (int)$projectNumberRaw);

        setAppSetting('page_feedback_enabled', $enabled);
        setAppSetting('page_feedback_github_owner', $owner);
        setAppSetting('page_feedback_github_repo', $repo);
        setAppSetting('page_feedback_github_labels_default', $labels);
        setAppSetting('page_feedback_public_base_url', $publicBaseUrl);

        // Invalidate the cached project node id whenever the owner or
        // number changes — otherwise we'd keep dropping issues into the
        // old project after the admin repointed the integration.
        $previousOwner = (string)getAppSetting('page_feedback_github_project_owner');
        $previousNumber = (string)getAppSetting('page_feedback_github_project_number');
        if ($projectOwner !== $previousOwner || $projectNumber !== $previousNumber) {
            deleteAppSetting('page_feedback_github_project_node_id');
        }
        setAppSetting('page_feedback_github_project_owner', $projectOwner);
        setAppSetting('page_feedback_github_project_number', $projectNumber);

        $message = 'Page feedback sync settings saved.';
        $messageType = 'success';
    } elseif ($action === 'save_documentation_writes') {
        $mode = $_POST['documentation_write_mode'] ?? 'disabled';
        if (!in_array($mode, ['disabled', 'direct-to-main'], true)) {
            $mode = 'disabled';
        }
        $repo = trim($_POST['documentation_write_repo'] ?? '');
        $rateLimit = (int)($_POST['documentation_write_rate_limit_per_hour'] ?? 30);
        if ($rateLimit < 1) {
            $rateLimit = 1;
        } elseif ($rateLimit > 1000) {
            $rateLimit = 1000;
        }

        setAppSetting('documentation_write_mode', $mode);
        if ($repo !== '') {
            setAppSetting('documentation_write_repo', $repo);
        }
        setAppSetting('documentation_write_rate_limit_per_hour', (string)$rateLimit);

        $message = 'Documentation write settings saved.';
        $messageType = 'success';
    }

    // POST-Redirect-GET
    if ($message) {
        redirectWithFlash($base . '/settings/github.php', $message, $messageType);
    }
}

// Pick up flash message
$flash = getFlash();
if ($flash) {
    $message = $flash['message'];
    $messageType = $flash['type'];
}

// Load current settings
$currentOrg = getAppSetting('github_org') ?? 'PSA-Corporate-Learning-Branch';
$hasToken = getAppSetting('github_api_token_encrypted') !== null;
$docWriteMode = getAppSetting('documentation_write_mode') ?: 'disabled';
$docWriteRepo = getAppSetting('documentation_write_repo') ?: 'lsapp5000';
$docWriteRateLimit = (int)(getAppSetting('documentation_write_rate_limit_per_hour') ?: 30);
$pageFeedbackEnabled = getAppSetting('page_feedback_enabled') === '1';
$pageFeedbackOwner = getAppSetting('page_feedback_github_owner') ?? $currentOrg;
$pageFeedbackRepo = getAppSetting('page_feedback_github_repo') ?? '';
$pageFeedbackLabels = getAppSetting('page_feedback_github_labels_default') ?? 'page-feedback,lsapp';
$pageFeedbackPublicBaseUrl = getAppSetting('page_feedback_public_base_url') ?? '';
$pageFeedbackProjectOwner = getAppSetting('page_feedback_github_project_owner') ?? '';
$pageFeedbackProjectNumber = getAppSetting('page_feedback_github_project_number') ?? '';
$pandocHealth = documentationPandocHealthCheck();

$page_title = 'GitHub Settings';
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
                        <a class="nav-link active" href="<?= $base ?>/settings/github.php">GitHub</a>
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
                    <h1 class="mb-2">GitHub</h1>
                    <p class="text-body-secondary mb-0">GitHub API integration for repository stats and profile linking</p>
                </div>

                <?php if ($message) : ?>
                    <div class="alert alert-<?= htmlspecialchars($messageType) ?> alert-dismissible" role="alert">
                        <?= htmlspecialchars($message) ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                    </div>
                <?php endif; ?>

                <?php if (!isEncryptionConfigured()) : ?>
                    <div class="alert alert-warning" role="alert">
                        <strong>Encryption not configured.</strong> Set the <code>LSAPP_ENCRYPTION_KEY</code> environment variable. Generate a key with:
                        <pre class="mt-2 mb-0"><code>php -r "echo base64_encode(random_bytes(32));"</code></pre>
                    </div>
                <?php endif; ?>

                <!-- Settings Form -->
                <div class="card mb-4">
                    <div class="card-header">
                        <h2 class="h5 mb-0">Configuration</h2>
                    </div>
                    <div class="card-body">
                        <p class="text-body-secondary">
                            Provide a GitHub Personal Access Token (PAT) for your organization. Read access covers
                            stats, docs sync, and repo lookups; <strong>creating course repositories</strong>
                            (repo scaffolding and legacy-folder conversion) additionally needs
                            <strong>Administration: write</strong> and <strong>Contents: write</strong> (fine-grained),
                            or the classic <code>repo</code> scope plus org repo-creation rights.
                            The token is stored encrypted in the database.
                        </p>

                        <form method="post">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="save_github">

                            <div class="mb-3">
                                <label for="github_org" class="form-label">Organization</label>
                                <input type="text" class="form-control" id="github_org" name="github_org"
                                       value="<?= htmlspecialchars($currentOrg) ?>"
                                       placeholder="PSA-Corporate-Learning-Branch">
                                <div class="form-text">The GitHub organization name. Used for connection testing and default repo lookups.</div>
                            </div>

                            <div class="mb-3">
                                <label for="github_token" class="form-label">Personal Access Token</label>
                                <?php if ($hasToken) : ?>
                                    <div class="mb-2">
                                        <span class="form-control-plaintext"><code>********</code> (token saved)</span>
                                    </div>
                                    <input type="password" class="form-control" id="github_token" name="github_token"
                                           placeholder="Enter new token to replace existing one" autocomplete="off">
                                <?php else : ?>
                                    <input type="password" class="form-control" id="github_token" name="github_token"
                                           placeholder="ghp_..." autocomplete="off"
                                           <?= !isEncryptionConfigured() ? 'disabled' : '' ?>>
                                <?php endif; ?>
                                <div class="form-text">A fine-grained PAT. Read access to repositories is the minimum; add <em>Administration: write</em> + <em>Contents: write</em> to enable course-repo creation. Stored encrypted.</div>
                            </div>

                            <button type="submit" class="btn btn-primary" <?= !isEncryptionConfigured() ? 'disabled' : '' ?>>
                                Save Settings
                            </button>
                        </form>

                        <?php if ($hasToken) : ?>
                            <form method="post" class="mt-2">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="clear_token">
                                <button type="submit" class="btn btn-sm btn-outline-danger">Clear Saved Token</button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Documentation Writes -->
                <div class="card mb-4">
                    <div class="card-header">
                        <h2 class="h5 mb-0">Documentation Writes</h2>
                    </div>
                    <div class="card-body">
                        <p class="text-body-secondary">
                            Controls the documentation mini-CMS. When enabled, admins can edit, create,
                            and delete documentation pages from inside the app, with each change committed
                            back to the configured repository on <code>main</code>.
                        </p>

                        <form method="post">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="save_documentation_writes">

                            <div class="mb-3">
                                <label class="form-label d-block">Write mode</label>
                                <div class="form-check">
                                    <input class="form-check-input" type="radio" name="documentation_write_mode"
                                           id="doc_write_mode_disabled" value="disabled"
                                           <?= $docWriteMode === 'disabled' ? 'checked' : '' ?>>
                                    <label class="form-check-label" for="doc_write_mode_disabled">
                                        Disabled <span class="text-body-secondary">— read-only browser only</span>
                                    </label>
                                </div>
                                <div class="form-check">
                                    <input class="form-check-input" type="radio" name="documentation_write_mode"
                                           id="doc_write_mode_direct" value="direct-to-main"
                                           <?= $docWriteMode === 'direct-to-main' ? 'checked' : '' ?>
                                           <?= !$hasToken ? 'disabled' : '' ?>>
                                    <label class="form-check-label" for="doc_write_mode_direct">
                                        Direct-to-main <span class="text-body-secondary">— admins commit straight to <code>main</code></span>
                                    </label>
                                </div>
                                <?php if (!$hasToken) : ?>
                                    <div class="form-text text-warning">Save a GitHub token first to enable writes.</div>
                                <?php endif; ?>
                            </div>

                            <div class="mb-3">
                                <label for="documentation_write_repo" class="form-label">Repository</label>
                                <input type="text" class="form-control" id="documentation_write_repo"
                                       name="documentation_write_repo"
                                       value="<?= htmlspecialchars($docWriteRepo) ?>"
                                       placeholder="lsapp5000">
                                <div class="form-text">
                                    Repository name under <code><?= htmlspecialchars($currentOrg) ?></code>.
                                    Use <code>lsapp-docs-test</code> when running the Phase 1 ship-criterion harness.
                                </div>
                            </div>

                            <div class="mb-3">
                                <label for="documentation_write_rate_limit_per_hour" class="form-label">
                                    Rate limit (writes per hour, per user)
                                </label>
                                <input type="number" class="form-control" id="documentation_write_rate_limit_per_hour"
                                       name="documentation_write_rate_limit_per_hour"
                                       value="<?= $docWriteRateLimit ?>" min="1" max="1000" style="max-width: 8rem;">
                                <div class="form-text">Bucket resets every UTC hour. Default 30.</div>
                            </div>

                            <button type="submit" class="btn btn-primary">Save Documentation Settings</button>
                        </form>

                        <hr>
                        <section aria-labelledby="word-import-health-heading">
                            <h3 class="h6" id="word-import-health-heading">Word document imports</h3>
                            <?php if ($pandocHealth['ok']) : ?>
                                <p class="text-success mb-1">
                                    <i class="bi bi-check-circle me-1" aria-hidden="true"></i>
                                    Pandoc <?= htmlspecialchars((string)$pandocHealth['version']) ?> is ready.
                                </p>
                            <?php else : ?>
                                <p class="text-danger mb-1">
                                    <i class="bi bi-x-circle me-1" aria-hidden="true"></i>
                                    Pandoc is unavailable:
                                    <?= htmlspecialchars((string)($pandocHealth['message'] ?? 'health check failed')) ?>
                                </p>
                            <?php endif; ?>
                            <p class="small text-body-secondary mb-0">
                                Configured executable:
                                <code class="text-break"><?= htmlspecialchars(PANDOC_BINARY_PATH) ?></code>
                            </p>
                        </section>
                    </div>
                </div>

                <!-- Page Feedback Sync -->
                <div class="card mb-4">
                    <div class="card-header">
                        <h2 class="h5 mb-0">Page Feedback Sync</h2>
                    </div>
                    <div class="card-body">
                        <p class="text-body-secondary">
                            Pushes page feedback threads and comments out to GitHub Issues. The
                            <code>Page Feedback Push</code> scheduled task runs every five minutes and
                            picks up anything still in <code>pending</code> or <code>error</code> sync state.
                        </p>

                        <form method="post">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="save_page_feedback">

                            <div class="form-check form-switch mb-3">
                                <input class="form-check-input" type="checkbox" role="switch"
                                       id="page_feedback_enabled" name="page_feedback_enabled" value="1"
                                       <?= $pageFeedbackEnabled ? 'checked' : '' ?>
                                       <?= !$hasToken ? 'disabled' : '' ?>>
                                <label class="form-check-label" for="page_feedback_enabled">
                                    Enable GitHub sync
                                </label>
                                <?php if (!$hasToken) : ?>
                                    <div class="form-text text-warning">Save a GitHub token first to enable sync.</div>
                                <?php endif; ?>
                            </div>

                            <div class="row g-3 mb-3">
                                <div class="col-md-6">
                                    <label for="page_feedback_github_owner" class="form-label">Owner</label>
                                    <input type="text" class="form-control" id="page_feedback_github_owner"
                                           name="page_feedback_github_owner"
                                           value="<?= htmlspecialchars($pageFeedbackOwner) ?>"
                                           placeholder="<?= htmlspecialchars($currentOrg) ?>">
                                    <div class="form-text">GitHub org or user that owns the issue tracker repo.</div>
                                </div>
                                <div class="col-md-6">
                                    <label for="page_feedback_github_repo" class="form-label">Repository</label>
                                    <input type="text" class="form-control" id="page_feedback_github_repo"
                                           name="page_feedback_github_repo"
                                           value="<?= htmlspecialchars($pageFeedbackRepo) ?>"
                                           placeholder="lsapp-feedback">
                                    <div class="form-text">Repo that receives feedback issues.</div>
                                </div>
                            </div>

                            <div class="mb-3">
                                <label for="page_feedback_github_labels_default" class="form-label">Default labels</label>
                                <input type="text" class="form-control" id="page_feedback_github_labels_default"
                                       name="page_feedback_github_labels_default"
                                       value="<?= htmlspecialchars($pageFeedbackLabels) ?>"
                                       placeholder="page-feedback,lsapp">
                                <div class="form-text">
                                    Comma-separated. Always applied. <code>page:&lt;path&gt;</code> and
                                    <code>priority:&lt;level&gt;</code> labels are appended automatically.
                                </div>
                            </div>

                            <div class="mb-3">
                                <label for="page_feedback_public_base_url" class="form-label">Public base URL (optional)</label>
                                <input type="text" class="form-control" id="page_feedback_public_base_url"
                                       name="page_feedback_public_base_url"
                                       value="<?= htmlspecialchars($pageFeedbackPublicBaseUrl) ?>"
                                       placeholder="https://lsapp.gov.bc.ca">
                                <div class="form-text">Used when an issue body needs a fully-qualified link back to a page.</div>
                            </div>

                            <hr>
                            <h3 class="h6">Add new issues to a Project (optional)</h3>
                            <p class="form-text">
                                When set, newly-created feedback issues are dropped into the configured Projects v2 board's backlog.
                                Leave blank to skip. The PAT needs <code>project</code> scope (classic) or
                                <em>Projects: write</em> (fine-grained) — without it, GitHub returns
                                "Resource not accessible by integration" and the warning surfaces on the thread row.
                            </p>
                            <div class="row g-3 mb-3">
                                <div class="col-md-6">
                                    <label for="page_feedback_github_project_owner" class="form-label">Project owner</label>
                                    <input type="text" class="form-control" id="page_feedback_github_project_owner"
                                           name="page_feedback_github_project_owner"
                                           value="<?= htmlspecialchars($pageFeedbackProjectOwner) ?>"
                                           placeholder="<?= htmlspecialchars($pageFeedbackOwner) ?>">
                                    <div class="form-text">Org or user that owns the project. Often the same as the repo owner, but not always.</div>
                                </div>
                                <div class="col-md-6">
                                    <label for="page_feedback_github_project_number" class="form-label">Project number</label>
                                    <input type="number" min="1" class="form-control" id="page_feedback_github_project_number"
                                           name="page_feedback_github_project_number"
                                           value="<?= htmlspecialchars($pageFeedbackProjectNumber) ?>"
                                           placeholder="7">
                                    <div class="form-text">The integer in the project URL: <code>/orgs/&lt;owner&gt;/projects/&lt;number&gt;</code>.</div>
                                </div>
                            </div>

                            <button type="submit" class="btn btn-primary">Save Page Feedback Settings</button>
                        </form>
                    </div>
                </div>

                <!-- Test Connection -->
                <div class="card mb-4">
                    <div class="card-header">
                        <h2 class="h5 mb-0">Test Connection</h2>
                    </div>
                    <div class="card-body">
                        <p class="text-body-secondary">
                            Test the GitHub API by fetching organization info.
                        </p>
                        <form method="post">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="test_connection">
                            <button type="submit" class="btn btn-outline-primary"
                                    <?= !$hasToken ? 'disabled' : '' ?>>
                                Test Connection
                            </button>
                            <?php if (!$hasToken) : ?>
                                <div class="form-text text-warning mt-2">Save a token first.</div>
                            <?php endif; ?>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
