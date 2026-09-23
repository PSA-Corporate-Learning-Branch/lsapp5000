<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PDO;

require_once __DIR__ . '/../../includes/analytics_service.php';
require_once __DIR__ . '/../../includes/analytics_jobs_service.php';
require_once __DIR__ . '/../../includes/analytics_pages.php';

/**
 * The frozen-month invariant (#424 review).
 *
 * Rollups exist because de-identification destroys the visitor keys a unique
 * count is computed from: once a month's keys are gone, its `visitors` figure
 * can never be recomputed, only preserved. The original implementation decided
 * "is this month frozen?" from the *current* horizon setting and decided "may
 * this row be de-identified?" from its *month's* membership in the rollups
 * table. Both are wrong: the first lets a settings change resurrect and
 * overwrite unrecoverable history, the second strips keys off rows that were
 * never counted.
 *
 * The four invariants pinned here:
 *
 *   1. FROZEN IS A DATA FACT. A month is frozen iff its keys have actually
 *      been destroyed (month_state.deidentified_at), never because of what the
 *      horizon happens to say today.
 *   2. NOTHING IS DE-IDENTIFIED BEFORE IT IS COUNTED. Only rows at or below the
 *      watermark the rollup was computed from (month_state.max_hit_id).
 *   3. A MONTH THAT CAN STILL GROW IS NOT FROZEN. Freezing waits until every
 *      source has demonstrably ingested past the month end — bounded by a
 *      grace window, so a dormant source can delay the freeze but never stall
 *      it into retaining keys forever.
 *   4. MUTATIONS INVALIDATE. Re-attribution marks months stale; a stale month
 *      that is not yet frozen is recomputed, and one that is frozen has its
 *      countable columns recomputed while its uniques are marked UNKNOWN —
 *      never left silently wrong.
 *
 * @see docs/development/analytics-design.md
 */
class AnalyticsFrozenMonthTest extends TestCase
{
    private function memDb(): PDO
    {
        $db = new PDO('sqlite::memory:');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        analyticsEnsureSchema($db);
        return $db;
    }

    private function seedHit(PDO $db, string $date, ?string $visitorKey, ?string $courseId = 'C1', string $path = '/c1/a.html', string $source = 'intranet'): int
    {
        $st = $db->prepare("INSERT INTO hits (source, via, ts_utc, date_local, host, path, hit_type, status, course_id, visitor_key) VALUES (?, 'log', ?, ?, 'h', ?, 'page', 200, ?, ?)");
        $st->execute([$source, $date . ' 12:00:00', $date, $path, $courseId, $visitorKey]);
        return (int)$db->lastInsertId();
    }

    /** A finished, healthy ingest run for a source — so freeze eligibility is satisfied. */
    private function seedIngestRun(PDO $db, string $source, string $at = '2026-08-15 03:00:00'): void
    {
        $db->prepare("INSERT INTO ingest_runs (started_at, finished_at, source, lines_read, hits_stored, files_touched, budget_exhausted, error) VALUES (?, ?, ?, 10, 10, 1, 0, NULL)")
            ->execute([$at, $at, $source]);
    }

    private function siteVisitors(PDO $db, string $month): ?int
    {
        $v = $db->query("SELECT visitors FROM rollups WHERE period_type='month' AND period_key='$month' AND scope_type='site'")->fetchColumn();
        return $v === false ? null : (int)$v;
    }

    private function opts(array $over = []): array
    {
        return array_merge(['horizon_days' => 35, 'retention_days' => 400, 'sources' => ['intranet'], 'now' => strtotime('2026-08-15 03:05:00 UTC')], $over);
    }

    /**
     * Seeds June + July with distinct visitors and freezes them at horizon 35
     * as of 2026-08-15. June ends up with 2 uniques, July with 2.
     */
    private function seedAndFreeze(PDO $db): void
    {
        $this->seedHit($db, '2026-06-10', 'v1');
        $this->seedHit($db, '2026-06-11', 'v2');
        $this->seedHit($db, '2026-07-05', 'v1');
        $this->seedHit($db, '2026-07-06', 'v3');
        $this->seedHit($db, '2026-08-14', 'v1');
        $this->seedIngestRun($db, 'intranet');
        analyticsMaintenanceRun($db, $this->opts(), '2026-08-15');
    }

    // ----- Invariant 1: frozen is a data fact -------------------------------

    public function testWideningTheHorizonDoesNotResurrectAndZeroFrozenMonths(): void
    {
        $db = $this->memDb();
        $this->seedAndFreeze($db);
        $this->assertSame(2, $this->siteVisitors($db, '2026-06'), 'precondition: June rolled up with 2 uniques');
        $this->assertSame(0, (int)$db->query("SELECT COUNT(*) FROM hits WHERE date_local < '2026-07-11' AND visitor_key IS NOT NULL")->fetchColumn(), 'precondition: June keys destroyed');

        // The operator widens the horizon 35 -> 90. Under the old rule June's
        // month start became "identifiable" again, so it was deleted and
        // rewritten from NULL keys -> 0 uniques, irreversibly.
        analyticsMaintenanceRun($db, $this->opts(['horizon_days' => 90]), '2026-08-16');

        $this->assertSame(2, $this->siteVisitors($db, '2026-06'), 'June must keep its 2 uniques — its keys are gone and cannot be recounted');
        $this->assertSame(2, $this->siteVisitors($db, '2026-07'), 'July likewise');
    }

