<?php

// Legacy URL shim: the old app served the dashboard at /dashboard.php.
// The dashboard lives at the root now (index.php) — send old links home.
header('Location: /lsapp/');
exit;
