<?php

/**
 * Calendar feed publisher — CLI runner.
 *
 * Rebuilds the public iCal feed artifact (feed-data.json) from the live token
 * table and current class data. Safe to re-run; the artifact is rewritten
 * wholesale, so revoked/expired tokens and unsubscribed scopes drop out
 * automatically (nothing to prune). Registered in the unified scheduler as
 * `ical_publish`.
 *
 * Usage:
 *   php tools/publish_ical_feeds.php
 */

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/ical_publish_service.php';

$result = publishCalendarFeeds($db);

echo "Calendar feed published — {$result['path']}\n";
echo "  Active tokens: {$result['token_count']}\n";
echo "  Scope feeds:   {$result['scope_count']}\n";
