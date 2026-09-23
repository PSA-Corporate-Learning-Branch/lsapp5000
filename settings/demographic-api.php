<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/app_settings.php';

// Super-admin only
requireAuth(true);

$message = '';
$messageType = '';
$base = APP_BASE_PATH;

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();

    $action = $_POST['action'] ?? '';

    if ($action === 'save_demographic_api') {
        $url = trim($_POST['api_url'] ?? '');
        $token = trim($_POST['api_token'] ?? '');

        if (!isEncryptionConfigured()) {
            $message = 'Cannot save API token: LSAPP_ENCRYPTION_KEY environment variable is not set.';
            $messageType = 'danger';
        } else {
            if ($url) {
                setAppSetting('demographic_api_url', $url);
            }
            if ($token) {
                setAppSetting('demographic_api_token_encrypted', $token);
            }
            $message = 'Demographic API settings saved.';
            $messageType = 'success';
        }
    } elseif ($action === 'clear_token') {
        deleteAppSetting('demographic_api_token_encrypted');
        $message = 'API token has been cleared.';
        $messageType = 'info';
    } elseif ($action === 'test_connection') {
        $testIdir = trim($_POST['test_idir'] ?? '');
        if (!$testIdir) {
            $message = 'Please enter an IDIR to test with.';
            $messageType = 'warning';
        } else {
            require_once __DIR__ . '/../includes/demographic_client.php';
            $testResult = testDemographicAPI($testIdir);
            $message = $testResult['message'];
            $messageType = $testResult['success'] ? 'success' : 'danger';
        }
    }

    // POST-Redirect-GET
    if ($message) {
        redirectWithFlash($base . '/settings/demographic-api.php', $message, $messageType);
    }
}

// Pick up flash message
$flash = getFlash();
if ($flash) {
    $message = $flash['message'];
    $messageType = $flash['type'];
}

// Load current settings
$currentUrl = getAppSetting('demographic_api_url') ?? '';
$hasToken = getAppSetting('demographic_api_token_encrypted') !== null;

$page_title = 'Demographic API Settings';
include __DIR__ . '/../includes/header.php';
?>
    <div class="container-fluid">
        <div class="row">
            <!-- Sidebar -->
            <div class="col-md-3 bg-body-tertiary border-end p-4" style="min-height: 100vh;">
                <h2 class="h5 mb-4">Settings</h2>
                <ul class="nav flex-column">
                    <li class="nav-item">
                        <a class="nav-link active" href="<?= $base ?>/settings/demographic-api.php">Demographic API</a>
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
                    <h1 class="mb-2">Demographic API</h1>
                    <p class="text-body-secondary mb-0">PSA Analytics employee directory lookup for onboarding and people audit</p>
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
                            This API is used to look up employee information during onboarding and the people audit process.
                            It contains sensitive PII and the token must be stored encrypted.
                        </p>

                        <form method="post">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="save_demographic_api">

                            <div class="mb-3">
                                <label for="api_url" class="form-label">API URL</label>
                                <input type="url" class="form-control" id="api_url" name="api_url"
                                       value="<?= htmlspecialchars($currentUrl) ?>"
                                       placeholder="Enter the demographic API base URL">
                                <div class="form-text">The base URL for the employee demographic endpoint (without query parameters).</div>
                            </div>

                            <div class="mb-3">
                                <label for="api_token" class="form-label">API Token</label>
                                <?php if ($hasToken) : ?>
                                    <div class="mb-2">
                                        <span class="form-control-plaintext"><code>********</code> (token saved)</span>
                                    </div>
                                    <input type="password" class="form-control" id="api_token" name="api_token"
                                           placeholder="Enter new token to replace existing one" autocomplete="off">
                                <?php else : ?>
                                    <input type="password" class="form-control" id="api_token" name="api_token"
                                           placeholder="x-cdata-authtoken value" autocomplete="off"
                                           <?= !isEncryptionConfigured() ? 'disabled' : '' ?>>
                                <?php endif; ?>
                                <div class="form-text">The authentication token is stored encrypted in the database.</div>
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
                            Test the demographic API by looking up a known IDIR.
                        </p>
                        <form method="post">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="test_connection">
                            <div class="input-group">
                                <input type="text" class="form-control" name="test_idir"
                                       aria-label="IDIR to test"
                                       placeholder="Enter an IDIR to test (e.g., ahaggett)"
                                       <?= (!$hasToken || !$currentUrl) ? 'disabled' : '' ?>>
                                <button type="submit" class="btn btn-outline-primary"
                                        <?= (!$hasToken || !$currentUrl) ? 'disabled' : '' ?>>
                                    Test
                                </button>
                            </div>
                            <?php if (!$hasToken || !$currentUrl) : ?>
                                <div class="form-text text-warning">Configure and save the API URL and token first.</div>
                            <?php endif; ?>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
