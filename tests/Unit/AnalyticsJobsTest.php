<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PDO;

require_once __DIR__ . '/../../includes/analytics_service.php';
require_once __DIR__ . '/../../includes/analytics_jobs_service.php';

/**
 * Phase 2 of front-end analytics (#424): the visitor resolver (IDIR →
 * demographic dimensions, then the IDIR is deleted), the nightly maintenance
 * (period rollups, the de-identification horizon, retention), the
 * approximate-uniques read path that rollups make possible, and the user-agent
 * classifier. All against an in-memory analytics database with an injected
 * lookup and a fixed "today".
 */
class AnalyticsJobsTest extends TestCase
{
    private function memDb(): PDO
    {
        $db = new PDO('sqlite::memory:');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        analyticsEnsureSchema($db);
        return $db;
    }

    private function seedVisitor(PDO $db, string $key, ?string $idir, string $since, ?string $resolvedAt = null): void
    {
        $st = $db->prepare("INSERT INTO visitors (visitor_key, idir_pending, idir_pending_since, first_seen, last_seen, resolved_at) VALUES (?, ?, ?, ?, ?, ?)");
        $st->execute([$key, $idir, $idir !== null ? $since : null, $since, $since, $resolvedAt]);
    }

    private function seedHit(PDO $db, string $date, ?string $visitorKey, ?string $courseId = 'C1', string $path = '/c1/a.html', string $source = 'intranet', ?string $ministry = null): void
    {
        $st = $db->prepare("INSERT INTO hits (source, via, ts_utc, date_local, host, path, hit_type, status, course_id, visitor_key, ministry) VALUES (?, 'log', ?, ?, 'h', ?, 'page', 200, ?, ?, ?)");
        $st->execute([$source, $date . ' 12:00:00', $date, $path, $courseId, $visitorKey, $ministry]);
    }

    // ----- schema migration ------------------------------------------------

    public function testEnsureSchemaAddsNewColumnsAndTablesToAnExistingDatabase(): void
    {
        $db = new PDO('sqlite::memory:');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        // A Phase-1 shaped visitors table without the Phase-2 column.
        $db->exec("CREATE TABLE visitors (visitor_key TEXT PRIMARY KEY, idir_pending TEXT, ministry TEXT, division TEXT, branch TEXT, classification TEXT, empl_status TEXT, resolved_at TEXT, resolve_attempts INTEGER NOT NULL DEFAULT 0, last_error TEXT, first_seen TEXT NOT NULL, last_seen TEXT NOT NULL)");
        analyticsEnsureSchema($db);
        $cols = array_column($db->query("PRAGMA table_info(visitors)")->fetchAll(PDO::FETCH_ASSOC), 'name');
        $this->assertContains('idir_pending_since', $cols);
        $tables = $db->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertContains('rollups', $tables);
        $this->assertContains('job_runs', $tables);
        analyticsEnsureSchema($db); // idempotent
        $this->assertTrue(true);
    }

    // ----- resolver ---------------------------------------------------------

    public function testResolverStoresDimensionsBackfillsHitsAndDeletesTheIdir(): void
    {
        $db = $this->memDb();
        $this->seedVisitor($db, 'k1', 'ahaggett', '2026-08-15 10:00:00');
        $this->seedHit($db, '2026-08-15', 'k1');
        $this->seedHit($db, '2026-08-14', 'k1');
        $this->seedHit($db, '2026-08-14', 'k2');

        $calls = [];
        $lookup = function (string $idir) use (&$calls): array {
            $calls[] = $idir;
            return ['status' => 'ok', 'record' => [
                'IDIR' => 'AHAGGETT', 'name' => 'Haggett, Allan', 'Organization' => 'BC Public Service Agency',
                'level1_program' => 'Leadership, Learning & Culture', 'level2_division' => 'Corporate Learning',
                'level3_branch' => 'Corp Learning - Ops & Tech', 'jobcode_desc' => 'Info Sys R24', 'EMPL_STATUS' => 'A',
            ], 'error' => null];
        };
        $res = analyticsResolvePendingVisitors($db, $lookup, ['now' => '2026-08-15 12:00:00', 'delay_ms' => 0]);
        $this->assertSame(['ahaggett'], $calls);
        $this->assertSame(1, $res['resolved']);
        $v = $db->query("SELECT * FROM visitors WHERE visitor_key = 'k1'")->fetch();
        $this->assertNull($v['idir_pending'], 'the IDIR is deleted once resolved');
        $this->assertNull($v['idir_pending_since']);
        $this->assertSame('BC Public Service Agency', $v['ministry']);
        $this->assertSame('Corporate Learning', $v['division']);
        $this->assertSame('Corp Learning - Ops & Tech', $v['branch']);
        // Job title and employment status are deliberately not collected —
        // nothing reads them and they narrow an individual too far. See
        // AnalyticsFrozenMonthTest::testJobTitleIsNeitherCollectedNorRetained.
        $this->assertNull($v['classification']);
        $this->assertNull($v['empl_status']);
        $this->assertSame('2026-08-15 12:00:00', $v['resolved_at']);
        $this->assertSame(1, (int)$v['resolve_attempts']);
        $this->assertNull($v['last_error']);
        // Hits carrying that key got the dimensions; the other visitor's did not.
        $this->assertSame(2, (int)$db->query("SELECT COUNT(*) FROM hits WHERE ministry = 'BC Public Service Agency'")->fetchColumn());
        $this->assertNull($db->query("SELECT ministry FROM hits WHERE visitor_key = 'k2'")->fetchColumn());
        // No plaintext anywhere in the visitors table.
        $this->assertSame(0, (int)$db->query("SELECT COUNT(*) FROM visitors WHERE idir_pending IS NOT NULL")->fetchColumn());
    }

