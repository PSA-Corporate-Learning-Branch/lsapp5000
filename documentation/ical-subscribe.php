<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';

requireAuth();

$base = APP_BASE_PATH;
$authUser = getCurrentUser();
$userIdir = $authUser['idir'] ?? 'your-idir';

// Build the base URL for iCal feeds
$protocol = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') ? 'https' : 'http';
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
$icalBase = $protocol . '://' . $host . $base . '/classes-ical.php';

$page_title = 'Subscribe to Class Calendar';
include __DIR__ . '/../includes/header.php';
?>

<div class="container py-4" style="max-width: 800px;">
    <nav aria-label="breadcrumb" class="mb-3">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= $base ?>/classes.php?tab=calendar">Classes</a></li>
            <li class="breadcrumb-item active">Subscribe to Calendar</li>
        </ol>
    </nav>

    <h1 class="mb-2">Subscribe to Class Calendar</h1>
    <p class="text-body-secondary mb-4">Add Corporate Learning classes to your Outlook or other calendar app as a live feed that updates automatically.</p>

    <div class="card mb-4">
        <div class="card-header"><h2 class="h5 mb-0">Your Feed URLs</h2></div>
        <div class="card-body">
            <p class="small text-body-secondary">Because this application is behind authentication, you need to include your credentials in the URL. Your IDIR username is <code><?= htmlspecialchars($userIdir) ?></code>.</p>

            <div class="alert alert-warning-subtle border-warning-subtle small">
                <i class="bi bi-shield-lock me-1" aria-hidden="true"></i>
                These URLs contain your credentials. Do not share them or post them publicly.
            </div>

            <h3 class="h6 mt-3">All Classes (firehose)</h3>
            <div class="input-group mb-3">
                <input type="text" class="form-control form-control-sm font-monospace" readonly
                       value="<?= htmlspecialchars($protocol . '://' . $userIdir . ':YOUR_PASSWORD@' . $host . $base . '/classes-ical.php') ?>"
                       id="url-all" aria-label="All classes iCal feed URL">
            </div>

            <h3 class="h6">By Course</h3>
            <p class="small text-body-secondary">Replace <code>COURSE_ID</code> with the course ID (e.g., <code>88</code>).</p>
            <div class="input-group mb-3">
                <input type="text" class="form-control form-control-sm font-monospace" readonly
                       value="<?= htmlspecialchars($protocol . '://' . $userIdir . ':YOUR_PASSWORD@' . $host . $base . '/classes-ical.php?course_id=COURSE_ID') ?>"
                       id="url-course" aria-label="By-course iCal feed URL">
            </div>

            <h3 class="h6">By Team</h3>
            <p class="small text-body-secondary">Replace <code>TEAM_ID</code> with the team ID (e.g., <code>Operations</code>).</p>
            <div class="input-group mb-3">
                <input type="text" class="form-control form-control-sm font-monospace" readonly
                       value="<?= htmlspecialchars($protocol . '://' . $userIdir . ':YOUR_PASSWORD@' . $host . $base . '/classes-ical.php?team=TEAM_ID') ?>"
                       id="url-team" aria-label="By-team iCal feed URL">
            </div>

            <p class="small text-body-secondary mb-0">Replace <code>YOUR_PASSWORD</code> with your network password in each URL above.</p>
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-header"><h2 class="h5 mb-0">Outlook (Desktop)</h2></div>
        <div class="card-body">
            <ol>
                <li>Copy one of the feed URLs above (with your password filled in)</li>
                <li>In Outlook, go to <strong>File &rarr; Account Settings &rarr; Account Settings</strong></li>
                <li>Click the <strong>Internet Calendars</strong> tab</li>
                <li>Click <strong>New</strong></li>
                <li>Paste the feed URL and click <strong>Add</strong></li>
                <li>Give the calendar a name (e.g., "Corporate Learning Classes") and click <strong>OK</strong></li>
                <li>The calendar will appear in your calendar sidebar. Outlook refreshes it periodically.</li>
            </ol>
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-header"><h2 class="h5 mb-0">Outlook (Web / Microsoft 365)</h2></div>
        <div class="card-body">
            <ol>
                <li>Copy one of the feed URLs above</li>
                <li>Go to <strong>outlook.office.com</strong> and open the Calendar</li>
                <li>Click <strong>Add calendar</strong> in the left sidebar</li>
                <li>Select <strong>Subscribe from web</strong></li>
                <li>Paste the feed URL</li>
                <li>Name the calendar and choose a color</li>
                <li>Click <strong>Import</strong></li>
            </ol>
            <p class="small text-body-secondary mb-0">Note: Outlook Web may not support URLs with embedded credentials. If it does not work, try the desktop app or Apple Calendar instead.</p>
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-header"><h2 class="h5 mb-0">Apple Calendar (macOS / iOS)</h2></div>
        <div class="card-body">
            <ol>
                <li>Copy one of the feed URLs above (without the <code>username:password@</code> part)</li>
                <li>In Calendar, go to <strong>File &rarr; New Calendar Subscription</strong></li>
                <li>Paste the URL and click <strong>Subscribe</strong></li>
                <li>Apple Calendar will prompt you for a username and password &mdash; enter your IDIR and network password</li>
                <li>Set the auto-refresh interval (every hour is recommended)</li>
                <li>Click <strong>OK</strong></li>
            </ol>
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-header"><h2 class="h5 mb-0">Google Calendar</h2></div>
        <div class="card-body">
            <ol>
                <li>Copy one of the feed URLs above (with credentials embedded)</li>
                <li>Go to <strong>calendar.google.com</strong></li>
                <li>Click the <strong>+</strong> next to "Other calendars" in the left sidebar</li>
                <li>Select <strong>From URL</strong></li>
                <li>Paste the feed URL and click <strong>Add calendar</strong></li>
            </ol>
            <p class="small text-body-secondary mb-0">Google Calendar may not support authenticated feeds. If it does not work, use Outlook or Apple Calendar instead.</p>
        </div>
    </div>

    <div class="card">
        <div class="card-header"><h2 class="h5 mb-0">Troubleshooting</h2></div>
        <div class="card-body">
            <dl>
                <dt>Calendar shows no events</dt>
                <dd class="text-body-secondary">Check that the URL is correct and your password is right. Try opening the URL directly in a browser first &mdash; you should see calendar data (text starting with <code>BEGIN:VCALENDAR</code>).</dd>

                <dt>Authentication error</dt>
                <dd class="text-body-secondary">Ensure you are using your IDIR username (e.g., <code><?= htmlspecialchars($userIdir) ?></code>) and your current network password. If your password changes, you will need to update the calendar subscription.</dd>

                <dt>Events not updating</dt>
                <dd class="text-body-secondary">Calendar apps refresh subscriptions on their own schedule (typically every few hours). You can usually force a refresh from the calendar app's settings.</dd>

                <dt>Special characters in password</dt>
                <dd class="text-body-secondary">If your password contains special characters like <code>@</code>, <code>:</code>, or <code>/</code>, you may need to URL-encode them (e.g., <code>@</code> becomes <code>%40</code>).</dd>
            </dl>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
