<?php

/**
 * Newsletter Configuration Editor
 * Create or edit newsletter configurations including CHEFs API credentials.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/newsletter_db.php';
require_once __DIR__ . '/../includes/app_settings.php';

requireAuth(1);

$base = APP_BASE_PATH;
$nlDb = getNewsletterDb();

$newsletter = null;
$newsletterId = isset($_GET['id']) ? (int)$_GET['id'] : null;

// Load existing newsletter if editing
if ($newsletterId) {
    $stmt = $nlDb->prepare("SELECT * FROM newsletters WHERE id = ?");
    $stmt->execute([$newsletterId]);
    $newsletter = $stmt->fetch();

    if (!$newsletter) {
        header('Location: ' . $base . '/newsletters/');
        exit;
    }

    $hasApiPassword = !empty($newsletter['api_password']);
}

// Determine type: from existing record, query param, or default
$type = $newsletter['type'] ?? $_GET['type'] ?? 'newsletter';
if (!in_array($type, ['newsletter', 'one-off'])) {
    $type = 'newsletter';
}
$isOneOff = $type === 'one-off';

$message = '';
$messageType = '';

function validateOutboundApiBaseUrl(string $apiUrl): void
{
    $parts = parse_url($apiUrl);
    if ($parts === false || empty($parts['scheme']) || empty($parts['host'])) {
        throw new Exception('API URL must be a valid absolute URL.');
    }

    if (strtolower($parts['scheme']) !== 'https') {
        throw new Exception('API URL must use HTTPS.');
    }

    $host = strtolower($parts['host']);
    if ($host === 'localhost' || str_ends_with($host, '.local')) {
        throw new Exception('Local API hosts are not allowed.');
    }

    if (filter_var($host, FILTER_VALIDATE_IP)) {
        $flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
        if (!filter_var($host, FILTER_VALIDATE_IP, $flags)) {
            throw new Exception('Private or reserved API hosts are not allowed.');
        }
    }
}

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();

    try {
        $name = sanitizeText($_POST['name'] ?? '');
        $description = sanitizeText($_POST['description'] ?? '');
        $formId = trim($_POST['form_id'] ?? '') ?: null;
        $apiUsername = trim($_POST['api_username'] ?? '') ?: null;
        $apiPassword = trim($_POST['api_password'] ?? '') ?: null;
        $apiUrl = trim($_POST['api_url'] ?? '') ?: 'https://submit.digital.gov.bc.ca/app/api/v1/forms';
        $trackingUrl = trim($_POST['tracking_url'] ?? '') ?: null;
        $featureImageUrl = trim($_POST['feature_image_url'] ?? '') ?: null;
        $templateId = (int)($_POST['template_id'] ?? 0) ?: null;

        if (empty($name)) {
            throw new Exception('Newsletter name is required.');
        }

        if ($formId && !preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i', $formId)) {
            throw new Exception('Form ID must be a valid UUID format.');
        }

        $hasAnyApi = $formId || $apiUsername || $apiPassword;
        if ($hasAnyApi && (!$formId || !$apiUsername || !$apiPassword)) {
            throw new Exception('If using form API sync, all API fields (Form ID, Username, Password) are required.');
        }
        validateOutboundApiBaseUrl($apiUrl);

        // Encrypt password — refuse to store without encryption
        $encryptedPassword = null;
        if ($apiPassword) {
            if (!isEncryptionConfigured()) {
                throw new Exception('Cannot save API password: LSAPP_ENCRYPTION_KEY environment variable is not set.');
            }
            $encryptedPassword = encryptValue($apiPassword);
        } elseif ($newsletterId && !$apiPassword && $hasAnyApi) {
            // Editing and no new password entered — keep existing
            $encryptedPassword = $newsletter['api_password'] ?? null;
        }

        if ($newsletterId) {
            $stmt = $nlDb->prepare("
                UPDATE newsletters SET name = ?, description = ?, form_id = ?, api_username = ?,
                    api_password = ?, api_url = ?, tracking_url = ?, feature_image_url = ?, template_id = ?, updated_at = datetime('now', 'localtime')
                WHERE id = ?
            ");
            $stmt->execute([$name, $description, $formId, $apiUsername, $encryptedPassword, $apiUrl, $trackingUrl, $featureImageUrl, $templateId, $newsletterId]);
            $message = 'Newsletter updated.';
        } else {
            if ($formId) {
                $checkStmt = $nlDb->prepare("SELECT id FROM newsletters WHERE form_id = ?");
                $checkStmt->execute([$formId]);
                if ($checkStmt->fetch()) {
                    throw new Exception('A newsletter with this Form ID already exists.');
                }
            }

            $stmt = $nlDb->prepare("
                INSERT INTO newsletters (name, description, form_id, api_username, api_password, api_url, tracking_url, feature_image_url, template_id, type)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([$name, $description, $formId, $apiUsername, $encryptedPassword, $apiUrl, $trackingUrl, $featureImageUrl, $templateId, $type]);
            $newsletterId = $nlDb->lastInsertId();
            $message = ($isOneOff ? 'One-off email' : 'Newsletter') . ' created.';
        }
        $messageType = 'success';

        // Test connection if requested
        if (isset($_POST['test_connection']) && $formId && $apiUsername && $apiPassword) {
            $testUrl = rtrim($apiUrl, '/') . '/' . $formId . '/export?format=json&type=submissions';
            $context = stream_context_create([
                'http' => [
                    'header' => 'Authorization: Basic ' . base64_encode("$apiUsername:$apiPassword"),
                    'timeout' => 10,
                    'follow_location' => 0,
                ],
            ]);
            $response = @file_get_contents($testUrl, false, $context); // nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename
            if ($response === false) {
                $message .= ' Warning: Could not connect to API with provided credentials.';
                $messageType = 'warning';
            } else {
                $message .= ' API connection test successful.';
            }
        }

        if ($messageType === 'success' && !isset($_POST['test_connection'])) {
            header('Location: ' . $base . '/newsletters/');
            exit;
        }
    } catch (Exception $e) {
        $message = $e->getMessage();
        $messageType = 'danger';
    }
}

if ($newsletterId) {
    $pageTitle = 'Edit ' . ($isOneOff ? 'One-off Email' : 'Newsletter');
} else {
    $pageTitle = 'New ' . ($isOneOff ? 'One-off Email' : 'Newsletter');
}
$page_title = $pageTitle;
include __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid mt-4">
    <nav aria-label="breadcrumb">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= $base ?>/newsletters/">Newsletters</a></li>
            <li class="breadcrumb-item active"><?= $pageTitle ?></li>
        </ol>
    </nav>

    <?php if ($message) : ?>
        <div class="alert alert-<?= htmlspecialchars($messageType) ?> alert-dismissible" role="alert">
            <?= htmlspecialchars($message) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <?php if (!isEncryptionConfigured()) : ?>
        <div class="alert alert-warning" role="alert">
            <strong>Encryption not configured.</strong> Set the <code>LSAPP_ENCRYPTION_KEY</code> environment variable to store API passwords securely.
        </div>
    <?php endif; ?>

    <div class="row">
        <div class="col-md-8">
            <div class="card">
                <div class="card-header">
                    <h1 class="h5 mb-0"><?= $pageTitle ?></h1>
                </div>
                <div class="card-body">
                    <form method="post">
                        <?= csrfField() ?>

                        <div class="mb-3">
                            <label for="name" class="form-label">Newsletter Name <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="name" name="name"
                                   value="<?= htmlspecialchars($_POST['name'] ?? $newsletter['name'] ?? '') ?>" required>
                        </div>

                        <div class="mb-3">
                            <label for="description" class="form-label">Description</label>
                            <textarea class="form-control" id="description" name="description" rows="2"><?= htmlspecialchars($_POST['description'] ?? $newsletter['description'] ?? '') ?></textarea>
                        </div>

                        <input type="hidden" name="type" value="<?= htmlspecialchars($type) ?>">

                        <?php if (!$isOneOff) : ?>
                        <hr>
                        <h2 class="h6">API Configuration <span class="text-body-secondary">(optional &mdash; for automated CHEFs sync)</span></h2>
                        <p class="text-body-secondary small">Leave empty to import subscribers manually via CSV.</p>

                        <div class="mb-3">
                            <label for="form_id" class="form-label">Form ID</label>
                            <input type="text" class="form-control font-monospace" id="form_id" name="form_id"
                                   value="<?= htmlspecialchars($_POST['form_id'] ?? $newsletter['form_id'] ?? '') ?>"
                                   placeholder="xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx"
                                   pattern="[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}">
                            <div class="form-text">The UUID of the form in BC Gov Digital Forms (CHEFs).</div>
                        </div>

                        <div class="mb-3">
                            <label for="api_username" class="form-label">API Username</label>
                            <input type="text" class="form-control font-monospace" id="api_username" name="api_username"
                                   value="<?= htmlspecialchars($_POST['api_username'] ?? $newsletter['api_username'] ?? '') ?>"
                                   autocomplete="username">
                            <div class="form-text">Often the same as the Form ID.</div>
                        </div>

                        <div class="mb-3">
                            <label for="api_password" class="form-label">API Password</label>
                            <?php if ($newsletterId && ($hasApiPassword ?? false)) : ?>
                                <div class="mb-2">
                                    <span class="form-control-plaintext"><code>********</code> (password saved)</span>
                                </div>
                                <input type="password" class="form-control font-monospace" id="api_password" name="api_password"
                                       placeholder="Enter new password to replace existing one" autocomplete="new-password">
                            <?php else : ?>
                                <input type="password" class="form-control font-monospace" id="api_password" name="api_password"
                                       placeholder="API key for Basic Authentication" autocomplete="new-password"
                                       <?= !isEncryptionConfigured() ? 'disabled' : '' ?>>
                            <?php endif; ?>
                            <div class="form-text">Stored encrypted. Requires LSAPP_ENCRYPTION_KEY environment variable.</div>
                        </div>

                        <div class="mb-3">
                            <label for="api_url" class="form-label">API Base URL</label>
                            <input type="url" class="form-control font-monospace" id="api_url" name="api_url"
                                   value="<?= htmlspecialchars($_POST['api_url'] ?? $newsletter['api_url'] ?? 'https://submit.digital.gov.bc.ca/app/api/v1/forms') ?>">
                            <div class="form-text">Leave default unless using a different endpoint.</div>
                        </div>
                        <?php endif; ?>

                        <hr>
                        <h2 class="h6">Email Tracking <span class="text-body-secondary">(optional)</span></h2>

                        <div class="mb-3">
                            <label for="tracking_url" class="form-label">Tracking Pixel URL</label>
                            <input type="url" class="form-control font-monospace" id="tracking_url" name="tracking_url"
                                   value="<?= htmlspecialchars($_POST['tracking_url'] ?? $newsletter['tracking_url'] ?? '') ?>"
                                   placeholder="https://your-server.com/track.php">
                            <div class="form-text">Leave blank to disable open tracking.</div>
                        </div>

                        <hr>
                        <h2 class="h6">Email Template & Branding <span class="text-body-secondary">(optional)</span></h2>

                        <div class="mb-3">
                            <label for="template_id" class="form-label">Email Template</label>
                            <select class="form-select" id="template_id" name="template_id">
                                <option value="0">No template (raw HTML)</option>
                                <?php
                                $nlTemplates = $nlDb->query("SELECT id, name, is_default FROM newsletter_templates ORDER BY is_default DESC, name")->fetchAll();
                                foreach ($nlTemplates as $tpl) :
                                    $selected = ((int)($_POST['template_id'] ?? $newsletter['template_id'] ?? 0)) === (int)$tpl['id'];
                                    ?>
                                <option value="<?= $tpl['id'] ?>" <?= $selected ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($tpl['name']) ?><?= $tpl['is_default'] ? ' (default)' : '' ?>
                                </option>
                                <?php endforeach; ?>
                            </select>
                            <div class="form-text">
                                Template wraps around the email content. <a href="<?= $base ?>/newsletters/templates.php">Manage templates</a>
                            </div>
                        </div>

                        <div class="mb-3">
                            <label for="feature_image_url" class="form-label">Feature Image URL</label>
                            <input type="url" class="form-control" id="feature_image_url" name="feature_image_url"
                                   value="<?= htmlspecialchars($_POST['feature_image_url'] ?? $newsletter['feature_image_url'] ?? '') ?>"
                                   placeholder="https://example.com/images/banner.jpg">
                            <div class="form-text">Displayed at the top of the email template, below the header. Leave blank for no image.</div>
                        </div>

                        <div class="d-flex gap-2">
                            <button type="submit" class="btn btn-primary">
                                <?= $newsletterId ? 'Save Changes' : ($isOneOff ? 'Create One-off Email' : 'Create Newsletter') ?>
                            </button>
                            <?php if (!$isOneOff) : ?>
                            <button type="submit" name="test_connection" value="1" class="btn btn-outline-secondary">
                                Test Connection
                            </button>
                            <?php endif; ?>
                            <a href="<?= $base ?>/newsletters/" class="btn btn-outline-secondary">Cancel</a>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <div class="col-md-4">
            <div class="card bg-info-subtle">
                <div class="card-body">
                    <?php if ($isOneOff) : ?>
                        <h2 class="h6">One-off Email</h2>
                        <p class="small">A one-off email is for a single send to an imported recipient list.</p>
                        <ol class="small mb-0">
                            <li>Create the email configuration here</li>
                            <li>Import recipients via CSV from the dashboard</li>
                            <li>Compose and send your email</li>
                        </ol>
                    <?php else : ?>
                        <h2 class="h6">Newsletter</h2>
                        <p class="small"><strong>Two ways to manage subscribers:</strong></p>
                        <ol class="small">
                            <li><strong>Form API Sync:</strong> Provide Form ID and API credentials to auto-sync from CHEFs.</li>
                            <li><strong>CSV Import:</strong> Skip API fields and import subscribers manually.</li>
                        </ol>
                        <p class="small mb-0">All API fields are required if using sync. The API password is encrypted before storage.</p>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ($newsletterId && !$isOneOff) : ?>
            <div class="card bg-warning-subtle mt-3">
                <div class="card-body">
                    <h2 class="h6">Important</h2>
                    <p class="small mb-0">Changing the Form ID or API credentials will affect the ability to sync subscriptions. Verify new credentials are correct before saving.</p>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
