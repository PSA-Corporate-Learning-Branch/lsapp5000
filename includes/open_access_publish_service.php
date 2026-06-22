<?php

/**
 * Open Access Publisher
 *
 * Generates one self-contained static .php file per opted-in course into
 * OPEN_ACCESS_PUBLISH_DIR, mirroring the legacy lsapp/course-feed/
 * course-openaccess-publish.php approach so existing partner-distributed
 * URLs (e.g. /openaccess/chngmgmtf.php?accesscode=...) keep working.
 *
 * Each generated file embeds the current access code, the course copy, and
 * a snapshot of upcoming Active classes. Files for courses that are no
 * longer opted in are removed.
 */

require_once __DIR__ . '/config.php';

/**
 * Build the slug used as the filename for a course's published page.
 * Matches the legacy rule: lowercase, spaces replaced with dashes.
 */
function openAccessSlug(string $courseShort): string
{
    return strtolower(str_replace(' ', '-', trim($courseShort)));
}

/**
 * Whether a value in the OpenAccessOptin column counts as opted in.
 */
function openAccessIsOptedIn(mixed $value): bool
{
    return !empty($value);
}

/**
 * Read the current open access code directly from the supplied PDO. Avoids
 * coupling the publisher to the `getAppSetting()` global `$db`, which makes
 * the service usable from unit tests with their own connection.
 */
function readOpenAccessCode(PDO $db): ?string
{
    $stmt = $db->prepare("SELECT value FROM app_settings WHERE key = 'open_access_code'");
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ? (string) $row['value'] : null;
}

/**
 * Publish all opted-in courses as static .php files.
 *
 * @param string|null $dirOverride Optional publish dir override (tests).
 *                                 Defaults to OPEN_ACCESS_PUBLISH_DIR.
 *
 * @return array{
 *   published: list<string>,
 *   skipped: list<array{course_id: string, reason: string}>,
 *   removed: list<string>,
 *   dir: string,
 *   code_present: bool,
 * }
 */
