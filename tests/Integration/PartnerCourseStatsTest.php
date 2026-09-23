<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;
use PDO;

require_once __DIR__ . '/../../includes/analytics_service.php';

class PartnerCourseStatsTest extends TestCase
{
    protected bool $usesFileDatabase = true;
    private string $analyticsPath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->db->exec("INSERT INTO partners (id, name, slug, status) VALUES
            (50, 'Partner One', 'one', 'active'), (51, 'Partner Two', 'two', 'active')");
        $this->db->exec("INSERT INTO partner_contacts (partner_id, name, person_id)
            VALUES (50, 'Contact One', 1)");
        $this->db->exec("UPDATE courses SET learninghub_partner_id = 50, platform = 'Other'
            WHERE course_id IN ('COURSE001', 'COURSE003')");
        $this->db->exec("UPDATE courses SET learninghub_partner_id = 51 WHERE course_id = 'COURSE002'");
        $this->analyticsPath = tempnam(sys_get_temp_dir(), 'partner-stats-');
        // Leave the path absent until a test seeds data, to detect unauthorized DB access.
        unlink($this->analyticsPath);
    }

    protected function tearDown(): void
    {
        foreach (['', '-wal', '-shm'] as $suffix) {
            if (is_file($this->analyticsPath . $suffix)) {
                unlink($this->analyticsPath . $suffix);
            }
        }
        parent::tearDown();
    }

    private function seedTraffic(): void
    {
        $analytics = new PDO('sqlite:' . $this->analyticsPath);
        $analytics->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        analyticsEnsureSchema($analytics);
        $stmt = $analytics->prepare('INSERT INTO hits
            (source, ts_utc, date_local, host, path, hit_type, status, course_id, visitor_key, ministry, referrer_host)
            VALUES (?, ?, ?, ?, ?, ?, 200, ?, ?, ?, ?)');
        foreach ([
            ['COURSE001', '/first/page.html', 'page', 'visitor-one', 'Ministry One', 'referrer-one.example'],
            ['COURSE001', '/first/page.html', 'page', 'visitor-one', 'Ministry One', 'referrer-one.example'],
            ['COURSE001', '/first/guide.pdf', 'download', null, null, null],
            ['COURSE002', '/private-other-course/', 'page', 'secret-visitor', 'Secret Ministry', 'secret-referrer.example'],
        ] as [$courseId, $path, $type, $visitor, $ministry, $referrer]) {
            $stmt->execute(['test', gmdate('Y-m-d H:i:s'), date('Y-m-d'), 'content.example', $path, $type, $courseId, $visitor, $ministry, $referrer]);
        }
    }

    private function stats(array $query = [], string $user = 'TEST001'): array
    {
        return $this->requestPage(
            'learninghub/partners/course-stats.php',
            array_replace(['partnerid' => '50', 'courseid' => 'COURSE001'], $query),
            [],
            ['REMOTE_USER' => $user === '' ? '' : 'IDIR\\' . $user, 'HTTP_X_REMOTE_USER' => ''],
            [],
            ['LSAPP_TEST_ANALYTICS_DB_PATH' => $this->analyticsPath]
        );
    }

    public function testContactSeesOnlyTheirCourseTrafficWithoutAdministrativeControls(): void
    {
        $this->seedTraffic();
        $response = $this->stats();
        $this->assertPageRenders($response);
        foreach (['Test Course 1', 'Partner One', '3 hits', '/first/page.html', '/first/guide.pdf', 'Ministry One', 'referrer-one.example', '1 anonymous hit'] as $text) {
            $this->assertStringContainsString($text, $response['body']);
        }
        foreach (['private-other-course', 'Secret Ministry', 'secret-referrer', 'secret-visitor', 'visitor-one', 'Where this traffic is counted from', 'ANALYTICS_LOG_SOURCES', 'course-paths.php', 'Drop-in tracking'] as $text) {
            $this->assertStringNotContainsString($text, $response['body']);
        }
    }

    public function testNonContactsAnonymousAndRetiredContactsCannotReadAnalytics(): void
    {
        foreach (['TEST003', ''] as $user) {
            $response = $this->stats([], $user);
            $this->assertPageRenders($response, 403);
            $this->assertStringNotContainsString('Test Course 1', $response['body']);
            $this->assertFileDoesNotExist($this->analyticsPath);
        }
        $this->db->exec("UPDATE partner_contacts SET retired_at = datetime('now') WHERE partner_id = 50");
        $this->assertPageRenders($this->stats(), 403);
        $this->assertFileDoesNotExist($this->analyticsPath);
    }

    public function testBeaconViewsStayCourseScopedAndNeverAppearAsPageLinks(): void
    {
        $analytics = new PDO('sqlite:' . $this->analyticsPath);
        $analytics->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        analyticsEnsureSchema($analytics);
        $insert = $analytics->prepare("INSERT INTO hits
            (source, via, ts_utc, date_local, host, path, hit_type, status, course_id, site_key, visitor_key)
            VALUES ('test', 'beacon', ?, ?, 'beacon', '/', 'page', 200, ?, ?, ?)");
        foreach (['COURSE001', 'COURSE002'] as $courseId) {
            $insert->execute([gmdate('Y-m-d H:i:s'), date('Y-m-d'), $courseId, $courseId, null]);
        }
        $analytics->exec("UPDATE hits SET referrer_host = CASE course_id WHEN 'COURSE001' THEN 'learninghub.example' ELSE 'other-partner.example' END");
        $response = $this->stats();
        $this->assertPageRenders($response);
        $this->assertStringContainsString('1 hits', $response['body']);
        $this->assertStringContainsString('Not measured for anonymous views', $response['body']);
        $this->assertStringContainsString('Public beacon views are anonymous and cannot supply ministry counts.', $response['body']);
        $this->assertStringContainsString('This course uses beacon tracking.', $response['body']);
        $this->assertStringContainsString('no page breakdown for those views', $response['body']);
        $this->assertStringNotContainsString('https://beacon/', $response['body']);
        $this->assertStringContainsString('learninghub.example', $response['body']);
        $this->assertStringNotContainsString('other-partner.example', $response['body']);

        // Mixed courses retain their actual page/download breakdown alongside beacon totals.
        $this->seedTraffic();
        $response = $this->stats();
        $this->assertPageRenders($response);
        $this->assertStringContainsString('4 hits', $response['body']);
        $this->assertStringContainsString('/first/page.html', $response['body']);
        $this->assertStringContainsString('/first/guide.pdf', $response['body']);
        $this->assertStringContainsString('Direct / unknown', $response['body']);
        $this->assertStringContainsString('learninghub.example', $response['body']);
        $this->assertStringNotContainsString('https://beacon/', $response['body']);
    }

    public function testChangingPartnerOrCourseCannotExposeAnotherPartnersTraffic(): void
    {
        $this->assertPageRenders($this->stats(['partnerid' => 51, 'courseid' => 'COURSE002']), 403);
        $this->assertPageRenders($this->stats(['courseid' => 'COURSE002']), 404);
        // Even an admin must use the course's actual partner, not mix IDs.
        $this->assertPageRenders($this->stats(['courseid' => 'COURSE002'], 'TEST002'), 404);
        $this->assertFileDoesNotExist($this->analyticsPath);
    }

    public function testAdminCanReadAnotherPartnersCourse(): void
    {
        $this->seedTraffic();
        $this->db->exec("UPDATE people SET role_level = 1 WHERE IDIR = 'TEST002'");
        $response = $this->stats(['partnerid' => 51, 'courseid' => 'COURSE002'], 'TEST002');
        $this->assertPageRenders($response);
        $this->assertStringContainsString('/private-other-course/', $response['body']);
        $this->assertStringNotContainsString('/first/page.html', $response['body']);
    }

    public function testInvalidIdentifiersDoNotOpenAnalytics(): void
    {
        foreach ([['partnerid' => ''], ['partnerid' => ['50']], ['courseid' => []], ['courseid' => 'missing']] as $query) {
            $this->assertPageRenders($this->stats($query), 404);
        }
        $this->assertFileDoesNotExist($this->analyticsPath);
    }

    public function testRangeFiltersTrafficAndPreservesCourseAndPartner(): void
    {
        $this->seedTraffic();
        $day = date('Y-m-d', strtotime('-1 day'));
        $response = $this->stats(['range' => 'custom', 'from' => $day, 'to' => $day]);
        $this->assertPageRenders($response);
        foreach (['No recorded traffic in this date range.', '0 hits', 'name="partnerid" value="50"', 'name="courseid" value="COURSE001"', 'value="' . $day . '"'] as $text) {
            $this->assertStringContainsString($text, $response['body']);
        }
        $this->assertStringNotContainsString('/first/page.html', $response['body']);
        $this->assertPageRenders($this->stats(['range' => [], 'from' => [], 'to' => []]));
    }

    public function testUntrackedCourseHasUsefulEmptyState(): void
    {
        $response = $this->stats(['courseid' => 'COURSE003']);
        $this->assertPageRenders($response);
        $this->assertStringContainsString('No recorded traffic in this date range.', $response['body']);
        $this->assertStringContainsString('do not measure enrolments or completions', $response['body']);
    }

    public function testLsappCourseTabStillShowsReportAndAttributionControls(): void
    {
        $this->seedTraffic();
        $response = $this->requestPage(
            'course.php',
            ['id' => 'COURSE001', 'tab' => 'stats'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            [],
            ['LSAPP_TEST_ANALYTICS_DB_PATH' => $this->analyticsPath]
        );
        $this->assertPageRenders($response);
        foreach (['3 hits', '/first/page.html', 'Where this traffic is counted from', 'Drop-in tracking'] as $text) {
            $this->assertStringContainsString($text, $response['body']);
        }
    }

    public function testDashboardLinksDraftActiveAndElmCoursesToStats(): void
    {
        $this->db->exec("INSERT INTO courses (course_id, course_name, status, platform, elm_course_id, learninghub_partner_id)
            VALUES ('ELM001', 'ELM Course', 'Active', 'PSA Learning System', '1234', 50)");
        $response = $this->requestPage('learninghub/partners/dashboard.php', ['partnerid' => 50]);
        $this->assertPageRenders($response);
        foreach (['COURSE001', 'COURSE003', 'ELM001'] as $courseId) {
            $this->assertStringContainsString('/partners/course-stats.php?partnerid=50&amp;courseid=' . $courseId, $response['body']);
        }
        $this->assertStringContainsString('&edit=COURSE001', $response['body']);
        $this->assertStringContainsString('Edit in ELM', $response['body']);
        $this->assertStringNotContainsString('courseid=COURSE002', $response['body']);
    }
}
