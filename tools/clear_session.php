<?php

/**
 * Clear Session Utility
 * Use this to force clear your session during development
 */

require_once __DIR__ . '/../includes/auth.php';

if (php_sapi_name() !== 'cli-server') {
    requireAuth(true);
}

session_start();
session_destroy();
session_start();
$_SESSION = [];

// Clear session cookie as well
if (ini_get("session.use_cookies")) {
    $params = session_get_cookie_params();
    setcookie(
        session_name(),
        '',
        time() - 42000,
        $params["path"],
        $params["domain"],
        $params["secure"],
        $params["httponly"]
    );
}

?>
<!DOCTYPE html>
<html lang="en" data-bs-theme="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Session Cleared</title>
    <link href="/assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
</head>
<body>
    <div class="container mt-5">
        <div class="row justify-content-center">
            <div class="col-md-6">
                <div class="card">
                    <div class="card-header bg-success text-white">
                        <h4 class="mb-0">Session Cleared</h4>
                    </div>
                    <div class="card-body">
                        <p>Your session has been completely cleared.</p>
                        <p>The next page you visit will authenticate with the current REMOTE_USER.</p>
                        <hr>
                        <a href="/auth_test.php" class="btn btn-primary">Go to Auth Test</a>
                        <a href="/" class="btn btn-outline-secondary">Go to Home</a>
                    </div>
                </div>
            </div>
        </div>
    </div>
</body>
</html>
