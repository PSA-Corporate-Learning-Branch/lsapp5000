<?php

// Redirect to the new settings directory
require_once __DIR__ . '/includes/config.php';
header('Location: ' . APP_BASE_PATH . '/settings/');
exit;
