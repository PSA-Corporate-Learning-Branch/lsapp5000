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

    if ($action === 'save_ches') {
        $chesClientId = trim($_POST['ches_client_id'] ?? '');
        $chesSecret = trim($_POST['ches_client_secret'] ?? '');
        $chesTokenEndpoint = trim($_POST['ches_token_endpoint'] ?? '');
        $chesApiBase = trim($_POST['ches_api_base'] ?? '');

        if (!isEncryptionConfigured()) {
            $message = 'Cannot save CHES credentials: LSAPP_ENCRYPTION_KEY environment variable is not set.';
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
            setAppSetting('ches_api_base', $chesApiBase);
            $message = 'CHES email settings saved.';
            $messageType = 'success';
        }
    } elseif ($action === 'clear_ches_secret') {
        deleteAppSetting('ches_client_secret_encrypted');
        $message = 'Client secret has been cleared.';
        $messageType = 'info';
    } elseif ($action === 'test_ches') {
        require_once __DIR__ . '/../includes/ches_client.php';
        $testResult = testCHESConnection();
        $message = $testResult['message'];
        $messageType = $testResult['success'] ? 'success' : 'danger';
    }

    // POST-Redirect-GET
    if ($message) {
        redirectWithFlash($base . '/settings/ches-email.php', $message, $messageType);
    }
}

// Pick up flash message
$flash = getFlash();
if ($flash) {
    $message = $flash['message'];
    $messageType = $flash['type'];
}

// Load current settings
$chesClientId = getAppSetting('ches_client_id') ?? '';
$chesHasSecret = getAppSetting('ches_client_secret_encrypted') !== null;
$chesTokenEndpoint = getAppSetting('ches_token_endpoint') ?? '';
$chesApiBase = getAppSetting('ches_api_base') ?? '';
$chesConfigured = $chesClientId && $chesHasSecret && $chesTokenEndpoint;

$page_title = 'CHES Email Settings';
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
                        <a class="nav-link active" href="<?= $base ?>/settings/ches-email.php">CHES Email</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="<?= $base ?>/settings/github.php">GitHub</a>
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
                    <h1 class="mb-2">CHES Email Service</h1>
                    <p class="text-body-secondary mb-0">Common Hosted Email Service for sending notification emails</p>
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
                            CHES uses OAuth2 client credentials for authentication.
                            The client secret is stored encrypted in the database.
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

                <!-- Test Connection -->
                <div class="card mb-4">
                    <div class="card-header">
                        <h2 class="h5 mb-0">Test Connection</h2>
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
<?php include __DIR__ . '/../includes/footer.php'; ?>
