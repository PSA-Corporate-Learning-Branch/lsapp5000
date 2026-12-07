<?php

$relativePath = $argv[1] ?? '';
$payload = json_decode(base64_decode($argv[2] ?? ''), true);

if ($relativePath === '' || !is_array($payload)) {
    fwrite(STDERR, "Invalid render payload\n");
    exit(1);
}

define('TEST_MODE', true);
define('TEST_DB_PATH', getenv('LSAPP_TEST_DB_PATH') ?: (__DIR__ . '/../test_database.db'));
date_default_timezone_set('America/Vancouver');

$testSessionDir = __DIR__ . '/../tmp/sessions';
if (!is_dir($testSessionDir)) {
    mkdir($testSessionDir, 0777, true);
}
session_save_path($testSessionDir);

$_GET = $payload['get'] ?? [];
$_POST = $payload['post'] ?? [];
$_FILES = $payload['files'] ?? [];
$_REQUEST = array_merge($_GET, $_POST);
$_SERVER = array_merge($_SERVER, $payload['server'] ?? []);
if (array_key_exists('raw_body', $payload)) {
    putenv('LSAPP_TEST_RAW_BODY=' . ($payload['raw_body'] ?? ''));
}

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

$_SESSION = $payload['session'] ?? [];

require_once __DIR__ . '/../../includes/config.php';

ob_start();

// Simulates output that reached the buffer before the page ran: on prod, a
// server-edited include saved with a UTF-8 BOM emits EF BB BF, and
// output_buffering holds it back. Binary endpoints must discard it.
$strayOutputHex = getenv('LSAPP_TEST_STRAY_OUTPUT_HEX');
if (is_string($strayOutputHex) && $strayOutputHex !== '') {
    echo hex2bin($strayOutputHex);
}

$emitResponse = static function () {
    $body = '';
    while (ob_get_level() > 0) {
        $body = ob_get_clean() . $body;
    }

    echo json_encode([
        'body' => base64_encode($body),
        'body_encoding' => 'base64',
        'status' => http_response_code() ?: 200,
        'headers' => headers_list(),
        // The CLI SAPI keeps the response code from header() but throws the
        // header string away, so headers_list() is always empty here. Redirects
        // routed through redirectTo()/redirectWithFlash() record their target
        // for us instead (#489).
        'redirect' => $GLOBALS['__lsapp_redirect'] ?? null,
        'session' => $_SESSION ?? [],
        'error' => error_get_last(),
    ]);
};

register_shutdown_function($emitResponse);

include dirname(__DIR__, 2) . '/' . ltrim($relativePath, '/');
