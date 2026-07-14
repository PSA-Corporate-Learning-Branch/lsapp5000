<?php

/**
 * Public iCalendar subscription endpoint.
 *
 * Served from the unauthenticated (NonSSO) host — in production this directory
 * is exposed via a host junction (like /courses). Access is gated by a
 * per-user, revocable calendar token, NOT by IIS/IDIR auth.
 *
 * This endpoint is deliberately self-contained: it loads NO application code,
 * opens NO database, and writes nothing. It reads ONE pre-published artifact
 * (feed-data.json, produced by includes/ical_publish_service.php), looks up the
 * presented token, and streams the matching scope body. So the NonSSO app-pool
 * needs read access to a single directory and nothing else.
 *
 * Usage:  /ical/feed.php?t=<token>
 */

// Where the publisher writes feed-data.json. Set ICAL_PUBLISH_DIR in the NonSSO
// site's FastCGI environment; falls back to the app tree's storage for dev.
$publishDir = getenv('ICAL_PUBLISH_DIR');
if ($publishDir === false || $publishDir === '') {
    $publishDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'ical-publish';
}

// auth.php is not loaded here, so set the protective headers it would have set.
// A bearer-token URL must never send a Referer to anywhere.
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');

/**
 * Uniform "not found" for every failure mode — malformed / unknown / revoked /
 * expired / missing artifact. Never reveal which case it was.
 */
$notFound = static function (): void {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Not found.';
};

$token = isset($_GET['t']) && is_string($_GET['t']) ? $_GET['t'] : '';
if (preg_match('/^[0-9a-f]{64}$/', $token) !== 1) {
    $notFound();
    return;
}

$artifactPath = rtrim($publishDir, '/\\') . DIRECTORY_SEPARATOR . 'feed-data.json';
$raw = is_file($artifactPath) ? file_get_contents($artifactPath) : false;
$data = $raw !== false ? json_decode($raw, true) : null;
if (!is_array($data) || !isset($data['tokens']) || !isset($data['bodies'])) {
    $notFound();
    return;
}

$entry = $data['tokens'][hash('sha256', $token)] ?? null;
if (!is_array($entry)) {
    $notFound();
    return;
}

// Defence-in-depth expiry check (the publisher also omits expired tokens, but
// this catches a token that lapses between publishes).
//
// Expiries are written by the publisher with SQLite datetime('now','localtime'),
// which is Pacific because includes/config.php sets that timezone. This file
// loads no application code, so it never gets that call and would otherwise
// compare Pacific timestamps against the NonSSO host's php.ini timezone —
// refusing live tokens hours early on a host ahead of Pacific, and honouring
// expired ones on a host behind it. State the writer's timezone explicitly
// rather than inheriting the host's.
$expires = $entry['expires'] ?? null;
if ($expires !== null) {
    $now = new DateTimeImmutable('now', new DateTimeZone('America/Vancouver'));
    if ($expires <= $now->format('Y-m-d H:i:s')) {
        $notFound();
        return;
    }
}

$body = $data['bodies'][$entry['scope'] ?? ''] ?? null;
if (!is_string($body)) {
    $notFound();
    return;
}

header('Content-Type: text/calendar; charset=utf-8');
header('Cache-Control: public, max-age=900');
echo $body;
