<?php

require __DIR__ . '/bootstrap.php';
/** @var string $repo Path supplied by the demo bootstrap. */
$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
if ($path === '/deck' || $path === '/deck/') {
    header('Content-Type: text/html; charset=utf-8');
    readfile(dirname(__DIR__) . '/analytics-leadership.html');
    return;
}
// Permit rule edits in the isolated sample database; the real dispatcher
// still enforces admin access and CSRF validation.
$ruleEdit = $path === '/lsapp/analytics/course-paths.php' && $_SERVER['REQUEST_METHOD'] === 'POST';
if ($_SERVER['REQUEST_METHOD'] !== 'GET' && !$ruleEdit) {
    http_response_code(405);
    exit('This local demo supports browsing and analytics rule edits.');
}
if (in_array($path, ['/okri-alignment.md', '/site-keys-explained.md', '/deck/okri-alignment.md', '/deck/site-keys-explained.md'], true)) {
    header('Content-Type: text/plain; charset=utf-8');
    readfile(dirname(__DIR__) . '/' . basename($path));
    return;
}
// Serve the deck's local images with or without a trailing slash on /deck.
if (preg_match('#^/(?:deck/)?screenshots/(beacon|course-pages-ministries|course-stats|overview)\.png$#', $path, $match)) {
    header('Content-Type: image/png');
    readfile(dirname(__DIR__) . '/screenshots/' . $match[1] . '.png');
    return;
}
if (str_starts_with($path, '/lsapp/assets/')) {
    $file = realpath($repo . substr($path, strlen('/lsapp')));
    if ($file && str_starts_with($file, realpath($repo . '/assets') . '/') && is_file($file)) {
        $ext = pathinfo($file, PATHINFO_EXTENSION);
        header('Content-Type: ' . (['css' => 'text/css','js' => 'application/javascript','woff2' => 'font/woff2','woff' => 'font/woff','svg' => 'image/svg+xml','png' => 'image/png','ico' => 'image/x-icon'][$ext] ?? 'application/octet-stream'));
        readfile($file);
        return;
    }
    http_response_code(404);
    return;
}
if ($path === '/' || $path === '/lsapp/') {
    header('Location: /lsapp/analytics/');
    return;
}
$relative = ltrim(substr($path, strlen('/lsapp/')), '/');
if ($relative === 'analytics/' || $relative === 'analytics') {
    $relative = 'analytics/index.php';
}
$allowed = ['course.php','analytics/index.php','analytics/pages.php','analytics/ministries.php','analytics/unattributed.php','analytics/attribution.php','analytics/beacon.php','analytics/course-paths.php'];
if (!str_starts_with($path, '/lsapp/') || !in_array($relative, $allowed, true)) {
    http_response_code(404);
    exit('Not part of this recording demo.');
}
$_SERVER['REMOTE_USER'] = 'IDIR\\DEMO';
$_SERVER['SCRIPT_NAME'] = '/lsapp/' . $relative;
$_SERVER['PHP_SELF'] = '/lsapp/' . $relative;
$_SERVER['SCRIPT_FILENAME'] = $repo . '/' . $relative;
chdir($repo);
ob_start();
require $repo . '/' . $relative;
$html = ob_get_clean();
$html = str_replace('</body>', '<div style="position:fixed;bottom:12px;right:20px;background:#fff2cc;color:#4e3a00;padding:8px 16px;border:1px solid #ad8b38;z-index:9999;font:600 13px system-ui">DEMO: fictional courses and traffic</div></body>', $html);
echo $html;