    public function testAnEarlierTodayDoesNotResurrectFrozenMonths(): void
    {
        // tools/analytics-maintenance.php --today=<earlier date> is the same trap.
        $db = $this->memDb();
        $this->seedAndFreeze($db);
        analyticsMaintenanceRun($db, $this->opts(), '2026-07-01');
        $this->assertSame(2, $this->siteVisitors($db, '2026-06'));
    }

    public function testFreezeIsRecordedAgainstTheDataNotInferredFromSettings(): void
    {
        $db = $this->memDb();
        $this->seedAndFreeze($db);
        $state = $db->query("SELECT period_key, deidentified_at, max_hit_id FROM month_state ORDER BY period_key")->fetchAll();
        $byMonth = array_column($state, null, 'period_key');

        $this->assertArrayHasKey('2026-06', $byMonth);
        $this->assertNotNull($byMonth['2026-06']['deidentified_at'], 'June is frozen because its keys were destroyed');
        $this->assertGreaterThan(0, (int)$byMonth['2026-06']['max_hit_id'], 'the watermark the rollup was computed from is persisted');
    }

    // ----- Invariant 2: nothing de-identified before it is counted ----------

    public function testALateArrivingHitIsNotStrippedBeforeItHasBeenCounted(): void
    {
        $db = $this->memDb();
        $this->seedAndFreeze($db);

        // An archived June log is restored and ingested after June froze. Its
        // row is inserted now, so it carries a high id but an old date_local.
        $lateId = $this->seedHit($db, '2026-06-20', 'v9', 'C1', '/c1/late.html');

        $res = analyticsMaintenanceRun($db, $this->opts(), '2026-08-16');

        $key = $db->query("SELECT visitor_key FROM hits WHERE id = $lateId")->fetchColumn();
        $counted = (int)$db->query("SELECT hits FROM rollups WHERE period_type='month' AND period_key='2026-06' AND scope_type='site'")->fetchColumn();

        // It must not be BOTH uncounted and stripped — that is the silent loss.
        $this->assertFalse(
            $key === null && $counted < 3,
            'the late hit was de-identified without ever being counted in June'
        );
        $this->assertSame(3, $counted, 'June hit count is recomputable without keys, so it must include the late row');
        $this->assertArrayHasKey('late_hits', $res, 'the run reports late arrivals rather than swallowing them');
        $this->assertSame(1, (int)$res['late_hits']);
    }

    public function testUniquesBecomeUnknownRatherThanWrongWhenAFrozenMonthGrows(): void
    {
        $db = $this->memDb();
        $this->seedAndFreeze($db);
        $this->seedHit($db, '2026-06-20', 'v9', 'C1', '/c1/late.html');
        analyticsMaintenanceRun($db, $this->opts(), '2026-08-16');

        $row = $db->query("SELECT visitors, visitors_known FROM rollups WHERE period_type='month' AND period_key='2026-06' AND scope_type='site'")->fetch();
        $this->assertSame(0, (int)$row['visitors_known'], 'June uniques are no longer knowable: v9 may or may not be one of the 2 already counted');
        $this->assertSame(2, $this->siteVisitors($db, '2026-07'), 'an untouched frozen month is unaffected');
    }

    public function testLateArrivalsAreEventuallyDeidentifiedSoPrivacyStillHolds(): void
    {
        $db = $this->memDb();
        $this->seedAndFreeze($db);
        $lateId = $this->seedHit($db, '2026-06-20', 'v9', 'C1', '/c1/late.html');

        analyticsMaintenanceRun($db, $this->opts(), '2026-08-16'); // counts it
        analyticsMaintenanceRun($db, $this->opts(), '2026-08-17'); // must strip it

        $this->assertNull(
            $db->query("SELECT visitor_key FROM hits WHERE id = $lateId")->fetchColumn(),
            'a late row past the horizon must still lose its key once counted — the horizon is not optional'
        );
    }

    // ----- Invariant 3: a month that can still grow is not frozen -----------

    public function testAMonthStillBeingFilledIsNotFrozenYet(): void
    {
        $db = $this->memDb();
        // 'public' has only ever delivered June data, so as far as we can tell
        // it may still be mid-June: freezing now would strip keys off rows that
        // have not arrived to be counted.
        $this->seedHit($db, '2026-06-10', 'v1', 'C1', '/c1/a.html', 'intranet');
        $this->seedHit($db, '2026-06-11', 'v2', 'C1', '/c1/a.html', 'intranet');
        $this->seedHit($db, '2026-06-01', 'v3', 'C2', '/c2/a.html', 'public');
        $this->seedHit($db, '2026-07-02', 'v1', 'C1', '/c1/a.html', 'intranet');
        $this->seedIngestRun($db, 'intranet');
        $this->seedIngestRun($db, 'public');

        // Five days past June, inside the 7-day grace window.
        analyticsMaintenanceRun($db, $this->opts(['horizon_days' => 3]), '2026-07-05');

        $deid = $db->query("SELECT deidentified_at FROM month_state WHERE period_key = '2026-06'")->fetchColumn();
        $this->assertNotNull($deid, 'Expired identity is a data fact even while source coverage is incomplete');
        $this->assertSame(0, (int)$db->query("SELECT COUNT(*) FROM hits WHERE date_local LIKE '2026-06%' AND visitor_key IS NOT NULL")->fetchColumn(), 'The identity horizon is a hard maximum');
        $this->assertFalse(analyticsVisitorsFor($db, 'site', '', '2026-06-01', '2026-06-30', '2026-07-02')['known']);
    }

