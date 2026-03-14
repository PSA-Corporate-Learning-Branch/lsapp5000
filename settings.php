<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';
require_once __DIR__ . '/includes/app_settings.php';

// Super-admin only
requireAuth(true);

$message = '';
$messageType = '';

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();

    $action = $_POST['action'] ?? '';

    if ($action === 'save_demographic_api') {
        $url = trim($_POST['api_url'] ?? '');
        $token = trim($_POST['api_token'] ?? '');

        if (!isEncryptionConfigured()) {
            $message = 'Cannot save API token: APP_ENCRYPTION_KEY is not configured in config.local.php.';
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
        $message = 'Demographic API token has been cleared.';
        $messageType = 'info';
    } elseif ($action === 'save_ches') {
        $chesClientId = trim($_POST['ches_client_id'] ?? '');
        $chesSecret = trim($_POST['ches_client_secret'] ?? '');
        $chesTokenEndpoint = trim($_POST['ches_token_endpoint'] ?? '');
        $chesApiBase = trim($_POST['ches_api_base'] ?? '');

        if (!isEncryptionConfigured()) {
            $message = 'Cannot save CHES credentials: APP_ENCRYPTION_KEY is not configured in config.local.php.';
            $messageType = 'danger';
        } else {
            if ($chesClientId) {
                setAppSetting('ches_client_id', $chesClientId);
            }
            if ($chesSecret) {
                setAppSetting('ches_client_secret_encrypted', $chesSecret);
            }
            if ($chesTokenEndpoint) {
                setAppSetting('ches_token_endpoint', $chesTokenEndpoint);
            }
            // API base can be empty (defaults to production)
            setAppSetting('ches_api_base', $chesApiBase);
            $message = 'CHES email settings saved.';
            $messageType = 'success';
        }
    } elseif ($action === 'clear_ches_secret') {
        deleteAppSetting('ches_client_secret_encrypted');
        $message = 'CHES client secret has been cleared.';
        $messageType = 'info';
    } elseif ($action === 'test_ches') {
        require_once __DIR__ . '/includes/ches_client.php';
        $testResult = testCHESConnection();
        $message = $testResult['message'];
        $messageType = $testResult['success'] ? 'success' : 'danger';
    } elseif ($action === 'test_connection') {
        $testIdir = trim($_POST['test_idir'] ?? '');
        if (!$testIdir) {
            $message = 'Please enter an IDIR to test with.';
            $messageType = 'warning';
        } else {
            require_once __DIR__ . '/includes/demographic_client.php';
            $testResult = testDemographicAPI($testIdir);
            $message = $testResult['message'];
            $messageType = $testResult['success'] ? 'success' : 'danger';
        }
    }

    // POST-Redirect-GET to prevent resubmission
    if ($message) {
        $_SESSION['settings_message'] = $message;
        $_SESSION['settings_message_type'] = $messageType;
        header('Location: ' . APP_BASE_PATH . '/settings.php');
        exit;
    }
}

// Pick up flash message from redirect
if (isset($_SESSION['settings_message'])) {
    $message = $_SESSION['settings_message'];
    $messageType = $_SESSION['settings_message_type'] ?? 'info';
    unset($_SESSION['settings_message'], $_SESSION['settings_message_type']);
}

// Load current settings (always reflects latest state)
$currentUrl = getAppSetting('demographic_api_url') ?? '';
$hasToken = getAppSetting('demographic_api_token_encrypted') !== null;

$chesClientId = getAppSetting('ches_client_id') ?? '';
$chesHasSecret = getAppSetting('ches_client_secret_encrypted') !== null;
$chesTokenEndpoint = getAppSetting('ches_token_endpoint') ?? '';
$chesApiBase = getAppSetting('ches_api_base') ?? '';
$chesConfigured = $chesClientId && $chesHasSecret && $chesTokenEndpoint;

