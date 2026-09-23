<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

set_time_limit(0);

/**
 * Analytics Visitor Resolver (thin dispatcher, #424 Phase 2)
 *
 * For each visitor with a pending IDIR, looks the person up in the PSA
 * demographic API, stores their ministry (`Organization`) plus division /
 * branch / classification / status, back-fills their hits, and DELETES the
 * IDIR. A genuine miss also drops the IDIR (marked not_found, not retried);
 * a transport error keeps it for retry until --ttl-days, after which it is
 * discarded unresolved. Budgeted and rate-limited: at most --max lookups,
 * --delay ms apart, within --max-seconds. All logic lives in
 * includes/analytics_jobs_service.php.
 *
 * Usage:
 *   php tools/analytics-resolve-visitors.php                  # Resolve a budgeted batch
 *   php tools/analytics-resolve-visitors.php --max=500        # Lookups per run (default 500)
 *   php tools/analytics-resolve-visitors.php --delay=500      # ms between lookups (default 500, min 200)
 *   php tools/analytics-resolve-visitors.php --max-seconds=45 # Soft budget (default 45)
 *   php tools/analytics-resolve-visitors.php --ttl-days=7     # Drop unresolved IDIRs after (default 7)
 *   php tools/analytics-resolve-visitors.php --status         # Counts and last run, then exit
 *   php tools/analytics-resolve-visitors.php --simulate       # DEV ONLY: fake ministries; refused when the API is configured
 *
 * Scheduled via the unified task scheduler every minute (a quick no-op when
 * nothing is pending).
 */

$options = getopt('', ['status', 'simulate', 'max:', 'delay:', 'max-seconds:', 'ttl-days:']);

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/app_settings.php';
require_once __DIR__ . '/../includes/demographic_client.php';
require_once __DIR__ . '/../includes/analytics_db.php';
require_once __DIR__ . '/../includes/analytics_jobs_service.php';

$aDb = getAnalyticsDb();

if (isset($options['status'])) {
    $s = analyticsResolverStatus($aDb);
    echo "Visitors: {$s['total']} total — {$s['resolved']} resolved, {$s['not_found']} not found, {$s['unresolved']} unresolved, {$s['pending']} pending"
        . ($s['oldest_pending'] ? " (oldest pending since {$s['oldest_pending']} UTC)" : '') . "\n";
    $last = analyticsLastJobRun($aDb, 'resolver');
    echo 'Last run: ' . ($last ? $last['ran_at'] . ' UTC — ' . json_encode($last['summary']) : 'never') . "\n";
    exit(0);
}

$pending = (int)$aDb->query("SELECT COUNT(*) FROM visitors WHERE idir_pending IS NOT NULL")->fetchColumn();
if ($pending === 0) {
    // Still let the TTL sweep run? Nothing pending means nothing to expire either.
    exit(0);
}

$apiConfigured = (bool)getAppSetting('demographic_api_url') && (bool)getAppSetting('demographic_api_token_encrypted');

if (isset($options['simulate'])) {
    if ($apiConfigured) {
        fwrite(STDERR, "--simulate is refused when the demographic API is configured (that would overwrite real data).\n");
        exit(2);
    }
    echo "*** SIMULATED RESOLUTION — fake ministries, dev only ***\n";
    $fake = ['Ministry of Health', 'Ministry of Finance', 'BC Public Service Agency', 'Ministry of Education and Child Care',
        'Ministry of Citizens\' Services', 'Ministry of Forests', 'Ministry of Attorney General', 'Ministry of Transportation and Transit'];
    $lookup = function (string $idir) use ($fake): array {
        $n = hexdec(substr(md5($idir), 0, 4));
        if ($n % 13 === 0) {
            return ['status' => 'not_found', 'record' => null, 'error' => null];
        }
        return ['status' => 'ok', 'record' => ['Organization' => $fake[$n % count($fake)], 'level2_division' => 'Division ' . chr(65 + $n % 5),
            'level3_branch' => 'Branch ' . ($n % 9), 'jobcode_desc' => 'Clerk R9', 'EMPL_STATUS' => 'A'], 'error' => null];
    };
} else {
    if (!$apiConfigured) {
        echo "Demographic API not configured; $pending visitor(s) stay pending until it is (IDIRs expire after the TTL).\n";
        exit(0);
    }
    $lookup = fn(string $idir): array => queryDemographicAPIDetailed($idir);
}

$opts = [
    'max' => isset($options['max']) ? max(1, (int)$options['max']) : 500,
    'delay_ms' => isset($options['delay']) ? max(200, (int)$options['delay']) : 500,
    'max_seconds' => isset($options['max-seconds']) ? (float)$options['max-seconds'] : 45,
    'ttl_days' => isset($options['ttl-days']) ? max(1, (int)$options['ttl-days']) : 7,
];
if (isset($options['simulate'])) {
    $opts['delay_ms'] = 0;
}

$res = analyticsResolvePendingVisitors($aDb, $lookup, $opts);
analyticsRecordJobRun($aDb, 'resolver', $res + ['simulated' => isset($options['simulate'])]);

printf(
    "Processed %d: %d resolved, %d not found, %d errors, %d expired; %d still pending%s (%.1fs)%s\n",
    $res['processed'],
    $res['resolved'],
    $res['not_found'],
    $res['errors'],
    $res['expired'],
    $res['remaining'],
    $res['budget_exhausted'] ? ' — budget reached, continuing next run' : '',
    $res['elapsed'],
    $res['stopped'] ? " — STOPPED: {$res['stopped']}" : ''
);
exit($res['stopped'] ? 1 : 0);
