<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Page Feedback Auto-Close — flips "Accept new feedback" off when the
 * scheduled close-at timestamp has passed. Idempotent.
 *
 * Usage:
 *   php tools/page-feedback-auto-close.php
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/page_feedback_service.php';

$now = new DateTimeImmutable();
$result = pageFeedbackProcessAutoClose($now);

if ($result['closed']) {
    fwrite(STDOUT, "[" . $now->format('c') . "] page-feedback-auto-close: closed (reason: {$result['reason']})\n");
    exit(0);
}

if ($result['reason'] !== null && $result['reason'] !== 'not_yet') {
    fwrite(STDOUT, "[" . $now->format('c') . "] page-feedback-auto-close: no-op (reason: {$result['reason']})\n");
}

exit(0);
