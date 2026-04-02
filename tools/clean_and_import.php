<?php

/**
 * Legacy alias — delegates to import_csv_data.php
 *
 * This file exists for backward compatibility with scripts that
 * reference clean_and_import.php. All import logic now lives in
 * import_csv_data.php.
 */

require_once __DIR__ . '/import_csv_data.php';
