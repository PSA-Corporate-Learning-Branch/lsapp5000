<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();


/**
 * Newsletter Subscriber Email Audit
 *
 * Verifies that email addresses subscribed to newsletters belong to active
 * government employees by checking the PSA demographic API. Emails that
 * cannot be found or belong to inactive employees are automatically
 * unsubscribed and flagged with the reason.
 *
 * Only audits @gov.bc.ca addresses on newsletters (type = 'newsletter').
 * One-off email lists and non-government addresses are skipped.
 *
 * Usage:
 *   php tools/newsletter-subscriber-audit.php                  # Audit next batch
 *   php tools/newsletter-subscriber-audit.php --batch=50       # Override batch size
 *   php tools/newsletter-subscriber-audit.php --delay=1        # Override delay (seconds)
 *   php tools/newsletter-subscriber-audit.php --stale-days=14  # Override re-audit interval
 *   php tools/newsletter-subscriber-audit.php --dry-run        # Preview without changes
 *
 * Cron example (hourly, 15 emails per run):
 *   0 * * * * cd /path/to/lsapp5000 && php tools/newsletter-subscriber-audit.php >> storage/sync/logs/subscriber-audit.log 2>&1
 *
 * At 15 emails/hour, a list of 5,000 subscribers would be fully audited
 * in about 14 days with minimal API impact (~15 requests/hour).
 */

// ----- Configuration defaults -----
$batchSize = 15;       // Emails to audit per run
$delaySeconds = 0.3;   // Seconds to sleep between API calls
$staleDays = 30;       // Re-audit emails not checked in this many days

// ----- Parse CLI arguments -----
$options = getopt('', ['batch:', 'delay:', 'stale-days:', 'dry-run']);
if (isset($options['batch'])) {
    $batchSize = max(1, min(100, (int)$options['batch']));
}
if (isset($options['delay'])) {
    $delaySeconds = max(0.1, (float)$options['delay']);
}
if (isset($options['stale-days'])) {
    $staleDays = max(1, (int)$options['stale-days']);
}
$dryRun = isset($options['dry-run']);

// ----- Bootstrap -----
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/newsletter_db.php';
require_once __DIR__ . '/../includes/demographic_client.php';

$nlDb = getNewsletterDb();

$timestamp = date('Y-m-d H:i:s');
echo "=== Newsletter Subscriber Audit - $timestamp ===\n";
echo "Batch: $batchSize | Delay: {$delaySeconds}s | Stale: {$staleDays} days";
echo $dryRun ? " | DRY RUN\n" : "\n";

// Check API is configured
$apiUrl = getAppSetting('demographic_api_url');
$apiToken = getAppSetting('demographic_api_token_encrypted');
if (!$apiUrl || !$apiToken) {
    echo "ERROR: Demographic API not configured. Set URL and token in Settings.\n";
    exit(1);
}

// Check that audit columns exist
$columns = $nlDb->query("PRAGMA table_info(subscriptions)")->fetchAll(PDO::FETCH_ASSOC);
$columnNames = array_column($columns, 'name');
if (!in_array('last_audited_at', $columnNames) || !in_array('audit_flag', $columnNames)) {
    echo "ERROR: Audit columns missing. Run: php tools/migrate_newsletter_subscriber_audit.php\n";
    exit(1);
}

