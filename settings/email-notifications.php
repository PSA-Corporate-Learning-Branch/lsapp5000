<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/app_settings.php';
require_once __DIR__ . '/../includes/email_service.php';

requireAuth(true);

$base = APP_BASE_PATH;

$tabs = [
    'ches'      => 'CHES Email',
    'redirect'  => 'Test Redirect',
    'digest'    => 'Daily Digest',
    'templates' => 'Email Templates',
    'log'       => 'Email Log',
];

$tab = $_GET['tab'] ?? 'ches';
if (!isset($tabs[$tab])) {
    $tab = 'ches';
}

$message = '';
$messageType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();
    $action = $_POST['action'] ?? '';
    $postedTab = $_POST['tab'] ?? $tab;
    if (!isset($tabs[$postedTab])) {
        $postedTab = 'ches';
    }

    // ---- CHES Email ----
    if ($action === 'save_ches') {
        $chesClientId      = trim($_POST['ches_client_id'] ?? '');
        $chesSecret        = trim($_POST['ches_client_secret'] ?? '');
        $chesTokenEndpoint = trim($_POST['ches_token_endpoint'] ?? '');
        $chesApiBase       = trim($_POST['ches_api_base'] ?? '');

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

    // ---- Test Redirect ----
    } elseif ($action === 'set_redirect') {
        $redirectEmails = trim($_POST['redirect_emails'] ?? '');
        if ($redirectEmails === '') {
            $db->prepare("DELETE FROM app_settings WHERE key = ?")->execute(['email_redirect']);
            $message = 'Email redirect cleared. Emails will be sent to actual recipients.';
            $messageType = 'info';
        } else {
            $db->prepare("INSERT OR REPLACE INTO app_settings (key, value) VALUES (?, ?)")
               ->execute(['email_redirect', $redirectEmails]);
            $message = 'Email redirect updated. Outbound emails will be diverted.';
            $messageType = 'success';
        }

    // ---- Daily Digest ----
    } elseif ($action === 'save_digest_time') {
        $raw = trim((string)($_POST['digest_send_time'] ?? ''));
        if (!preg_match('/^\d{2}:\d{2}$/', $raw)) {
            $message = 'Send time must be in HH:MM format (24-hour).';
            $messageType = 'danger';
        } else {
            [$h, $m] = array_map('intval', explode(':', $raw));
            if ($h < 0 || $h > 23 || $m < 0 || $m > 59) {
                $message = 'Send time is out of range.';
                $messageType = 'danger';
            } else {
                setAppSetting('digest_send_time', sprintf('%02d:%02d', $h, $m));
                $message = 'Digest send time updated.';
                $messageType = 'success';
            }
        }
    } elseif ($action === 'run_digest_now') {
        $script = dirname(__DIR__) . '/tools/process_daily_notification_digests.php';
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' --force 2>&1';
        $output = shell_exec($cmd);
        $message = "Processor run. Output:\n" . trim((string)$output);
        $messageType = 'info';
    }

    if ($message) {
        redirectWithFlash($base . '/settings/email-notifications.php?tab=' . $postedTab, $message, $messageType);
    }
}

$flash = getFlash();
if ($flash) {
    $message = $flash['message'];
    $messageType = $flash['type'];
}

// ---- Load data per tab ----
$chesClientId = '';
$chesHasSecret = false;
$chesTokenEndpoint = '';
$chesApiBase = '';
$chesConfigured = false;
$currentRedirect = '';
$currentTime = '16:30';
$pendingCount = 0;
$optedInCount = 0;
$eligibleTemplates = 0;
$grouped = [];
$events = [];
$filterEvent = '';
$filterStatus = '';
$filterFrom = '';
$filterTo = '';
$logPage = 1;
$totalRows = 0;
$totalPages = 1;

if ($tab === 'ches') {
    $chesClientId      = getAppSetting('ches_client_id') ?? '';
    $chesHasSecret     = getAppSetting('ches_client_secret_encrypted') !== null;
    $chesTokenEndpoint = getAppSetting('ches_token_endpoint') ?? '';
    $chesApiBase       = getAppSetting('ches_api_base') ?? '';
    $chesConfigured    = $chesClientId && $chesHasSecret && $chesTokenEndpoint;
}

