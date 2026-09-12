<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PDO;

require_once __DIR__ . '/../../includes/analytics_service.php';
require_once __DIR__ . '/../../includes/analytics_content_feed_service.php';

/**
 * Phase 4 of front-end analytics (#424): mapping hits onto content-inventory
 * files and writing the `file_hits` aggregate the inventory pages read.
 */
class AnalyticsContentFeedTest extends TestCase
{
    private const SOURCES = [
        'learning' => ['label' => 'Learning (Intranet)', 'scan_root' => 'E:/WebSites/Prod/BCPSA/Intranet/wwwroot/Learning', 'base_url' => 'https://gww.bcpublicservice.gov.bc.ca/learning/', 'trash_root' => ''],
        'public' => ['label' => 'Public (NonSSO)', 'scan_root' => 'E:\\WebSites\\NonSSOLearning', 'base_url' => 'https://learn.bcpublicservice.gov.bc.ca/', 'trash_root' => ''],
        'unscanned' => ['label' => 'No root', 'scan_root' => '', 'base_url' => 'https://other.example/', 'trash_root' => ''],
    ];

    private string $logDir;

    protected function setUp(): void
    {
        $this->logDir = sys_get_temp_dir() . '/analytics-feed-' . bin2hex(random_bytes(5));
        mkdir($this->logDir);
    }

    protected function tearDown(): void
    {
        rmdir($this->logDir);
    }

    private function feedOptions(): array
    {
        return ['sources' => ['learning' => self::SOURCES['learning']],
            'log_sources' => ['intranet' => ['host' => 'gww.bcpublicservice.gov.bc.ca', 'log_dir' => $this->logDir]],
            'now' => strtotime('2026-08-15 03:05:00 UTC')];
    }

    private function analyticsDb(): PDO
    {
        $db = new PDO('sqlite::memory:');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        analyticsEnsureSchema($db);
        $db->prepare("INSERT INTO ingest_runs (source, started_at, finished_at, log_dir) VALUES ('intranet', '2026-08-15 03:00:00', '2026-08-15 03:00:01', ?)")
            ->execute([$this->logDir]);
        return $db;
    }

    /** Minimal content-inventory shape: files + scan_runs, with the normalized-path index the lookup relies on. */
    private function contentDb(): PDO
    {
        $db = new PDO('sqlite::memory:');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $db->exec("CREATE TABLE files (id INTEGER PRIMARY KEY AUTOINCREMENT, full_path TEXT NOT NULL UNIQUE, directory TEXT NOT NULL, name TEXT NOT NULL,
            extension TEXT, size_bytes INTEGER NOT NULL DEFAULT 0, root_folder TEXT, source TEXT NOT NULL DEFAULT 'learning')");
        $db->exec("CREATE INDEX idx_files_path_norm ON files(lower(replace(full_path, '\\', '/')))");
        $db->exec("CREATE TABLE scan_runs (id INTEGER PRIMARY KEY AUTOINCREMENT, source TEXT, status TEXT NOT NULL DEFAULT 'running')");
        return $db;
    }

