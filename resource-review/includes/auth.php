<?php

/**
 * Resource Review Authentication
 *
 * Delegates to the main app auth system for all authentication and RBAC.
 * Provides review-specific wrapper functions for backward compatibility.
 */

// Resolve the path to the main LSApp includes/ directory.
// In dev, the sub-app sits inside the main app, so the default works.
// In production the sub-app may live elsewhere on disk — override via:
//   - environment variable LSAPP_INCLUDES_DIR, or
//   - define('LSAPP_INCLUDES_DIR', '...') in resource-review/config.local.php
if (!defined('LSAPP_INCLUDES_DIR')) {
    $rrLocalConfig = dirname(__DIR__) . '/config.local.php';
    if (file_exists($rrLocalConfig)) {
        require_once $rrLocalConfig;
    }
    if (!defined('LSAPP_INCLUDES_DIR')) {
        $envIncludes = getenv('LSAPP_INCLUDES_DIR');
        define('LSAPP_INCLUDES_DIR', ($envIncludes !== false && $envIncludes !== '')
            ? rtrim($envIncludes, "/\\")
            : dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes');
    }
}

require_once LSAPP_INCLUDES_DIR . '/auth.php';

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
