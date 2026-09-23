<?php

namespace App\Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../includes/analytics_service.php';

class AnalyticsFileRulesTest extends TestCase
{
    private function database(): PDO
    {
        $db = new PDO('sqlite::memory:');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        analyticsEnsureSchema($db);
        return $db;
    }

    private function hit(PDO $db, string $host, string $path): void
    {
        $st = $db->prepare("INSERT INTO hits (source, via, ts_utc, date_local, host, path, hit_type, status)
            VALUES ('public', 'log', '2026-09-01 12:00:00', '2026-09-01', ?, ?, 'page', 200)");
        $st->execute([$host, analyticsNormalizePath($path)]);
    }

    public function testOneCourseCanCombineDispersedFoldersAndAnExactFile(): void
    {
        $db = $this->database();
        foreach (['/course/start.html', '/elsewhere/module/page.html', '/shared/guide.pdf', '/shared/guide.pdf.bak', '/shared/other.pdf'] as $path) {
            $this->hit($db, 'intranet', $path);
        }
        $this->hit($db, 'public', '/extras/worksheet.pdf');
        analyticsAddCoursePath($db, 'C1', 'intranet', '/course/', 7);
        analyticsAddCoursePath($db, 'C1', 'intranet', '/elsewhere/module/', 7);
        analyticsAddCoursePath($db, 'C1', 'intranet', '/shared/guide.pdf', 7, 'exact');
        analyticsAddCoursePath($db, 'C1', 'public', '/extras/worksheet.pdf', 7, 'exact');
        $this->assertCount(4, analyticsCourseRules($db, 'C1'));
        $this->assertSame(4, (int)$db->query("SELECT COUNT(*) FROM hits WHERE course_id = 'C1'")->fetchColumn());
        $this->assertSame(2, (int)$db->query("SELECT COUNT(*) FROM hits WHERE course_id IS NULL")->fetchColumn());
        $rules = analyticsLoadRules($db);
        $this->assertSame('C1', analyticsAttribute('public', '/extras/worksheet.pdf', null, $rules));
        $this->assertNull(analyticsAttribute('intranet', '/extras/worksheet.pdf', null, $rules));
    }

    public function testFileOverrideAndRemovalReattributeOnlyTheFileAndInvalidateRollups(): void
    {
        $db = $this->database();
        foreach (['/shared/guide.pdf', '/shared/guide.pdf/extra', '/shared/guide.pdf.bak', '/shared/other.pdf'] as $path) {
            $this->hit($db, 'h', $path);
        }
        analyticsAddCoursePath($db, 'FOLDER', 'h', '/shared/', 7);
        $result = analyticsAddCoursePath($db, 'FILE', 'h', '/SHARED/guide.pdf?download=1#top', 7, 'exact');
        $this->assertSame('success', $result['type']);
        $this->assertSame(1, (int)$db->query("SELECT COUNT(*) FROM hits WHERE course_id = 'FILE'")->fetchColumn());
        $this->assertSame(3, (int)$db->query("SELECT COUNT(*) FROM hits WHERE course_id = 'FOLDER'")->fetchColumn());
        $rules = analyticsAllRulesWithTraffic($db, '2026-09-01', '2026-09-30');
        $file = array_values(array_filter($rules, fn($r) => $r['course_id'] === 'FILE'))[0];
        $this->assertSame(1, $file['hits']);
        $this->assertSame(['FOLDER'], $file['overlaps']);
        $this->assertNotEmpty($db->query("SELECT stale_reason FROM month_state WHERE period_key = '2026-09'")->fetchColumn());
        analyticsDeleteCoursePath($db, (int)$file['id']);
        $this->assertSame(4, (int)$db->query("SELECT COUNT(*) FROM hits WHERE course_id = 'FOLDER'")->fetchColumn());
    }

    public function testDefaultDocumentMatchesOnlyItsCanonicalPageNotTheFolderContents(): void
    {
        $db = $this->database();
        foreach (['/package/', '/package/index.html', '/package/default.aspx', '/package/next.html'] as $path) {
            $this->hit($db, 'h', $path);
        }
        analyticsAddCoursePath($db, 'PACKAGE', 'h', '/package/', 7);
        analyticsAddCoursePath($db, 'LANDING', 'h', '/package/index.html', 7, 'exact');
        $rules = analyticsAllRulesWithTraffic($db, '2026-09-01', '2026-09-30');
        $file = array_values(array_filter($rules, fn($r) => $r['course_id'] === 'LANDING'))[0];
        $this->assertSame('/package/index.html', $file['path_prefix']);
        $this->assertSame(3, $file['hits'], 'Existing analytics groups folder URLs and default documents together');
        $this->assertSame(['PACKAGE'], $file['overlaps']);
        $this->assertSame(1, (int)$db->query("SELECT COUNT(*) FROM hits WHERE course_id = 'PACKAGE'")->fetchColumn());
        analyticsDeleteCoursePath($db, (int)$file['id']);
        $this->assertSame(4, (int)$db->query("SELECT COUNT(*) FROM hits WHERE course_id = 'PACKAGE'")->fetchColumn());
    }

    public function testExactRulesEscapeSqlWildcardsAndSupportRootFiles(): void
    {
        $db = $this->database();
        foreach (['/guide_1.pdf', '/guideX1.pdf', '/guide_1.pdf.bak'] as $path) {
            $this->hit($db, 'h', $path);
        }
        analyticsAddCoursePath($db, 'C1', 'h', '/guide_1.pdf', 7, 'exact');
        $this->assertSame(1, (int)$db->query("SELECT COUNT(*) FROM hits WHERE course_id = 'C1'")->fetchColumn());
        $rules = analyticsAllRulesWithTraffic($db, '2026-09-01', '2026-09-30');
        $this->assertSame(1, $rules[0]['hits']);
        foreach (['/', '/folder/', 'https://h/guide.pdf'] as $bad) {
            $this->assertSame('danger', analyticsAddCoursePath($db, 'C1', 'h', $bad, 7, 'exact')['type']);
        }
        $this->assertSame('danger', analyticsAddCoursePath($db, 'C1', 'h', '/guide.pdf', 7, 'unknown')['type']);
    }

    public function testExistingRulesMigrateAsFolderRules(): void
    {
        $db = new PDO('sqlite::memory:');
        $db->exec("CREATE TABLE course_paths (id INTEGER PRIMARY KEY, course_id TEXT, host TEXT, path_prefix TEXT, origin TEXT, created_by_id INTEGER, created_at TEXT)");
        $db->exec("INSERT INTO course_paths VALUES (1, 'C1', 'h', '/course/', 'manual', 7, '2026-09-01')");
        analyticsEnsureSchema($db);
        analyticsEnsureSchema($db);
        $this->assertSame('prefix', $db->query('SELECT match_type FROM course_paths')->fetchColumn());
        $this->assertSame('C1', analyticsAttribute('h', '/course/any/page.html', null, analyticsLoadRules($db)));
    }

    public function testDeletedCourseReleasesItsExactDefaultPageDuringAutoRefresh(): void
    {
        $db = $this->database();
        $this->hit($db, 'h', '/package/index.html');
        analyticsAddCoursePath($db, 'GONE', 'h', '/package/index.html', 7, 'exact');
        $main = new PDO('sqlite::memory:');
        $main->exec('CREATE TABLE courses (course_id TEXT, course_name TEXT, status TEXT, path_live TEXT,
            legacy_content_folder TEXT, legacy_content_source TEXT, course_name_slug TEXT,
            repository_url TEXT, repo_publish_target TEXT, repo_published_at TEXT)');
        $main->exec('CREATE TABLE link_types (id INTEGER, name TEXT)');
        $main->exec('CREATE TABLE courses_links (id INTEGER, course_id TEXT, url TEXT, link_type_id INTEGER)');
        analyticsSyncAutoCoursePaths($db, $main, []);
        $this->assertNull($db->query('SELECT course_id FROM hits')->fetchColumn());
        $this->assertCount(0, analyticsCourseRules($db, 'GONE'));
    }

    public function testSiteKeyPriorityAndEquivalentFileCollisionsStayDeterministic(): void
    {
        $db = $this->database();
        analyticsAddCoursePath($db, 'A', 'h', '/package/index.html', 7, 'exact');
        analyticsAddCoursePath($db, 'B', 'h', '/package/default.aspx', 7, 'exact');
        analyticsAddCoursePath($db, 'BEACON', '*', 'site-label', 7);
        $rules = analyticsLoadRules($db);
        $this->assertSame('A', analyticsAttribute('h', '/package/', null, $rules));
        $this->assertSame('BEACON', analyticsAttribute('h', '/package/', 'site-label', $rules));
        $report = analyticsAllRulesWithTraffic($db, '2026-09-01', '2026-09-30');
        $file = array_values(array_filter($report, fn($r) => $r['course_id'] === 'A'))[0];
        $this->assertSame(['B'], $file['collides']);
    }
}
