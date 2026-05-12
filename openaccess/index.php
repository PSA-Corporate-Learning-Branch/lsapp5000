<?php

/**
 * Open Access — Public-facing course page
 *
 * Displays course information and upcoming classes to external learners.
 * No IDIR authentication required — access is gated by a shared code
 * passed as a query parameter.
 *
 * URL pattern:
 *   /openaccess/?course=course-short-slug&accesscode=abc123
 */

require_once dirname(__DIR__) . '/includes/config.php';
require_once dirname(__DIR__) . '/includes/db_connection.php';
require_once dirname(__DIR__) . '/includes/app_settings.php';

$courseSlug = trim($_GET['course'] ?? '');
$accessCode = trim($_GET['accesscode'] ?? '');

// --- Verify access code ---
$expectedCode = getAppSetting('open_access_code');

if ($accessCode === '' || $expectedCode === null || !hash_equals($expectedCode, $accessCode)) {
    http_response_code(403);
    renderPage('Access Denied', '<div class="alert alert-danger">Sorry, you do not have access to this resource.</div>');
    exit;
}

// --- Look up course ---
if ($courseSlug === '') {
    http_response_code(400);
    renderPage('Missing Course', '<div class="alert alert-warning">No course specified.</div>');
    exit;
}

// Match by CourseShort slug (lowercased, spaces replaced with dashes) — same as the old system
$stmt = $db->prepare("
    SELECT c.CourseID, c.CourseName, c.CourseShort, c.CourseDescription, c.PreWork, dm.name AS Method
    FROM courses c
    LEFT JOIN delivery_methods dm ON dm.id = c.delivery_method_id
    WHERE LOWER(REPLACE(c.CourseShort, ' ', '-')) = :slug
      AND LOWER(c.OpenAccessOptin) IN ('yes', 'on', '1', 'true')
");
$stmt->execute([':slug' => strtolower($courseSlug)]);
$course = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$course) {
    http_response_code(404);
    renderPage('Course Not Found', '<div class="alert alert-warning">The requested course was not found or is not available via Open Access.</div>');
    exit;
}

