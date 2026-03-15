<?php

// Redirect to the renamed classes page
require_once __DIR__ . '/includes/config.php';
$query = $_SERVER['QUERY_STRING'] ?? '';
header('Location: ' . APP_BASE_PATH . '/classes.php' . ($query ? '?' . $query : ''));
exit;
