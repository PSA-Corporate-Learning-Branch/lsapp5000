<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/email_service.php';

requireAuth(1);

$base = APP_BASE_PATH;
repairDefaultEmailTemplates();
$chesConfigured = getCHESClient() !== null;

// Ensure app_settings table exists
$db->exec("CREATE TABLE IF NOT EXISTS app_settings (key TEXT PRIMARY KEY, value TEXT)");

// Handle redirect form
$redirectMessage = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'set_redirect') {
    requireCSRFToken();
    $redirectEmails = trim($_POST['redirect_emails'] ?? '');
    if ($redirectEmails === '') {
        $db->prepare("DELETE FROM app_settings WHERE key = ?")->execute(['email_redirect']);
        $redirectMessage = 'Email redirect cleared. Emails will be sent to actual recipients.';
    } else {
        $db->prepare("INSERT OR REPLACE INTO app_settings (key, value) VALUES (?, ?)")
           ->execute(['email_redirect', $redirectEmails]);
        $redirectMessage = 'Email redirect updated.';
    }
}

// Get current redirect setting
$redirectStmt = $db->prepare("SELECT value FROM app_settings WHERE key = ?");
$redirectStmt->execute(['email_redirect']);
$currentRedirect = $redirectStmt->fetchColumn() ?: '';

