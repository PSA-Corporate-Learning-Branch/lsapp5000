<?php

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/documentation_service.php';

requireAuth(1);

$base = APP_BASE_PATH;

function documentationDeleteErrorMessage(array $result): string
{
    $message = $result['message'] ?? $result['error'] ?? 'unknown';
    return 'Delete failed: ' . $message;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . $base . '/documentation/');
    exit;
}

requireCSRFToken();

$path = trim($_POST['path'] ?? '');
$expectedSha = trim($_POST['expected_sha'] ?? '');
$confirmed = ($_POST['confirmed'] ?? '') === '1';

$viewerUrl = $base . '/documentation/github-doc.php?path=' . urlencode($path);

if (!$confirmed) {
    redirectWithFlash($viewerUrl, 'Delete must be confirmed.', 'danger');
}

$user = [
    'idir' => getAuthenticatedUser() ?: 'unknown',
    'displayName' => (getCurrentUser() ?? [])['Name']
        ?? (getAuthenticatedUser() ?: 'unknown'),
    'role_level' => getUserRoleLevel(),
];

$result = deleteDocumentationPage($db, $path, $expectedSha, $user);

if ($result['ok']) {
    redirectWithFlash(
        $base . '/documentation/',
        "Deleted: {$path}",
        'success'
    );
}

$msg = match ($result['error'] ?? '') {
    'disabled' => 'Documentation writes are currently disabled.',
    'forbidden' => 'You do not have permission to delete this page.',
    'invalid_path' => 'Invalid page path: ' . ($result['message'] ?? ''),
    'invalid_argument' => 'Invalid request: ' . ($result['message'] ?? ''),
    'rate_limited' => $result['message'] ?? 'Hourly write limit reached.',
    'conflict' => 'The page changed upstream; refresh and try again.',
    'not_found' => 'Page not found on GitHub.',
    'network' => 'Could not reach GitHub. Please try again.',
    default => documentationDeleteErrorMessage($result),
};

redirectWithFlash($viewerUrl, $msg, 'danger');
