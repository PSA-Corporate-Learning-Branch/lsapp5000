<?php
/**
 * Database connection configuration
 */

// Include development authentication helper if running in dev server
if (php_sapi_name() === 'cli-server') {
    require_once __DIR__ . '/dev_auth.php';
}

// Set Pacific timezone for all date/time operations
date_default_timezone_set('America/Vancouver');

$dbFile = __DIR__ . '/course_management.db';

try {
    $db = new PDO("sqlite:$dbFile");
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    die("Connection failed: " . $e->getMessage());
}