    public function testResolverReadsTheMinistryFieldCaseInsensitively(): void
    {
        $db = $this->memDb();
        $this->seedVisitor($db, 'k1', 'jdoe', '2026-08-15 10:00:00');
        $lookup = fn(string $idir): array => ['status' => 'ok', 'record' => ['organization' => 'Ministry of Health', 'LEVEL2_DIVISION' => 'Div'], 'error' => null];
        analyticsResolvePendingVisitors($db, $lookup, ['now' => '2026-08-15 12:00:00', 'delay_ms' => 0]);
        $v = $db->query("SELECT ministry, division FROM visitors")->fetch();
        $this->assertSame(['ministry' => 'Ministry of Health', 'division' => 'Div'], $v);
    }

    public function testResolverNotFoundDropsTheIdirAndStopsRetrying(): void
    {
        $db = $this->memDb();
        $this->seedVisitor($db, 'k1', 'svc-nobody', '2026-08-15 10:00:00');
        $lookup = fn(string $idir): array => ['status' => 'not_found', 'record' => null, 'error' => null];
        $res = analyticsResolvePendingVisitors($db, $lookup, ['now' => '2026-08-15 12:00:00', 'delay_ms' => 0]);
        $this->assertSame(1, $res['not_found']);
        $v = $db->query("SELECT * FROM visitors")->fetch();
        $this->assertNull($v['idir_pending']);
        $this->assertNull($v['ministry']);
        $this->assertNotNull($v['resolved_at'], 'marked resolved (as unknown) so it is not retried every run');
        $this->assertSame('not_found', $v['last_error']);
        // Second run: nothing pending, lookup not called.
        $called = false;
        $res2 = analyticsResolvePendingVisitors($db, function () use (&$called) {
            $called = true;
            return ['status' => 'ok', 'record' => [], 'error' => null];
        }, ['now' => '2026-08-15 12:05:00', 'delay_ms' => 0]);
        $this->assertFalse($called);
        $this->assertSame(0, $res2['processed']);
    }

    public function testResolverKeepsTheIdirOnTransportErrorUntilTheTtlExpires(): void
    {
        $db = $this->memDb();
        $this->seedVisitor($db, 'k1', 'jdoe', '2026-08-10 10:00:00');
        $this->seedVisitor($db, 'k2', 'old', '2026-08-01 10:00:00');
        $lookup = fn(string $idir): array => ['status' => 'error', 'record' => null, 'error' => 'HTTP 503'];
        $res = analyticsResolvePendingVisitors($db, $lookup, ['now' => '2026-08-15 12:00:00', 'delay_ms' => 0, 'ttl_days' => 7]);
        $this->assertSame(1, $res['errors']);
        $this->assertSame(1, $res['expired']);
        $rows = $db->query("SELECT visitor_key, idir_pending, resolve_attempts, last_error, resolved_at FROM visitors ORDER BY visitor_key")->fetchAll();
        $this->assertSame('jdoe', $rows[0]['idir_pending'], 'kept for retry while inside the TTL');
        $this->assertSame(1, (int)$rows[0]['resolve_attempts']);
        $this->assertSame('HTTP 503', $rows[0]['last_error']);
        $this->assertNull($rows[1]['idir_pending'], 'past the TTL the IDIR is discarded without a call');
        $this->assertNull($rows[1]['resolved_at'], 'still unresolved (unknown ministry), not marked resolved');
        $this->assertStringContainsString('expired', (string)$rows[1]['last_error']);
    }