    public function testTheFillingGuardDelaysTheFreezeButNeverStallsIt(): void
    {
        // A decommissioned source's MAX(date_local) stops advancing forever. If
        // that could block freezing, keys would be retained indefinitely — the
        // exact privacy failure the horizon exists to prevent. The grace window
        // has to bound the wait.
        $db = $this->memDb();
        $this->seedHit($db, '2026-06-10', 'v1', 'C1', '/c1/a.html', 'intranet');
        $this->seedHit($db, '2026-06-01', 'v3', 'C2', '/c2/a.html', 'retired-source');
        $this->seedHit($db, '2026-07-02', 'v1', 'C1', '/c1/a.html', 'intranet');
        $this->seedIngestRun($db, 'intranet');
        $this->seedIngestRun($db, 'retired-source');

        analyticsMaintenanceRun($db, $this->opts(['horizon_days' => 3]), '2026-07-05'); // inside grace
        $this->assertSame(0, (int)$db->query("SELECT COUNT(*) FROM hits WHERE date_local LIKE '2026-06%' AND visitor_key IS NOT NULL")->fetchColumn());

        // Past the grace window: the dead source no longer holds June hostage.
        analyticsMaintenanceRun($db, $this->opts(['horizon_days' => 3]), '2026-07-10');
        $this->assertSame(0, (int)$db->query("SELECT COUNT(*) FROM hits WHERE date_local LIKE '2026-06%' AND visitor_key IS NOT NULL")->fetchColumn(), 'the freeze must proceed once the grace window closes');
        $this->assertNotNull($db->query("SELECT deidentified_at FROM month_state WHERE period_key = '2026-06'")->fetchColumn());
    }

    public function testAnErroredIngestRunCountsAsBehindNotAsCaughtUp(): void
    {
        // An unreadable log share records budget_exhausted = 0 with an error,
        // which the original caught-up check read as healthy.
        $db = $this->memDb();
        $this->seedHit($db, '2026-06-10', 'v1');
        $db->exec("INSERT INTO ingest_runs (started_at, finished_at, source, lines_read, hits_stored, files_touched, budget_exhausted, error) VALUES ('2026-08-15 03:00:00', '2026-08-15 03:00:01', 'intranet', 0, 0, 0, 0, 'log dir unreadable')");

        $res = analyticsMaintenanceRun($db, $this->opts(), '2026-08-15');
        $this->assertTrue($res['skipped'], 'a source whose last run errored is not caught up');
        $this->assertStringContainsString('intranet', (string)$res['skip_reason']);
    }

    // ----- Invariant 4: mutations invalidate --------------------------------

    public function testReattributionRecomputesAMonthThatIsNotYetFrozen(): void
    {
        $db = $this->memDb();
        // Everything inside the horizon: nothing is frozen.
        $this->seedHit($db, '2026-08-02', 'v1', null, '/shared/a.html');
        $this->seedHit($db, '2026-08-03', 'v2', null, '/shared/b.html');
        $this->seedIngestRun($db, 'intranet');
        analyticsMaintenanceRun($db, $this->opts(), '2026-09-02'); // August completes, rolls, but stays inside horizon

        $db->prepare("INSERT INTO course_paths (course_id, host, path_prefix, origin, created_at) VALUES ('C7', 'h', '/shared/', 'manual', '2026-09-02')")->execute();
        analyticsReattributePrefix($db, 'h', '/shared/');
        analyticsMaintenanceRun($db, $this->opts(), '2026-09-03');

        $this->assertSame(
            2,
            (int)$db->query("SELECT visitors FROM rollups WHERE period_type='month' AND period_key='2026-08' AND scope_type='course' AND scope_key='C7'")->fetchColumn(),
            'keys are intact, so the course rollup must be recomputed to reflect the new rule'
        );
    }

    public function testReattributingAFrozenMonthMarksUniquesUnknownAndFixesTheCountableColumns(): void
    {
        $db = $this->memDb();
        $this->seedAndFreeze($db);

        // A rule change re-points June/July traffic at a different course.
        $db->prepare("INSERT INTO course_paths (course_id, host, path_prefix, origin, created_at) VALUES ('C9', 'h', '/c1/', 'manual', '2026-08-16')")->execute();
        $moved = analyticsReattributePrefix($db, 'h', '/c1/');
        $this->assertGreaterThan(0, $moved, 'precondition: hits actually moved course');

        analyticsMaintenanceRun($db, $this->opts(), '2026-08-16');

        $row = $db->query("SELECT hits, visitors, visitors_known FROM rollups WHERE period_type='month' AND period_key='2026-06' AND scope_type='course' AND scope_key='C9'")->fetch();
        $this->assertNotFalse($row, 'C9 must get a June rollup row — it now owns those hits');
        $this->assertSame(2, (int)$row['hits'], 'hit counts need no keys, so they are exact');
        $this->assertSame(0, (int)$row['visitors_known'], 'uniques for a frozen month cannot be recomputed after re-attribution');
    }

