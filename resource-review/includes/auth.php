<?php

/**
 * Resource Review Authentication
 *
 * Delegates to the main app auth system for all authentication and RBAC.
 * Provides review-specific wrapper functions for backward compatibility.
 */

function reviewResolveLsappIncludesDir(): string
{
    $rrLocalConfig = dirname(__DIR__) . '/config.local.php';
    if (file_exists($rrLocalConfig)) {
        require_once $rrLocalConfig;
    }

    if (defined('LSAPP_INCLUDES_DIR')) {
        return rtrim(LSAPP_INCLUDES_DIR, "/\\");
    }

    $envIncludes = getenv('LSAPP_INCLUDES_DIR');
    if ($envIncludes !== false && $envIncludes !== '') {
        return rtrim($envIncludes, "/\\");
    }

    $candidates = [];
    $candidates[] = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes';

    $wwwRoot = dirname(dirname(__DIR__));
    foreach (glob($wwwRoot . DIRECTORY_SEPARATOR . '*' . DIRECTORY_SEPARATOR . 'includes', GLOB_ONLYDIR) ?: [] as $candidate) {
        $parentDir = basename(dirname($candidate));
        if ($parentDir === 'resource-review') {
            continue;
        }
        $candidates[] = $candidate;
    }

    usort($candidates, static function (string $left, string $right): int {
        $leftBase = strtolower(basename(dirname($left)));
        $rightBase = strtolower(basename(dirname($right)));
        $leftScore = str_starts_with($leftBase, 'lsapp') ? 0 : 1;
        $rightScore = str_starts_with($rightBase, 'lsapp') ? 0 : 1;
        return $leftScore <=> $rightScore ?: strcmp($left, $right);
    });

    foreach (array_unique($candidates) as $candidate) {
        if (is_file($candidate . DIRECTORY_SEPARATOR . 'auth.php')
            && is_file($candidate . DIRECTORY_SEPARATOR . 'config.php')) {
            return $candidate;
        }
    }

    return dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes';
}

// Resolve the path to the main LSApp includes/ directory.
// In dev, the sub-app sits inside the main app, so the default works.
// In production the sub-app may live elsewhere on disk — override via:
//   - environment variable LSAPP_INCLUDES_DIR, or
//   - define('LSAPP_INCLUDES_DIR', '...') in resource-review/config.local.php
if (!defined('LSAPP_INCLUDES_DIR')) {
    define('LSAPP_INCLUDES_DIR', reviewResolveLsappIncludesDir());
}

require_once LSAPP_INCLUDES_DIR . '/auth.php';

function reviewIncludesDir(): string
{
    return LSAPP_INCLUDES_DIR;
}

/**
 * Get the current IDIR username (delegates to main auth).
 */
function reviewGetCurrentUser(): ?string
{
    return getAuthenticatedUser() ?: null;
}

/**
 * Check if the current user is an admin (role_level >= 1).
 */
function reviewIsAdmin(): bool
{
    return isAdmin();
}

/**
 * Check if the current user is a super user (role_level >= 2).
 */
function reviewIsSuper(): bool
{
    return isSuperUser();
}

/**
 * Require that a user is authenticated. Sends 403 if not.
 */
function reviewRequireAuth(): void
{
    $user = reviewGetCurrentUser();
    if (!$user) {
        http_response_code(403);
        echo '<h1>403 Forbidden</h1><p>You must be authenticated to access this page.</p>';
        exit;
    }
}

/**
 * Check if the current user can edit a specific review.
 */
function reviewCanEdit(string $createdBy): bool
{
    $user = reviewGetCurrentUser();
    if (!$user) {
        return false;
    }
    if (strtolower($createdBy) === $user) {
        return true;
    }
    return reviewIsAdmin();
}

/**
 * Generate a CSRF token (delegates to main auth).
 */
function reviewCSRFToken(): string
{
    return generateCSRFToken();
}

/**
 * Return a hidden CSRF field for forms.
 */
function reviewCSRFField(): string
{
    return csrfField();
}

/**
 * Verify the CSRF token from POST data.
 */
function reviewRequireCSRF(): void
{
    requireCSRFToken();
}