    public function testResolverStopsOnUnconfiguredApiWithoutBurningAttempts(): void
    {
        $db = $this->memDb();
        $this->seedVisitor($db, 'k1', 'jdoe', '2026-08-15 10:00:00');
        $lookup = fn(string $idir): array => ['status' => 'unconfigured', 'record' => null, 'error' => 'not configured'];
        $res = analyticsResolvePendingVisitors($db, $lookup, ['now' => '2026-08-15 12:00:00', 'delay_ms' => 0]);
        $this->assertSame(1, $res['processed']);
        $this->assertNotNull($res['stopped']);
        $this->assertSame(0, (int)$db->query("SELECT resolve_attempts FROM visitors")->fetchColumn());
        $this->assertSame('jdoe', $db->query("SELECT idir_pending FROM visitors")->fetchColumn());
    }

    public function testResolverRespectsMaxAndBudget(): void
    {
        $db = $this->memDb();
        for ($i = 0; $i < 5; $i++) {
            $this->seedVisitor($db, "k$i", "user$i", '2026-08-15 10:00:0' . $i);
        }
        $lookup = fn(string $idir): array => ['status' => 'ok', 'record' => ['Organization' => 'X'], 'error' => null];
        $res = analyticsResolvePendingVisitors($db, $lookup, ['now' => '2026-08-15 12:00:00', 'delay_ms' => 0, 'max' => 2]);
        $this->assertSame(2, $res['resolved']);
        $this->assertSame(3, $res['remaining']);
        $res = analyticsResolvePendingVisitors($db, $lookup, ['now' => '2026-08-15 12:00:00', 'delay_ms' => 0, 'max_seconds' => 0]);
        $this->assertSame(1, $res['resolved'], 'a zero budget still makes progress on one visitor');
        $this->assertTrue($res['budget_exhausted']);
    }

    public function testResolverRefreshOverwritesDimensionsWithoutTouchingOlderHits(): void
    {
        $db = $this->memDb();
        // Resolved long ago; the ingester re-set idir_pending on re-sighting.
        $this->seedVisitor($db, 'k1', 'jdoe', '2026-08-15 10:00:00', '2025-01-01 00:00:00');
        $db->exec("UPDATE visitors SET ministry = 'Old Ministry'");
        $this->seedHit($db, '2025-06-01', 'k1', 'C1', '/c1/a.html', 'intranet', 'Old Ministry');
        $this->seedHit($db, '2026-08-15', 'k1');
        $lookup = fn(string $idir): array => ['status' => 'ok', 'record' => ['Organization' => 'New Ministry'], 'error' => null];
        analyticsResolvePendingVisitors($db, $lookup, ['now' => '2026-08-15 12:00:00', 'delay_ms' => 0]);
        $this->assertSame('New Ministry', $db->query("SELECT ministry FROM visitors")->fetchColumn());
        $this->assertSame('Old Ministry', $db->query("SELECT ministry FROM hits WHERE date_local = '2025-06-01'")->fetchColumn(), 'history keeps the ministry of the time');
        $this->assertSame('New Ministry', $db->query("SELECT ministry FROM hits WHERE date_local = '2026-08-15'")->fetchColumn(), 'unfilled hits get the current one');
    }

    // ----- maintenance ------------------------------------------------------

