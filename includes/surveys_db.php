<?php

/**
 * Surveys Database Connection
 *
 * Thin wrapper around getSecondaryDb('surveys').
 * Kept for backwards compatibility with existing callers.
 */

require_once __DIR__ . '/secondary_db.php';

function getSurveysDb(): PDO
{
    return getSecondaryDb('surveys');
}
