<?php

/*
 * =============================================================================
 * TEST-SITE BANNER DISMISS  —  TEMPORARY, REMOVE BEFORE GO-LIVE
 * -----------------------------------------------------------------------------
 * Persists dismissal of the site-wide test-data banner in a cookie so it stays
 * hidden across page loads and refreshes. htmx removes the banner in place (it
 * gets an empty body and swaps it out); the plain form-POST fallback sets the
 * cookie and returns to the page the tester was on.
 *
 * TO REMOVE BEFORE GO-LIVE: delete this file, includes/test_site_banner.php,
 * and the single include line in includes/header.php (grep for 'test_site_banner').
 * =============================================================================
 */

require_once __DIR__ . '/includes/auth.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();

    setcookie('tsb_dismissed', '1', [
        'expires'  => time() + 60 * 60 * 24 * 90, // 90 days
        'path'     => '/',
        'secure'   => !empty($_SERVER['HTTPS']),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    // htmx path: empty 200 body so hx-swap="outerHTML" removes the banner.
    if (!empty($_SERVER['HTTP_HX_REQUEST'])) {
        http_response_code(200);
        exit;
    }
}

// No-JS fallback: return to the previous page (same-host only, guard against
// open redirect), or the dashboard if there is no usable referer.
$base = defined('APP_BASE_PATH') ? APP_BASE_PATH : '';
$back = $_SERVER['HTTP_REFERER'] ?? '';
// HTTP_HOST may carry a port (e.g. localhost:8383); parse_url's host does not,
// so compare on the bare hostname to keep the same-host redirect guard working.
$host = strtok($_SERVER['HTTP_HOST'] ?? '', ':');
if ($back === '' || parse_url($back, PHP_URL_HOST) !== $host) {
    $back = $base . '/';
}
header('Location: ' . $back);
exit;