    public function testMaintenanceRollsUpFreezesDeidentifiesAndPrunes(): void
    {
        $db = $this->memDb();
        // Today 2026-08-15, horizon 35 days → identifiable from 2026-07-11.
        // June: 3 hits, 2 visitors (v1 twice, v2), one page each; July 1: v1; July 20: v3; Aug 14: v1, v3.
        $this->seedHit($db, '2026-06-10', 'v1', 'C1', '/c1/a.html');
        $this->seedHit($db, '2026-06-11', 'v1', 'C1', '/c1/b.html');
        $this->seedHit($db, '2026-06-12', 'v2', 'C1', '/c1/a.html');
        $this->seedHit($db, '2026-07-01', 'v1', 'C1', '/c1/a.html');
        $this->seedHit($db, '2026-07-20', 'v3', 'C1', '/c1/a.html');
        $this->seedHit($db, '2026-08-14', 'v1', 'C1', '/c1/a.html');
        $this->seedHit($db, '2026-08-14', 'v3', 'C2', '/c2/', 'public');
        $this->seedHit($db, '2024-01-01', 'vx', 'C1', '/c1/old.html'); // beyond retention
        $db->exec("UPDATE hits SET ministry = 'Min A' WHERE visitor_key IN ('v1', 'v2')");
        $db->exec("UPDATE hits SET ministry = 'Min B' WHERE visitor_key = 'v3'");

        $res = analyticsMaintenanceRun($db, ['horizon_days' => 35, 'retention_days' => 400, 'sources' => []], '2026-08-15');
        $this->assertFalse($res['skipped']);
        $this->assertSame(1, $res['pruned_hits'], 'the 2024 hit is beyond retention');

        // Month rollups exist for complete months (June, July); August is not complete.
        $months = $db->query("SELECT period_key, visitors, hits FROM rollups WHERE period_type = 'month' AND scope_type = 'site' ORDER BY period_key")->fetchAll();
        $this->assertSame([['period_key' => '2026-06', 'visitors' => 2, 'hits' => 3], ['period_key' => '2026-07', 'visitors' => 2, 'hits' => 2]], array_map(fn($r) => ['period_key' => $r['period_key'], 'visitors' => (int)$r['visitors'], 'hits' => (int)$r['hits']], $months));
        $this->assertSame(2, (int)$db->query("SELECT visitors FROM rollups WHERE period_type='month' AND period_key='2026-06' AND scope_type='course' AND scope_key='C1'")->fetchColumn());
        $this->assertSame(2, (int)$db->query("SELECT visitors FROM rollups WHERE period_type='month' AND period_key='2026-06' AND scope_type='page' AND scope_key='h|/c1/a.html'")->fetchColumn());
        $this->assertSame(2, (int)$db->query("SELECT visitors FROM rollups WHERE period_type='month' AND period_key='2026-06' AND scope_type='ministry' AND scope_key='Min A'")->fetchColumn());
        // Day rollups for complete days (course scope).
        $this->assertSame(1, (int)$db->query("SELECT visitors FROM rollups WHERE period_type='day' AND period_key='2026-06-10' AND scope_type='course' AND scope_key='C1'")->fetchColumn());
        $this->assertSame(2, (int)$db->query("SELECT visitors FROM rollups WHERE period_type='day' AND period_key='2026-08-14' AND scope_type='site'")->fetchColumn(), 'v1 and v3 on Aug 14');

        // De-identification: hits before 2026-07-11 in rolled-up months lose their key; later ones keep it.
        $this->assertSame(0, (int)$db->query("SELECT COUNT(*) FROM hits WHERE date_local < '2026-07-11' AND visitor_key IS NOT NULL")->fetchColumn());
        $this->assertSame(3, (int)$db->query("SELECT COUNT(*) FROM hits WHERE date_local >= '2026-07-11' AND visitor_key IS NOT NULL")->fetchColumn());
        $this->assertSame(4, (int)$res['deidentified']);
        // Dimensions survive on de-identified rows.
        $this->assertSame('Min A', $db->query("SELECT ministry FROM hits WHERE date_local = '2026-06-10'")->fetchColumn());

        // THE invariant: a frozen month is never recomputed from de-identified data.
        $res2 = analyticsMaintenanceRun($db, ['horizon_days' => 35, 'retention_days' => 400, 'sources' => []], '2026-08-16');
        $this->assertSame(2, (int)$db->query("SELECT visitors FROM rollups WHERE period_type='month' AND period_key='2026-06' AND scope_type='site'")->fetchColumn(), 'June stays at 2 visitors even though its keys are gone');
        $this->assertSame(0, (int)$res2['deidentified'], 'nothing new to de-identify a day later (2026-07-12 boundary has no hits)');
        $this->assertSame(1, (int)$db->query("SELECT COUNT(*) FROM job_runs WHERE job = 'maintenance' AND ran_at LIKE '2026-08-16%'")->fetchColumn());
    }