$page_title = 'Settings';
include 'includes/header.php';
?>
    <div class="container-fluid">
        <div class="row">
            <!-- Sidebar -->
            <div class="col-md-3 bg-body-tertiary-subtle border-end p-4" style="min-height: 100vh;">
                <h2 class="h5 mb-4">Settings</h2>
                <ul class="nav flex-column">
                    <li class="nav-item">
                        <a class="nav-link" href="#demographic-api">Demographic API</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="#ches-email">CHES Email</a>
                    </li>
                </ul>
            </div>

            <!-- Main Content -->
            <div class="col-md-9 p-4">
                <div class="bg-body-secondary-subtle p-4 mb-4 rounded">
                    <h1 class="mb-2">Application Settings</h1>
                    <p class="text-body-secondary mb-0">Configure system integrations and API connections</p>
                </div>

                <?php if ($message) : ?>
                    <div class="alert alert-<?= htmlspecialchars($messageType) ?> alert-dismissible" role="alert">
                        <?= htmlspecialchars($message) ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                    </div>
                <?php endif; ?>

                <?php if (!isEncryptionConfigured()) : ?>
                    <div class="alert alert-warning" role="alert">
                        <strong>Encryption not configured.</strong> To store API tokens securely, add an <code>APP_ENCRYPTION_KEY</code> constant to your <code>config.local.php</code>. Generate one by running:
                        <pre class="mt-2 mb-0"><code>php tools/migrate_access_requests.php</code></pre>
                    </div>
                <?php endif; ?>

                <!-- Demographic API Settings -->
                <div class="card mb-4" id="demographic-api">
                    <div class="card-header">
                        <h2 class="h5 mb-0">Demographic API</h2>
                    </div>
                    <div class="card-body">
                        <p class="text-body-secondary">
                            The PSA Analytics demographic API is used to look up employee information during the onboarding process.
                            This data contains sensitive PII and the token must be stored encrypted.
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
                                           placeholder="Bearer token for API authentication" autocomplete="off"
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
                <!-- CHES Email Settings -->
                <div class="card mb-4" id="ches-email">
                    <div class="card-header">
                        <h2 class="h5 mb-0">CHES Email Service</h2>
                    </div>
                    <div class="card-body">
                        <p class="text-body-secondary">
                            The Common Hosted Email Service (CHES) is used for sending notification emails.
                            It uses OAuth2 client credentials for authentication.
                        </p>

                        <form method="post">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="save_ches">

                            <div class="mb-3">
                                <label for="ches_client_id" class="form-label">Client ID</label>
                                <input type="text" class="form-control" id="ches_client_id" name="ches_client_id"
                                       value="<?= htmlspecialchars($chesClientId) ?>"
                                       placeholder="Enter the CHES client ID"
                                       <?= !isEncryptionConfigured() ? 'disabled' : '' ?>>
                            </div>

                            <div class="mb-3">
                                <label for="ches_client_secret" class="form-label">Client Secret</label>
                                <?php if ($chesHasSecret) : ?>
                                    <div class="mb-2">
                                        <span class="form-control-plaintext"><code>********</code> (secret saved)</span>
                                    </div>
                                    <input type="password" class="form-control" id="ches_client_secret" name="ches_client_secret"
                                           placeholder="Enter new secret to replace existing one" autocomplete="off">
                                <?php else : ?>
                                    <input type="password" class="form-control" id="ches_client_secret" name="ches_client_secret"
                                           placeholder="Enter the CHES client secret" autocomplete="off"
                                           <?= !isEncryptionConfigured() ? 'disabled' : '' ?>>
                                <?php endif; ?>
                                <div class="form-text">The client secret is stored encrypted in the database.</div>
                            </div>

                            <div class="mb-3">
                                <label for="ches_token_endpoint" class="form-label">Token Endpoint</label>
                                <input type="url" class="form-control" id="ches_token_endpoint" name="ches_token_endpoint"
                                       value="<?= htmlspecialchars($chesTokenEndpoint) ?>"
                                       placeholder="Enter the OAuth2 token endpoint URL"
                                       <?= !isEncryptionConfigured() ? 'disabled' : '' ?>>
                                <div class="form-text">The Keycloak token endpoint for obtaining access tokens.</div>
                            </div>

                            <div class="mb-3">
                                <label for="ches_api_base" class="form-label">API Base URL <span class="text-body-secondary">(optional)</span></label>
                                <input type="url" class="form-control" id="ches_api_base" name="ches_api_base"
                                       value="<?= htmlspecialchars($chesApiBase) ?>"
                                       placeholder="Defaults to https://ches.api.gov.bc.ca/api/v1"
                                       <?= !isEncryptionConfigured() ? 'disabled' : '' ?>>
                                <div class="form-text">Leave blank to use the production CHES API base URL.</div>
                            </div>

                            <button type="submit" class="btn btn-primary" <?= !isEncryptionConfigured() ? 'disabled' : '' ?>>
                                Save Settings
                            </button>
                        </form>

                        <?php if ($chesHasSecret) : ?>
                            <form method="post" class="mt-2">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="clear_ches_secret">
                                <button type="submit" class="btn btn-sm btn-outline-danger">Clear Saved Secret</button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- CHES Test Connection -->
                <div class="card mb-4">
                    <div class="card-header">
                        <h2 class="h5 mb-0">Test CHES Connection</h2>
                    </div>
                    <div class="card-body">
                        <p class="text-body-secondary">
                            Test the CHES connection by requesting an OAuth2 access token.
                        </p>
                        <form method="post">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="test_ches">
                            <button type="submit" class="btn btn-outline-primary"
                                    <?= !$chesConfigured ? 'disabled' : '' ?>>
                                Test Connection
                            </button>
                            <?php if (!$chesConfigured) : ?>
                                <div class="form-text text-warning mt-2">Configure and save Client ID, Client Secret, and Token Endpoint first.</div>
                            <?php endif; ?>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>
<?php include 'includes/footer.php'; ?>
