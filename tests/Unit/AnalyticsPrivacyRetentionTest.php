<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PDO;
use SQLite3;

require_once __DIR__ . '/../../includes/analytics_service.php';
require_once __DIR__ . '/../../includes/analytics_jobs_service.php';
require_once __DIR__ . '/../../includes/sqlite_backup.php';

/**
 * Privacy horizons must hold everywhere the data goes, not only in the live
 * `hits` table (PR #442 review, P1 items 1 and 2).
 *
 * The feature promises that an IDIR lives at most ~7 days (resolver TTL) and
 * that a hit stops being linkable to a person after ~35 days. Two places
 * quietly outlived those promises: the `visitors` table, which kept a
 * pseudonymous row with demographics until the 400-day raw-retention cutoff
 * even after every hit referencing it had been de-identified; and the backup
 * set, where a monthly snapshot retained for 12 months preserved whatever was
 * identifiable on the day it was taken.
 */
class AnalyticsPrivacyRetentionTest extends TestCase
{
    private function memDb(): PDO
    {
        $db = new PDO('sqlite::memory:');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        analyticsEnsureSchema($db);
        return $db;
    }

    private function seedHit(PDO $db, string $date, ?string $key, string $source = 'intranet'): void
    {
        $db->prepare("INSERT INTO hits (source, via, ts_utc, date_local, host, path, hit_type, status, course_id, visitor_key, ministry, division, branch)
            VALUES (?, 'log', ?, ?, 'h', '/c1/a.html', 'page', 200, 'C1', ?, 'Ministry of Health', 'Division D', 'Branch 6')")
            ->execute([$source, $date . ' 12:00:00', $date, $key]);
    }

    private function seedVisitor(PDO $db, string $key, string $first, string $last, ?string $idir = null): void
    {
        $db->prepare("INSERT INTO visitors (visitor_key, idir_pending, idir_pending_since, ministry, division, branch, resolved_at, first_seen, last_seen)
            VALUES (?, ?, ?, 'Ministry of Health', 'Division D', 'Branch 6', '2026-06-11 09:00:00', ?, ?)")
            ->execute([$key, $idir, $idir !== null ? $first : null, $first, $last]);
    }

    private function seedRun(PDO $db, string $source): void
    {
        $db->prepare("INSERT INTO ingest_runs (started_at, finished_at, source, lines_read, hits_stored, files_touched, budget_exhausted, error) VALUES ('2026-08-15 03:00:00','2026-08-15 03:00:01',?,10,10,1,0,NULL)")
            ->execute([$source]);
    }

    // ----- item 2: the visitors table ---------------------------------------

    public function testAVisitorRowIsDroppedOnceNoKeyedHitStillNeedsIt(): void
    {
        $db = $this->memDb();
        $this->seedHit($db, '2026-06-10', 'gone');     // will be de-identified
        $this->seedHit($db, '2026-08-14', 'active');   // still inside the horizon
        $this->seedVisitor($db, 'gone', '2026-06-10 12:00:00', '2026-06-10 12:00:00');
        $this->seedVisitor($db, 'active', '2026-08-14 12:00:00', '2026-08-14 12:00:00');
        $this->seedRun($db, 'intranet');

        analyticsMaintenanceRun($db, ['horizon_days' => 35, 'retention_days' => 400, 'sources' => []], '2026-08-15');

        $keys = $db->query("SELECT visitor_key FROM visitors ORDER BY visitor_key")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame(['active'], $keys, 'a visitor whose hits are all de-identified is a standing per-person record with no purpose');
    }

    public function testAVisitorWithAPendingIdirIsNeverDroppedMidResolution(): void
    {
        $db = $this->memDb();
        $this->seedHit($db, '2026-06-10', 'pending');
        $this->seedHit($db, '2026-08-14', 'other');
        $this->seedVisitor($db, 'pending', '2026-08-14 12:00:00', '2026-08-14 12:00:00', 'fictional-pending');
        $this->seedRun($db, 'intranet');

        analyticsMaintenanceRun($db, ['horizon_days' => 35, 'retention_days' => 400, 'sources' => []], '2026-08-15');

        $this->assertSame('1', (string)$db->query("SELECT COUNT(*) FROM visitors WHERE visitor_key = 'pending'")->fetchColumn(), 'the resolver still owns this row; its own TTL retires it');
    }

    // ----- item 1: backups ---------------------------------------------------

    public function testTheAnalyticsBackupSnapshotCarriesNoIdentifiableData(): void
    {
        $dir = sys_get_temp_dir() . '/analytics-backup-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $live = $dir . '/analytics.db';
        $snap = $dir . '/snapshot.db';

        $db = new PDO('sqlite:' . $live);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        analyticsEnsureSchema($db);
        $this->seedHit($db, '2026-08-14', 'live-key');
        $this->seedVisitor($db, 'live-key', '2026-08-14 12:00:00', '2026-08-14 12:00:00', 'ahaggett');
        $db->exec("INSERT INTO rollups (period_type, period_key, scope_type, scope_key, hits, page_hits, download_hits, visitors, computed_at) VALUES ('month','2026-06','site','',9,9,0,4,'2026-07-02 03:00:00')");
        $db->exec("INSERT INTO month_state (period_key, rolled_at, max_hit_id, deidentified_at) VALUES ('2026-06','2026-07-02 03:00:00',1,'2026-07-02 03:00:00')");
        $db->exec("INSERT INTO log_files (source, log_dir, filename, byte_offset, size_seen) VALUES ('intranet','/logs','u_ex260814.log',5000,5000)");
        $db = null;

        sqliteBackupCreateSnapshot($live, $snap);
        $registry = sqliteBackupRegistry();
        $this->assertArrayHasKey('analytics', $registry);
        $this->assertNotEmpty($registry['analytics']['sanitize_sql'] ?? [], 'the analytics database must declare how its snapshot is sanitized');
        sqliteBackupSanitizeSnapshot($snap, $registry['analytics']['sanitize_sql']);

        $out = new PDO('sqlite:' . $snap);
        $out->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        // Gone: everything that ties a row to a person.
        $this->assertSame(0, (int)$out->query("SELECT COUNT(*) FROM visitors")->fetchColumn(), 'visitors holds the plaintext IDIR and the pseudonym; none of it belongs in a 12-month snapshot');
        $this->assertSame(0, (int)$out->query("SELECT COUNT(*) FROM hits WHERE visitor_key IS NOT NULL")->fetchColumn());
        $this->assertSame(0, (int)$out->query("SELECT COUNT(*) FROM hits WHERE division IS NOT NULL OR branch IS NOT NULL")->fetchColumn(), 'branch is the small-population quasi-identifier');

        // Kept: everything the snapshot exists to protect.
        $this->assertSame(4, (int)$out->query("SELECT visitors FROM rollups WHERE period_key='2026-06'")->fetchColumn(), 'frozen uniques cannot be recomputed and are the reason to back this up at all');
        $this->assertNotNull($out->query("SELECT deidentified_at FROM month_state WHERE period_key='2026-06'")->fetchColumn(), 'without the freeze facts a restore would recompute frozen months to zero');
        $this->assertSame(5000, (int)$out->query("SELECT byte_offset FROM log_files")->fetchColumn(), 'without cursors a restore re-ingests every log and duplicates hits');
        $this->assertSame(1, (int)$out->query("SELECT COUNT(*) FROM hits")->fetchColumn(), 'the hit itself survives — course counts and configured content locations survive; this is not a blanket anonymity guarantee');
        $this->assertSame('Ministry of Health', $out->query("SELECT ministry FROM hits")->fetchColumn(), 'ministry is the reporting dimension and survives de-identification by design');

        // And the deleted bytes are actually gone from the file, not just unlinked.
        $out = null;
        $this->assertSame(0, (int)(new SQLite3($snap))->querySingle("PRAGMA freelist_count"), 'the snapshot must be VACUUMed or deleted rows linger in free pages');

        array_map('unlink', glob($dir . '/*'));
        rmdir($dir);
    }
}
