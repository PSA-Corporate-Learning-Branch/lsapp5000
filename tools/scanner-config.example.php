<?php

/**
 * Standalone Scanner Configuration
 *
 * Copy this file to scanner-config.php alongside content-inventory-scanner-standalone.php
 * and set your values. This file is loaded automatically by the standalone scanner.
 *
 * On the NonSSO/public server:
 *   'db_path'   => path to the shared SQLite database in the data folder
 *   'source'    => 'public' (or 'learning' for the intranet folder)
 *   'scan_root' => the filesystem path to scan
 */

return [
    'db_path'   => 'D:\\inetpub\\data\\lsapp\\content_inventory.db',
    'source'    => 'public',
    'scan_root' => 'E:\\WebSites\\NonSSOLearning',
];