    public function testAFrozenMonthLeftAloneKeepsKnownUniques(): void
    {
        $db = $this->memDb();
        $this->seedAndFreeze($db);
        analyticsMaintenanceRun($db, $this->opts(), '2026-08-16');
        $row = $db->query("SELECT visitors, visitors_known FROM rollups WHERE period_type='month' AND period_key='2026-06' AND scope_type='site'")->fetch();
        $this->assertSame(1, (int)$row['visitors_known'], 'no mutation, no doubt');
        $this->assertSame(2, (int)$row['visitors']);
    }

    // ----- how the three states render --------------------------------------

    public function testAnUnrecomputableFigureRendersAsUnknownNotAsANumber(): void
    {
        // The whole point of tracking visitors_known: never print a figure the
        // data can no longer support.
        $unknown = analyticsVisitorsCell(['visitors' => 47, 'visitors_approx' => true, 'visitors_known' => false], 'note');
        $this->assertStringNotContainsString('47', $unknown, 'the stale figure must not be shown');
        $this->assertStringContainsString('&mdash;', $unknown);
        $this->assertStringContainsString('Unavailable', $unknown, 'and it must say why');

        $approx = analyticsVisitorsCell(['visitors' => 47, 'visitors_approx' => true, 'visitors_known' => true], 'note');
        $this->assertStringContainsString('47', $approx);
        $this->assertStringContainsString('≈', $approx);

        $exact = analyticsVisitorsCell(['visitors' => 47, 'visitors_approx' => false, 'visitors_known' => true], 'note');
        $this->assertStringContainsString('47', $exact);
        $this->assertStringNotContainsString('≈', $exact);

        // Rows from paths that never set the flag keep rendering as before.
        $this->assertStringContainsString('47', analyticsVisitorsCell(['visitors' => 47, 'visitors_approx' => false], 'note'));
    }

    public function testTheUnknownStatePropagatesFromTheRollupToTheReadPath(): void
    {
        $db = $this->memDb();
        $this->seedAndFreeze($db);
        $this->seedHit($db, '2026-06-20', 'v9', 'C1', '/c1/late.html');
        analyticsMaintenanceRun($db, $this->opts(), '2026-08-16');

        $r = analyticsVisitorsFor($db, 'site', '', '2026-06-01', '2026-08-16', '2026-07-12');
        $this->assertFalse($r['known'], 'a June rollup marked unknown must poison the range that includes it');
        $this->assertStringContainsString('&mdash;', analyticsVisitorsCell([
            'visitors' => $r['visitors'], 'visitors_approx' => $r['approx'], 'visitors_known' => $r['known'],
        ], 'note'));

        // A range that does not reach into the damaged month is unaffected.
        $clean = analyticsVisitorsFor($db, 'site', '', '2026-07-01', '2026-08-16', '2026-07-12');
        $this->assertTrue($clean['known']);
    }

    // ----- the partial-month cap --------------------------------------------

    public function testAPartiallyCoveredFrozenMonthCannotContributeMoreUniquesThanItHasHits(): void
    {
        // Day rollups are only written for site/source/course, so the
        // min($days, $month) cap silently degraded to the bare month for the
        // page and ministry scopes — a range covering three days of a busy
        // month contributed the WHOLE month's uniques.
        $db = $this->memDb();
        for ($i = 1; $i <= 40; $i++) {
            $day = str_pad((string)(($i % 25) + 1), 2, '0', STR_PAD_LEFT);
            $this->seedHit($db, '2026-06-' . $day, 'v' . $i, 'C1', '/p1');
        }
        // Only two people touched the page in the last three days of June.
        $this->seedHit($db, '2026-06-29', 'x1', 'C1', '/p1');
        $this->seedHit($db, '2026-06-30', 'x2', 'C1', '/p1');
        $this->seedHit($db, '2026-08-14', 'v1', 'C1', '/p1');
        $this->seedIngestRun($db, 'intranet');
        analyticsMaintenanceRun($db, $this->opts(), '2026-08-15');

        $monthUniques = (int)$db->query("SELECT visitors FROM rollups WHERE period_type='month' AND period_key='2026-06' AND scope_type='page' AND scope_key='h|/p1'")->fetchColumn();
        $this->assertGreaterThan(30, $monthUniques, 'precondition: June is a busy month for this page');

        $r = analyticsVisitorsFor($db, 'page', 'h|/p1', '2026-06-28', '2026-06-30', '2026-07-12');
        $this->assertLessThanOrEqual(
            2,
            $r['visitors'],
            'three days holding 2 hits cannot contain more than 2 unique visitors, whatever the month total is'
        );
    }

    // ----- rule precedence when two courses claim one prefix ----------------

    public function testAManualRuleBeatsAnAutoRuleForTheSamePrefix(): void
    {
        // Two courses genuinely sharing a folder cannot both be credited by a
        // path rule, so some arbitration is unavoidable. The defect was that
        // `origin` took no part in it: the tie broke on the lexically smallest
        // course_id, and analyticsLoadRules did not even select origin — so an
        // admin adding a manual rule to correct it had no lever at all.
        $rules = analyticsCompileRules([
            ['course_id' => 'ZZZ', 'host' => 'h', 'path_prefix' => '/shared/', 'origin' => 'manual'],
            ['course_id' => 'AAA', 'host' => 'h', 'path_prefix' => '/shared/', 'origin' => 'auto:path_live'],
        ]);
        $this->assertSame('ZZZ', analyticsAttribute('h', '/shared/x.html', null, $rules), 'the hand-written rule must win, despite the later course_id');
    }

