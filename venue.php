<?php

// Legacy URL shim (#564): the venue detail page moved to venues/view.php.
// Auth is enforced by the destination.
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/venue_service.php';
header('Location: ' . venueLegacyRedirectUrl(APP_BASE_PATH, 'venue.php', $_GET));
exit;