if ($tab === 'redirect') {
    $stmt = $db->prepare("SELECT value FROM app_settings WHERE key = ?");
    $stmt->execute(['email_redirect']);
    $currentRedirect = $stmt->fetchColumn() ?: '';
}

if ($tab === 'digest') {
    $currentTime = getAppSetting('digest_send_time') ?: '16:30';
    $pendingCount = (int)$db->query("
        SELECT COUNT(*) FROM notification_digest_items WHERE status = 'pending'
    ")->fetchColumn();
    $optedInCount = (int)$db->query("
        SELECT COUNT(*) FROM people WHERE email_notification_mode = 'daily_digest' AND status = 'Active'
    ")->fetchColumn();
    $eligibleTemplates = (int)$db->query("
        SELECT COUNT(*) FROM email_templates WHERE allow_daily_digest = 1
    ")->fetchColumn();
}

if ($tab === 'templates') {
    repairDefaultEmailTemplates();
    $chesConfigured = getCHESClient() !== null;
    $templates = $db->query("
        SELECT et.*,
               (SELECT COUNT(*) FROM email_log el WHERE el.template_id = et.id) AS send_count,
               (SELECT MAX(el.sent_at) FROM email_log el WHERE el.template_id = et.id) AS last_sent
        FROM email_templates et
        ORDER BY et.event_trigger, et.name
    ")->fetchAll();
    foreach ($templates as $t) {
        $grouped[$t['event_trigger']][] = $t;
    }
}

if ($tab === 'log') {
    $filterEvent  = $_GET['event']  ?? '';
    $filterStatus = $_GET['status'] ?? '';
    $filterFrom   = $_GET['from']   ?? '';
    $filterTo     = $_GET['to']     ?? '';
    $logPage      = max(1, (int)($_GET['page'] ?? 1));
    $perPage      = 50;
    $offset       = ($logPage - 1) * $perPage;

    $where = [];
    $params = [];
    if ($filterEvent) {
        $where[] = 'el.event_trigger = ?';
        $params[] = $filterEvent;
    }
    if ($filterStatus) {
        $where[] = 'el.status = ?';
        $params[] = $filterStatus;
    }
    if ($filterFrom) {
        $where[] = 'el.sent_at >= ?';
        $params[] = $filterFrom . ' 00:00:00';
    }
    if ($filterTo) {
        $where[] = 'el.sent_at <= ?';
        $params[] = $filterTo . ' 23:59:59';
    }
    $whereClause = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    $countStmt = $db->prepare("SELECT COUNT(*) FROM email_log el $whereClause");
    $countStmt->execute($params);
    $totalRows = (int)$countStmt->fetchColumn();
    $totalPages = max(1, (int)ceil($totalRows / $perPage));

    $stmt = $db->prepare("
        SELECT el.* FROM email_log el
        $whereClause
        ORDER BY el.sent_at DESC
        LIMIT ? OFFSET ?
    ");
    $stmt->execute(array_merge($params, [$perPage, $offset]));
    $logs = $stmt->fetchAll();

    $events = $db->query("SELECT DISTINCT event_trigger FROM email_log ORDER BY event_trigger")
        ->fetchAll(PDO::FETCH_COLUMN);
}

$page_title = 'Email Notifications';
include __DIR__ . '/../includes/header.php';
?>
<div class="container-fluid">
    <div class="row">
        <!-- Sidebar -->
        <div class="col-md-3 bg-body-tertiary border-end p-4" style="min-height: 100vh;">
            <h2 class="h5 mb-4">Settings</h2>
            <ul class="nav flex-column">
                <li class="nav-item"><a class="nav-link" href="<?= $base ?>/settings/demographic-api.php">Demographic API</a></li>
                <li class="nav-item"><a class="nav-link active" href="<?= $base ?>/settings/email-notifications.php">Email Notifications</a></li>
                <li class="nav-item"><a class="nav-link" href="<?= $base ?>/settings/github.php">GitHub</a></li>
                <li class="nav-item"><a class="nav-link" href="<?= $base ?>/settings/page-feedback.php">Page Feedback</a></li>
                <li class="nav-item"><a class="nav-link" href="<?= $base ?>/settings/scheduling.php">Class Scheduling</a></li>
                <li class="nav-item"><a class="nav-link" href="<?= $base ?>/settings/scheduler.php">Scheduled Tasks</a></li>
                    <li class="nav-item">
                        <a class="nav-link" href="<?= $base ?>/settings/analytics.php">Analytics</a>
                    </li>
                <li class="nav-item"><a class="nav-link" href="<?= $base ?>/settings/backup-status.php">Backup Status</a></li>
            </ul>
            <hr>
            <a href="<?= $base ?>/settings/" class="btn btn-sm btn-outline-secondary w-100">
                <i class="bi bi-arrow-left"></i> All Settings
            </a>
        </div>

        <!-- Main Content -->
        <div class="col-md-9 p-4">
            <div class="bg-body-secondary-subtle p-4 mb-4 rounded">
                <h1 class="mb-2">Email Notifications<?= docInfoIcon('docs/guides/email/overview.md', 'About email notifications') ?></h1>
                <p class="text-body-secondary mb-0">CHES credentials, outbound delivery, daily digest, templates, and the send log.</p>
            </div>

            <?php if ($message) : ?>
                <div class="alert alert-<?= htmlspecialchars($messageType) ?> alert-dismissible" role="alert">
                    <pre class="mb-0" style="white-space: pre-wrap;"><?= htmlspecialchars($message) ?></pre>
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
            <?php endif; ?>

            <ul class="nav nav-tabs mb-4">
                <?php foreach ($tabs as $key => $label) : ?>
                    <li class="nav-item">
                        <a class="nav-link <?= $tab === $key ? 'active' : '' ?>"
                           href="<?= $base ?>/settings/email-notifications.php?tab=<?= $key ?>">
                            <?= htmlspecialchars($label) ?>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ul>

            <?php if ($tab === 'ches') : ?>
                <?php if (!isEncryptionConfigured()) : ?>
                    <div class="alert alert-warning" role="alert">
                        <strong>Encryption not configured.</strong> Set the <code>LSAPP_ENCRYPTION_KEY</code> environment variable. Generate a key with:
                        <pre class="mt-2 mb-0"><code>php -r "echo base64_encode(random_bytes(32));"</code></pre>
                    </div>
                <?php endif; ?>

                <div class="card mb-4">
                    <div class="card-header"><h2 class="h5 mb-0">Configuration</h2></div>
                    <div class="card-body">
                        <p class="text-body-secondary">
                            CHES uses OAuth2 client credentials for authentication.
                            The client secret is stored encrypted in the database.
                        </p>
                        <form method="post">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="save_ches">
                            <input type="hidden" name="tab" value="ches">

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
                                <input type="hidden" name="tab" value="ches">
                                <button type="submit" class="btn btn-sm btn-outline-danger">Clear Saved Secret</button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="card mb-4">
                    <div class="card-header"><h2 class="h5 mb-0">Test Connection</h2></div>
                    <div class="card-body">
                        <p class="text-body-secondary">
                            Test the CHES connection by requesting an OAuth2 access token.
                        </p>
                        <form method="post">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="test_ches">
                            <input type="hidden" name="tab" value="ches">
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

            <?php elseif ($tab === 'redirect') : ?>
                <div class="card mb-4">
                    <div class="card-header"><h2 class="h5 mb-0">Outbound Email Diversion</h2></div>
                    <div class="card-body">
                        <p class="text-body-secondary">
                            Divert all outbound emails to these addresses instead of the actual recipients.
                            Useful in staging or while testing template changes — the recipient list, event,
                            and template are preserved in the email log but delivery goes only to the diverted addresses.
                        </p>
                        <?php if ($currentRedirect) : ?>
                            <div class="alert alert-warning mb-3">
                                <strong>Diversion is active.</strong> All outbound emails are being sent to
                                <code><?= htmlspecialchars($currentRedirect) ?></code> instead of their real recipients.
                            </div>
                        <?php endif; ?>
                        <form method="post">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="set_redirect">
                            <input type="hidden" name="tab" value="redirect">
                            <div class="mb-3">
                                <label for="redirect_emails" class="form-label">Redirect addresses</label>
                                <input type="text" class="form-control" id="redirect_emails"
                                       name="redirect_emails" placeholder="test@gov.bc.ca, dev@gov.bc.ca"
                                       value="<?= htmlspecialchars($currentRedirect) ?>">
                                <div class="form-text">Comma-separated list. Leave blank and submit to clear and resume normal delivery.</div>
                            </div>
                            <button type="submit" class="btn <?= $currentRedirect ? 'btn-warning' : 'btn-primary' ?>">
                                <?= $currentRedirect ? 'Update Diversion' : 'Enable Diversion' ?>
                            </button>
                            <?php if ($currentRedirect) : ?>
                                <button type="submit" class="btn btn-outline-danger ms-2"
                                        name="redirect_emails" value="">
                                    Disable Diversion
                                </button>
                            <?php endif; ?>
                        </form>
                    </div>
                </div>

            <?php elseif ($tab === 'digest') : ?>
                <div class="row g-3 mb-4">
                    <div class="col-md-4">
                        <div class="card h-100">
                            <div class="card-body">
                                <div class="small text-body-secondary">Opted-in recipients</div>
                                <div class="h3 mb-0"><?= $optedInCount ?></div>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="card h-100">
                            <div class="card-body">
                                <div class="small text-body-secondary">Digest-eligible templates</div>
                                <div class="h3 mb-0"><?= $eligibleTemplates ?></div>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="card h-100">
                            <div class="card-body">
                                <div class="small text-body-secondary">Pending items (all dates)</div>
                                <div class="h3 mb-0"><?= $pendingCount ?></div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="card mb-4">
                    <div class="card-header"><h2 class="h5 mb-0">Send Time<?= docInfoIcon('docs/guides/email/daily-digest.md', 'About the daily digest') ?></h2></div>
                    <div class="card-body">
                        <p class="text-body-secondary">
                            The scheduler runs every minute, but the processor only builds and queues
                            digests when the clock matches this time. 24-hour format, local Pacific.
                        </p>
                        <form method="post" class="row g-2 align-items-end">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="save_digest_time">
                            <input type="hidden" name="tab" value="digest">
                            <div class="col-auto">
                                <label for="digest_send_time" class="form-label">Send at</label>
                                <input type="time" class="form-control" id="digest_send_time" name="digest_send_time"
                                       value="<?= htmlspecialchars($currentTime) ?>" required>
                            </div>
                            <div class="col-auto">
                                <button type="submit" class="btn btn-primary">Save Time</button>
                            </div>
                        </form>
                    </div>
                </div>

                <div class="card mb-4">
                    <div class="card-header"><h2 class="h5 mb-0">Run Now (for testing)</h2></div>
                    <div class="card-body">
                        <p class="text-body-secondary mb-3">
                            Bypass the send-time gate and run the processor right now. It will bundle all
                            currently-pending items for today into a digest email per opted-in person and
                            queue them for CHES delivery.
                        </p>
                        <form method="post">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="run_digest_now">
                            <input type="hidden" name="tab" value="digest">
                            <button type="submit" class="btn btn-outline-primary">
                                <i class="bi bi-play-fill"></i> Run Digest Processor Now
                            </button>
                        </form>
                    </div>
                </div>

            <?php elseif ($tab === 'templates') : ?>
                <?php if (!$chesConfigured) : ?>
                    <div class="alert alert-warning">
                        CHES is not configured. Email events will be logged as skipped until CHES credentials are set
                        on the <a href="<?= $base ?>/settings/email-notifications.php?tab=ches">CHES Email</a> tab.
                    </div>
                <?php endif; ?>

                <?php if (empty($templates)) : ?>
                    <div class="text-center py-5 text-body-secondary">
                        <p>No email templates found. Run the migration script to seed default templates:</p>
                        <code>php tools/migrate_email_tables.php</code>
                    </div>
                <?php else : ?>
                    <?php foreach ($grouped as $event => $tpls) : ?>
                        <div class="card mb-3">
                            <div class="card-header d-flex align-items-center justify-content-between">
                                <h2 class="h6 mb-0 text-uppercase text-body-secondary"><?= htmlspecialchars($event) ?></h2>
                                <span class="badge bg-secondary-subtle text-secondary-emphasis rounded-pill"><?= count($tpls) ?></span>
                            </div>
                            <div class="table-responsive">
                                <table class="table table-sm align-middle mb-0">
                                    <thead>
                                        <tr>
                                            <th>Name</th>
                                            <th>Recipient</th>
                                            <th class="text-end">Sent</th>
                                            <th>Last Sent</th>
                                            <th>Flags</th>
                                            <th class="text-end">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($tpls as $t) : ?>
                                            <tr>
                                                <td>
                                                    <div><?= htmlspecialchars($t['name']) ?></div>
                                                    <div class="small text-body-secondary"><?= htmlspecialchars($t['description'] ?? '') ?></div>
                                                </td>
                                                <td class="small">
                                                    <?php if ($t['recipient_type'] === 'function') : ?>
                                                        <?php
                                                        $funcName = '';
                                                        if ($t['recipient_function_id']) {
                                                            $fStmt = $db->prepare("SELECT name FROM functions WHERE id = ?");
                                                            $fStmt->execute([$t['recipient_function_id']]);
                                                            $funcName = $fStmt->fetchColumn() ?: '';
                                                        }
                                                        ?>
                                                        <?php if (!$funcName && isLegacyPartnerTeamTemplate($t)) : ?>
                                                            Superusers <span class="text-body-secondary">(legacy)</span>
                                                        <?php elseif ($funcName) : ?>
                                                            Function: <strong><?= htmlspecialchars($funcName) ?></strong>
                                                        <?php else : ?>
                                                            <span class="text-warning">Function (none selected)</span>
                                                        <?php endif; ?>
                                                    <?php else : ?>
                                                        <?= htmlspecialchars(ucfirst($t['recipient_type'])) ?>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="text-end"><?= (int)$t['send_count'] ?></td>
                                                <td class="small"><?= $t['last_sent'] ? htmlspecialchars($t['last_sent']) : '<span class="text-body-secondary">Never</span>' ?></td>
                                                <td>
                                                    <?php if (!$t['is_active']) : ?>
                                                        <span class="badge bg-secondary-subtle text-secondary-emphasis">inactive</span>
                                                    <?php else : ?>
                                                        <span class="badge bg-success-subtle text-success-emphasis">active</span>
                                                    <?php endif; ?>
                                                    <?php if (!empty($t['allow_daily_digest'])) : ?>
                                                        <span class="badge bg-info-subtle text-info-emphasis" title="Digest-eligible">digest</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="text-end">
                                                    <a href="<?= $base ?>/settings/email-template-edit.php?slug=<?= urlencode($t['slug']) ?>"
                                                       class="btn btn-sm btn-outline-primary">Edit</a>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>

            <?php elseif ($tab === 'log') : ?>
                <form method="get" action="<?= $base ?>/settings/email-notifications.php" class="row g-2 mb-4 align-items-end">
                    <input type="hidden" name="tab" value="log">
                    <div class="col-auto">
                        <label for="event" class="form-label small mb-1">Event</label>
                        <select class="form-select form-select-sm" id="event" name="event">
                            <option value="">All events</option>
                            <?php foreach ($events as $ev) : ?>
                                <option value="<?= htmlspecialchars($ev) ?>" <?= $filterEvent === $ev ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($ev) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-auto">
                        <label for="status" class="form-label small mb-1">Status</label>
                        <select class="form-select form-select-sm" id="status" name="status">
                            <option value="">All</option>
                            <option value="sent"     <?= $filterStatus === 'sent'    ? 'selected' : '' ?>>Sent</option>
                            <option value="failed"   <?= $filterStatus === 'failed'  ? 'selected' : '' ?>>Failed</option>
                            <option value="skipped"  <?= $filterStatus === 'skipped' ? 'selected' : '' ?>>Skipped</option>
                        </select>
                    </div>
                    <div class="col-auto">
                        <label for="from" class="form-label small mb-1">From date</label>
                        <input type="date" class="form-control form-control-sm" id="from" name="from"
                               value="<?= htmlspecialchars($filterFrom) ?>">
                    </div>
                    <div class="col-auto">
                        <label for="to" class="form-label small mb-1">To date</label>
                        <input type="date" class="form-control form-control-sm" id="to" name="to"
                               value="<?= htmlspecialchars($filterTo) ?>">
                    </div>
                    <div class="col-auto">
                        <button type="submit" class="btn btn-sm btn-primary">Filter</button>
                        <a href="<?= $base ?>/settings/email-notifications.php?tab=log" class="btn btn-sm btn-secondary">Clear</a>
                    </div>
                </form>

                <p class="text-body-secondary small mb-3"><?= $totalRows ?> email<?= $totalRows !== 1 ? 's' : '' ?> found.</p>

                <?php if (empty($logs)) : ?>
                    <p class="text-body-secondary">No email log entries match your filters.</p>
                <?php else : ?>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle">
                            <thead>
                                <tr>
                                    <th>Date</th>
                                    <th>Event</th>
                                    <th>Template</th>
                                    <th>Subject</th>
                                    <th>Recipients</th>
                                    <th>Status</th>
                                    <th>Details</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php
                                $statusBadges = [
                                    'sent'    => 'bg-success-subtle text-success-emphasis',
                                    'failed'  => 'bg-danger-subtle text-danger-emphasis',
                                    'skipped' => 'bg-warning-subtle text-warning-emphasis',
                                ];
                                ?>
                                <?php foreach ($logs as $log) : ?>
                                    <?php $badgeClass = $statusBadges[$log['status']] ?? 'bg-secondary-subtle text-secondary-emphasis'; ?>
                                    <tr>
                                        <td class="text-nowrap small"><?= htmlspecialchars($log['sent_at'] ?? '') ?></td>
                                        <td><code class="small"><?= htmlspecialchars($log['event_trigger'] ?? '') ?></code></td>
                                        <td class="small"><?= htmlspecialchars($log['template_slug'] ?? '') ?></td>
                                        <td class="small"><?= htmlspecialchars($log['subject'] ?? '') ?></td>
                                        <td class="small"><?= htmlspecialchars($log['recipients'] ?? '') ?></td>
                                        <td><span class="badge <?= $badgeClass ?>"><?= htmlspecialchars($log['status']) ?></span></td>
                                        <td>
                                            <details>
                                                <summary class="small">Expand</summary>
                                                <div class="mt-2 p-2 bg-body-tertiary rounded small">
                                                    <?php if ($log['ches_tx_id']) : ?>
                                                        <p class="mb-1"><strong>CHES TX:</strong> <?= htmlspecialchars($log['ches_tx_id']) ?></p>
                                                    <?php endif; ?>
                                                    <?php if ($log['error_message']) : ?>
                                                        <p class="mb-1 text-danger"><strong>Error:</strong> <?= htmlspecialchars($log['error_message']) ?></p>
                                                    <?php endif; ?>
                                                    <?php if ($log['sent_by']) : ?>
                                                        <p class="mb-1"><strong>Sent by:</strong> <?= htmlspecialchars($log['sent_by']) ?></p>
                                                    <?php endif; ?>
                                                    <?php if ($log['body_preview']) : ?>
                                                        <p class="mb-1"><strong>Preview:</strong></p>
                                                        <pre class="mb-1" style="white-space: pre-wrap;"><?= htmlspecialchars($log['body_preview']) ?></pre>
                                                    <?php endif; ?>
                                                    <?php if ($log['context_json']) : ?>
                                                        <p class="mb-1"><strong>Context:</strong></p>
                                                        <pre class="mb-0" style="white-space: pre-wrap;"><?= htmlspecialchars(json_encode(json_decode($log['context_json'], true), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) ?></pre>
                                                    <?php endif; ?>
                                                </div>
                                            </details>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <?php if ($totalPages > 1) : ?>
                        <nav aria-label="Email log pagination">
                            <ul class="pagination pagination-sm justify-content-center">
                                <?php if ($logPage > 1) : ?>
                                    <li class="page-item">
                                        <a class="page-link" href="?<?= htmlspecialchars(http_build_query(array_merge($_GET, ['page' => $logPage - 1]))) ?>">Previous</a>
                                    </li>
                                <?php endif; ?>
                                <?php for ($p = max(1, $logPage - 3); $p <= min($totalPages, $logPage + 3); $p++) : ?>
                                    <li class="page-item <?= $p === $logPage ? 'active' : '' ?>">
                                        <a class="page-link" href="?<?= htmlspecialchars(http_build_query(array_merge($_GET, ['page' => $p]))) ?>"><?= htmlspecialchars((string)(int)$p) ?></a>
                                    </li>
                                <?php endfor; ?>
                                <?php if ($logPage < $totalPages) : ?>
                                    <li class="page-item">
                                        <a class="page-link" href="?<?= htmlspecialchars(http_build_query(array_merge($_GET, ['page' => $logPage + 1]))) ?>">Next</a>
                                    </li>
                                <?php endif; ?>
                            </ul>
                        </nav>
                    <?php endif; ?>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
</div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
