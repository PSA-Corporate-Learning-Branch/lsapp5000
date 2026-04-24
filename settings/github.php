<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/app_settings.php';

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
                        <a class="nav-link" href="<?= $base ?>/settings/ches-email.php">CHES Email</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link active" href="<?= $base ?>/settings/github.php">GitHub</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="<?= $base ?>/settings/digest.php">Daily Digest</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="<?= $base ?>/settings/scheduler.php">Scheduled Tasks</a>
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
                            Provide a GitHub Personal Access Token (PAT) with read access to your organization's repositories.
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
                                <div class="form-text">A fine-grained PAT with read access to repositories. Stored encrypted.</div>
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
