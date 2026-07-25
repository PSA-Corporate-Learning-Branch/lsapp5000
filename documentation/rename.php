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

$oldPath = trim($_POST['path'] ?? '');
$newPath = trim($_POST['new_path'] ?? '');
$expectedSha = trim($_POST['expected_sha'] ?? '');

$user = [
    'idir' => getAuthenticatedUser() ?: 'unknown',
    'displayName' => (getCurrentUser() ?? [])['Name']
        ?? (getAuthenticatedUser() ?: 'unknown'),
    'role_level' => getUserRoleLevel(),
];

$result = renameDocumentationPage($db, $oldPath, $newPath, $expectedSha, $user);

$oldViewer = $base . '/documentation/github-doc.php?path=' . urlencode($oldPath);

if ($result['ok']) {
    $flash = "Moved to {$newPath}.";
    $type = 'success';
    $repointed = count($result['repointed'] ?? []);
    $repointFailed = count($result['repoint_failed'] ?? []);
    if ($repointed > 0) {
        $flash .= " Repointed inbound links in {$repointed} page(s).";
    }
    if ($repointFailed > 0) {
        $flash .= " {$repointFailed} page(s) still link to the old path and could not be updated automatically — check them.";
        $type = 'warning';
    }
    redirectWithFlash(
        $base . '/documentation/github-doc.php?path=' . urlencode($newPath),
        $flash,
        $type
    );
}

$msg = match ($result['error'] ?? '') {
    'disabled' => 'Documentation writes are currently disabled.',
    'forbidden' => 'You do not have permission to rename this page.',
    'invalid_path' => 'Invalid new path: ' . ($result['message'] ?? ''),
    'invalid_argument' => 'Invalid request: ' . ($result['message'] ?? ''),
    'already_exists' => 'A page already exists at the new path.',
    'rate_limited' => $result['message'] ?? 'Hourly write limit reached.',
    'not_found' => 'The original page no longer exists on GitHub.',
    'partial_rename' => 'New file was created but the old file could not be deleted. Visit the new path and delete the old one manually if needed.',
    'network' => 'Could not reach GitHub. Please try again.',
    default => 'Move/rename failed: ' . ($result['message'] ?? $result['error'] ?? 'unknown'),
};

redirectWithFlash($oldViewer, $msg, 'danger');
