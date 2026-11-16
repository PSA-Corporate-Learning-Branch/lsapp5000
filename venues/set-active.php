<?php

/**
 * Deactivate or reactivate a venue (POST only). Posted from the Deactivate /
 * Reactivate button on venues/view.php.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/venue_service.php';

requireAuth(1);

$base = APP_BASE_PATH;
$venueId = (int)($_POST['id'] ?? $_GET['id'] ?? 0);
$viewUrl = $venueId > 0 ? $base . '/venues/view.php?id=' . $venueId : $base . '/venues/';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirectTo($viewUrl);
}

requireCSRFToken();

if (getVenue($db, $venueId) === null) {
    redirectWithFlash($base . '/venues/', 'Venue not found.', 'warning');
}

$result = setVenueActive($db, $venueId, ($_POST['active'] ?? '') === '1');
redirectWithFlash($viewUrl, $result['message'], $result['type']);
