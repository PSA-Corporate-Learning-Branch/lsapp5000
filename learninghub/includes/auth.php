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

// Resolve the path to the main LSApp includes/ directory.
// In dev, the sub-app sits inside the main app, so the default works.
// In production the sub-app may live elsewhere on disk — override via:
//   - environment variable LSAPP_INCLUDES_DIR, or
//   - define('LSAPP_INCLUDES_DIR', '...') in learninghub/config.local.php
if (!defined('LSAPP_INCLUDES_DIR')) {
    $hubLocalConfig = dirname(__DIR__) . '/config.local.php';
    if (file_exists($hubLocalConfig)) {
        require_once $hubLocalConfig;
    }
    if (!defined('LSAPP_INCLUDES_DIR')) {
        $envIncludes = getenv('LSAPP_INCLUDES_DIR');
        define('LSAPP_INCLUDES_DIR', ($envIncludes !== false && $envIncludes !== '')
            ? rtrim($envIncludes, "/\\")
            : dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes');
    }
}

// Delegate core auth, sessions, CSRF, and security headers to the main app
require_once LSAPP_INCLUDES_DIR . '/auth.php';

/**
 * Get the current IDIR username (delegates to main auth).
 */
function hubGetCurrentUser(): ?string
{
    return getAuthenticatedUser() ?: null;
}

/**
 * Check if the current user is an LSApp admin (role_level >= 1).
 */
function hubIsAdmin(): bool
{
    return isAdmin();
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
 * Generate a CSRF token (delegates to main auth).
 */
function hubCSRFToken(): string
{
    return generateCSRFToken();
}

/**
 * Get CSRF hidden input field HTML.
 */
function hubCSRFField(): string
{
    return csrfField();
}

/**
 * Verify CSRF token on POST requests.
 */
function hubRequireCSRF(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return;
    }
    requireCSRFToken();
}