    public function testEqualAutoRulesStillBreakTheTieDeterministically(): void
    {
        $a = analyticsCompileRules([
            ['course_id' => 'B', 'host' => 'h', 'path_prefix' => '/s/', 'origin' => 'auto:links'],
            ['course_id' => 'A', 'host' => 'h', 'path_prefix' => '/s/', 'origin' => 'auto:path_live'],
        ]);
        $b = analyticsCompileRules([
            ['course_id' => 'A', 'host' => 'h', 'path_prefix' => '/s/', 'origin' => 'auto:path_live'],
            ['course_id' => 'B', 'host' => 'h', 'path_prefix' => '/s/', 'origin' => 'auto:links'],
        ]);
        $this->assertSame(
            analyticsAttribute('h', '/s/x', null, $a),
            analyticsAttribute('h', '/s/x', null, $b),
            'row order must not change the answer'
        );
    }

    public function testLongestPrefixStillWinsRegardlessOfOrigin(): void
    {
        // Specificity outranks origin: a manual rule on a shorter prefix must
        // not swallow a more specific auto rule.
        $rules = analyticsCompileRules([
            ['course_id' => 'BROAD', 'host' => 'h', 'path_prefix' => '/c/', 'origin' => 'manual'],
            ['course_id' => 'DEEP', 'host' => 'h', 'path_prefix' => '/c/deep/', 'origin' => 'auto:links'],
        ]);
        $this->assertSame('DEEP', analyticsAttribute('h', '/c/deep/a.html', null, $rules));
        $this->assertSame('BROAD', analyticsAttribute('h', '/c/other.html', null, $rules));
    }

    public function testRulesLoadedFromTheDatabaseCarryTheirOrigin(): void
    {
        $db = $this->memDb();
        $db->exec("INSERT INTO course_paths (course_id, host, path_prefix, origin, created_at) VALUES ('ZZZ','h','/shared/','manual','2026-08-17')");
        $db->exec("INSERT INTO course_paths (course_id, host, path_prefix, origin, created_at) VALUES ('AAA','h','/shared/','auto:path_live','2026-08-17')");
        $this->assertSame('ZZZ', analyticsAttribute('h', '/shared/x.html', null, analyticsLoadRules($db)), 'origin must survive the round trip through the database');
    }

    // ----- data minimisation -------------------------------------------------

    public function testDeidentificationAlsoDropsTheQuasiIdentifyingDimensions(): void
    {
        // Nulling only visitor_key left (ministry, division, branch) on the hit
        // at full second precision. A real level3_branch is a handful of
        // people, so grouping de-identified rows on that tuple reconstructs the
        // per-person trail the horizon exists to destroy. Ministry is kept —
        // it is the reporting dimension; division and branch are read by
        // nothing at all.
        $db = $this->memDb();
        $this->seedHit($db, '2026-06-10', 'v1');
        $this->seedHit($db, '2026-06-11', 'v2');
        $this->seedHit($db, '2026-08-14', 'v1');
        $db->exec("UPDATE hits SET ministry = 'Ministry of Health', division = 'Division D', branch = 'Branch 6'");
        $this->seedIngestRun($db, 'intranet');

        analyticsMaintenanceRun($db, $this->opts(), '2026-08-15');

        $row = $db->query("SELECT ministry, division, branch FROM hits WHERE date_local = '2026-06-10'")->fetch();
        $this->assertSame('Ministry of Health', $row['ministry'], 'ministry is the reporting dimension and survives');
        $this->assertNull($row['division'], 'division re-links a trail and is read by nothing');
        $this->assertNull($row['branch'], 'branch is the small-population quasi-identifier');

        // Inside the horizon nothing is stripped.
        $recent = $db->query("SELECT branch FROM hits WHERE date_local = '2026-08-14'")->fetch();
        $this->assertSame('Branch 6', $recent['branch']);
    }

    public function testJobTitleIsNeitherCollectedNorRetained(): void
    {
        // classification (jobcode_desc) and empl_status were stored for every
        // resolved visitor and read by nothing — collection beyond purpose, and
        // job title + branch + ministry is close to a direct identifier.
        $dims = analyticsDimensionsFromRecord([
            'Organization' => 'Ministry of Health',
            'level2_division' => 'Division D',
            'level3_branch' => 'Branch 6',
            'jobcode_desc' => 'Info Sys R24',
            'EMPL_STATUS' => 'A',
        ]);
        $this->assertSame('Ministry of Health', $dims['ministry']);
        $this->assertArrayNotHasKey('classification', $dims, 'job title must not be collected');
        $this->assertArrayNotHasKey('empl_status', $dims);
    }

