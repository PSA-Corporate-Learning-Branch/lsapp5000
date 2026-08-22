<?php

/**
 * LearningHUB Partner Authentication
 *
 * Partners authenticate via IDIR (same REMOTE_USER mechanism). Authorization is
 * checked against partner_contacts, but note the join runs THROUGH the people
 * table: hubGetUserPartners() and hubCanManagePartner() both match on
 * partner_contacts.person_id, so a contact row whose person_id is NULL grants
 * nothing at all, whatever its idir column says (#453).
 *
 * Access model:
 * - A user is authorized for a partner if a partner_contacts row for that
 *   partner resolves to their people row via person_id
 * - LSApp ADMINS (role_level >= 1) can access any partner dashboard. This said
 *   "super users" for a long time while hubIsAdmin() called isAdmin(); the code
 *   is the intended behaviour — admins manage partners — and the comment was
 *   simply wrong.
 * - Unauthenticated users can access the new partner request form
 */

function hubResolveLsappIncludesDir(): string
{
    $hubLocalConfig = dirname(__DIR__) . '/config.local.php';
    if (file_exists($hubLocalConfig)) {
        require_once $hubLocalConfig;
    }

    if (defined('LSAPP_INCLUDES_DIR')) {
        return rtrim(LSAPP_INCLUDES_DIR, "/\\");
    }

    $envIncludes = getenv('LSAPP_INCLUDES_DIR');
    if ($envIncludes !== false && $envIncludes !== '') {
        return rtrim($envIncludes, "/\\");
    }

    $candidates = [];

    // Dev/default: learninghub/ lives inside the main app repo.
    $candidates[] = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes';

    // Production: learninghub/ may live beside the main app directory.
    $wwwRoot = dirname(dirname(__DIR__));
    foreach (glob($wwwRoot . DIRECTORY_SEPARATOR . '*' . DIRECTORY_SEPARATOR . 'includes', GLOB_ONLYDIR) ?: [] as $candidate) {
        $parentDir = basename(dirname($candidate));
        if ($parentDir === 'learninghub') {
            continue;
        }
        $candidates[] = $candidate;
    }

    // Prefer sibling directories that look like LSApp deployments.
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
//   - define('LSAPP_INCLUDES_DIR', '...') in learninghub/config.local.php
if (!defined('LSAPP_INCLUDES_DIR')) {
    define('LSAPP_INCLUDES_DIR', hubResolveLsappIncludesDir());
}

// Delegate core auth, sessions, CSRF, and security headers to the main app
require_once LSAPP_INCLUDES_DIR . '/auth.php';

function hubIncludesDir(): string
{
    return LSAPP_INCLUDES_DIR;
}

/**
 * Get the IDIR from the server environment (REMOTE_USER).
 * Returns the IDIR if the web server authenticated the user, null otherwise.
 * Does NOT require the user to exist in the people table.
 */
function hubGetAuthenticatedIdir(): ?string
{
    return getAuthenticatedUser() ?: null;
}

/**
 * Check if the current user is an LSApp admin (role_level >= 1).
 *
 * Named for what it does. The file header used to describe this as a super-user
 * override, which it never was.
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
    $idir = hubGetAuthenticatedIdir();
    if (!$idir) {
        return [];
    }

    $stmt = $db->prepare("
        SELECT p.*
        FROM partners p
        INNER JOIN partner_contacts pc ON p.id = pc.partner_id
        INNER JOIN people pe ON pe.id = pc.person_id
        WHERE pe.idir = :idir COLLATE NOCASE AND pc.retired_at IS NULL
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
    $idir = hubGetAuthenticatedIdir();
    if (!$idir) {
        return false;
    }

    $stmt = $db->prepare("
        SELECT COUNT(*) FROM partner_contacts pc
        INNER JOIN people pe ON pe.id = pc.person_id
        WHERE pc.partner_id = :partner_id AND pe.idir = :idir COLLATE NOCASE AND pc.retired_at IS NULL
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
    // Identity resolves from `people` — partner_contacts is an edge table since
    // #453 phase 3b and no longer carries name/email/title/idir.
    require_once LSAPP_INCLUDES_DIR . '/partner_service.php';
    return partnerContactsForDisplay($db, $partnerId);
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
        SELECT c.course_id, c.course_name, c.course_short, c.status, c.platform, c.elm_course_id,
               c.hub_published, c.course_name_slug, dm.name AS method, c.course_description,
               c.registration_link, a.name AS audience, t.name AS topic, c.keywords,
               c.hub_expires_at, c.hub_persistent, c.hub_persist_message
        FROM courses c
        LEFT JOIN delivery_methods dm ON dm.id = c.delivery_method_id
        LEFT JOIN audiences a ON a.id = c.audience_id
        LEFT JOIN topics t ON t.id = c.topic_id
        WHERE c.learninghub_partner_id = :partner_id
        ORDER BY c.status, c.course_name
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
        $status = $course['status'] ?? 'Active';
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
