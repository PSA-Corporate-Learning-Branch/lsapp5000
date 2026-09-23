<?php

namespace App\Tests\Unit;

use PDO;
use App\Tests\AnalyticsInterleavedPDO;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../includes/analytics_jobs_service.php';
require_once __DIR__ . '/../../includes/sqlite_backup.php';
require_once __DIR__ . '/../../includes/analytics_chart.php';

class AnalyticsLaunchBlockersTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/analytics-launch-' . bin2hex(random_bytes(5));
        mkdir($this->dir);
        mkdir($this->dir . '/logs');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/logs/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir . '/logs');
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    private function db(?string $path = null): AnalyticsInterleavedPDO
    {
        $db = new AnalyticsInterleavedPDO('sqlite:' . ($path ?? ':memory:'));
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $db->exec('PRAGMA journal_mode=WAL');
        $db->exec('PRAGMA busy_timeout=100');
        analyticsEnsureSchema($db);
        return $db;
    }

    private function hit(PDO $db, string $day = '2026-09-10', ?string $visitor = 'fictional-key', string $path = '/shared/guide.pdf', string $course = 'C1'): void
    {
        $db->prepare("INSERT INTO hits (source, ts_utc, date_local, host, path, hit_type, status, visitor_key, course_id)
            VALUES ('review', ?, ?, 'review.example', ?, 'page', 200, ?, ?)")->execute([$day . ' 12:00:00', $day, $path, $visitor, $course]);
    }

    private function config(): array
    {
        return ['pepper' => 'test-only-pepper', 'sync_rules' => false, 'ignore_before' => '2026-01-01',
            'batch_size' => 50, 'sources' => ['review' => ['host' => 'review.example', 'authenticated' => true, 'log_dir' => $this->dir . '/logs']]];
    }

    private function log(int $lines = 1): string
    {
        $file = $this->dir . '/logs/u_ex260910.log';
        file_put_contents($file, "#Fields: date time cs-method cs-uri-stem cs-host sc-status cs(User-Agent)\n"
            . str_repeat("2026-09-10 12:00:00 GET /shared/guide.pdf review.example 200 Mozilla/5.0\n", $lines));
        return $file;
    }

    private function rejectHitUpdates(PDO $db): void
    {
        $db->exec("CREATE TRIGGER reject_updates BEFORE UPDATE OF course_id ON hits BEGIN SELECT RAISE(ABORT, 'injected attribution failure'); END");
    }

    private function assertFailsAndRollsBack(PDO $db, callable $edit): void
    {
        try {
            $edit();
            $this->fail('The injected write failure must escape the operation');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('injected attribution failure', $e->getMessage());
        }
        $this->assertFalse($db->inTransaction());
        $db->exec('DROP TRIGGER reject_updates');
    }

    public function testFailedAddLeavesNoRuleAndRetryRepairsTraffic(): void
    {
        foreach (['prefix', 'exact', 'site'] as $mode) {
            $db = $this->db();
            $this->hit($db);
            $db->exec("UPDATE hits SET course_id = NULL, site_key = 'approved-course'");
            $this->rejectHitUpdates($db);
            $add = fn() => analyticsAddCoursePath(
                $db,
                'C1',
                $mode === 'site' ? '*' : 'review.example',
                $mode === 'site' ? 'approved-course' : ($mode === 'exact' ? '/shared/guide.pdf' : '/shared/'),
                null,
                $mode === 'exact' ? 'exact' : 'prefix'
            );
            $this->assertFailsAndRollsBack($db, $add);
            $this->assertSame(0, (int)$db->query('SELECT COUNT(*) FROM course_paths')->fetchColumn());
            $this->assertNull($db->query('SELECT course_id FROM hits')->fetchColumn());
            $this->assertSame('success', $add()['type']);
            $this->assertSame('C1', $db->query('SELECT course_id FROM hits')->fetchColumn());
        }
    }

    public function testFailedRemovalPreservesRuleAndAssignmentsUntilRetry(): void
    {
        $db = $this->db();
        $this->hit($db);
        analyticsAddCoursePath($db, 'C1', 'review.example', '/shared/guide.pdf', null, 'exact');
        $id = (int)$db->query('SELECT id FROM course_paths')->fetchColumn();
        $this->rejectHitUpdates($db);
        $this->assertFailsAndRollsBack($db, fn() => analyticsDeleteCoursePath($db, $id));
        $this->assertSame($id, (int)$db->query('SELECT id FROM course_paths')->fetchColumn());
        $this->assertSame('C1', $db->query('SELECT course_id FROM hits')->fetchColumn());
        analyticsDeleteCoursePath($db, $id);
        $this->assertNull($db->query('SELECT course_id FROM hits')->fetchColumn());
    }

    public function testAutoRefreshAndOrphanRetirementRollBackTogether(): void
    {
        $db = $this->db();
        $main = new PDO('sqlite::memory:');
        $main->exec('CREATE TABLE courses (course_id TEXT, course_name TEXT, status TEXT, path_live TEXT,
            legacy_content_folder TEXT, legacy_content_source TEXT, course_name_slug TEXT,
            repository_url TEXT, repo_publish_target TEXT, repo_published_at TEXT)');
        $main->exec('CREATE TABLE link_types (id INTEGER, name TEXT)');
        $main->exec('CREATE TABLE courses_links (id INTEGER, course_id TEXT, url TEXT, link_type_id INTEGER)');
        $main->exec("INSERT INTO courses (course_id, status, path_live) VALUES ('C2', 'Active', 'https://review.example/shared/')");
        $this->hit($db);
        analyticsAddCoursePath($db, 'C1', 'review.example', '/shared/', null);
        $this->rejectHitUpdates($db);
        $sync = fn() => analyticsSyncAutoCoursePaths($db, $main, [['match' => 'https://review.example/', 'host' => 'review.example', 'base' => '/']]);
        $this->assertFailsAndRollsBack($db, $sync);
        $this->assertSame(['C1'], $db->query('SELECT course_id FROM course_paths')->fetchAll(PDO::FETCH_COLUMN));
        $this->assertSame('C1', $db->query('SELECT course_id FROM hits')->fetchColumn());
        $sync();
        $this->assertSame('C2', $db->query('SELECT course_id FROM hits')->fetchColumn());
    }

    public function testRuleChangeBeforeFirstBatchAndBetweenBatchesConvergesWithoutReplay(): void
    {
        $this->log(101);
        $a = $this->db($this->dir . '/race.db');
        $b = $this->db($this->dir . '/race.db');
        $a->beforeHitPrepare = fn() => analyticsAddCoursePath($b, 'C1', 'review.example', '/shared/guide.pdf', null, 'exact');
        $a->afterCommit = function () use ($b): void {
            $id = (int)$b->query('SELECT id FROM course_paths')->fetchColumn();
            analyticsDeleteCoursePath($b, $id);
            analyticsAddCoursePath($b, 'C2', 'review.example', '/shared/guide.pdf', null, 'exact');
        };
        analyticsIngestRunOnce($a, null, $this->config());
        $this->assertSame(['C2'], $a->query('SELECT DISTINCT course_id FROM hits')->fetchAll(PDO::FETCH_COLUMN));
        $cursor = $a->query('SELECT byte_offset FROM log_files')->fetchColumn();
        analyticsIngestRunOnce($a, null, $this->config());
        $this->assertSame(101, (int)$a->query('SELECT COUNT(*) FROM hits')->fetchColumn());
        $this->assertSame($cursor, $a->query('SELECT byte_offset FROM log_files')->fetchColumn());
    }

    public function testTheWriterReservationPreventsRuleChangesUntilCommit(): void
    {
        $a = $this->db($this->dir . '/writer.db');
        $b = $this->db($this->dir . '/writer.db');
        analyticsWriteTransaction($a, function () use ($b): void {
            try {
                analyticsAddCoursePath($b, 'C1', 'review.example', '/shared/', null);
                $this->fail('A second connection must not change rules while the first holds the writer');
            } catch (\PDOException $e) {
                $this->assertStringContainsString('locked', $e->getMessage());
            }
        });
        $this->assertSame('success', analyticsAddCoursePath($b, 'C1', 'review.example', '/shared/', null)['type']);
        $this->assertSame(1, (int)$a->query('SELECT COUNT(*) FROM course_paths')->fetchColumn());
    }

    public function testExactIncomingRulesRejectSuffixesAndSiblingPaths(): void
    {
        $db = $this->db();
        analyticsAddCoursePath($db, 'C1', 'review.example', '/shared/guide.pdf', null, 'exact');
        $rules = analyticsLoadRules($db);
        $this->assertSame('C1', analyticsAttribute('review.example', '/shared/guide.pdf', null, $rules));
        foreach (['/shared/guide.pdf.bak', '/shared/guide.pdf/extra', '/shared/guide2.pdf'] as $path) {
            $this->assertNull(analyticsAttribute('review.example', $path, null, $rules));
        }
    }

    public function testQuietSourceNeedsAFirstObservationAndThatObservationExpires(): void
    {
        $db = $this->db();
        $sources = $this->config()['sources'];
        $this->assertSame(['review'], analyticsSourcesBehind($db, $sources));
        analyticsIngestRunOnce($db, null, $this->config());
        $this->assertSame([], analyticsSourcesBehind($db, $sources));
        $this->assertSame(['review'], analyticsSourcesBehind($db, $sources, time() + 901));
        analyticsIngestRunOnce($db, null, $this->config());
        $this->assertSame([], analyticsSourcesBehind($db, $sources));
        $this->assertSame(1, (int)$db->query('SELECT COUNT(*) FROM ingest_runs')->fetchColumn(), 'Quiet heartbeats update the observation without flooding history');
    }

    public function testNewLogsGrowthAndRepointingInvalidateAHealthyObservation(): void
    {
        $db = $this->db();
        $cfg = $this->config();
        analyticsIngestRunOnce($db, null, $cfg);
        $file = $this->log();
        $this->assertSame(['review'], analyticsSourcesBehind($db, $cfg['sources']));
        analyticsIngestRunOnce($db, null, $cfg);
        $this->assertSame([], analyticsSourcesBehind($db, $cfg['sources']));
        // A formerly completed file may still grow; do not trust its old flag.
        $db->exec("UPDATE log_files SET completed_at = datetime('now')");
        file_put_contents($file, "2026-09-10 12:01:00 GET /shared/guide.pdf review.example 200 Mozilla/5.0\n", FILE_APPEND);
        $this->assertSame(['review'], analyticsSourcesBehind($db, $cfg['sources']));
        analyticsIngestRunOnce($db, null, $cfg);
        $this->assertSame(2, (int)$db->query('SELECT COUNT(*) FROM hits')->fetchColumn());
        $this->assertSame([], analyticsSourcesBehind($db, $cfg['sources']));
        $cfg['sources']['review']['log_dir'] = $this->dir;
        $this->assertSame(['review'], analyticsSourcesBehind($db, $cfg['sources']));
    }

    public function testDisabledOrBrokenSourcesCannotExtendIdentityExpiry(): void
    {
        foreach (['', $this->dir . '/missing'] as $logDir) {
            $db = $this->db();
            $this->hit($db, '2026-06-01');
            $db->exec("INSERT INTO visitors (visitor_key, idir_pending, idir_pending_since, first_seen, last_seen)
                VALUES ('fictional-key', 'FICTIONAL-PERSON', '2026-06-01', '2026-06-01', '2026-06-01')");
            $db->exec("INSERT INTO ingest_runs (source, started_at, error) VALUES ('review', '2026-09-11', 'broken')");
            $sources = ['review' => ['host' => 'review.example', 'log_dir' => $logDir]];
            $result = analyticsMaintenanceRun($db, ['sources' => $sources, 'require_ingest_caught_up' => false], '2026-09-12');
            $this->assertSame($logDir !== '', $result['skipped']);
            $this->assertNull($db->query('SELECT visitor_key FROM hits')->fetchColumn());
            $this->assertSame(0, (int)$db->query('SELECT COUNT(*) FROM visitors')->fetchColumn());
            if ($logDir !== '') {
                $this->assertFalse(analyticsCourseSummary($db, 'C1', '2026-06-01', '2026-09-12')['visitors_known']);
            }
        }
    }

    public function testDirectFeedCannotCertifyMissingStaleOrUnscannedSources(): void
    {
        $db = $this->db();
        $content = new PDO('sqlite::memory:');
        $content->exec('CREATE TABLE scan_runs (source TEXT, status TEXT)');
        $content->exec('CREATE TABLE files (id INTEGER, source TEXT, full_path TEXT)');
        analyticsContentFeedEnsureSchema($content);
        $content->exec("INSERT INTO file_hits (file_id, hits_365d, updated_at) VALUES (1, 99, '2026-09-01')");
        $opts = ['sources' => ['review' => ['scan_root' => '/content', 'base_url' => 'https://review.example/']],
            'log_sources' => $this->config()['sources']];
        foreach (['never', 'stale', 'unscanned'] as $state) {
            if ($state !== 'never') {
                analyticsIngestRunOnce($db, null, $this->config());
            }
            $opts['now'] = time() + ($state === 'stale' ? 1000 : 0);
            $result = analyticsRebuildFileHits($db, $content, '2026-09-12', $opts);
            $this->assertSame('skipped', $result['status'], $state);
            $this->assertFalse(analyticsContentFeedStatus($content)['complete']);
            $this->assertSame(99, (int)$content->query('SELECT hits_365d FROM file_hits')->fetchColumn());
        }
        $content->exec("INSERT INTO scan_runs VALUES ('review', 'completed')");
        $this->assertSame('rebuilt', analyticsRebuildFileHits($db, $content, '2026-09-12', $opts)['status']);
        $this->assertTrue(analyticsContentFeedStatus($content)['complete']);
        $this->log();
        $this->assertSame('skipped', analyticsRebuildFileHits($db, $content, '2026-09-12', $opts)['status'], 'New unread traffic invalidates a direct rebuild too');
    }

    public function testLegacyBeaconMetadataIsDiscardedAndOnlyRegisteredLabelsAreStored(): void
    {
        $db = $this->db();
        analyticsAddCoursePath($db, 'C1', '*', 'approved-course', null);
        $marker = 'FICTIONAL-PERSON-8472';
        $query = http_build_query(['s' => 'approved-course', 'u' => 'https://partner.example/users/' . $marker,
            'r' => 'https://partner.example/people/' . $marker, 't' => $marker . ' personal learning plan']);
        file_put_contents($this->dir . '/logs/u_ex260910.log', "#Fields: date time cs-method cs-uri-stem cs-uri-query cs-host sc-status cs(User-Agent)\n"
            . "2026-09-10 12:00:00 GET /lsapp/analytics/collect.php $query review.example 200 Mozilla/5.0\n"
            . "2026-09-10 12:00:00 GET /lsapp/analytics/collect.php s=$marker review.example 200 Mozilla/5.0\n");
        $result = analyticsIngestRunOnce($db, null, $this->config());
        $this->assertSame(1, $result['sources']['review']['hits_stored']);
        $this->assertSame(1, $result['sources']['review']['dropped_beacon']);
        $row = $db->query('SELECT * FROM hits')->fetch();
        $this->assertSame('C1', $row['course_id']);
        $this->assertSame('beacon', $row['host']);
        $this->assertSame('/', $row['path']);
        $this->assertNull($row['title']);
        $this->assertNull($row['referrer_path']);
        $this->assertNull($row['referrer_host']);
        $this->assertStringNotContainsString($marker, json_encode($row));
    }

    public function testBeaconHostnamesSurviveIngestMaintenanceAndSanitizedBackup(): void
    {
        $live = $this->dir . '/referrers.db';
        $snapshot = $this->dir . '/referrers-snapshot.db';
        $db = $this->db($live);
        analyticsAddCoursePath($db, 'C1', '*', 'approved-course', null);
        file_put_contents($this->dir . '/logs/u_ex260910.log', "#Fields: date time cs-method cs-uri-stem cs-uri-query cs-host sc-status cs(User-Agent)\n"
            . "2026-09-10 12:00:00 GET /lsapp/analytics/collect.php s=approved-course&rh=learninghub.example review.example 200 Mozilla/5.0\n"
            . "2026-09-10 12:01:00 GET /lsapp/analytics/collect.php s=approved-course review.example 200 Mozilla/5.0\n");
        analyticsIngestRunOnce($db, null, $this->config());
        analyticsMaintenanceRun($db, ['sources' => []], '2026-09-12');
        $expected = [['referrer_host' => null, 'hits' => 1], ['referrer_host' => 'learninghub.example', 'hits' => 1]];
        $this->assertSame($expected, analyticsCourseReferrers($db, 'C1', '2026-09-10', '2026-09-10'));
        $this->assertSame([], analyticsCourseReferrers($db, 'OTHER', '2026-09-10', '2026-09-10'));
        $this->assertSame([], analyticsCourseReferrers($db, 'C1', '2026-09-11', '2026-09-11'));
        $marker = 'NEVER-RETAIN-REFERRER-DETAILS';
        $db->exec("UPDATE hits SET title = '$marker', referrer_path = '/person/$marker?token=$marker'");
        $db = null;
        sqliteBackupCreateSnapshot($live, $snapshot);
        sqliteBackupSanitizeSnapshot($snapshot, sqliteBackupRegistry()['analytics']['sanitize_sql']);
        $restored = $this->db($snapshot);
        $this->assertSame($expected, analyticsCourseReferrers($restored, 'C1', '2026-09-10', '2026-09-10'));
        $this->assertStringNotContainsString($marker, file_get_contents($snapshot));
    }

    public function testMetadataCleanupRejectsFullUrlsAndMalformedBeaconHosts(): void
    {
        $db = $this->db();
        $inputs = ['learninghub.example', 'xn--bcher-kva.example', 'intranet',
            'https://valid.example/private', 'valid.example?token=secret', 'person@valid.example',
            'valid.example:8443', 'bad_label.example', 'bad..example', '-bad.example',
            'bad-.example', 'bad.-example', 'bad-.label.example', '"quoted.example',
            "valid.example\0/private", str_repeat('a', 64) . '.example', str_repeat('abcd.', 51) . 'example'];
        foreach ($inputs as $input) {
            $this->hit($db);
            $db->prepare("UPDATE hits SET via = 'beacon', host = 'beacon', path = '/', referrer_host = ? WHERE id = ?")
                ->execute([$input, $db->lastInsertId()]);
        }
        foreach (analyticsMinimizeMetadataSql() as $sql) {
            $db->exec($sql);
        }
        $rows = $db->query('SELECT referrer_host FROM hits ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
        foreach ($inputs as $index => $input) {
            $this->assertSame(analyticsBeaconReferrerHostname($input), $rows[$index], bin2hex($input));
        }
    }

    public function testSchemaInitializationPreservesReferringHostnames(): void
    {
        $db = $this->db();
        $this->hit($db);
        $db->exec("UPDATE hits SET via = 'beacon', referrer_host = 'learninghub.example'");
        analyticsEnsureSchema($db);
        $this->assertSame('learninghub.example', $db->query('SELECT referrer_host FROM hits')->fetchColumn());
    }

    public function testLiveUpgradeUsesMainDatabaseRetentionSettings(): void
    {
        $mainPath = $this->dir . '/main.db';
        $analyticsPath = $this->dir . '/analytics.db';
        $main = new PDO('sqlite:' . $mainPath);
        $main->exec('CREATE TABLE app_settings (key TEXT PRIMARY KEY, value TEXT)');
        $main->exec("INSERT INTO app_settings VALUES ('analytics_horizon_days', '60')");
        $main = null;
        $db = $this->db($analyticsPath);
        $this->hit($db, date('Y-m-d', strtotime('-50 days')), 'inside-configured-horizon');
        $this->hit($db, date('Y-m-d', strtotime('-70 days')), 'expired-fixture-identity');
        $db = null;
        $command = [PHP_BINARY, __DIR__ . '/../../tools/analytics-privacy-upgrade.php'];
        $env = array_merge(getenv(), ['LSAPP_A11Y_TEST_MODE' => '1', 'DATABASE_PATH' => $mainPath,
            'ANALYTICS_DB_PATH' => $analyticsPath, 'STORAGE_DIR' => $this->dir . '/']);
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        $this->assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), $errors);
        $this->assertSame('', $errors, 'The upgrade must read app_settings from the main connection');
        $this->assertStringContainsString('1 expired identities removed', $output);
        $db = $this->db($analyticsPath);
        $this->assertSame(['inside-configured-horizon'], $db->query('SELECT visitor_key FROM hits WHERE visitor_key IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN));
        $db = null;
        $this->assertStringNotContainsString('expired-fixture-identity', file_get_contents($analyticsPath));
    }

    public function testSanitizedSnapshotRestoresCountsAsUnavailableAndKeepsPublicTrafficAndCursors(): void
    {
        $live = $this->dir . '/live.db';
        $snapshot = $this->dir . '/snapshot.db';
        $restore = $this->dir . '/restored.db';
        $db = $this->db($live);
        $this->hit($db, '2026-06-10', 'old-key');
        $this->hit($db, '2026-08-01', 'head-key');
        $this->hit($db, '2026-08-31', 'tail-key');
        $this->hit($db, '2026-09-10', 'recent-key');
        $this->hit($db, '2026-09-10', null, '/public/', 'PUBLIC');
        analyticsMaintenanceRun($db, ['sources' => []], '2026-09-12');
        $this->log();
        analyticsIngestRunOnce($db, null, $this->config());
        $cursor = $db->query('SELECT byte_offset FROM log_files')->fetchColumn();
        // Legacy identifying metadata is scrubbed in the actual on-disk snapshot.
        $marker = 'FICTIONAL-SNAPSHOT-PERSON-76245';
        $db->exec("UPDATE hits SET via = 'beacon', host = 'partner.example', path = '/users/$marker', title = '$marker', referrer_path = '/$marker' WHERE course_id = 'C1'");
        $db = null;
        sqliteBackupCreateSnapshot($live, $snapshot);
        sqliteBackupSanitizeSnapshot($snapshot, sqliteBackupRegistry()['analytics']['sanitize_sql']);
        sqliteBackupCreateSnapshot($snapshot, $restore);
        $this->assertStringNotContainsString($marker, file_get_contents($snapshot), 'Check deleted bytes, not just freelist_count');
        $this->assertStringNotContainsString('recent-key', file_get_contents($snapshot));
        $db = $this->db($restore);
        $before = analyticsCourseSummary($db, 'C1', '2026-09-01', '2026-09-12', '2026-08-08');
        $this->assertSame(1, $before['hits']);
        $this->assertFalse($before['visitors_known']);
        $this->assertSame(0, $before['anonymous_hits'], 'Scrubbed authenticated traffic is not reclassified as originally anonymous');
        $public = analyticsCourseSummary($db, 'PUBLIC', '2026-09-01', '2026-09-12', '2026-08-08');
        $this->assertTrue($public['visitors_known']);
        $this->assertSame(1, $public['anonymous_hits']);
        $this->assertTrue(analyticsCourseSummary($db, 'C1', '2026-06-01', '2026-06-30', '2026-08-08')['visitors_known']);
        $this->assertFalse(analyticsCourseSummary($db, 'C1', '2026-08-01', '2026-08-31', '2026-08-08')['visitors_known']);
        $daily = analyticsCourseDaily($db, 'C1', '2026-09-10', '2026-09-10');
        $this->assertNull($daily['2026-09-10']['visitors']);
        $series = analyticsBucketSeries($daily);
        ob_start();
        analyticsRenderChart($series['labels'], $series['hits'], $series['visitors'], $series['unit'], 'test');
        $chart = ob_get_clean();
        $this->assertStringContainsString('Unavailable', $chart);
        $this->assertStringNotContainsString('0 visitors', $chart);
        $this->assertSame([], analyticsCourseTopPages($db, 'C1', '2026-09-01', '2026-09-12'), 'Beacon traffic has no page-level breakdown');
        $this->assertFalse(analyticsCourseMinistries($db, 'C1', '2026-09-01', '2026-09-12')[0]['visitors_known']);
        $this->assertFalse(analyticsMinistries($db, '2026-09-01', '2026-09-12', 'review', null)[0]['visitors_known']);
        $publicPage = analyticsCourseTopPages($db, 'PUBLIC', '2026-09-01', '2026-09-12')[0];
        $this->assertTrue($publicPage['visitors_known']);
        $this->assertFalse($publicPage['visitors_approx'], 'An exact current-window table must not acquire an approximation marker');
        analyticsMaintenanceRun($db, ['sources' => []], '2026-10-20');
        analyticsIngestRunOnce($db, null, $this->config());
        $this->assertSame($cursor, $db->query('SELECT byte_offset FROM log_files')->fetchColumn());
        $after = analyticsCourseSummary($db, 'C1', '2026-09-01', '2026-09-12', '2026-09-15');
        $this->assertSame(1, $after['hits']);
        $this->assertFalse($after['visitors_known'], 'Maintenance and subsequent ingestion must not erase restore uncertainty');
        $db = null;
    }
}
