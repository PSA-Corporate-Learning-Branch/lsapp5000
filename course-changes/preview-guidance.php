<?php

/**
 * Markdown preview endpoint for guidance field
 * Used by AJAX from the guidance edit form
 */

require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/Parsedown.php';

header('Content-Type: text/html; charset=utf-8');

// Require authentication
requireAuth();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['guidance'])) {
    // Verify CSRF token
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        echo '<p class="text-danger">Invalid security token. Please refresh the page.</p>';
        exit;
    }

    $guidance = $_POST['guidance'];

    $parsedown = new Parsedown();
    $parsedown->setSafeMode(true);

    echo $parsedown->text($guidance); // nosemgrep: php.lang.security.injection.echoed-request.echoed-request
} else {
    echo '<p class="text-body-secondary">No content to preview.</p>';
}
