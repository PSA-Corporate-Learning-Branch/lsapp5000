<?php

require_once __DIR__ . '/../vendor/autoload.php';

define('TEST_MODE', true);
define('TEST_DB_PATH', __DIR__ . '/test_database.db');

date_default_timezone_set('America/Vancouver');

if (file_exists(TEST_DB_PATH)) {
    unlink(TEST_DB_PATH);
}
