<?php

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/documentation_import_service.php';

requireAuth(1);

$id = trim((string)($_GET['id'] ?? ''));
$relative = rawurldecode(trim((string)($_GET['file'] ?? '')));
$owner = getAuthenticatedUser() ?: '';
$import = loadDocumentationImport($id, $owner);

if (!$import['ok']) {
    http_response_code(404);
    exit;
}

$match = null;
foreach ($import['media'] as $media) {
    if (hash_equals((string)$media['relative_path'], $relative)) {
        $match = $media;
        break;
    }
}
if ($match === null) {
    http_response_code(404);
    exit;
}

$bytes = file_get_contents((string)$match['absolute_path']);
if ($bytes === false) {
    http_response_code(404);
    exit;
}

if (ob_get_level() > 0) {
    ob_clean();
}
header('Content-Type: ' . $match['mime']);
header('Content-Length: ' . strlen($bytes));
header('Cache-Control: private, no-store');
// Defense in depth for serving Word-derived image bytes: never let the browser
// sniff a different type, and treat the response as inert if opened directly.
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; sandbox");
echo $bytes;
exit;
