<?php

// Isolated demonstration only. Never loads the worktree's local configuration.
$repo = dirname(__DIR__, 3) . '/.claude/worktrees/analytics';
$sampleRoot = '/private/tmp/lsapp-analytics-leadership-demo';
putenv('LSAPP_A11Y_TEST_MODE=1');
putenv('STORAGE_DIR=' . $sampleRoot . '/');
putenv('DATABASE_PATH=' . $sampleRoot . '/app.db');
putenv('ANALYTICS_DB_PATH=' . $sampleRoot . '/analytics.db');
putenv('APP_BASE_PATH=/lsapp');
define('TEST_MODE', true);
define('TEST_DB_PATH', $sampleRoot . '/app.db');
define('ANALYTICS_LOG_SOURCES', [
    'intranet' => ['label' => 'Learning (Intranet)', 'host' => 'gww.bcpublicservice.gov.bc.ca', 'log_dir' => $sampleRoot . '/logs/intranet', 'authenticated' => true],
    'public' => ['label' => 'Public (NonSSO)', 'host' => 'learn.bcpublicservice.gov.bc.ca', 'log_dir' => $sampleRoot . '/logs/public', 'authenticated' => false],
]);