    public function testMaintenanceDrainsJobTitlesAlreadyStored(): void
    {
        $db = $this->memDb();
        $db->exec("INSERT INTO visitors (visitor_key, ministry, classification, empl_status, first_seen, last_seen) VALUES ('v1','Ministry of Health','Clerk R9','A','2026-06-10 09:00:00','2026-08-14 09:00:00')");
        $this->seedHit($db, '2026-08-14', 'v1');
        $this->seedIngestRun($db, 'intranet');

        analyticsMaintenanceRun($db, $this->opts(), '2026-08-15');

        $v = $db->query("SELECT ministry, classification, empl_status FROM visitors WHERE visitor_key = 'v1'")->fetch();
        $this->assertNull($v['classification'], 'previously collected job titles must be cleared, not just left');
        $this->assertNull($v['empl_status']);
        $this->assertSame('Ministry of Health', $v['ministry']);
    }

    // ----- the ingest-behind skip ------------------------------------------

    public function testADecommissionedSourceDoesNotBlockMaintenanceForever(): void
    {
        // The behind check was not restricted to configured sources, so a
        // source removed from ANALYTICS_LOG_SOURCES kept its last
        // budget_exhausted row and blocked rollups — and therefore
        // de-identification — site-wide, indefinitely, while the retention
        // prune carried on regardless.
        $db = $this->memDb();
        $this->seedHit($db, '2026-06-10', 'v1');
        $this->seedHit($db, '2026-08-14', 'v1');
        $this->seedIngestRun($db, 'intranet');
        $db->exec("INSERT INTO ingest_runs (started_at, finished_at, source, lines_read, hits_stored, files_touched, budget_exhausted, error) VALUES ('2026-08-15 03:00:00','2026-08-15 03:00:45','retired-source',0,0,0,1,NULL)");

        $res = analyticsMaintenanceRun($db, $this->opts(['sources' => ['intranet']]), '2026-08-15');
        $this->assertFalse($res['skipped'], 'a source that is no longer configured cannot hold maintenance hostage');
    }

    public function testAConfiguredSourceThatIsBehindStillBlocksAndIsReported(): void
    {
        $db = $this->memDb();
        $this->seedHit($db, '2026-06-10', 'v1');
        $db->exec("INSERT INTO ingest_runs (started_at, finished_at, source, lines_read, hits_stored, files_touched, budget_exhausted, error) VALUES ('2026-08-15 03:00:00','2026-08-15 03:00:45','intranet',0,0,0,1,NULL)");

        $res = analyticsMaintenanceRun($db, $this->opts(['sources' => ['intranet']]), '2026-08-15');
        $this->assertTrue($res['skipped']);
        $this->assertStringContainsString('intranet', (string)$res['skip_reason']);
        $this->assertSame(1, (int)$db->query("SELECT COUNT(*) FROM hits WHERE visitor_key IS NULL")->fetchColumn(), 'Identity expiry continues while reporting is blocked');
    }

    public function testAProlongedSkipIsSurfacedRatherThanSilent(): void
    {
        // Skipping is correct, but skipping unboundedly and quietly is not:
        // keys are retained past the horizon for as long as it lasts.
        $db = $this->memDb();
        $this->seedHit($db, '2026-06-10', 'v1');
        $db->exec("INSERT INTO ingest_runs (started_at, finished_at, source, lines_read, hits_stored, files_touched, budget_exhausted, error) VALUES ('2026-08-01 03:00:00','2026-08-01 03:00:45','intranet',0,0,0,1,NULL)");

        for ($d = 1; $d <= 4; $d++) {
            $res = analyticsMaintenanceRun($db, $this->opts(['sources' => ['intranet']]), '2026-08-0' . $d);
        }

        $this->assertTrue($res['skipped']);
        $this->assertArrayHasKey('skipped_days', $res, 'the run reports how long this has been going on');
        $this->assertGreaterThanOrEqual(3, (int)$res['skipped_days']);
        $this->assertTrue((bool)($res['skip_escalated'] ?? false), 'a prolonged skip is escalated, not left to be noticed');
    }

    // ----- a source must be able to stop being behind ------------------------

    public function testACleanNoOpPassClearsAStuckBudgetExhaustedFlag(): void
    {
        // A run that stops exactly on the batch boundary records
        // budget_exhausted = 1 even though it finished the file. The next pass
        // has nothing to read, and quiet no-op ticks are deliberately not
        // recorded — so the exhausted row stays the latest one forever and
        // rollups, de-identification and the content feed are all blocked
        // indefinitely by a source that is in fact caught up.
        $db = $this->memDb();
        $db->exec("INSERT INTO ingest_runs (started_at, finished_at, source, lines_read, hits_stored, files_touched, budget_exhausted, error) VALUES ('2026-08-15 03:00:00','2026-08-15 03:00:45','intranet',500,500,1,1,NULL)");
        $this->assertSame(['intranet'], analyticsSourcesBehind($db, ['intranet']), 'precondition: marked behind');

        // A clean pass over the same source that reads nothing new.
        analyticsRecordCaughtUp($db, 'intranet');

        $this->assertSame([], analyticsSourcesBehind($db, ['intranet']), 'a source with nothing left to read is not behind');
    }

