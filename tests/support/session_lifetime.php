<?php

// Exercise the real session startup and database write (render_page.php starts
// a file session first, so it cannot verify the application's session setup).
define('TEST_MODE', true);
define('TEST_DB_PATH', $argv[1]);
putenv('LSAPP_A11Y_TEST_MODE=1');
putenv('LSAPP_SESSION_TTL=' . ($argv[2] ?? ''));
session_id('lifetime-test');
require __DIR__ . '/../../includes/auth.php';

$_SESSION['probe'] = 'saved';
session_write_close();
$row = $db->query("SELECT expires_at, updated_at FROM sessions WHERE id = 'lifetime-test'")->fetch();
echo json_encode([
    'lifetime' => (int)ini_get('session.gc_maxlifetime'),
    'stored_lifetime' => strtotime($row['expires_at']) - strtotime($row['updated_at']),
    'cookie_lifetime' => session_get_cookie_params()['lifetime'],
]);
