<?php

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/calendar_token_service.php';
require_once __DIR__ . '/../includes/ical_publish_service.php';

requireAuth(false); // any authenticated user manages their own subscriptions

$base = APP_BASE_PATH;
$selfUrl = $base . '/documentation/ical-subscribe.php';
$user = getCurrentUser();
$personId = (int)($user['id'] ?? 0);

// Public base URL of the token-gated feed. In production this is the NonSSO
// host's /ical junction; in dev it is derived from the current request.
$icalBaseUrl = ICAL_PUBLIC_URL !== ''
    ? ICAL_PUBLIC_URL
    : (((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http')
        . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $base . '/ical');

/**
 * Best-effort republish of the public feed artifact after a token change.
 * A failure here must never break the user's action — the `ical_publish`
 * scheduler task republishes on its next tick regardless.
 */
function calendarSubscribeRepublish(PDO $db): void
{
    try {
        publishCalendarFeeds($db);
    } catch (\Throwable $e) {
        error_log('ical-subscribe republish failed: ' . $e->getMessage());
    }
}

// ---- POST handlers (Post-Redirect-Get) ----
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();
    $action = $_POST['action'] ?? '';

    if ($action === 'generate') {
        $scope = trim($_POST['scope'] ?? 'firehose');
        $label = $_POST['label'] ?? '';
        if (!calendarTokenIsValidScope($scope)) {
            redirectWithFlash($selfUrl, 'That subscription type is not valid.', 'danger');
        }
        $result = calendarTokenGenerate($db, $personId, $scope, $label !== '' ? $label : null);
        calendarSubscribeRepublish($db); // reflect the new token in the public feed immediately
        // One-time reveal: the plaintext is never recoverable afterwards.
        $_SESSION['_ical_reveal'] = $icalBaseUrl . '/feed.php?t=' . $result['plaintext'];
        redirectWithFlash($selfUrl, 'Subscription link created. Copy it now — the full link is shown only once.', 'success');
    }

    if ($action === 'revoke') {
        $tokenId = (int)($_POST['token_id'] ?? 0);
        $ok = calendarTokenRevoke($db, $tokenId, $personId);
        if ($ok) {
            calendarSubscribeRepublish($db); // drop the revoked token from the public feed immediately
        }
        redirectWithFlash(
            $selfUrl,
            $ok ? 'Subscription revoked. Calendar apps using it will stop updating.' : 'That subscription was already revoked or could not be found.',
            $ok ? 'success' : 'warning'
        );
    }

    redirectWithFlash($selfUrl, 'Unknown action.', 'danger');
}

// ---- GET render ----
$reveal = $_SESSION['_ical_reveal'] ?? null;
unset($_SESSION['_ical_reveal']);
$flash = getFlash();
$tokens = calendarTokenList($db, $personId);
$teams = $db->query("SELECT id, name FROM teams ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);

// Optional deep-linked course scope (e.g. from course.php's Calendar Subscribe).
$prefillScope = $_GET['scope'] ?? '';
$prefillLabel = '';
if (preg_match('/^course:[A-Za-z0-9_-]+$/', $prefillScope) === 1 && calendarTokenIsValidScope($prefillScope)) {
    $prefillLabel = calendarTokenScopeDescription($db, $prefillScope);
} else {
    $prefillScope = '';
}

$page_title = 'Subscribe to Class Calendar';
include __DIR__ . '/../includes/header.php';
?>

<div class="container py-4" style="max-width: 820px;">
    <nav aria-label="breadcrumb" class="mb-3">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= htmlspecialchars($base) ?>/classes.php?tab=calendar">Classes</a></li>
            <li class="breadcrumb-item active">Subscribe to Calendar</li>
        </ol>
    </nav>

    <h1 class="mb-2">Subscribe to Class Calendar<?= docInfoIcon('docs/guides/calendar.md', 'About calendar subscriptions') ?></h1>
    <p class="text-body-secondary mb-4">Add Corporate Learning classes to Outlook, Apple Calendar, or Google Calendar as a live feed that updates automatically. Each subscription link is private to you and can be revoked at any time — no password required.</p>

    <?php if ($flash) : ?>
        <div class="alert alert-<?= htmlspecialchars($flash['type']) ?>-subtle border-<?= htmlspecialchars($flash['type']) ?>-subtle">
            <?= htmlspecialchars($flash['message']) ?>
        </div>
    <?php endif; ?>

    <?php if ($reveal) : ?>
        <div class="card border-success-subtle mb-4">
            <div class="card-header bg-success-subtle"><h2 class="h5 mb-0"><i class="bi bi-check-circle me-1" aria-hidden="true"></i>Your new subscription link</h2></div>
            <div class="card-body">
                <p class="small mb-2"><strong>Copy this now.</strong> For your security the full link is shown only once. If you lose it, just create a new one and revoke this.</p>
                <div class="input-group mb-2">
                    <input type="text" class="form-control form-control-sm font-monospace" readonly
                           value="<?= htmlspecialchars($reveal) ?>"
                           aria-label="Your subscription URL"
                           onfocus="this.select()">
                </div>
                <p class="small text-body-secondary mb-0">Paste it into your calendar app using the instructions below.</p>
            </div>
        </div>
    <?php endif; ?>

    <div class="card mb-4">
        <div class="card-header"><h2 class="h5 mb-0">Create a subscription link</h2></div>
        <div class="card-body">
            <form method="post" action="<?= htmlspecialchars($selfUrl) ?>">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="generate">
                <div class="row g-3">
                    <div class="col-md-6">
                        <label for="scope" class="form-label">What to include</label>
                        <select class="form-select" id="scope" name="scope">
                            <option value="firehose"<?= $prefillScope === '' ? ' selected' : '' ?>>All upcoming classes</option>
                            <?php if ($prefillScope !== '') : ?>
                                <option value="<?= htmlspecialchars($prefillScope) ?>" selected><?= htmlspecialchars($prefillLabel) ?></option>
                            <?php endif; ?>
                            <?php if ($teams) : ?>
                                <optgroup label="Classes run by a team">
                                    <?php foreach ($teams as $team) : ?>
                                        <option value="team:<?= htmlspecialchars($team['id']) ?>"><?= htmlspecialchars($team['name']) ?></option>
                                    <?php endforeach; ?>
                                </optgroup>
                            <?php endif; ?>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label for="label" class="form-label">Label <span class="text-body-secondary">(optional)</span></label>
                        <input type="text" class="form-control" id="label" name="label" maxlength="120" placeholder="e.g. Outlook on my laptop">
                        <div class="form-text">Helps you tell your subscriptions apart.</div>
                    </div>
                </div>
                <button type="submit" class="btn btn-primary mt-3"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Create subscription link</button>
            </form>
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-header"><h2 class="h5 mb-0">Your subscriptions</h2></div>
        <div class="card-body">
            <?php if (!$tokens) : ?>
                <p class="text-body-secondary mb-0">You have no calendar subscriptions yet. Create one above.</p>
            <?php else : ?>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead>
                            <tr>
                                <th scope="col">Feed</th>
                                <th scope="col">Label</th>
                                <th scope="col">Created</th>
                                <th scope="col">Expires</th>
                                <th scope="col">Status</th>
                                <th scope="col" class="text-end">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($tokens as $tok) : ?>
                                <?php
                                if ($tok['revoked_at'] !== null) {
                                    $statusBadge = '<span class="badge text-bg-secondary">Revoked</span>';
                                } elseif (!$tok['active']) {
                                    $statusBadge = '<span class="badge text-bg-warning">Expired</span>';
                                } else {
                                    $statusBadge = '<span class="badge text-bg-success">Active</span>';
                                }
                                ?>
                                <tr>
                                    <td><?= htmlspecialchars(calendarTokenScopeDescription($db, $tok['scope'])) ?></td>
                                    <td><?= $tok['label'] !== null ? htmlspecialchars($tok['label']) : '<span class="text-body-secondary">—</span>' ?></td>
                                    <td class="text-body-secondary small"><?= htmlspecialchars((string)$tok['created_at']) ?></td>
                                    <td class="text-body-secondary small"><?= $tok['expires_at'] !== null ? htmlspecialchars((string)$tok['expires_at']) : 'Never' ?></td>
                                    <td><?= $statusBadge ?></td>
                                    <td class="text-end">
                                        <?php if ($tok['active']) : ?>
                                            <form method="post" action="<?= htmlspecialchars($selfUrl) ?>" class="d-inline" onsubmit="return confirm('Revoke this subscription? Calendar apps using it will stop updating.');">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="action" value="revoke">
                                                <input type="hidden" name="token_id" value="<?= (int)$tok['id'] ?>">
                                                <button type="submit" class="btn btn-sm btn-outline-danger">Revoke</button>
                                            </form>
                                        <?php else : ?>
                                            <span class="text-body-secondary">—</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="alert alert-warning-subtle border-warning-subtle">
        <h2 class="h6"><i class="bi bi-shield-lock me-1" aria-hidden="true"></i>Keep your link private</h2>
        <ul class="small mb-0">
            <li>Anyone who has the link can see this calendar — treat it like a password. It is <strong>not</strong> your IDIR or network password, and it only grants read access to this calendar.</li>
            <li>If a link is exposed (a screenshot, a help-desk ticket, a shared device), click <strong>Revoke</strong> and create a new one. Never paste the link into a support ticket — share the new link only with your calendar app.</li>
            <li>Revoking stops new updates within minutes, but events your calendar app has <strong>already downloaded</strong> will remain until you delete the calendar.</li>
        </ul>
    </div>

    <div class="card mb-4">
        <div class="card-header"><h2 class="h5 mb-0">Outlook (Desktop)</h2></div>
        <div class="card-body">
            <ol class="mb-0">
                <li>Copy your subscription link from above.</li>
                <li>In Outlook, go to <strong>File &rarr; Account Settings &rarr; Account Settings</strong>.</li>
                <li>Open the <strong>Internet Calendars</strong> tab and click <strong>New</strong>.</li>
                <li>Paste the link, click <strong>Add</strong>, give it a name, and click <strong>OK</strong>.</li>
            </ol>
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-header"><h2 class="h5 mb-0">Outlook (Web / Microsoft 365)</h2></div>
        <div class="card-body">
            <ol class="mb-0">
                <li>Copy your subscription link.</li>
                <li>Go to <strong>outlook.office.com</strong> and open the Calendar.</li>
                <li>Click <strong>Add calendar &rarr; Subscribe from web</strong>.</li>
                <li>Paste the link, name the calendar, and click <strong>Import</strong>.</li>
            </ol>
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-header"><h2 class="h5 mb-0">Apple Calendar (macOS / iOS)</h2></div>
        <div class="card-body">
            <ol class="mb-0">
                <li>Copy your subscription link.</li>
                <li>In Calendar, go to <strong>File &rarr; New Calendar Subscription</strong>.</li>
                <li>Paste the link and click <strong>Subscribe</strong>.</li>
                <li>Set the auto-refresh interval (hourly is recommended) and click <strong>OK</strong>. No username or password is needed.</li>
            </ol>
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-header"><h2 class="h5 mb-0">Google Calendar</h2></div>
        <div class="card-body">
            <ol class="mb-0">
                <li>Copy your subscription link.</li>
                <li>Go to <strong>calendar.google.com</strong>.</li>
                <li>Next to <strong>Other calendars</strong>, click <strong>+</strong> and choose <strong>From URL</strong>.</li>
                <li>Paste the link and click <strong>Add calendar</strong>.</li>
            </ol>
        </div>
    </div>

    <div class="card">
        <div class="card-header"><h2 class="h5 mb-0">Troubleshooting</h2></div>
        <div class="card-body">
            <dl class="mb-0">
                <dt>Calendar shows no events</dt>
                <dd class="text-body-secondary">Open the link in a browser — you should see text starting with <code>BEGIN:VCALENDAR</code>. If you see <em>Not found</em>, the subscription may have been revoked or expired; create a new one.</dd>

                <dt>Events not updating</dt>
                <dd class="text-body-secondary">Calendar apps refresh subscriptions on their own schedule (often only every few hours). You can usually force a refresh in the app's settings.</dd>

                <dt>I lost my link</dt>
                <dd class="text-body-secondary">The full link is only shown once. Create a new subscription, then revoke the old one.</dd>
            </dl>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