    public function testClearingIsScopedToTheSourceThatCaughtUp(): void
    {
        $db = $this->memDb();
        $db->exec("INSERT INTO ingest_runs (started_at, finished_at, source, lines_read, hits_stored, files_touched, budget_exhausted, error) VALUES ('2026-08-15 03:00:00','2026-08-15 03:00:45','intranet',500,500,1,1,NULL)");
        $db->exec("INSERT INTO ingest_runs (started_at, finished_at, source, lines_read, hits_stored, files_touched, budget_exhausted, error) VALUES ('2026-08-15 03:00:00','2026-08-15 03:00:45','public',500,500,1,1,NULL)");

        analyticsRecordCaughtUp($db, 'intranet');

        $this->assertSame(['public'], analyticsSourcesBehind($db, ['intranet', 'public']), 'the other source really is still behind');
    }

    public function testAnAlreadyHealthySourceIsNotSpammedWithNoOpRuns(): void
    {
        $db = $this->memDb();
        $db->exec("INSERT INTO ingest_runs (started_at, finished_at, source, lines_read, hits_stored, files_touched, budget_exhausted, error) VALUES ('2026-08-15 03:00:00','2026-08-15 03:00:01','intranet',10,10,1,0,NULL)");
        $before = (int)$db->query("SELECT COUNT(*) FROM ingest_runs")->fetchColumn();

        analyticsRecordCaughtUp($db, 'intranet');
        analyticsRecordCaughtUp($db, 'intranet');

        $this->assertSame($before, (int)$db->query("SELECT COUNT(*) FROM ingest_runs")->fetchColumn(), 'nothing to clear, nothing to write — the run log stays readable');
    }

    // ----- reporting correctness (PR #442 review, items 5-8) -----------------