function publishOpenAccessPages(PDO $db, ?string $dirOverride = null): array
{
    $dir = $dirOverride ?? OPEN_ACCESS_PUBLISH_DIR;
    if (!str_ends_with($dir, DIRECTORY_SEPARATOR)) {
        $dir .= DIRECTORY_SEPARATOR;
    }
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        throw new RuntimeException("Open Access publish directory could not be created: {$dir}");
    }

    $accessCode = readOpenAccessCode($db);
    $codePresent = $accessCode !== null && $accessCode !== '';

    $courses = $db->query("
        SELECT course_id, course_name, course_short, course_description, pre_work, open_access_optin
        FROM courses
        WHERE open_access_optin = 1
    ")->fetchAll(PDO::FETCH_ASSOC);

    $today = date('Y-m-d');
    $classesStmt = $db->prepare("
        SELECT start_date, start_time, end_time, enrolled, max_enroll, webinar_link, status
        FROM classes
        WHERE course_id = :cid
          AND status = 'Active'
          AND start_date >= :today
        ORDER BY start_date ASC
    ");

    $published = [];
    $skipped = [];
    $keepFilenames = [];

    foreach ($courses as $course) {
        if (!openAccessIsOptedIn($course['open_access_optin'])) {
            continue;
        }
        $slug = openAccessSlug($course['course_short'] ?? '');
        if ($slug === '') {
            $skipped[] = ['course_id' => $course['course_id'], 'reason' => 'empty course_short'];
            continue;
        }

        $classesStmt->execute([':cid' => $course['course_id'], ':today' => $today]);
        $upcoming = $classesStmt->fetchAll(PDO::FETCH_ASSOC);

        $contents = renderOpenAccessFile(
            (string) $accessCode,
            (string) ($course['course_name'] ?? ''),
            (string) ($course['course_description'] ?? ''),
            (string) ($course['pre_work'] ?? ''),
            $upcoming,
            $today
        );

        $filename = $slug . '.php';
        $target = $dir . $filename;
        $tmp = $target . '.tmp';
        if (file_put_contents($tmp, $contents) === false) {
            $skipped[] = ['course_id' => $course['course_id'], 'reason' => 'write failed'];
            @unlink($tmp);
            continue;
        }
        if (!rename($tmp, $target)) {
            @unlink($tmp);
            $skipped[] = ['course_id' => $course['course_id'], 'reason' => 'rename failed'];
            continue;
        }

        $published[] = $filename;
        $keepFilenames[$filename] = true;
    }

    $removed = removeStaleOpenAccessFiles($dir, $keepFilenames);

    return [
        'published' => $published,
        'skipped' => $skipped,
        'removed' => $removed,
        'dir' => $dir,
        'code_present' => $codePresent,
    ];
}

/**
 * Remove generated .php files in the publish dir that no longer belong to an
 * opted-in course. Reserved filenames (index.php, .htaccess) are preserved.
 *
 * @param array<string, true> $keep Filenames (basename only) to retain.
 * @return list<string>
 */
function removeStaleOpenAccessFiles(string $dir, array $keep): array
{
    $reserved = ['index.php' => true, '.htaccess' => true, 'web.config' => true];
    $removed = [];
    foreach (glob(rtrim($dir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '*.php') ?: [] as $path) {
        $name = basename($path);
        if (isset($reserved[$name])) {
            continue;
        }
        if (isset($keep[$name])) {
            continue;
        }
        if (@unlink($path)) {
            $removed[] = $name;
        }
    }
    return $removed;
}

/**
 * Render the body of one generated .php file. Embeds the access code, course
 * copy, and a snapshot of upcoming classes — no runtime DB dependency.
 *
 * @param list<array<string, mixed>> $upcoming
 */
function renderOpenAccessFile(
    string $accessCode,
    string $courseName,
    string $description,
    string $preWork,
    array $upcoming,
    string $todayDate
): string {
    $codeLiteral = "'" . addslashes($accessCode) . "'";
    $title = htmlspecialchars($courseName, ENT_QUOTES, 'UTF-8');
    $descHtml = nl2br(htmlspecialchars($description, ENT_QUOTES, 'UTF-8'));
    $preWorkHtml = '';
    if ($preWork !== '') {
        $preWorkUrl = htmlspecialchars($preWork, ENT_QUOTES, 'UTF-8');
        $preWorkHtml = '<div class="my-3"><a class="btn btn-lg btn-secondary" href="'
            . $preWorkUrl . '" target="_blank" rel="noopener">Pre-work Link</a></div>';
    }

    $offerings = renderOpenAccessOfferings($upcoming, $todayDate);

    $body = '<h1>' . $title . '</h1>' . PHP_EOL
        . '<p>' . $descHtml . '</p>' . PHP_EOL
        . $preWorkHtml . PHP_EOL
        . $offerings;

    $bodyLiteral = var_export($body, true);
    $titleLiteral = var_export($courseName, true);

    return <<<PHP
<?php

// Auto-generated by includes/open_access_publish_service.php — do not edit.

\$code = isset(\$_GET['accesscode']) ? (string) \$_GET['accesscode'] : '';
if (!hash_equals({$codeLiteral}, \$code)) {
    http_response_code(403);
    die('Sorry, you do not have access.');
}
\$title = {$titleLiteral};
\$body  = {$bodyLiteral};
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Permissions-Policy: geolocation=(), microphone=(), camera=()');
header("Content-Security-Policy: default-src 'none'; script-src 'unsafe-inline' https://cdn.jsdelivr.net https://www2.gov.bc.ca; style-src 'unsafe-inline' https://cdn.jsdelivr.net; img-src 'self' data: https:; connect-src https://spt.apps.gov.bc.ca; frame-ancestors 'none'; base-uri 'none'; form-action 'none'");
if (!empty(\$_SERVER['HTTPS']) && \$_SERVER['HTTPS'] !== 'off') {
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= htmlspecialchars(\$title) ?></title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH" crossorigin="anonymous">
</head>
<body>
<header class="mb-3 p-5" style="background-color: #0b3642">
<div class="container">
    <div class="row justify-content-md-center">
        <div class="col-md-8">
            <h1 style="color:white">Open Access</h1>
        </div>
    </div>
</div>
</header>
<div class="container">
    <div class="row justify-content-md-center">
        <div class="col-md-8">
<?= \$body ?>
        </div>
    </div>
</div>
<div class="container">
    <div class="row justify-content-md-center">
        <div class="col-md-8">
            <div><?= htmlspecialchars(\$title) ?></div>
            <div>Brought to you by PSA Corporate Learning Branch</div>
        </div>
    </div>
</div>
<script>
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
PHP;
}

/**
 * Render the "Upcoming offerings" table (or no-offerings alert) for an
 * opted-in course. Matches the legacy table structure and the "available on
 * the day" gate for webinar join links.
 *
 * @param list<array<string, mixed>> $upcoming
 */
function renderOpenAccessOfferings(array $upcoming, string $today): string
{
    if (empty($upcoming)) {
        return "<div class='alert alert-warning'>No upcoming offerings.</div>";
    }

    $rows = '';
    foreach ($upcoming as $class) {
        $startDate = (string) ($class['start_date'] ?? '');
        if ($startDate === '') {
            continue;
        }
        try {
            $formattedDate = (new DateTimeImmutable($startDate))->format('l, M j Y');
        } catch (Exception $e) {
            $formattedDate = htmlspecialchars($startDate, ENT_QUOTES, 'UTF-8');
        }
        $startTime = htmlspecialchars((string) ($class['start_time'] ?? ''), ENT_QUOTES, 'UTF-8');
        $endTime = htmlspecialchars((string) ($class['end_time'] ?? ''), ENT_QUOTES, 'UTF-8');
        $timeCell = $startTime !== '' && $endTime !== '' ? $startTime . ' - ' . $endTime : '';
        $enrolled = (int) ($class['enrolled'] ?? 0);
        $maxEnroll = (int) ($class['max_enroll'] ?? 0);
        $webinarLink = (string) ($class['webinar_link'] ?? '');

        if ($startDate === $today && $webinarLink !== '') {
            $help = '';
            if (str_contains($webinarLink, 'teams.microsoft.com')) {
                $help = ' <a href="https://aka.ms/JoinTeamsMeeting?omkt=en-US" target="_blank" rel="noopener">Need help?</a>';
            }
            $webinarCell = '<a class="btn btn-primary" href="'
                . htmlspecialchars($webinarLink, ENT_QUOTES, 'UTF-8')
                . '" target="_blank" rel="noopener">Join</a>' . $help;
        } else {
            $webinarCell = '<span class="text-muted">Available on the day</span>';
        }

        $rows .= '<tr>'
            . '<td>' . $formattedDate . '</td>'
            . '<td>' . $timeCell . '</td>'
            . '<td>' . $enrolled . '/' . $maxEnroll . '</td>'
            . '<td>' . $webinarCell . '</td>'
            . '</tr>';
    }

    if ($rows === '') {
        return "<div class='alert alert-warning'>No upcoming offerings.</div>";
    }

    return "<table class='table table-bordered table-striped'>"
        . '<thead><tr>'
        . '<th>Date</th><th>Time</th><th>Enrolment</th><th>Webinar Link</th>'
        . '</tr></thead><tbody>'
        . $rows
        . '</tbody></table>';
}
