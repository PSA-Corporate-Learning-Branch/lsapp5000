<?php

/**
 * Open Access publisher — CLI runner.
 *
 * Regenerates the per-course static .php files served from
 * OPEN_ACCESS_PUBLISH_DIR. Safe to re-run; files for courses that are no
 * longer opted in are removed.
 *
 * Usage:
 *   php tools/publish_open_access.php
 */

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/open_access_publish_service.php';

$result = publishOpenAccessPages($db);

echo "Open Access publish — " . $result['dir'] . "\n";
if (!$result['code_present']) {
    echo "WARNING: no open_access_code configured; generated files will reject all requests.\n";
}
echo 'Published: ' . count($result['published']) . "\n";
foreach ($result['published'] as $name) {
    echo "  + {$name}\n";
}
if (!empty($result['removed'])) {
    echo 'Removed: ' . count($result['removed']) . "\n";
    foreach ($result['removed'] as $name) {
        echo "  - {$name}\n";
    }
}
if (!empty($result['skipped'])) {
    echo 'Skipped: ' . count($result['skipped']) . "\n";
    foreach ($result['skipped'] as $row) {
        echo "  ! {$row['course_id']}: {$row['reason']}\n";
    }
}
