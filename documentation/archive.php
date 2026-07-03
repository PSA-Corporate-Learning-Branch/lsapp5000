<?php

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/documentation_service.php';

requireAuth(1);

$base = APP_BASE_PATH;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . $base . '/documentation/');
    exit;
}

requireCSRFToken();

$path = trim($_POST['path'] ?? '');
$action = ($_POST['action'] ?? '') === 'restore' ? 'restore' : 'archive';

$user = [
    'idir' => getAuthenticatedUser() ?: 'unknown',
    'displayName' => (getCurrentUser() ?? [])['Name']
        ?? (getAuthenticatedUser() ?: 'unknown'),
    'role_level' => getUserRoleLevel(),
];

$result = $action === 'restore'
    ? restoreDocumentationPage($db, $path, $user)
    : archiveDocumentationPage($db, $path, $user);

$viewer = $base . '/documentation/github-doc.php?path=';

if ($result['ok']) {
    $verb = $action === 'restore' ? 'Restored to' : 'Archived to';
    redirectWithFlash(
        $viewer . urlencode($result['new_path']),
        "{$verb} {$result['new_path']}.",
        'success'
    );
}

$msg = match ($result['error'] ?? '') {
    'disabled' => 'Documentation writes are currently disabled.',
    'forbidden' => 'You do not have permission to ' . $action . ' this page.',
    'invalid_path' => $result['message'] ?? 'This page cannot be moved.',
    'invalid_argument' => 'Invalid request: ' . ($result['message'] ?? ''),
    'already_archived' => 'This page is already archived.',
    'not_archived' => 'This page is not in the archive.',
    'already_exists' => 'A page already exists at the destination path.',
    'rate_limited' => $result['message'] ?? 'Hourly write limit reached.',
    'not_found' => 'The page no longer exists on GitHub.',
    'partial_rename' => 'The new file was created but the old one could not be removed. Check both paths.',
    'network' => 'Could not reach GitHub. Please try again.',
    default => 'Operation failed: ' . ($result['message'] ?? $result['error'] ?? 'unknown'),
};

redirectWithFlash($viewer . urlencode($path), $msg, 'danger');
