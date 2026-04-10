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
 * Set a flash message, send a redirect, and exit.
 *
 * Combines setFlash() + header(Location) + exit into one call.
 * Use this in POST handlers that follow the PRG pattern.
 *
 * @return never
 */
function redirectWithFlash(string $url, string $message, string $type = 'info'): never
{
    setFlash($message, $type);
    header('Location: ' . $url);
    exit;
}
