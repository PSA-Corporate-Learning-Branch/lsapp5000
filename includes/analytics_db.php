<?php

/**
 * Analytics Database Connection (#424)
 *
 * Thin wrapper around getSecondaryDb('analytics') that also guarantees the
 * schema exists — the analytics tables are created lazily by the engine
 * (analyticsEnsureSchema), so a page can be viewed before the migration
 * script has ever run without hitting "no such table".
 */

require_once __DIR__ . '/secondary_db.php';
require_once __DIR__ . '/analytics_service.php';

function getAnalyticsDb(): PDO
{
    static $ensured = false;
    $db = getSecondaryDb('analytics');
    if (!$ensured) {
        analyticsEnsureSchema($db);
        $ensured = true;
    }
    return $db;
}
