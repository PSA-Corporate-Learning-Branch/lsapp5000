<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();
require_once __DIR__ . '/../includes/email_service.php';

ensureChangeNotificationSchema($db);
repairDefaultEmailTemplates($db);
echo "Change request notification bundles are ready. The existing email_queue task processes due summaries.\n";
