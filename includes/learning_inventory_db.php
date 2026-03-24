<?php

/**
 * Learning Inventory Database Connection
 *
 * Provides a separate PDO connection to the learning inventory SQLite database.
 * Kept separate from the main app database as it holds 200K+ rows of file
 * metadata from the production /Learning folder.
 */

require_once __DIR__ . '/config.php';

/**
 * Get a PDO connection to the learning inventory database.
 *
 * @return PDO
 */
function getLearningInventoryDb(): PDO
{
    static $db = null;

    if ($db === null) {
        $db = new PDO('sqlite:' . LEARNING_INVENTORY_DB_PATH);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $db->exec('PRAGMA journal_mode = WAL');
        $db->exec('PRAGMA foreign_keys = ON');
    }

    return $db;
}
