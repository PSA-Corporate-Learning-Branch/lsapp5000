<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../newsletters/includes/subscription_history_repair.php';

$options = getopt('', ['apply', 'newsletter:', 'help']);
if (isset($options['help'])) {
    echo "Usage: php tools/repair_newsletter_history.php [--newsletter=18] [--apply]\n";
    echo "Default: read-only preview. --apply archives redundant CHEFS events before removing them from activity.\n";
    exit(0);
}
$newsletterId = isset($options['newsletter']) ? filter_var($options['newsletter'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : null;
if ($newsletterId === false) {
    fwrite(STDERR, "--newsletter must be a positive integer.\n");
    exit(1);
}
if (!is_file(NEWSLETTER_DB_PATH)) {
    fwrite(STDERR, "Newsletter database does not exist.\n");
    exit(1);
}
try {
    $uriPath = str_replace(['%2F', '%3A'], ['/', ':'], rawurlencode(str_replace('\\', '/', NEWSLETTER_DB_PATH)));
    $mode = isset($options['apply']) ? 'rw' : 'ro';
    $db = new PDO('sqlite:file:' . $uriPath . '?mode=' . $mode, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('PRAGMA busy_timeout = 5000');
    $db->exec('PRAGMA foreign_keys = ON');
    if (isset($options['apply'])) {
        $count = repairNewsletterHistory($db, $newsletterId);
        echo "Archived and removed $count redundant sync history entries. Subscription status was unchanged.\n";
    } else {
        $ids = findRedundantNewsletterHistory($db, $newsletterId);
        echo 'Preview: ' . count($ids) . " redundant sync history entries. No changes made.\n";
        if ($ids) {
            echo 'History IDs: ' . implode(', ', $ids) . "\n";
        }
        echo "Re-run with --apply to archive and remove these entries from activity.\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, "Repair failed: " . $e->getMessage() . "\n");
    exit(1);
}
