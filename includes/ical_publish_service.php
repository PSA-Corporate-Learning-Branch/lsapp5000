<?php

/**
 * Calendar feed publisher.
 *
 * Rebuilds a single self-contained artifact (feed-data.json) from the live
 * `calendar_tokens` table and the current class data, and writes it atomically
 * to ICAL_PUBLISH_DIR. The public endpoint (`ical/feed.php`) reads ONLY this
 * file — it never touches the database — so the unauthenticated NonSSO host
 * needs read-only access to one inert file and nothing else.
 *
 * Because the artifact is rebuilt wholesale every run, there is nothing to
 * prune: revoked / expired / departed-person tokens and unsubscribed scopes
 * simply stop being written. Invoke on a schedule (freshness) and on token
 * create/revoke (immediacy).
 *
 * Artifact shape:
 *   {
 *     "generated_at": "YYYY-MM-DD HH:MM:SS",
 *     "tokens": { "<sha256(token)>": { "scope": "<scope>", "expires": "<dt|null>" } },
 *     "bodies": { "<scope>": "<ics text>" }
 *   }
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/calendar_token_service.php';
require_once __DIR__ . '/ical_service.php';

/**
 * Rebuild and atomically publish the calendar feed artifact.
 *
 * @param string|null $dirOverride Optional publish dir override (tests).
 * @return array{path:string, dir:string, token_count:int, scope_count:int}
 */
function publishCalendarFeeds(PDO $db, ?string $dirOverride = null): array
{
    $dir = $dirOverride ?? ICAL_PUBLISH_DIR;
    if (!str_ends_with($dir, DIRECTORY_SEPARATOR)) {
        $dir .= DIRECTORY_SEPARATOR;
    }
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        throw new RuntimeException("iCal publish directory could not be created: {$dir}");
    }

    // In-event links point at the intranet app. Derived from config (CLI-safe);
    // empty when unconfigured (dev), which just omits the host from links.
    // appOrigin() ignores any path in APP_PUBLIC_URL, so the base path is added
    // exactly once (issue #248).
    $linkBase = (defined('APP_PUBLIC_URL') && APP_PUBLIC_URL !== '')
        ? appOrigin() . APP_BASE_PATH
        : '';

    $tokenMap = [];
    $scopes = [];
    foreach (calendarTokensForPublish($db) as $tok) {
        $tokenMap[$tok['token_hash']] = [
            'scope' => $tok['scope'],
            'expires' => $tok['expires_at'],
        ];
        $scopes[$tok['scope']] = true;
    }

    $bodies = [];
    foreach (array_keys($scopes) as $scope) {
        $bodies[$scope] = buildClassesIcal($db, $scope, $linkBase);
    }

    $artifact = [
        'generated_at' => $db->query("SELECT datetime('now', 'localtime')")->fetchColumn(),
        // Cast to object so empty maps serialize as {} rather than [].
        'tokens' => (object) $tokenMap,
        'bodies' => (object) $bodies,
    ];

    $json = json_encode($artifact, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($json === false) {
        throw new RuntimeException('Failed to encode iCal feed artifact: ' . json_last_error_msg());
    }

    $target = $dir . 'feed-data.json';
    $tmp = $target . '.tmp';
    if (file_put_contents($tmp, $json) === false || !rename($tmp, $target)) {
        @unlink($tmp);
        throw new RuntimeException("Failed to write iCal feed artifact: {$target}");
    }

    return [
        'path' => $target,
        'dir' => $dir,
        'token_count' => count($tokenMap),
        'scope_count' => count($bodies),
    ];
}