    public function testMaintenanceDoesNotDeidentifyAMonthWithoutARollupAndSkipsWhileIngestIsBehind(): void
    {
        $db = $this->memDb();
        $this->seedHit($db, '2026-06-10', 'v1');
        // Ingest still catching up: last run exhausted its budget.
        $db->exec("INSERT INTO ingest_runs (started_at, finished_at, source, lines_read, hits_stored, files_touched, budget_exhausted) VALUES ('2026-08-15 03:00:00', '2026-08-15 03:00:45', 'intranet', 100, 50, 1, 1)");
        $res = analyticsMaintenanceRun($db, ['horizon_days' => 35, 'sources' => ['intranet'], 'now' => strtotime('2026-08-15 03:05:00 UTC')], '2026-08-15');
        $this->assertTrue($res['skipped']);
        $this->assertSame(0, (int)$db->query("SELECT COUNT(*) FROM rollups")->fetchColumn());
        $this->assertNull($db->query("SELECT visitor_key FROM hits")->fetchColumn(), 'Reporting cannot extend identity retention');
        $this->assertFalse(analyticsVisitorsFor($db, 'site', '', '2026-06-01', '2026-06-30', null)['known']);

        // Ingest caught up: now it proceeds.
        $db->exec("UPDATE ingest_runs SET budget_exhausted = 0");
        $res = analyticsMaintenanceRun($db, ['horizon_days' => 35, 'sources' => ['intranet'], 'now' => strtotime('2026-08-15 03:05:00 UTC')], '2026-08-15');
        $this->assertFalse($res['skipped']);
        $this->assertNull($db->query("SELECT visitor_key FROM hits")->fetchColumn());
    }

    // ----- approximate uniques read path ------------------------------------

    public function testVisitorsForIsExactInsideTheWindowAndApproximateBeyond(): void
    {
        $db = $this->memDb();
        $this->seedHit($db, '2026-06-10', 'v1');
        $this->seedHit($db, '2026-06-11', 'v2');
        $this->seedHit($db, '2026-07-20', 'v1');
        $this->seedHit($db, '2026-08-14', 'v1');
        analyticsMaintenanceRun($db, ['horizon_days' => 35, 'sources' => []], '2026-08-15');
        $identifiableFrom = '2026-07-11';

        $exact = analyticsVisitorsFor($db, 'course', 'C1', '2026-07-11', '2026-08-15', $identifiableFrom);
        $this->assertSame(['visitors' => 1, 'approx' => false, 'known' => true], $exact);

        // Beyond the horizon: June's frozen month rollup (2) + the de-identified head of
        // July (Jul 1–10, day rollups: none) + exact from Jul 11 (v1) — v1 counted in June and again
        // in the exact part, hence ≈ 3 for a true 2.
        $approx = analyticsVisitorsFor($db, 'course', 'C1', '2026-06-01', '2026-08-15', $identifiableFrom);
        $this->assertSame(['visitors' => 3, 'approx' => true, 'known' => true], $approx);
        // A range that starts mid-June uses day rollups for June's covered days only.
        $mid = analyticsVisitorsFor($db, 'course', 'C1', '2026-06-11', '2026-08-15', $identifiableFrom);
        $this->assertSame(['visitors' => 2, 'approx' => true, 'known' => true], $mid, 'Jun 11 (v2) + exact (v1); Jun 10 is outside the range');

        $summary = analyticsCourseSummary($db, 'C1', '2026-06-01', '2026-08-15', $identifiableFrom);
        $this->assertSame(3, $summary['visitors']);
        $this->assertTrue($summary['visitors_approx']);
        $summary30 = analyticsCourseSummary($db, 'C1', '2026-07-17', '2026-08-15', $identifiableFrom);
        $this->assertSame(1, $summary30['visitors']);
        $this->assertFalse($summary30['visitors_approx']);

        // Daily series: de-identified days take their visitors from the day rollups.
        $daily = analyticsCourseDaily($db, 'C1', '2026-06-10', '2026-06-11', $identifiableFrom);
        $this->assertSame(['hits' => 1, 'visitors' => 1], $daily['2026-06-10']);
        $this->assertSame(['hits' => 1, 'visitors' => 1], $daily['2026-06-11']);
    }

