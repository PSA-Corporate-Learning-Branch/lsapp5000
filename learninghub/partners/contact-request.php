<?php

require_once __DIR__ . '/../includes/auth.php';

$currentUser = hubGetAuthenticatedIdir();
if (!$currentUser) {
    http_response_code(403);
    echo 'Authentication required';
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo 'Method Not Allowed';
    exit;
}

hubRequireCSRF();

$requiredFields = ['partner_id', 'partner_name', 'name', 'email', 'idir'];
foreach ($requiredFields as $field) {
    if (empty($_POST[$field])) {
        http_response_code(400);
        echo 'Missing required field: ' . htmlspecialchars($field);
        exit;
    }
}

$request = [
    'partner_id' => (int)$_POST['partner_id'],
    'partner_name' => sanitizeText($_POST['partner_name']),
    'name' => sanitizeText($_POST['name']),
    'email' => validateEmail($_POST['email']) ?? trim($_POST['email']),
    'idir' => trim($_POST['idir']),
    'title' => sanitizeText($_POST['title'] ?? ''),
];

// Stored in access_requests alongside staff onboarding, separated by `kind`
// (#453 phase 4). The JSON file this replaced was approved by array index, had
// no audit trail, and lost dismissed requests entirely.
require_once hubIncludesDir() . '/db_connection.php';
require_once hubIncludesDir() . '/partner_service.php';

$stored = createPartnerContactRequest($db, $request['partner_id'], [
    'idir' => $request['idir'],
    'name' => $request['name'],
    'email' => $request['email'],
    'title' => $request['title'],
]);

if ($stored['type'] === 'danger') {
    http_response_code(400);
    echo htmlspecialchars($stored['message']);
    exit;
}

$hubBase = LEARNINGHUB_BASE_PATH;

// Notify only when the queue actually changed. An already-Pending or
// already-Approved applicant re-submitting used to reach this unconditionally,
// sending administrators a request that was not in the queue to review.
if (empty($stored['queued'])) {
    $referer = $_SERVER['HTTP_REFERER'] ?? ($hubBase . '/partners/dashboard.php?partnerid=' . $request['partner_id']);
    header('Location: ' . $referer);
    exit;
}

// Send email notification
require_once hubIncludesDir() . '/email_service.php';

triggerEmailEvent('partner.contact_requested', [
    'partner_name' => $request['partner_name'],
    'requester_name' => $request['name'],
    'requester_email' => $request['email'],
    'requester_idir' => $request['idir'],
    'requester_title' => $request['title'],
    'submitter_email' => $request['email'],
    'dashboard_url' => $hubBase . '/partners/dashboard.php?partnerid=' . $request['partner_id'],
    'admin_url' => absoluteUrl(APP_BASE_PATH . '/partners/?tab=requests'),
]);

// Redirect back
$referer = $_SERVER['HTTP_REFERER'] ?? ($hubBase . '/partners/dashboard.php?partnerid=' . $request['partner_id']);
header('Location: ' . $referer);
exit;