    private function addFile(PDO $c, string $fullPath, string $source, int $size = 1000): int
    {
        $name = basename(str_replace('\\', '/', $fullPath));
        $dot = strrpos($name, '.');
        $ext = $dot === false ? '' : substr($name, $dot + 1);
        $dir = substr($fullPath, 0, strlen($fullPath) - strlen($name) - 1);
        $st = $c->prepare("INSERT INTO files (full_path, directory, name, extension, size_bytes, root_folder, source) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $st->execute([$fullPath, $dir, $name, $ext, $size, 'root', $source]);
        return (int)$c->lastInsertId();
    }

    private function addHit(PDO $a, string $date, string $host, string $path, ?string $visitor = 'v1', string $type = 'page'): void
    {
        $st = $a->prepare("INSERT INTO hits (source, via, ts_utc, date_local, host, path, hit_type, status, visitor_key) VALUES ('x', 'log', ?, ?, ?, ?, ?, 200, ?)");
        $st->execute([$date . ' 12:00:00', $date, $host, $path, $type, $visitor]);
    }

    public function testSourceMapAndCandidateResolution(): void
    {
        $map = analyticsContentSourceMap(self::SOURCES);
        $this->assertSame(['gww.bcpublicservice.gov.bc.ca', 'learn.bcpublicservice.gov.bc.ca'], array_keys($map), 'sources without a scan root are skipped');
        $this->assertSame(['source' => 'learning', 'base' => '/learning/', 'scan_root' => 'e:/websites/prod/bcpsa/intranet/wwwroot/learning'], $map['gww.bcpublicservice.gov.bc.ca']);
        $this->assertSame('e:/websites/nonssolearning', $map['learn.bcpublicservice.gov.bc.ca']['scan_root'], 'backslashes normalized');

        $c = analyticsHitToFileCandidates('gww.bcpublicservice.gov.bc.ca', '/learning/hiring/courses/cert/guide.pdf', $map);
        $this->assertSame(['source' => 'learning', 'candidates' => ['e:/websites/prod/bcpsa/intranet/wwwroot/learning/hiring/courses/cert/guide.pdf']], $c);

        $c = analyticsHitToFileCandidates('learn.bcpublicservice.gov.bc.ca', '/coaching-essentials/', $map);
        $this->assertSame('public', $c['source']);
        $this->assertSame('e:/websites/nonssolearning/coaching-essentials/index.html', $c['candidates'][0], 'folder hits try the default documents');
        $this->assertContains('e:/websites/nonssolearning/coaching-essentials/default.aspx', $c['candidates']);

        $this->assertNull(analyticsHitToFileCandidates('learning.gov.bc.ca', '/psc/x', $map), 'not a scanned host');
        $this->assertNull(analyticsHitToFileCandidates('gww.bcpublicservice.gov.bc.ca', '/other/x.html', $map), 'outside the base path');
        $this->assertTrue(analyticsIsCountableExtension('PDF'));
        $this->assertTrue(analyticsIsCountableExtension('.html'));
        $this->assertFalse(analyticsIsCountableExtension('css'));
        $this->assertFalse(analyticsIsCountableExtension(null));
    }

    public function testRebuildWritesFileHitsAndSummaries(): void
    {
        $a = $this->analyticsDb();
        $c = $this->contentDb();
        $c->exec("INSERT INTO scan_runs (source, status) VALUES ('learning', 'completed'), ('public', 'running')");
        $cert = $this->addFile($c, 'E:\\WebSites\\Prod\\BCPSA\\Intranet\\wwwroot\\Learning\\Hiring\\Courses\\Cert\\index.html', 'learning');
        $guide = $this->addFile($c, 'E:\\WebSites\\Prod\\BCPSA\\Intranet\\wwwroot\\Learning\\Hiring\\Courses\\Cert\\Guide.PDF', 'learning', 5000);
        $quiet = $this->addFile($c, 'E:\\WebSites\\Prod\\BCPSA\\Intranet\\wwwroot\\Learning\\Old\\quiet.html', 'learning', 700);
        $css = $this->addFile($c, 'E:\\WebSites\\Prod\\BCPSA\\Intranet\\wwwroot\\Learning\\Old\\site.css', 'learning');
        $pub = $this->addFile($c, 'E:\\WebSites\\NonSSOLearning\\coaching-essentials\\home.html', 'public');

        $g = 'gww.bcpublicservice.gov.bc.ca';
        // Folder hit and explicit index.html both land on the same file.
        $this->addHit($a, '2026-08-10', $g, '/learning/hiring/courses/cert/', 'v1');
        $this->addHit($a, '2026-08-11', $g, '/learning/hiring/courses/cert/', 'v2');
        $this->addHit($a, '2026-08-12', $g, '/learning/hiring/courses/cert/index.html', 'v1');
        $this->addHit($a, '2026-01-05', $g, '/learning/hiring/courses/cert/guide.pdf', 'v3', 'download');
        $this->addHit($a, '2025-01-05', $g, '/learning/hiring/courses/cert/guide.pdf', 'v3', 'download'); // beyond 365d
        $this->addHit($a, '2026-08-01', $g, '/learning/nowhere/missing.html', 'v1');                       // no such file
        $this->addHit($a, '2026-08-01', 'learn.bcpublicservice.gov.bc.ca', '/coaching-essentials/home.html', null); // source not scanned yet
        $this->addHit($a, '2026-08-01', 'learning.gov.bc.ca', '/psc/x', 'v1');                            // not our host

        $res = analyticsRebuildFileHits($a, $c, '2026-08-15', $this->feedOptions());
        $this->assertSame('mapped', $res['sources']['learning']);
        $this->assertArrayNotHasKey('public', $res['sources'], 'This rebuild explicitly covers only the Learning source');
        $this->assertSame(6, $res['paths'], 'distinct host+path pairs in the window');
        $this->assertSame(3, $res['mapped']);
        $this->assertSame(3, $res['unmapped']);
        $this->assertSame(2, $res['files']);

        $rows = analyticsFileHitsFor($c, [$cert, $guide, $quiet, $css, $pub]);
        $this->assertSame(['hits_30d' => 3, 'hits_365d' => 3, 'visitors_30d' => 2, 'last_hit_at' => '2026-08-12 12:00:00'], $rows[$cert]);
        $this->assertSame(['hits_30d' => 0, 'hits_365d' => 1, 'visitors_30d' => 0, 'last_hit_at' => '2026-01-05 12:00:00'], $rows[$guide]);
        $this->assertArrayNotHasKey($quiet, $rows);
        $this->assertArrayNotHasKey($pub, $rows);

        // Summary: countable files = cert, guide, quiet, home (css is not countable); no hits = quiet + home.
        $sum = analyticsFileHitsSummary($c);
        $this->assertSame(4, $sum['countable_files']);
        $this->assertSame(2, $sum['no_hit_files']);
        $this->assertSame(1700, $sum['no_hit_bytes']);
        $this->assertNotNull($sum['updated_at']);
        $sumLearning = analyticsFileHitsSummary($c, 'learning');
        $this->assertSame(1, $sumLearning['no_hit_files']);

        // Subtree totals for the Cert folder, using a folder-page style bound WHERE.
        $tot = analyticsFileHitsSubtreeTotals($c, "f.source = :src AND f.directory LIKE :dir", function ($st) {
            $st->bindValue(':src', 'learning');
            $st->bindValue(':dir', 'E:\\WebSites\\Prod\\BCPSA\\Intranet\\wwwroot\\Learning\\Hiring\\Courses\\Cert%');
        });
        $this->assertSame(['hits_365d' => 4, 'hits_30d' => 3, 'files_with_hits' => 2, 'last_hit_at' => '2026-08-12 12:00:00', 'countable_files' => 2, 'countable_no_hits' => 0], $tot);

        // Rebuild is a full replace: a file that goes quiet drops out.
        $a->exec("DELETE FROM hits WHERE path LIKE '%guide.pdf'");
        analyticsRebuildFileHits($a, $c, '2026-08-15', $this->feedOptions());
        $this->assertArrayNotHasKey($guide, analyticsFileHitsFor($c, [$guide]));
        $this->assertSame(1, (int)$c->query("SELECT COUNT(*) FROM file_hits")->fetchColumn());
    }

    public function testHelpersAreSafeBeforeTheFeedHasEverRun(): void
    {
        $c = $this->contentDb();
        $this->assertSame([], analyticsFileHitsFor($c, [1, 2]));
        $this->assertNull(analyticsContentFeedUpdatedAt($c));
        $this->assertSame(0, analyticsFileHitsSummary($c)['countable_files']);
    }

    // ----- the feed gates a deletion, so it must never publish a guess -------

    public function testMaintenanceDoesNotRepublishTheFeedWhileIngestIsBehind(): void
    {
        // The feed decides whether a file looks abandoned enough to purge, and
        // the inventory reads a MISSING row as "no traffic". Rebuilding from an
        // incomplete ingest therefore replaces a known-good snapshot with one
        // that marks live content as untouched.
        require_once __DIR__ . '/../../includes/analytics_jobs_service.php';
        $a = $this->analyticsDb();
        $c = $this->contentDb();
        $c->exec("INSERT INTO scan_runs (source, status) VALUES ('learning', 'completed')");
        $fileId = $this->addFile($c, 'E:/WebSites/Prod/BCPSA/Intranet/wwwroot/Learning/briw/index.html', 'learning');
        $this->addHit($a, '2026-08-14', 'gww.bcpublicservice.gov.bc.ca', '/learning/briw/index.html');

        // A healthy run publishes a good snapshot.
        analyticsMaintenanceRun($a, ['horizon_days' => 35, 'content_db' => $c, 'content_feed' => $this->feedOptions(), 'sources' => ['intranet'], 'now' => strtotime('2026-08-15 03:05:00 UTC')], '2026-08-15');
        $good = (int)$c->query("SELECT hits_365d FROM file_hits WHERE file_id = $fileId")->fetchColumn();
        $this->assertGreaterThan(0, $good, 'precondition: the file has recorded traffic');

        // Now ingest falls behind and the hits table is not yet complete.
        $a->exec("DELETE FROM hits");
        $a->prepare("INSERT INTO ingest_runs (started_at, finished_at, source, lines_read, hits_stored, files_touched, budget_exhausted, error) VALUES ('2026-08-16 03:00:00','2026-08-16 03:00:45','intranet',10,5,1,1,NULL)")->execute();

        $res = analyticsMaintenanceRun($a, ['horizon_days' => 35, 'content_db' => $c, 'content_feed' => $this->feedOptions(), 'sources' => ['intranet'], 'now' => strtotime('2026-08-16 03:05:00 UTC')], '2026-08-16');

        $this->assertTrue($res['skipped']);
        $this->assertSame($good, (int)$c->query("SELECT hits_365d FROM file_hits WHERE file_id = $fileId")->fetchColumn(), 'the last healthy snapshot must be retained, not replaced with zeroes');
        $this->assertSame('skipped', $res['content_feed']['status'] ?? null, 'and the run must say it did not republish');
    }

    public function testTheFeedReportsItsOwnFreshnessAndCompleteness(): void
    {
        require_once __DIR__ . '/../../includes/analytics_jobs_service.php';
        $a = $this->analyticsDb();
        $c = $this->contentDb();
        $c->exec("INSERT INTO scan_runs (source, status) VALUES ('learning', 'completed')");
        $this->addFile($c, 'E:/WebSites/Prod/BCPSA/Intranet/wwwroot/Learning/briw/index.html', 'learning');
        $this->addHit($a, '2026-08-14', 'gww.bcpublicservice.gov.bc.ca', '/learning/briw/index.html');

        analyticsMaintenanceRun($a, ['horizon_days' => 35, 'content_db' => $c, 'content_feed' => $this->feedOptions(), 'sources' => ['intranet'], 'now' => strtotime('2026-08-15 03:05:00 UTC')], '2026-08-15');
        $ok = analyticsContentFeedStatus($c);
        $this->assertTrue($ok['complete'], 'a healthy rebuild is complete');
        $this->assertNotNull($ok['generated_at']);

        // Behind: the stored status must flip so a reviewer can see the numbers
        // are older than they look.
        $a->prepare("INSERT INTO ingest_runs (started_at, finished_at, source, lines_read, hits_stored, files_touched, budget_exhausted, error) VALUES ('2026-08-16 03:00:00','2026-08-16 03:00:45','intranet',10,5,1,1,NULL)")->execute();
        analyticsMaintenanceRun($a, ['horizon_days' => 35, 'content_db' => $c, 'content_feed' => $this->feedOptions(), 'sources' => ['intranet'], 'now' => strtotime('2026-08-16 03:05:00 UTC')], '2026-08-16');

        $stale = analyticsContentFeedStatus($c);
        $this->assertFalse($stale['complete'], 'the feed is now older than the data it describes');
        $this->assertSame($ok['generated_at'], $stale['generated_at'], 'and still carries the timestamp of the last good rebuild');
        $this->assertNotSame('', (string)$stale['note']);
    }
}
