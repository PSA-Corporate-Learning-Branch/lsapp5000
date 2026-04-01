<?php

/**
 * Content Inventory Database Connection
 *
 * Provides a separate PDO connection to the content inventory SQLite database.
 * Kept separate from the main app database as it holds 200K+ rows of file
 * metadata from production content folders.
 */

require_once __DIR__ . '/config.php';

/**
 * Get a PDO connection to the content inventory database.
 *
 * @return PDO
 */
function getContentInventoryDb(): PDO
{
    static $db = null;

    if ($db === null) {
        $dbPath = (defined('TEST_MODE') && TEST_MODE && getenv('LSAPP_TEST_CONTENT_INVENTORY_DB_PATH'))
            ? getenv('LSAPP_TEST_CONTENT_INVENTORY_DB_PATH')
            : CONTENT_INVENTORY_DB_PATH;
        $db = new PDO('sqlite:' . $dbPath);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $db->exec('PRAGMA journal_mode = WAL');
        $db->exec('PRAGMA foreign_keys = ON');
    }

    return $db;
}

/**
 * Backwards-compatible alias.
 * @return PDO
 */
function getLearningInventoryDb(): PDO
{
    return getContentInventoryDb();
}
