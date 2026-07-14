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
    'partner_slug' => trim($_POST['partner_slug'] ?? ''),
    'partner_name' => sanitizeText($_POST['partner_name']),
    'name' => sanitizeText($_POST['name']),
    'email' => validateEmail($_POST['email']) ?? trim($_POST['email']),
    'idir' => trim($_POST['idir']),
    'title' => sanitizeText($_POST['title'] ?? ''),
    'timestamp' => date('c'),
];

// Store the request in a JSON file in the storage directory
$file = STORAGE_DIR . 'partner_contact_requests.json';
$requests = [];

if (file_exists($file)) {
    $json = file_get_contents($file);
    $requests = json_decode($json, true) ?? [];
}

$requests[] = $request;
file_put_contents($file, json_encode($requests, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

// Send email notification
require_once hubIncludesDir() . '/email_service.php';

$hubBase = LEARNINGHUB_BASE_PATH;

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
