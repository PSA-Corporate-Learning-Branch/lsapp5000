<?php

/**
 * Surveys Database Connection
 *
 * Provides a separate PDO connection to the surveys SQLite database.
 * Kept separate from the main app database to avoid audit trigger
 * overhead and write lock contention during bulk CHEFS response syncs.
 */

require_once __DIR__ . '/config.php';

/**
 * Get a PDO connection to the surveys database.
 *
 * @return PDO
 */
function getSurveysDb(): PDO
{
    static $db = null;

    if ($db === null) {
        $db = new PDO('sqlite:' . SURVEYS_DB_PATH);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $db->exec('PRAGMA journal_mode = WAL');
        $db->exec('PRAGMA foreign_keys = ON');
    }

    return $db;
}
