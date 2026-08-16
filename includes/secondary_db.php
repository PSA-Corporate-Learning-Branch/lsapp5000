<?php

/**
 * Secondary Database Factory
 *
 * Provides PDO connections to secondary SQLite databases (newsletters,
 * content inventory, surveys). Each secondary database is kept separate
 * from the main app database to avoid lock contention and audit overhead.
 *
 * Usage:
 *   $nlDb = getSecondaryDb('newsletters');
 *   $ciDb = getSecondaryDb('content_inventory');
 *   $svDb = getSecondaryDb('surveys');
 *
 * Existing convenience functions (getNewsletterDb, getContentInventoryDb,
 * getSurveysDb) still work — they delegate here.
 */

require_once __DIR__ . '/config.php';

/**
 * Get a PDO connection to a secondary SQLite database.
 *
 * Connections are cached per-name for the lifetime of the request.
 *
 * @param string $name One of: 'newsletters', 'content_inventory', 'surveys'
 * @return PDO
 * @throws InvalidArgumentException If the name is not recognized
 */
function getSecondaryDb(string $name): PDO
{
    static $connections = [];

    if (isset($connections[$name])) {
        return $connections[$name];
    }

    $pathMap = [
        'newsletters' => [
            'constant' => 'NEWSLETTER_DB_PATH',
            'test_env' => 'LSAPP_TEST_NEWSLETTER_DB_PATH',
        ],
        'content_inventory' => [
            'constant' => 'CONTENT_INVENTORY_DB_PATH',
            'test_env' => 'LSAPP_TEST_CONTENT_INVENTORY_DB_PATH',
        ],
        'surveys' => [
            'constant' => 'SURVEYS_DB_PATH',
            'test_env' => 'LSAPP_TEST_SURVEYS_DB_PATH',
        ],
        'analytics' => [
            'constant' => 'ANALYTICS_DB_PATH',
            'test_env' => 'LSAPP_TEST_ANALYTICS_DB_PATH',
        ],
    ];

    if (!isset($pathMap[$name])) {
        throw new InvalidArgumentException("Unknown secondary database: $name");
    }

    $config = $pathMap[$name];
    $testPath = (defined('TEST_MODE') && TEST_MODE) ? getenv($config['test_env']) : false;
    $dbPath = $testPath ?: constant($config['constant']);

    $db = new PDO('sqlite:' . $dbPath);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $db->exec('PRAGMA journal_mode = WAL');
    $db->exec('PRAGMA foreign_keys = ON');
    // Wait briefly rather than failing instantly with SQLITE_BUSY "database is
    // locked" when another connection holds the write lock — e.g. the content
    // scanner's per-directory transaction while a dashboard action writes. WAL
    // still allows only one writer at a time; without this, concurrent writers
    // error out immediately. Matches the main connection (db_connection.php).
    $db->exec('PRAGMA busy_timeout = 5000');

    $connections[$name] = $db;
    return $db;
}
