<?php

/**
 * Newsletter Database Connection
 *
 * Provides a separate PDO connection to the newsletter SQLite database.
 * Kept separate from the main app database to avoid lock contention
 * with the email queue processor (cron job).
 */

require_once __DIR__ . '/config.php';

/**
 * Get a PDO connection to the newsletter database.
 *
 * @return PDO
 */
function getNewsletterDb(): PDO
{
    static $nlDb = null;

    if ($nlDb === null) {
        $nlDb = new PDO('sqlite:' . NEWSLETTER_DB_PATH);
        $nlDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $nlDb->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $nlDb->exec('PRAGMA journal_mode = WAL');
        $nlDb->exec('PRAGMA foreign_keys = ON');
    }

    return $nlDb;
}
