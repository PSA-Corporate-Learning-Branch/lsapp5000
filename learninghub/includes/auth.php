<?php

/**
 * LearningHUB Partner Authentication
 *
 * Partners authenticate via IDIR (same REMOTE_USER mechanism) but authorization
 * is checked against the partner_contacts table rather than the people table.
 *
 * Access model:
 * - A user is authorized for a partner if their IDIR appears in partner_contacts for that partner
 * - LSApp super users can access any partner dashboard (admin override)
 * - Unauthenticated users can access the new partner request form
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
 * Get the current IDIR username from REMOTE_USER
 *
 * @return string|null The username without IDIR prefix, or null if not set
 */
function hubGetCurrentUser(): ?string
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

    // Strip IDIR\ prefix if present
    if (stripos($remoteUser, 'IDIR\\') === 0) {
        return substr($remoteUser, 5);
    }

    return $remoteUser;
}

/**
 * Check if the current user is an LSApp admin (exists in people table with Super=1)
 *
 * @return bool
 */
function hubIsAdmin(): bool
{
    global $db;
    $idir = hubGetCurrentUser();
    if (!$idir) {
        return false;
    }

    // Cache in session
    if (isset($_SESSION['hub_is_admin']) && $_SESSION['hub_user_idir'] === $idir) {
        return $_SESSION['hub_is_admin'];
    }

    try {
        $stmt = $db->prepare("SELECT Super FROM people WHERE IDIR = :idir LIMIT 1");
        $stmt->execute([':idir' => $idir]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        $isAdmin = $user && (int)$user['Super'] === 1;
    } catch (PDOException $e) {
        $isAdmin = false;
    }

    $_SESSION['hub_user_idir'] = $idir;
    $_SESSION['hub_is_admin'] = $isAdmin;
    return $isAdmin;
}

/**
 * Get all partners the current user is a contact for
 *
 * @return array List of partner records the user can manage
 */
function hubGetUserPartners(): array
{
    global $db;
    $idir = hubGetCurrentUser();
    if (!$idir) {
        return [];
    }

    $stmt = $db->prepare("
        SELECT p.*
        FROM partners p
        INNER JOIN partner_contacts pc ON p.id = pc.partner_id
        WHERE LOWER(pc.idir) = LOWER(:idir)
        ORDER BY p.name
    ");
    $stmt->execute([':idir' => $idir]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Check if the current user can manage a specific partner
 *
 * @param int $partnerId The partner ID to check
 * @return bool True if user is a contact for this partner or is an admin
 */
function hubCanManagePartner(int $partnerId): bool
{
    if (hubIsAdmin()) {
        return true;
    }

    global $db;
    $idir = hubGetCurrentUser();
    if (!$idir) {
        return false;
    }

    $stmt = $db->prepare("
        SELECT COUNT(*) FROM partner_contacts
        WHERE partner_id = :partner_id AND LOWER(idir) = LOWER(:idir)
    ");
    $stmt->execute([':partner_id' => $partnerId, ':idir' => $idir]);
    return (int)$stmt->fetchColumn() > 0;
}

/**
 * Get a partner by ID
 *
 * @param int $partnerId
 * @return array|false Partner record or false if not found
 */
function hubGetPartner(int $partnerId): array|false
{
    global $db;
    $stmt = $db->prepare("SELECT * FROM partners WHERE id = :id");
    $stmt->execute([':id' => $partnerId]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

/**
 * Get contacts for a partner
 *
 * @param int $partnerId
 * @return array List of contact records
 */
function hubGetPartnerContacts(int $partnerId): array
{
    global $db;
    $stmt = $db->prepare("SELECT * FROM partner_contacts WHERE partner_id = :id ORDER BY name");
    $stmt->execute([':id' => $partnerId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Get courses for a partner
 *
 * @param int $partnerId
 * @return array Courses grouped by status
 */
function hubGetPartnerCourses(int $partnerId): array
{
    global $db;
    $stmt = $db->prepare("
        SELECT CourseID, CourseName, CourseShort, Status, Platform, ELMCourseID,
               HUBInclude, CourseNameSlug, Method, CourseDescription,
               RegistrationLink, Audience, Topics, Keywords,
               HubExpirationDate, HubIncludePersist, HubPersistMessage
        FROM courses
        WHERE LearningHubPartner = :partner_id
        ORDER BY Status, CourseName
    ");
    $stmt->execute([':partner_id' => $partnerId]);
    $all = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $grouped = [
        'Draft' => [],
        'Requested' => [],
        'Active' => [],
        'Inactive' => [],
    ];

    foreach ($all as $course) {
        $status = $course['Status'] ?? 'Active';
        if (isset($grouped[$status])) {
            $grouped[$status][] = $course;
        } else {
            $grouped['Inactive'][] = $course;
        }
    }

    return $grouped;
}

/**
 * Generate a CSRF token (reuses session token if present)
 *
 * @return string The CSRF token
 */
function hubCSRFToken(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * Get CSRF hidden input field HTML
 *
 * @return string HTML input element
 */
function hubCSRFField(): string
{
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(hubCSRFToken()) . '">';
}

/**
 * Verify CSRF token on POST requests
 *
 * @return void Dies with 403 if invalid
 */
function hubRequireCSRF(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return;
    }

    $token = $_POST['csrf_token'] ?? '';
    if (empty($token) || empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $token)) {
        http_response_code(403);
        die('Invalid security token. Please go back and try again.');
    }
}
