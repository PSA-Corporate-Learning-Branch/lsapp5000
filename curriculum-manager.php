<?php

/**
 * Compatibility shim. The Curriculum Manager dashboard was renamed to the Catalog
 * Manager (catalog-manager.php); this preserves old bookmarks and links by
 * forwarding to the new page (same directory), query string intact.
 */

$qs = $_SERVER['QUERY_STRING'] ?? '';
header('Location: catalog-manager.php' . ($qs !== '' ? '?' . $qs : ''), true, 302);
exit;
