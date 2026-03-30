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
    SELECT CourseID, CourseName, CourseShort, CourseDescription, PreWork, Method
    FROM courses
    WHERE LOWER(REPLACE(CourseShort, ' ', '-')) = :slug
      AND LOWER(OpenAccessOptin) IN ('yes', 'on', '1', 'true')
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
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
          rel="stylesheet"
          integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH"
          crossorigin="anonymous">
</head>
<body>
    <header class="mb-3 p-5" style="background-color: #0b3642">
        <div class="container">
            <div class="row justify-content-md-center">
                <div class="col-md-8">
                    <h1 class="text-white mb-0">Open Access</h1>
                </div>
            </div>
        </div>
    </header>

    <main class="container">
        <div class="row justify-content-md-center">
            <div class="col-md-8">
                <?= $body ?>
            </div>
        </div>
    </main>

    <footer class="container mt-5 mb-4">
        <div class="row justify-content-md-center">
            <div class="col-md-8 text-body-secondary">
                <hr>
                <p>Brought to you by PSA Corporate Learning Branch</p>
            </div>
        </div>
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
