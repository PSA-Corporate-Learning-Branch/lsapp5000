<?php

/**
 * Flash Message Helpers
 *
 * Provides a unified flash message system for POST-Redirect-GET workflows.
 * Replaces the per-page session key patterns (course_flash, sq_flash,
 * oa_flash_message, li_flash_message, etc.) with a single API.
 *
 * Usage:
 *   setFlash('Record saved.', 'success');
 *   redirectWithFlash('/page.php', 'Record saved.', 'success');
 *   $flash = getFlash(); // returns ['message' => '...', 'type' => '...'] or null
 */

/**
 * Store a flash message in the session.
 */
function setFlash(string $message, string $type = 'info'): void
{
    $_SESSION['_flash'] = ['message' => $message, 'type' => $type];
}

/**
 * Retrieve and clear the flash message from the session.
 *
 * @return array{message: string, type: string}|null
 */
function getFlash(): ?array
{
    if (!isset($_SESSION['_flash'])) {
        return null;
    }
    $flash = $_SESSION['_flash'];
    unset($_SESSION['_flash']);
    return $flash;
}

/**
 * Send a redirect and exit.
 *
 * Prefer this over a bare header('Location: ...') so the target is observable in
 * tests: the page harness renders under the CLI SAPI, where header() discards the
 * header string and headers_list() is always empty, so a redirect target is
 * otherwise unrecoverable (#489). Recording it costs one global assignment on a
 * request that ends on the very next line.
 *
 * @return never
 */
function redirectTo(string $url, int $status = 302): never
{
    $GLOBALS['__lsapp_redirect'] = $url;
    header('Location: ' . $url, true, $status);
    exit;
}

/**
 * Set a flash message, send a redirect, and exit.
 *
 * Combines setFlash() + redirectTo() into one call.
 * Use this in POST handlers that follow the PRG pattern.
 *
 * @return never
 */
function redirectWithFlash(string $url, string $message, string $type = 'info'): never
{
    setFlash($message, $type);
    redirectTo($url);
}
