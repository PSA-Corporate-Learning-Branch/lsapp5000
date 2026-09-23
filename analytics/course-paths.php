<?php

/**
 * Attribution rule mutations (#424): add or remove a manual course_paths rule.
 *
 * Thin dispatcher: admin + CSRF, validate, call the service, flash + redirect
 * back to where the form lived (the course's Front-end Stats tab or the
 * attribution page). POST only.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/analytics_db.php';

requireAuth(1);

$base = APP_BASE_PATH;

/**
 * Only send people back to a relative page inside this app.
 */
$safeReturn = function (string $return) use ($base): string {
    $return = ltrim(trim($return), '/');
    if ($return === '' || !preg_match('#^[a-z0-9_\-/]+\.php(\?[^\s<>"\'\\\\]*)?$#i', $return) || str_contains($return, '..')) {
        return $base . '/analytics/attribution.php';
    }
    return $base . '/' . $return;
};

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . $base . '/analytics/attribution.php');
    exit;
}
requireCSRFToken();

$action = (string)($_POST['action'] ?? '');
$return = $safeReturn((string)($_POST['return'] ?? ''));
$aDb = getAnalyticsDb();
$user = getCurrentUser();
$userId = isset($user['id']) ? (int)$user['id'] : null;

if ($action === 'add') {
    $courseId = trim((string)($_POST['course_id'] ?? ''));
    $host = trim((string)($_POST['host'] ?? ''));
    $prefix = trim((string)($_POST['prefix'] ?? ''));

    $exists = $db->prepare("SELECT 1 FROM courses WHERE course_id = ?");
    $exists->execute([$courseId]);
    if (!$exists->fetchColumn()) {
        redirectWithFlash($return, 'Choose a course first.', 'danger');
    }
    $hosts = analyticsOwnHosts();
    if (!in_array(strtolower($host), $hosts, true)) {
        redirectWithFlash($return, 'That host is not one we log.', 'danger');
    }
    $result = analyticsAddCoursePath($aDb, $courseId, $host, $prefix, $userId, (string)($_POST['match_type'] ?? 'prefix'));
    redirectWithFlash($return, $result['message'], $result['type']);
}

if ($action === 'delete') {
    $id = validateInt($_POST['id'] ?? '', 1);
    if ($id === null) {
        redirectWithFlash($return, 'Rule not found.', 'warning');
    }
    $sel = $aDb->prepare("SELECT origin FROM course_paths WHERE id = ?");
    $sel->execute([$id]);
    $origin = $sel->fetchColumn();
    if ($origin === false) {
        redirectWithFlash($return, 'Rule not found.', 'warning');
    }
    if ($origin !== 'manual') {
        redirectWithFlash($return, 'Auto rules come from the course record and refresh on every ingest — change the course instead.', 'warning');
    }
    $result = analyticsDeleteCoursePath($aDb, $id);
    redirectWithFlash($return, $result['message'], $result['type']);
}

redirectWithFlash($return, 'Unknown action.', 'danger');
