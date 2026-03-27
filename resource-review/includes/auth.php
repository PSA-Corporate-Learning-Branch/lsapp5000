<?php

/**
 * Resource Review Authentication
 *
 * Uses the same IDIR REMOTE_USER mechanism as the main app.
 * Any authenticated user can create/view their own reviews.
 * Super users can view/edit all reviews.
 */

$sessionSecure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $sessionSecure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/db_connection.php';

if (!headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: geolocation=(), microphone=(), camera=()');
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data: https:; font-src 'self' data:; connect-src 'self'; frame-ancestors 'self'; base-uri 'self'; form-action 'self'");
}

/**
 * Get the current IDIR username from REMOTE_USER (stripped of domain prefix).
 */
function reviewGetCurrentUser(): ?string
{
    $remoteUser = $_SERVER['REMOTE_USER'] ?? null;

    if (!$remoteUser && (defined('TEST_MODE') || php_sapi_name() === 'cli-server')) {
        $remoteUser = $_SERVER['PHP_AUTH_USER'] ?? null;
    }

    if (!$remoteUser && isset($_SESSION['dev_remote_user'])) {
        $remoteUser = $_SESSION['dev_remote_user'];
    }

    if (!$remoteUser) {
        return null;
    }

    // Strip IDIR\ prefix
    if (stripos($remoteUser, 'IDIR\\') === 0) {
        return strtolower(substr($remoteUser, 5));
    }

    return strtolower($remoteUser);
}

/**
 * Check if the current user is a super user (Super in people table).
 */
function reviewIsAdmin(): bool
{
    if (isset($_SESSION['review_is_admin'])) {
        return $_SESSION['review_is_admin'];
    }

    global $db;
    $user = reviewGetCurrentUser();
    if (!$user) {
        return false;
    }

    $stmt = $db->prepare("SELECT Super FROM people WHERE LOWER(IDIR) = ?");
    $stmt->execute([$user]);
    $row = $stmt->fetch();
    $isAdmin = $row && (int)$row['Super'] === 1;

    $_SESSION['review_is_admin'] = $isAdmin;
    return $isAdmin;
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
 * Owners and admins can edit.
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
 * Generate a CSRF token.
 */
function reviewCSRFToken(): string
{
    if (empty($_SESSION['review_csrf_token'])) {
        $_SESSION['review_csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['review_csrf_token'];
}

/**
 * Return a hidden CSRF field for forms.
 */
function reviewCSRFField(): string
{
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(reviewCSRFToken()) . '">';
}

/**
 * Verify the CSRF token from POST data. Exits on failure.
 */
function reviewRequireCSRF(): void
{
    $token = $_POST['csrf_token'] ?? '';
    if (!hash_equals(reviewCSRFToken(), $token)) {
        http_response_code(403);
        echo '<h1>403 Forbidden</h1><p>Invalid or missing CSRF token.</p>';
        exit;
    }
}
