<?php

/**
 * Newsletter Database Connection
 *
 * Thin wrapper around getSecondaryDb('newsletters').
 * Kept for backwards compatibility with existing callers.
 */

require_once __DIR__ . '/secondary_db.php';

function getNewsletterDb(): PDO
{
    return getSecondaryDb('newsletters');
}
