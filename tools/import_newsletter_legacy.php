<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Import legacy newsletter data from legacy-data/subscriptions.db
 * into the newsletters.db built by migrate_newsletter_db.php.
 *
 * Copies: newsletters, subscriptions, subscription_history, last_sync,
 *         email_campaigns.
 * Skips:  email_queue (transient send state — no value re-importing old rows).
 *
 * Safe to re-run: truncates the target tables before copying.
 *
 * Usage: php tools/import_newsletter_legacy.php
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/newsletter_db.php';

$legacyPath = dirname(__DIR__) . '/legacy-data/subscriptions.db';
if (!file_exists($legacyPath)) {
    echo "ERROR: legacy database not found: $legacyPath\n";
    exit(1);
}

echo "=== Legacy Newsletter Import ===\n";
echo "Source: $legacyPath\n";
echo "Target: " . NEWSLETTER_DB_PATH . "\n\n";

$src = new PDO("sqlite:$legacyPath");
$src->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$src->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

$dst = getNewsletterDb();

// Disable FK checks during bulk copy — legacy data may reference
// newsletter_ids that have since been deleted; we preserve it as-is.
$dst->exec('PRAGMA foreign_keys = OFF');

function copyTable(PDO $src, PDO $dst, string $table, array $columns): void
{
    $rows = $src->query("SELECT * FROM $table")->fetchAll();
    echo "  $table: " . count($rows) . " rows";

    $dst->exec("DELETE FROM $table");

    if (!$rows) {
        echo " — nothing to copy\n";
        return;
    }

    $placeholders = implode(', ', array_fill(0, count($columns), '?'));
    $colList = implode(', ', $columns);
    $stmt = $dst->prepare("INSERT INTO $table ($colList) VALUES ($placeholders)");

    $dst->beginTransaction();
    foreach ($rows as $row) {
        $values = array_map(fn($c) => $row[$c] ?? null, $columns);
        $stmt->execute($values);
    }
    $dst->commit();

    echo " — copied\n";
}

copyTable($src, $dst, 'newsletters', [
    'id', 'name', 'description', 'form_id', 'api_username', 'api_password',
    'api_url', 'tracking_url', 'is_active', 'created_at', 'updated_at',
]);

copyTable($src, $dst, 'subscriptions', [
    'id', 'email', 'newsletter_id', 'status', 'source', 'created_at', 'updated_at',
]);

copyTable($src, $dst, 'subscription_history', [
    'id', 'email', 'newsletter_id', 'action', 'timestamp', 'submission_id', 'raw_data',
]);

copyTable($src, $dst, 'last_sync', [
    'id', 'newsletter_id', 'last_sync_timestamp', 'sync_type',
    'records_processed', 'created_at',
]);

copyTable($src, $dst, 'email_campaigns', [
    'id', 'newsletter_id', 'subject', 'html_body', 'text_body', 'from_email',
    'sent_to_count', 'sent_at', 'ches_transaction_id', 'status',
    'processing_status', 'processed_count', 'failed_count', 'last_processed_id',
    'paused_at', 'completed_at', 'error_message', 'created_at',
]);

echo "\nImport complete.\n";
