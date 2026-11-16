<?php

// Legacy URL shim (#564): the venue browse page moved into the venues/ sub-app.
// Filters in the query string carry over. Auth is enforced by the destination.
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/venue_service.php';
header('Location: ' . venueLegacyRedirectUrl(APP_BASE_PATH, 'venues.php', $_GET));
exit;
