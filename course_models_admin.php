<?php

/**
 * Retired page.
 *
 * Completion-model management (formerly "Delivery Models") moved into the
 * Taxonomy hub as a tab. This stub keeps old links/bookmarks working with a
 * permanent redirect.
 */

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';

requireAuth(1);

header('Location: ' . APP_BASE_PATH . '/taxonomy.php?tab=completion_models', true, 301);
exit;
