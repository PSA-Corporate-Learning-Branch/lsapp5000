<?php
/**
 * Database connection configuration
 */

// Set Pacific timezone for all date/time operations
date_default_timezone_set('America/Vancouver');

$dbFile = 'course_management.db';

try {
    $db = new PDO("sqlite:$dbFile");
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    die("Connection failed: " . $e->getMessage());
}