// --- Fetch upcoming classes ---
$today = date('Y-m-d');
$stmt = $db->prepare("
    SELECT StartDate, StartTime, EndTime, Enrolled, MaxEnroll, WebinarLink, DeliveryMethod
    FROM classes
    WHERE CourseID = :cid
      AND StartDate >= :today
      AND Status = 'Active'
    ORDER BY StartDate ASC
");
$stmt->execute([':cid' => $course['CourseID'], ':today' => $today]);
$upcomingClasses = $stmt->fetchAll(PDO::FETCH_ASSOC);

// --- Build page content ---
ob_start();
?>

<h2><?= htmlspecialchars($course['CourseName']) ?></h2>

<?php if (!empty($course['CourseDescription'])) : ?>
    <p class="lead"><?= nl2br(htmlspecialchars($course['CourseDescription'])) ?></p>
<?php endif; ?>

<?php if (!empty($course['PreWork'])) : ?>
    <div class="mb-4">
        <a class="btn btn-lg btn-secondary" href="<?= htmlspecialchars($course['PreWork']) ?>" target="_blank" rel="noopener">
            Pre-work Link
        </a>
    </div>
<?php endif; ?>

<h3>Upcoming Offerings</h3>

<?php if (empty($upcomingClasses)) : ?>
    <div class="alert alert-warning">No upcoming offerings scheduled at this time.</div>
<?php else : ?>
    <table class="table table-bordered table-striped">
        <thead>
            <tr>
                <th>Date</th>
                <th>Time</th>
                <th>Enrolment</th>
                <th>Webinar Link</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($upcomingClasses as $class) :
                $startDate = $class['StartDate'];
                $dateObj = new DateTime($startDate);
                $formattedDate = $dateObj->format('l, M j Y');

                $timeDisplay = '';
                if ($class['StartTime'] && $class['EndTime']) {
                    $timeDisplay = htmlspecialchars($class['StartTime'] . ' - ' . $class['EndTime']);
                }

                $enrolled = (int) ($class['Enrolled'] ?? 0);
                $maxEnroll = (int) ($class['MaxEnroll'] ?? 0);
                $enrolDisplay = $enrolled . '/' . $maxEnroll;

                // Only show the join link on the day of the class
                $webinarCell = '';
                $webinarLink = $class['WebinarLink'] ?? '';
                if ($startDate === $today && $webinarLink) {
                    $help = '';
                    if (str_contains($webinarLink, 'teams.microsoft.com')) {
                        $help = ' <a href="https://aka.ms/JoinTeamsMeeting?omkt=en-US" target="_blank" rel="noopener">Need help?</a>';
                    }
                    $webinarCell = '<a class="btn btn-primary btn-sm" href="' . htmlspecialchars($webinarLink) . '" target="_blank" rel="noopener">Join</a>' . $help;
                } elseif ($webinarLink) {
                    $webinarCell = '<span class="text-body-secondary">Available on the day</span>';
                }
                ?>
            <tr>
                <td><?= $formattedDate ?></td>
                <td><?= $timeDisplay ?></td>
                <td><?= $enrolDisplay ?></td>
                <td><?= $webinarCell ?></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
<?php endif; ?>

<?php
$content = ob_get_clean();
renderPage($course['CourseName'], $content);

// ============================================================
// Template function — self-contained, no external dependencies
// ============================================================
function renderPage(string $title, string $body): void
{
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= htmlspecialchars($title) ?> &mdash; Open Access</title>
    <style>
    :root {
        color-scheme: light dark;
        --bg: #f4f1e8;
        --panel: #fffdf7;
        --ink: #1f2c2f;
        --muted: #5a6b70;
        --brand: #0b3642;
        --brand-soft: #d9e5e8;
        --border: #d4d8d9;
        --accent: #7a4f22;
        --warning-bg: #fff4d6;
        --warning-border: #e4c983;
        --danger-bg: #f8d7da;
        --danger-border: #d7a4aa;
    }
    * { box-sizing: border-box; }
    body {
        margin: 0;
        font-family: "BCSans", "Segoe UI", sans-serif;
        background: linear-gradient(180deg, var(--bg), #ebe4d5);
        color: var(--ink);
        line-height: 1.5;
    }
    .shell {
        max-width: 980px;
        margin: 0 auto;
        padding: 0 1.25rem 3rem;
    }
    .hero {
        background: var(--brand);
        color: #fff;
        padding: 3rem 0 2.5rem;
        margin-bottom: 1.5rem;
        box-shadow: inset 0 -12px 24px rgba(0, 0, 0, 0.12);
    }
    .hero h1 {
        margin: 0;
        font-size: 2rem;
        letter-spacing: 0.02em;
    }
    .panel {
        background: var(--panel);
        border: 1px solid var(--border);
        border-radius: 16px;
        padding: 1.5rem;
        box-shadow: 0 12px 30px rgba(11, 54, 66, 0.08);
    }
    .lead {
        font-size: 1.05rem;
        color: var(--muted);
    }
    .button {
        display: inline-block;
        background: var(--accent);
        color: #fff;
        text-decoration: none;
        padding: 0.85rem 1.1rem;
        border-radius: 999px;
        font-weight: 600;
    }
    .btn,
    .btn:visited {
        display: inline-block;
        color: #fff;
        text-decoration: none;
        border: 0;
        border-radius: 999px;
        padding: 0.75rem 1rem;
        font-weight: 600;
        cursor: pointer;
    }
    .btn-primary { background: var(--brand); }
    .btn-secondary { background: var(--accent); }
    .btn-sm { padding: 0.45rem 0.8rem; font-size: 0.92rem; }
    .btn-lg { padding: 0.95rem 1.2rem; font-size: 1rem; }
    table {
        width: 100%;
        border-collapse: collapse;
        margin-top: 1rem;
        background: #fff;
        border-radius: 12px;
        overflow: hidden;
    }
    th, td {
        padding: 0.85rem 0.9rem;
        text-align: left;
        border-bottom: 1px solid var(--border);
        vertical-align: top;
    }
    th {
        background: var(--brand-soft);
        color: var(--brand);
        font-size: 0.92rem;
    }
    .alert {
        padding: 1rem 1.1rem;
        border-radius: 12px;
        border: 1px solid;
        margin: 1rem 0;
    }
    .alert-warning {
        background: var(--warning-bg);
        border-color: var(--warning-border);
    }
    .alert-danger {
        background: var(--danger-bg);
        border-color: var(--danger-border);
    }
    .text-muted {
        color: var(--muted);
    }
    .text-body-secondary {
        color: var(--muted);
    }
    footer {
        color: var(--muted);
        font-size: 0.95rem;
        margin-top: 2rem;
    }
    @media (max-width: 640px) {
        .hero { padding: 2.25rem 0 2rem; }
        .hero h1 { font-size: 1.6rem; }
        .panel { padding: 1rem; }
        th, td { padding: 0.7rem; }
    }
    </style>
</head>
<body>
    <header class="hero">
        <div class="shell">
            <h1>Open Access</h1>
        </div>
    </header>

    <main class="shell">
        <div class="panel">
                <?= $body ?>
        </div>
    </main>

    <footer class="shell">
        <p>Brought to you by PSA Corporate Learning Branch</p>
    </footer>
    <script>
    // Snowplow Analytics
    ;(function(p,l,o,w,i,n,g){if(!p[i]){p.GlobalSnowplowNamespace=p.GlobalSnowplowNamespace||[];
    p.GlobalSnowplowNamespace.push(i);p[i]=function(){(p[i].q=p[i].q||[]).push(arguments)
    };p[i].q=p[i].q||[];n=l.createElement(o);g=l.getElementsByTagName(o)[0];n.async=1;
    n.src=w;g.parentNode.insertBefore(n,g)}}(window,document,"script","https://www2.gov.bc.ca/StaticWebResources/static/sp/sp-2-14-0.js","snowplow"));
    var collector = 'spt.apps.gov.bc.ca';
    window.snowplow('newTracker','rt',collector, {
        appId: 'Snowplow_standalone_PSA',
        cookieLifetime: 86400 * 548,
        platform: 'web',
        post: true,
        forceSecureTracker: true,
        contexts: { webPage: true, performanceTiming: true }
    });
    window.snowplow('enableActivityTracking', 30, 30);
    window.snowplow('enableLinkClickTracking');
    window.snowplow('trackPageView');
    </script>
</body>
</html>
    <?php
}
