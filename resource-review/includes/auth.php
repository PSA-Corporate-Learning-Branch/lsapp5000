<?php

/**
 * Resource Review Authentication
 *
 * Delegates to the main app auth system for all authentication and RBAC.
 * Provides review-specific wrapper functions for backward compatibility.
 */

require_once __DIR__ . '/../../includes/auth.php';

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
