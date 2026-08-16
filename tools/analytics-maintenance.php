<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

set_time_limit(0);
ini_set('memory_limit', '-1');

/**
 * Analytics Maintenance (thin dispatcher, #424 Phase 2)
 *
 * Nightly housekeeping for the analytics database:
 *   1. prune hits (and idle visitors, old run logs) beyond the retention window;
 *   2. freeze period rollups — unique visitors per day/month per
 *      site/source/course/page/ministry — while hits are still identifiable;
 *   3. de-identify hits older than the horizon (visitor_key → NULL), only in
 *      months whose rollup exists so nothing analytical is lost.
 * Steps 2–3 are skipped (and reported) while any source's ingest is still
 * catching up, because rollups must be computed from complete months.
 * Settings (horizon/retention) come from Settings → Analytics.
 *
 * Usage:
 *   php tools/analytics-maintenance.php               # Run
 *   php tools/analytics-maintenance.php --today=YYYY-MM-DD   # Pretend it is another day (testing)
 *   php tools/analytics-maintenance.php --force       # Run rollups/de-identification even if ingest is behind
 *   php tools/analytics-maintenance.php --status      # Last run and rollup counts, then exit
 *
 * Scheduled via the unified task scheduler daily at 03:30.
 */

$options = getopt('', ['status', 'force', 'today:']);

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/analytics_db.php';
require_once __DIR__ . '/../includes/analytics_jobs_service.php';

$aDb = getAnalyticsDb();

if (isset($options['status'])) {
    $last = analyticsLastJobRun($aDb, 'maintenance');
    echo 'Last run: ' . ($last ? $last['ran_at'] . ' UTC — ' . json_encode($last['summary']) : 'never') . "\n";
    $r = $aDb->query("SELECT period_type, COUNT(DISTINCT period_key) AS periods, COUNT(*) AS rows_ FROM rollups GROUP BY period_type")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($r as $row) {
        echo "Rollups: {$row['period_type']} — {$row['periods']} periods, {$row['rows_']} rows\n";
    }
    $d = $aDb->query("SELECT COUNT(*) FROM hits WHERE visitor_key IS NULL")->fetchColumn();
    echo "Hits without a visitor key (anonymous or de-identified): $d\n";
    exit(0);
}

$settings = analyticsLoadSettings();
$today = isset($options['today']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$options['today']) ? (string)$options['today'] : null;

$res = analyticsMaintenanceRun($aDb, [
    'horizon_days' => $settings['horizon_days'],
    'retention_days' => $settings['retention_days'],
    'require_ingest_caught_up' => !isset($options['force']),
], $today);

if ($res['skipped']) {
    echo "Rollups/de-identification skipped: {$res['skip_reason']} (pruned {$res['pruned_hits']} hits). Use --force to override.\n";
} else {
    printf(
        "Rolled up %d month(s) / %d day(s); de-identified %d hit(s) before %s; pruned %d hit(s), %d idle visitor(s) (%.1fs)\n",
        $res['months_rolled'],
        $res['days_rolled'],
        $res['deidentified'],
        $res['identifiable_from'],
        $res['pruned_hits'],
        $res['pruned_visitors'],
        $res['elapsed']
    );
}
exit(0);