// ----- Select batch -----
// Only active subscriptions on type='newsletter', only @gov.bc.ca emails
// Priority: never-audited first, then oldest audited
$cutoff = date('Y-m-d H:i:s', strtotime("-{$staleDays} days"));
$stmt = $nlDb->prepare("
    SELECT s.id, s.email, s.newsletter_id, s.status, s.last_audited_at, s.audit_flag,
           n.name AS newsletter_name
    FROM subscriptions s
    JOIN newsletters n ON n.id = s.newsletter_id
    WHERE s.status = 'active'
      AND n.type = 'newsletter'
      AND s.email LIKE '%@gov.bc.ca'
      AND (s.last_audited_at IS NULL OR s.last_audited_at < :cutoff)
    ORDER BY
        CASE WHEN s.last_audited_at IS NULL THEN 0 ELSE 1 END,
        s.last_audited_at ASC
    LIMIT :limit
");
$stmt->bindValue(':cutoff', $cutoff, PDO::PARAM_STR);
$stmt->bindValue(':limit', $batchSize, PDO::PARAM_INT);
$stmt->execute();
$subscriptions = $stmt->fetchAll(PDO::FETCH_ASSOC);

if (empty($subscriptions)) {
    echo "No subscribers due for audit. All @gov.bc.ca emails audited within the last $staleDays days.\n";
    exit(0);
}

echo "Found " . count($subscriptions) . " subscribers to audit.\n\n";

// ----- Prepare statements -----
$updateAudit = $nlDb->prepare("
    UPDATE subscriptions
    SET last_audited_at = datetime('now', 'localtime'), audit_flag = :flag
    WHERE id = :id
");

$unsubscribe = $nlDb->prepare("
    UPDATE subscriptions
    SET status = 'unsubscribed', audit_flag = :flag,
        last_audited_at = datetime('now', 'localtime'), updated_at = datetime('now', 'localtime')
    WHERE id = :id
");

$recordHistory = $nlDb->prepare("
    INSERT INTO subscription_history (email, newsletter_id, action, timestamp, submission_id, raw_data)
    VALUES (:email, :newsletter_id, 'unsubscribe', datetime('now', 'localtime'), 'email-audit', :raw_data)
");

// ----- Counters -----
$stats = [
    'audited'      => 0,
    'active'       => 0,
    'unsubscribed' => 0,
    'not_found'    => 0,
];

// ----- Process batch -----
foreach ($subscriptions as $i => $sub) {
    $email = $sub['email'];
    $label = $sub['newsletter_name'] ? "[{$sub['newsletter_name']}]" : "[#{$sub['newsletter_id']}]";
    echo sprintf("  [%d/%d] %s %s... ", $i + 1, count($subscriptions), $email, $label);

    $record = queryDemographicAPIByEmailWithFallback($email, $db);

    if ($record === null) {
        if (!$dryRun) {
            $unsubscribe->execute([':id' => $sub['id'], ':flag' => 'not_found']);
            $recordHistory->execute([
                ':email' => $email,
                ':newsletter_id' => $sub['newsletter_id'],
                ':raw_data' => json_encode(['reason' => 'No record found in demographic API']),
            ]);
        }
        echo "NOT FOUND — unsubscribed\n";
        $stats['not_found']++;
        $stats['unsubscribed']++;
        $stats['audited']++;

        if ($i < count($subscriptions) - 1) {
            usleep((int)($delaySeconds * 1_000_000));
        }
        continue;
    }

    // Record found — check employment status
    $emplStatus = $record['EMPL_STATUS'] ?? null;

    if ($emplStatus === 'A') {
        // Active employee — all good, clear any previous flag
        if (!$dryRun) {
            $updateAudit->execute([':id' => $sub['id'], ':flag' => null]);
        }
        echo "OK (active";
        if ($sub['audit_flag']) {
            echo ", flag cleared";
        }
        echo ")\n";
        $stats['active']++;
    } else {
        // Inactive / terminated / other status — unsubscribe
        $flag = $emplStatus ?? 'unknown_status';
        $statusLabel = match ($emplStatus) {
            'I' => 'Inactive',
            'T' => 'Terminated',
            'D' => 'Deceased',
            'R' => 'Retired',
            'L' => 'Leave',
            'S' => 'Suspended',
            null => 'No status field',
            default => "Status: $emplStatus",
        };

        if (!$dryRun) {
            $unsubscribe->execute([':id' => $sub['id'], ':flag' => $flag]);
            $recordHistory->execute([
                ':email' => $email,
                ':newsletter_id' => $sub['newsletter_id'],
                ':raw_data' => json_encode([
                    'reason' => "Employee status: $statusLabel",
                    'EMPL_STATUS' => $emplStatus,
                    'name' => $record['name'] ?? null,
                ]),
            ]);
        }
        echo "$statusLabel — unsubscribed\n";
        $stats['unsubscribed']++;
    }

    $stats['audited']++;

    // Polite delay between requests (skip after last one)
    if ($i < count($subscriptions) - 1) {
        usleep((int)($delaySeconds * 1_000_000));
    }
}

// ----- Summary -----
echo "\n=== Summary ===\n";
echo "  Audited:      {$stats['audited']}\n";
echo "  Active:       {$stats['active']}\n";
echo "  Unsubscribed: {$stats['unsubscribed']}\n";
echo "  Not found:    {$stats['not_found']}\n";
if ($dryRun) {
    echo "  (DRY RUN — no changes written)\n";
}

// Report overall audit coverage across all newsletters
$totalGov = $nlDb->query("
    SELECT COUNT(*) FROM subscriptions s
    JOIN newsletters n ON n.id = s.newsletter_id
    WHERE s.status = 'active' AND n.type = 'newsletter' AND s.email LIKE '%@gov.bc.ca'
")->fetchColumn();
$auditedGov = $nlDb->query("
    SELECT COUNT(*) FROM subscriptions s
    JOIN newsletters n ON n.id = s.newsletter_id
    WHERE s.status = 'active' AND n.type = 'newsletter' AND s.email LIKE '%@gov.bc.ca'
      AND s.last_audited_at IS NOT NULL
")->fetchColumn();
echo "\n  Coverage: $auditedGov / $totalGov active @gov.bc.ca subscriptions audited\n";