// Fetch templates grouped by event trigger
$templates = $db->query("
    SELECT et.*,
           (SELECT COUNT(*) FROM email_log el WHERE el.template_id = et.id) AS send_count,
           (SELECT MAX(el.sent_at) FROM email_log el WHERE el.template_id = et.id) AS last_sent
    FROM email_templates et
    ORDER BY et.event_trigger, et.name
")->fetchAll();

$grouped = [];
foreach ($templates as $t) {
    $grouped[$t['event_trigger']][] = $t;
}

$selectedSlug = $_GET['slug'] ?? '';
$selected = null;
if ($selectedSlug) {
    foreach ($templates as $t) {
        if ($t['slug'] === $selectedSlug) {
            $selected = $t;
            break;
        }
    }
}

// If nothing selected, pick the first one
if (!$selected && !empty($templates)) {
    $selected = $templates[0];
}

$page_title = 'Email Templates';
include __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid">
    <div class="row">
        <!-- Sidebar -->
        <div class="col-md-3 bg-body-tertiary border-end p-4" style="min-height: 100vh;">
            <h2 class="h5 mb-3">Email Templates</h2>
            <p class="text-body-secondary small mb-4">Manage notification templates grouped by event trigger.</p>

            <?php foreach ($grouped as $event => $tpls) :
                $eventHasSelected = false;
                foreach ($tpls as $t) {
                    if ($selected && $selected['slug'] === $t['slug']) {
                        $eventHasSelected = true;
                        break;
                    }
                }
                ?>
                <details class="mb-2" <?= $eventHasSelected ? 'open' : '' ?>>
                    <summary class="h6 text-body-secondary text-uppercase mt-2 mb-0" style="cursor: pointer;"><?= htmlspecialchars($event) ?> <span class="badge bg-secondary-subtle text-secondary-emphasis rounded-pill fw-normal"><?= count($tpls) ?></span></summary>
                    <ul class="list-unstyled ms-2 mt-2">
                        <?php foreach ($tpls as $t) : ?>
                            <li class="mb-1">
                                <a href="<?= $base ?>/emails/?slug=<?= urlencode($t['slug']) ?>"
                                   class="text-decoration-none <?= ($selected && $selected['slug'] === $t['slug']) ? 'fw-bold' : '' ?>">
                                    <?= htmlspecialchars($t['name']) ?>
                                    <?php if (!$t['is_active']) : ?>
                                        <span class="badge bg-secondary-subtle text-secondary-emphasis">inactive</span>
                                    <?php endif; ?>
                                    <?php if (!empty($t['allow_daily_digest'])) : ?>
                                        <span class="badge bg-info-subtle text-info-emphasis" title="Digest-eligible">digest</span>
                                    <?php endif; ?>
                                </a>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </details>
            <?php endforeach; ?>

            <hr>
            <a href="<?= $base ?>/emails/log.php" class="btn btn-outline-secondary btn-sm w-100">
                <i class="bi bi-journal-text" aria-hidden="true"></i> View Email Log
            </a>

            <hr>
            <h3 class="h6 mb-2">Test Redirect</h3>
            <p class="text-body-secondary small mb-2">Divert all outbound emails to these addresses instead of the actual recipients.</p>
            <?php if ($redirectMessage) : ?>
                <div class="alert alert-success small py-1 px-2 mb-2"><?= htmlspecialchars($redirectMessage) ?></div>
            <?php endif; ?>
            <form method="post" action="<?= $base ?>/emails/<?= htmlspecialchars($selectedSlug ? '?slug=' . urlencode($selectedSlug) : '') ?>">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="set_redirect">
                <div class="mb-2">
                    <label for="redirect_emails" class="form-label small mb-1">Redirect addresses</label>
                    <input type="text" class="form-control form-control-sm" id="redirect_emails"
                           name="redirect_emails" placeholder="test@gov.bc.ca, dev@gov.bc.ca"
                           value="<?= htmlspecialchars($currentRedirect) ?>">
                    <div class="form-text small">Comma-separated. Clear to resume normal delivery.</div>
                </div>
                <button type="submit" class="btn btn-sm <?= $currentRedirect ? 'btn-warning' : 'btn-outline-secondary' ?> w-100">
                    <?= $currentRedirect ? 'Update Redirect' : 'Enable Redirect' ?>
                </button>
            </form>
            <?php if ($currentRedirect) : ?>
                <form method="post" action="<?= $base ?>/emails/<?= htmlspecialchars($selectedSlug ? '?slug=' . urlencode($selectedSlug) : '') ?>" class="mt-2">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="set_redirect">
                    <input type="hidden" name="redirect_emails" value="">
                    <button type="submit" class="btn btn-sm btn-outline-danger w-100">Disable Redirect</button>
                </form>
            <?php endif; ?>
        </div>

        <!-- Main Content -->
        <div class="col-md-9 p-4">
            <?php if ($selected) : ?>
                <div class="d-flex justify-content-between align-items-start mb-4">
                    <div>
                        <h1 class="h3 mb-1"><?= htmlspecialchars($selected['name']) ?></h1>
                        <p class="text-body-secondary mb-0"><?= htmlspecialchars($selected['description'] ?? '') ?></p>
                    </div>
                    <a href="<?= $base ?>/emails/template_edit.php?slug=<?= urlencode($selected['slug']) ?>"
                       class="btn btn-primary">Edit Template</a>
                </div>

                <div class="row g-4">
                    <div class="col-md-6">
                        <?php if (!$chesConfigured) : ?>
                            <div class="alert alert-warning">
                                CHES is not configured in this environment. Email events will be logged as skipped until CHES credentials are set.
                            </div>
                        <?php endif; ?>

                        <?php if ($selected['recipient_type'] === 'function' && !$selected['recipient_function_id'] && isLegacyPartnerTeamTemplate($selected)) : ?>
                            <div class="alert alert-info">
                                This partner team template currently falls back to all active superusers so existing installs keep sending. Saving it will convert it to the explicit Superusers recipient type.
                            </div>
                        <?php elseif ($selected['recipient_type'] === 'function' && !$selected['recipient_function_id']) : ?>
                            <div class="alert alert-warning">
                                This template is active but has no function group selected, so it cannot resolve any recipients.
                            </div>
                        <?php elseif ($selected['recipient_type'] === 'submitter') : ?>
                            <div class="alert alert-info">
                                This template sends to the <code>submitter_email</code> value provided by the triggering code. No further recipient configuration is required here.
                            </div>
                        <?php elseif ($selected['recipient_type'] === 'dynamic') : ?>
                            <div class="alert alert-info">
                                This template sends to recipient addresses supplied by the triggering code. No function group is used.
                            </div>
                        <?php elseif ($selected['recipient_type'] === 'superusers') : ?>
                            <div class="alert alert-info">
                                This template sends to all active superusers with an email address.
                            </div>
                        <?php endif; ?>

                        <div class="card bg-body-secondary-subtle">
                            <div class="card-body">
                                <h2 class="h6 mb-3">Template Details</h2>
                                <table class="table table-sm mb-0">
                                    <tr>
                                        <th class="text-nowrap" style="width: 40%">Slug</th>
                                        <td><code><?= htmlspecialchars($selected['slug']) ?></code></td>
                                    </tr>
                                    <tr>
                                        <th>Event Trigger</th>
                                        <td><code><?= htmlspecialchars($selected['event_trigger']) ?></code></td>
                                    </tr>
                                    <tr>
                                        <th>Recipient Type</th>
                                        <td>
                                            <?php if ($selected['recipient_type'] === 'function') : ?>
                                                <?php
                                                $funcName = '';
                                                if ($selected['recipient_function_id']) {
                                                    $fStmt = $db->prepare("SELECT name FROM functions WHERE id = ?");
                                                    $fStmt->execute([$selected['recipient_function_id']]);
                                                    $funcName = $fStmt->fetchColumn() ?: '';
                                                }
                                                ?>
                                                <?php if (!$funcName && isLegacyPartnerTeamTemplate($selected)) : ?>
                                                    Superusers (legacy default)
                                                <?php else : ?>
                                                    Function group<?= $funcName ? ': <strong>' . htmlspecialchars($funcName) . '</strong>' : '' ?>
                                                <?php endif; ?>
                                            <?php elseif ($selected['recipient_type'] === 'superusers') : ?>
                                                Superusers
                                            <?php else : ?>
                                                <?= htmlspecialchars(ucfirst($selected['recipient_type'])) ?>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th>From</th>
                                        <td><?= htmlspecialchars($selected['from_email']) ?></td>
                                    </tr>
                                    <tr>
                                        <th>Status</th>
                                        <td>
                                            <?php if ($selected['is_active']) : ?>
                                                <span class="badge bg-success-subtle text-success-emphasis">Active</span>
                                            <?php else : ?>
                                                <span class="badge bg-secondary-subtle text-secondary-emphasis">Inactive</span>
                                            <?php endif; ?>
                                            <?php if (!empty($selected['allow_daily_digest'])) : ?>
                                                <span class="badge bg-info-subtle text-info-emphasis" title="Rolled into the daily digest for recipients who opted in on their profile.">Digest-eligible</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th>Emails Sent</th>
                                        <td><?= (int)$selected['send_count'] ?></td>
                                    </tr>
                                    <tr>
                                        <th>Last Sent</th>
                                        <td><?= $selected['last_sent'] ? htmlspecialchars($selected['last_sent']) : 'Never' ?></td>
                                    </tr>
                                </table>
                            </div>
                        </div>
                    </div>

                    <div class="col-md-6">
                        <div class="card bg-body-secondary-subtle">
                            <div class="card-body">
                                <h2 class="h6 mb-3">Subject</h2>
                                <p class="mb-0"><code><?= htmlspecialchars($selected['subject']) ?></code></p>
                            </div>
                        </div>

                        <div class="card bg-body-secondary-subtle mt-3">
                            <div class="card-body">
                                <h2 class="h6 mb-3">HTML Body Preview</h2>
                                <?php if ($selected['body_html']) : ?>
                                    <div class="border rounded p-3 bg-body" style="max-height: 300px; overflow-y: auto;" tabindex="0">
                                        <?= $selected['body_html'] ?>
                                    </div>
                                <?php else : ?>
                                    <p class="text-body-secondary mb-0">No HTML body defined.</p>
                                <?php endif; ?>
                            </div>
                        </div>

                        <div class="card bg-body-secondary-subtle mt-3">
                            <div class="card-body">
                                <h2 class="h6 mb-3">Plain Text Body</h2>
                                <?php if ($selected['body_text']) : ?>
                                    <pre class="mb-0 small" tabindex="0"><?= htmlspecialchars($selected['body_text']) ?></pre>
                                <?php else : ?>
                                    <p class="text-body-secondary mb-0">No plain text body defined.</p>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
            <?php else : ?>
                <div class="text-center py-5 text-body-secondary">
                    <p>No email templates found. Run the migration script to seed default templates:</p>
                    <code>php tools/migrate_email_tables.php</code>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