    public function testBoundaryMonthEstimateCountsHeadOnlyVisitorsOnceAndSkipsHitlessMonths(): void
    {
        $db = $this->memDb();
        // July: vA only in the de-identified head, vB in head and tail; August: vC. Nothing before July.
        $this->seedHit($db, '2026-07-05', 'vA');
        $this->seedHit($db, '2026-07-05', 'vB');
        $this->seedHit($db, '2026-07-20', 'vB');
        $this->seedHit($db, '2026-08-14', 'vC');
        analyticsMaintenanceRun($db, ['horizon_days' => 35, 'sources' => []], '2026-08-15'); // identifiable from 2026-07-11
        $this->assertNull($db->query("SELECT visitor_key FROM hits WHERE date_local = '2026-07-05' LIMIT 1")->fetchColumn(), 'head de-identified');

        // Boundary month July: month uniques (2) − exact tail uniques (vB → 1) = vA; exact from Jul 11: vB, vC → 3 = the truth.
        $r = analyticsVisitorsFor($db, 'course', 'C1', '2026-07-01', '2026-08-15', '2026-07-11');
        $this->assertSame(['visitors' => 3, 'approx' => true, 'known' => true], $r);
        // Hit-less months before (May, June) contribute nothing and do not derail the plan.
        $r = analyticsVisitorsFor($db, 'course', 'C1', '2026-05-01', '2026-08-15', '2026-07-11');
        $this->assertSame(['visitors' => 3, 'approx' => true, 'known' => true], $r);
        // Site scope, same answer.
        $r = analyticsVisitorsFor($db, 'site', '', '2026-05-01', '2026-08-15', '2026-07-11');
        $this->assertSame(['visitors' => 3, 'approx' => true, 'known' => true], $r);
        // Table rows: the batch adds the head-only estimate on top of the row's own distinct count.
        $rows = analyticsTopCourses($db, '2026-05-01', '2026-08-15', 10, '2026-07-11');
        $this->assertSame(3, $rows[0]['visitors']);
        $this->assertTrue($rows[0]['visitors_approx']);
        // Before maintenance ever ran (no rollups anywhere), everything is exact.
        $fresh = $this->memDb();
        $this->seedHit($fresh, '2026-06-01', 'v1');
        $this->seedHit($fresh, '2026-08-01', 'v2');
        $this->assertSame(['visitors' => 2, 'approx' => false, 'known' => true], analyticsVisitorsFor($fresh, 'course', 'C1', '2026-05-01', '2026-08-15', '2026-07-11'));
    }

    // ----- user agent classifier ---------------------------------------------

    public function testClassifyUserAgent(): void
    {
        $this->assertSame(['browser' => 'Edge', 'os' => 'Windows', 'device' => 'desktop'], analyticsClassifyUserAgent('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/151.0.0.0 Safari/537.36 Edg/151.0.0.0'));
        $this->assertSame(['browser' => 'Chrome', 'os' => 'Windows', 'device' => 'desktop'], analyticsClassifyUserAgent('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/150.0.0.0 Safari/537.36'));
        $this->assertSame(['browser' => 'Safari', 'os' => 'iOS', 'device' => 'mobile'], analyticsClassifyUserAgent('Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1'));
        $this->assertSame(['browser' => 'Safari', 'os' => 'iOS', 'device' => 'tablet'], analyticsClassifyUserAgent('Mozilla/5.0 (iPad; CPU OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1'));
        $this->assertSame(['browser' => 'Chrome', 'os' => 'Android', 'device' => 'mobile'], analyticsClassifyUserAgent('Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/150.0.0.0 Mobile Safari/537.36'));
        $this->assertSame(['browser' => 'Firefox', 'os' => 'macOS', 'device' => 'desktop'], analyticsClassifyUserAgent('Mozilla/5.0 (Macintosh; Intel Mac OS X 10.15; rv:128.0) Gecko/20100101 Firefox/128.0'));
        $this->assertSame(['browser' => 'Safari', 'os' => 'macOS', 'device' => 'desktop'], analyticsClassifyUserAgent('Mozilla/5.0 (Macintosh; Intel Mac OS X 14_5) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Safari/605.1.15'));
        $this->assertSame(['browser' => 'Internet Explorer', 'os' => 'Windows', 'device' => 'desktop'], analyticsClassifyUserAgent('Mozilla/5.0 (Windows NT 10.0; WOW64; Trident/7.0; rv:11.0) like Gecko'));
        $this->assertSame(['browser' => 'Other', 'os' => 'Other', 'device' => 'desktop'], analyticsClassifyUserAgent('SomethingElse/1.0'));
        $this->assertSame(['browser' => null, 'os' => null, 'device' => null], analyticsClassifyUserAgent(null));
    }
}
