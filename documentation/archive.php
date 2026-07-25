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
    $flash = "{$verb} {$result['new_path']}.";
    $type = 'success';

    // Archiving a page leaves any inbound links pointing at the old path. Flag
    // the pages that still link to it so the archiver can update them.
    if ($action === 'archive') {
        $inbound = findDocumentationInboundLinks($db, $path);
        if (!empty($inbound)) {
            $titles = array_map(
                static fn (array $doc): string => $doc['title'] !== '' ? $doc['title'] : $doc['path'],
                array_slice($inbound, 0, 5)
            );
            $extra = count($inbound) > 5 ? ' and ' . (count($inbound) - 5) . ' more' : '';
            $flash .= ' Heads up: ' . count($inbound) . ' page(s) still link to it — '
                . implode(', ', $titles) . $extra . '. You may want to update or remove those links.';
            $type = 'warning';
        }
    }

    redirectWithFlash($viewer . urlencode($result['new_path']), $flash, $type);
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
