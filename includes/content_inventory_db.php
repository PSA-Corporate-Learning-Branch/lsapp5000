<?php

/**
 * Content Inventory Database Connection
 *
 * Thin wrapper around getSecondaryDb('content_inventory').
 * Kept for backwards compatibility with existing callers.
 */

require_once __DIR__ . '/secondary_db.php';

function getContentInventoryDb(): PDO
{
    return getSecondaryDb('content_inventory');
}

/**
 * Backwards-compatible alias.
 */
function getLearningInventoryDb(): PDO
{
    return getSecondaryDb('content_inventory');
}
