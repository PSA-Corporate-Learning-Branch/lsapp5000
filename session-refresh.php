<?php

require_once __DIR__ . '/includes/auth.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed.']);
    exit;
}

// A custom header requires a same-origin request (no CORS is enabled here).
// Bind renewal to the identity that rendered the form: never invite a user to
// resubmit somebody else's draft after an IDIR account switch.
$expectedUser = $_SERVER['HTTP_X_LSAPP_USER'] ?? '';
if ($expectedUser === '' || ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'cross-site') {
    http_response_code(403);
    echo json_encode(['error' => 'Session renewal requires a same-origin request.']);
    exit;
}

if (!isAuthenticated()) {
    http_response_code(401);
    echo json_encode(['error' => 'Your access could not be verified. Copy your draft before signing in again.']);
    exit;
}

if (isPartnerAccount()) {
    http_response_code(403);
    echo json_encode(['error' => 'Your access has changed. Copy your draft before reloading this page.']);
    exit;
}

if (!idirEquals($expectedUser, getAuthenticatedUser())) {
    http_response_code(409);
    echo json_encode(['error' => 'The signed-in account has changed. Copy your draft before reloading this page.']);
    exit;
}

echo json_encode(['csrf_token' => generateCSRFToken()]);