    public function testTheHitThatTriggersAStaleRefreshGetsTheNewMinistry(): void
    {
        // Ingest re-arms resolution after 180 days but denormalises the
        // PREVIOUS dimensions onto the triggering hit, and the resolver
        // back-fills only rows where ministry IS NULL — so that hit kept the
        // old ministry forever, which is precisely the hit that proved the
        // person had moved.
        $db = $this->memDb();
        $db->exec("INSERT INTO visitors (visitor_key, idir_pending, idir_pending_since, ministry, division, branch, resolved_at, first_seen, last_seen)
            VALUES ('v1', 'ahaggett', '2026-08-14 09:00:00', 'Old Ministry', 'Old Div', 'Old Branch', '2026-01-01 09:00:00', '2026-01-01 09:00:00', '2026-08-14 09:00:00')");
        $db->prepare("INSERT INTO hits (source, via, ts_utc, date_local, host, path, hit_type, status, visitor_key, ministry, division, branch)
            VALUES ('intranet','log','2026-08-14 12:00:00','2026-08-14','h','/c1/a.html','page',200,'v1','Old Ministry','Old Div','Old Branch')")->execute();

        analyticsResolvePendingVisitors($db, fn() => [
            'status' => 'ok',
            'record' => ['Organization' => 'New Ministry', 'level2_division' => 'New Div', 'level3_branch' => 'New Branch'],
        ], ['now' => '2026-08-15 09:00:00', 'delay_ms' => 0]);

        $this->assertSame('New Ministry', $db->query("SELECT ministry FROM hits")->fetchColumn(), 'the hit that triggered the refresh must be corrected too');
        $this->assertSame('New Branch', $db->query("SELECT branch FROM hits")->fetchColumn());
    }

    public function testAnAllTimeSummaryDoesNotMixPrunedHitsWithRetainedRollups(): void
    {
        // Hit totals come from retained `hits`; visitor totals can come from
        // frozen rollups. After retention pruning that produced "0 hits,
        // approximately 1 visitor" for the same period.
        $db = $this->memDb();
        $db->exec("INSERT INTO rollups (period_type, period_key, scope_type, scope_key, hits, page_hits, download_hits, visitors, computed_at)
            VALUES ('month','2024-01','course','C1',12,12,0,3,'2024-02-02 03:00:00')");
        $db->exec("INSERT INTO month_state (period_key, rolled_at, max_hit_id, deidentified_at) VALUES ('2024-01','2024-02-02 03:00:00',1,'2024-02-02 03:00:00')");
        // Every raw hit for that month has since been pruned.

        $summary = analyticsCourseSummary($db, 'C1', '2024-01-01', '2026-08-15', '2026-07-11');

        $this->assertFalse(
            $summary['hits'] === 0 && $summary['visitors'] > 0,
            'a period cannot hold zero hits and some visitors: ' . json_encode($summary)
        );
        $this->assertSame(12, $summary['hits'], 'hit counts survive in the rollup and must be used once the raw rows are gone');
    }

    public function testOverviewTotalsPropagateUnknownVisitorState(): void
    {
        $db = $this->memDb();
        $this->seedAndFreeze($db);
        $this->seedHit($db, '2026-06-20', 'v9', 'C1', '/c1/late.html');
        analyticsMaintenanceRun($db, $this->opts(), '2026-08-16');

        $totals = analyticsOverviewTotals($db, '2026-06-01', '2026-08-16', '2026-07-12');
        $this->assertArrayHasKey('visitors_known', $totals['total'], 'the overview must carry the unknown state, not silently drop it');
        $this->assertFalse($totals['total']['visitors_known'], 'June is unknown, so a range covering June is unknown');
    }

    public function testChartMonthUniquesReportUnknownRatherThanAStaleNumber(): void
    {
        $db = $this->memDb();
        $this->seedAndFreeze($db);
        $db->exec("UPDATE rollups SET visitors = 7, visitors_known = 0 WHERE period_type='month' AND period_key='2026-06' AND scope_type='site'");

        $months = analyticsMonthUniques($db, 'site', '', '2026-06-01', '2026-08-16');
        $this->assertArrayHasKey('2026-06', $months);
        $this->assertNull($months['2026-06'], 'a figure the data can no longer support must not be charted as 7');
        $this->assertNotNull($months['2026-07'] ?? null, 'an untouched month still reports its number');
    }

    public function testThePagesReportNeverAttributesOneRowToAnArbitraryCourse(): void
    {
        // Beacon URLs intentionally drop query strings, so several LMS courses
        // can share one path. Grouping by host/path while selecting a bare
        // course_id let SQLite pick whichever it liked, and the row linked to
        // it as though that were the answer.
        $db = $this->memDb();
        foreach (['C1', 'C2'] as $course) {
            $db->prepare("INSERT INTO hits (source, via, ts_utc, date_local, host, path, hit_type, status, course_id, visitor_key)
                VALUES ('intranet','log','2026-08-14 12:00:00','2026-08-14','h','/shared/page.html','page',200,?,?)")
                ->execute([$course, 'v-' . $course]);
        }

        $result = analyticsTopPages($db, '2026-08-01', '2026-08-16', [], 'hits', 'desc', 10, 0, null);
        $row = null;
        foreach ($result['rows'] ?? $result as $r) {
            if (($r['path'] ?? '') === '/shared/page.html') {
                $row = $r;
            }
        }
        $this->assertNotNull($row, 'the page should still be reported');
        $this->assertSame(2, (int)$row['hits']);
        $this->assertNull($row['course_id'], 'mixed attribution must be represented as mixed, not as one arbitrary winner');
        $this->assertSame(2, (int)($row['course_count'] ?? 0), 'and the report should say how many courses share the path');
    }

    // ----- migration of an existing database --------------------------------

    public function testBackfillDoesNotMistakeUnauthenticatedTrafficForDeidentification(): void
    {
        // Hits from the public NonSSO host are never keyed in the first place.
        // A month full of them is NOT frozen — it is perfectly recomputable —
        // and marking it frozen would strand it forever.
        $db = $this->memDb();
        $this->seedHit($db, '2026-06-10', null, 'C1', '/c1/a.html', 'public');
        $this->seedHit($db, '2026-06-11', null, 'C1', '/c1/b.html', 'public');
        $this->seedHit($db, '2026-06-12', 'v1', 'C1', '/c1/c.html', 'intranet');
        // A rollup whose stored uniques match what is still recountable (1).
        $db->exec("INSERT INTO rollups (period_type, period_key, scope_type, scope_key, hits, page_hits, download_hits, visitors, computed_at) VALUES ('month','2026-06','site','',3,3,0,1,'2026-07-02 03:00:00')");
        $db->exec("DROP TABLE month_state");

        analyticsEnsureSchema($db);

        $june = $db->query("SELECT deidentified_at FROM month_state WHERE period_key='2026-06'")->fetch();
        $this->assertNotFalse($june);
        $this->assertNull($june['deidentified_at'], 'no keys were destroyed: stored uniques equal what is recountable');
    }

    public function testEnsureSchemaBackfillsMonthStateForAnAlreadyDeidentifiedDatabase(): void
    {
        // A Phase-2 database that froze months before month_state existed: the
        // freeze fact must be inferred from the data, not lost (which would
        // make every historical month recomputable — and zero).
        $db = new PDO('sqlite::memory:');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        analyticsEnsureSchema($db);
        $this->seedHit($db, '2026-06-10', null);           // already de-identified
        $this->seedHit($db, '2026-07-05', 'v1');            // still keyed
        $db->exec("INSERT INTO rollups (period_type, period_key, scope_type, scope_key, hits, page_hits, download_hits, visitors, computed_at) VALUES ('month','2026-06','site','',1,1,0,5,'2026-07-02 03:00:00')");
        $db->exec("INSERT INTO rollups (period_type, period_key, scope_type, scope_key, hits, page_hits, download_hits, visitors, computed_at) VALUES ('month','2026-07','site','',1,1,0,1,'2026-08-02 03:00:00')");
        $db->exec("DROP TABLE month_state");

        analyticsEnsureSchema($db);

        $june = $db->query("SELECT deidentified_at, max_hit_id FROM month_state WHERE period_key='2026-06'")->fetch();
        $this->assertNotFalse($june, 'June must be reconstructed into month_state');
        $this->assertNotNull($june['deidentified_at'], 'June has a NULL-keyed hit and a rollup: it is demonstrably frozen');
        $this->assertGreaterThan(0, (int)$june['max_hit_id']);

        $july = $db->query("SELECT deidentified_at FROM month_state WHERE period_key='2026-07'")->fetch();
        $this->assertTrue($july === false || $july['deidentified_at'] === null, 'July still has its keys: not frozen');

        // And the reconstructed freeze survives a maintenance pass.
        $this->seedIngestRun($db, 'intranet');
        analyticsMaintenanceRun($db, $this->opts(['horizon_days' => 400]), '2026-08-15');
        $this->assertSame(5, $this->siteVisitors($db, '2026-06'), 'the inferred freeze protects June from being rewritten as 0');
    }
}
