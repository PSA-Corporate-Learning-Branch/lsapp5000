<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

set_time_limit(0);
ini_set('memory_limit', '-1');

/**
 * Analytics Maintenance (thin dispatcher, #424 Phase 2/4)
 *
 * Nightly housekeeping for the analytics database:
 *   1. prune hits (and idle visitors, old run logs) beyond the retention window;
 *   2. freeze period rollups — unique visitors per day/month per
 *      site/source/course/page/ministry — while hits are still identifiable;
 *   3. de-identify hits older than the horizon (visitor_key → NULL), preserving safe
 *      aggregates or marking visitor totals unavailable;
 *   4. rebuild the content-inventory `file_hits` feed (hits mapped onto
 *      inventory files) so the file browser, folder pages and deletion queue
 *      show real usage instead of NTFS timestamps.
 * Step 2 is skipped (and reported) while any source's ingest is still
 * catching up, because rollups must be computed from complete months.
 * Settings (horizon/retention) come from Settings → Analytics.
 *
 * Usage:
 *   php tools/analytics-maintenance.php                 # Run
 *   php tools/analytics-maintenance.php --today=YYYY-MM-DD   # Pretend it is another day (testing)
 *   php tools/analytics-maintenance.php --force         # Deprecated: source checks cannot be bypassed
 *   php tools/analytics-maintenance.php --content-feed  # Rebuild only the content-inventory feed
 *   php tools/analytics-maintenance.php --status        # Last run, rollup counts, feed age; then exit
 *
 * Scheduled via the unified task scheduler daily at 03:30.
 */

$options = getopt('', ['status', 'force', 'content-feed', 'today:']);

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/analytics_db.php';
require_once __DIR__ . '/../includes/analytics_jobs_service.php';
require_once __DIR__ . '/../includes/content_inventory_db.php';

$aDb = getAnalyticsDb();

// The content inventory is optional here: only feed it when its tables exist.
$cDb = null;
try {
    $candidate = getContentInventoryDb();
    if ((bool)$candidate->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'files'")->fetchColumn()) {
        $cDb = $candidate;
    }
} catch (Throwable $e) {
    $cDb = null;
}

if (isset($options['status'])) {
    $last = analyticsLastJobRun($aDb, 'maintenance');
    echo 'Last run: ' . ($last ? $last['ran_at'] . ' UTC — ' . json_encode($last['summary']) : 'never') . "\n";
    $r = $aDb->query("SELECT period_type, COUNT(DISTINCT period_key) AS periods, COUNT(*) AS rows_ FROM rollups GROUP BY period_type")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($r as $row) {
        echo "Rollups: {$row['period_type']} — {$row['periods']} periods, {$row['rows_']} rows\n";
    }
    $d = $aDb->query("SELECT COUNT(*) FROM hits WHERE visitor_key IS NULL")->fetchColumn();
    echo "Hits without a visitor key (anonymous or de-identified): $d\n";
    echo 'Content-inventory feed: ' . ($cDb === null ? 'inventory not set up here' : ('updated ' . (analyticsContentFeedUpdatedAt($cDb) ?? 'never'))) . "\n";
    exit(0);
}

$settings = analyticsLoadSettings();
$today = isset($options['today']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$options['today']) ? (string)$options['today'] : null;

if (isset($options['content-feed'])) {
    if ($cDb === null) {
        echo "Content inventory is not set up here (no files table); nothing to feed.\n";
        exit(0);
    }
    $feed = analyticsRebuildFileHits($aDb, $cDb, $today);
    if ($feed['status'] === 'skipped') {
        echo "Content feed skipped: {$feed['reason']}\n";
        exit(1);
    }
    printf(
        "Content feed: %d path(s) with traffic, %d mapped onto %d file(s), %d unmapped (%.1fs). Sources: %s\n",
        $feed['paths'],
        $feed['mapped'],
        $feed['files'],
        $feed['unmapped'],
        $feed['elapsed'],
        json_encode($feed['sources'])
    );
    exit(0);
}

$res = analyticsMaintenanceRun($aDb, [
    'horizon_days' => $settings['horizon_days'],
    'retention_days' => $settings['retention_days'],
    'content_db' => $cDb,
], $today);

if ($res['skipped']) {
    echo "Rollups skipped: {$res['skip_reason']}. Identity expiry continued ({$res['deidentified']} hits stripped; {$res['pruned_hits']} pruned).\n";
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
if (isset($res['content_feed'])) {
    $f = $res['content_feed'];
    if (($f['status'] ?? '') === 'skipped') {
        echo 'Content feed skipped: ' . ($f['reason'] ?? 'Source coverage is incomplete') . "\n";
    } elseif (isset($f['error'])) {
        echo "Content feed: ERROR {$f['error']}\n";
    } else {
        echo "Content feed: {$f['paths']} path(s), {$f['mapped']} mapped onto {$f['files']} file(s), {$f['unmapped']} unmapped.\n";
    }
}
exit(0);
