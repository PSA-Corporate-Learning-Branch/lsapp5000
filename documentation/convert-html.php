<?php

/**
 * Convert pasted HTML to Markdown for the documentation editor (JSON API).
 *
 * The EasyMDE paste handler POSTs clipboard HTML here and inserts the returned
 * Markdown at the cursor. Editing documentation is admin-only, so this is too.
 * On any failure the client falls back to pasting the plain text, so a non-200
 * response is a normal, non-fatal outcome.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/documentation_import_service.php';

requireAuth(1);

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'method_not_allowed']);
    exit;
}

requireCSRFToken();

$result = convertDocumentationHtmlToMarkdown((string)($_POST['html'] ?? ''));

if (!$result['ok']) {
    http_response_code(($result['error'] ?? '') === 'too_large' ? 413 : 422);
    echo json_encode([
        'error' => $result['error'] ?? 'conversion_failed',
        'message' => (string)($result['message'] ?? ''),
    ]);
    exit;
}

echo json_encode(['markdown' => (string)$result['markdown']]);
