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
$expectedSha = trim($_POST['expected_sha'] ?? '');
// Markdown body is NOT run through sanitizeText() — that helper normalizes
// Word/Outlook paste artifacts in plain-text fields, which would mangle
// legitimate markdown punctuation (em-dashes, smart quotes inside fenced
// code blocks, etc.).
$content = (string)($_POST['content'] ?? '');

$sessionUser = getCurrentUser() ?? [];
$user = [
    'idir' => getAuthenticatedUser() ?: 'unknown',
    'displayName' => $sessionUser['Name'] ?? (getAuthenticatedUser() ?: 'unknown'),
    'role_level' => getUserRoleLevel(),
];

$result = saveDocumentationPage($db, $path, $content, $expectedSha, $user);

$viewerUrl = $base . '/documentation/github-doc.php?path=' . urlencode($path);

if ($result['ok']) {
    redirectWithFlash($viewerUrl, 'Page saved.', 'success');
}

if (($result['error'] ?? '') === 'conflict') {
    $upstream = $result['upstream'] ?? ['content' => '', 'sha' => ''];
    $attempted = $result['attempted'] ?? ['content' => $content, 'sha' => $expectedSha];
    $page_title = 'Conflict — ' . $path;
    include __DIR__ . '/../includes/header.php';
    include __DIR__ . '/conflict.php';
    include __DIR__ . '/../includes/footer.php';
    exit;
}

$msg = match ($result['error'] ?? '') {
    'disabled' => 'Documentation writes are currently disabled.',
    'forbidden' => 'You do not have permission to edit this page.',
    'invalid_path' => 'Invalid page path: ' . ($result['message'] ?? ''),
    'invalid_argument' => 'Invalid request: ' . ($result['message'] ?? ''),
    'rate_limited' => $result['message'] ?? 'Hourly write limit reached.',
    'validation' => 'GitHub rejected the request: ' . ($result['message'] ?? ''),
    'not_found' => 'GitHub could not find the page on the configured branch.',
    'network' => 'Could not reach GitHub. Please try again.',
    'not_configured' => 'GitHub API is not configured.',
    default => 'Save failed: ' . ($result['message'] ?? ($result['error'] ?? 'unknown error')),
};

redirectWithFlash($viewerUrl, $msg, 'danger');
