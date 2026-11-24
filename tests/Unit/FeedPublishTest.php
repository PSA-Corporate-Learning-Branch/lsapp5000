<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

class FeedPublishTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        require_once __DIR__ . '/../../sync/includes/feed_publish_helpers.php';

        // Insert a partner for FK references (partners table has no seed data in tests)
        $this->db->exec("
            INSERT OR IGNORE INTO partners (id, name, slug, status)
            VALUES (1, 'Test Partner', 'test-partner', 'active')
        ");
    }

    /**
     * Helper: insert a course that qualifies for the feed
     * (Active, hub_published=1, has LearningHubPartner)
     */
    private function insertFeedCourse(
        string $courseId = 'FEED001',
        string $name = 'Feed Test Course',
        string $partner = '1',
        array $overrides = []
    ): void {
        $defaults = [
            'status' => 'Active',
            'hub_published' => 1,
            'hub_include_sync' => 1,
            'learninghub_partner_id' => $partner,
            'course_name' => $name,
            'course_description' => 'Test description',
            'platform' => 'PSA Learning System',
            'elm_course_id' => '12345',
            'keywords' => 'test,feed',
            'course_name_slug' => 'feed-test-course',
            'item_code' => 'ITEM-TEST-1',
        ];
        $data = array_merge($defaults, $overrides);

        $this->db->prepare("
            INSERT INTO courses (course_id, course_name, status, hub_published, hub_include_sync,
                learninghub_partner_id, course_description, platform, elm_course_id,
                keywords, course_name_slug, item_code)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ")->execute([
            $courseId, $data['course_name'], $data['status'], $data['hub_published'],
            $data['hub_include_sync'], $data['learninghub_partner_id'], $data['course_description'],
            $data['platform'], $data['elm_course_id'], $data['keywords'],
            $data['course_name_slug'],
            $data['item_code'],
        ]);
    }

    // --- Feed eligibility ---

    public function testActiveCourseWithPartnerAndHubIncludeQualifies(): void
    {
        $this->insertFeedCourse();

        $courses = $this->db->query("
            SELECT c.*, p.name AS partner_name
            FROM courses c
            LEFT JOIN partners p ON c.learninghub_partner_id = p.id
            WHERE c.status = 'Active'
              AND c.hub_published = 1
              AND c.learninghub_partner_id IS NOT NULL
        ")->fetchAll();

        $this->assertCount(1, $courses);
        $this->assertEquals('Feed Test Course', $courses[0]['course_name']);
    }

    public function testInactiveCourseExcluded(): void
    {
        $this->insertFeedCourse('INACTIVE1', 'Inactive', '1', ['status' => 'Inactive']);

        $count = $this->db->query("
            SELECT COUNT(*) FROM courses
            WHERE status = 'Active' AND hub_published = 1 AND learninghub_partner_id IS NOT NULL
        ")->fetchColumn();

        $this->assertEquals(0, $count);
    }

    public function testHubIncludeNoExcluded(): void
    {
        $this->insertFeedCourse('NOHUB1', 'No Hub', '1', ['hub_published' => 0]);

        $count = $this->db->query("
            SELECT COUNT(*) FROM courses
            WHERE status = 'Active' AND hub_published = 1 AND learninghub_partner_id IS NOT NULL
        ")->fetchColumn();

        $this->assertEquals(0, $count);
    }

    public function testNoPartnerExcluded(): void
    {
        $this->insertFeedCourse('NOPART1', 'No Partner', '1', ['learninghub_partner_id' => null]);

        // Need to update directly since the insert helper won't set NULL through prepared stmt
        $this->db->exec("UPDATE courses SET learninghub_partner_id = NULL WHERE course_id = 'NOPART1'");

        $count = $this->db->query("
            SELECT COUNT(*) FROM courses
            WHERE status = 'Active' AND hub_published = 1 AND learninghub_partner_id IS NOT NULL
        ")->fetchColumn();

        $this->assertEquals(0, $count);
    }

    public function testExpiredCourseExcluded(): void
    {
        $past = date('Y-m-d', strtotime('-1 day'));
        $this->insertFeedCourse('EXPIRED1', 'Expired Course', '1');
        $this->db->prepare("UPDATE courses SET hub_expires_at = ? WHERE course_id = 'EXPIRED1'")
            ->execute([$past]);

        // The feed-publish WHERE clause is what gates inclusion.
        $count = $this->db->query("
            SELECT COUNT(*) FROM courses
            WHERE status = 'Active' AND hub_published = 1 AND learninghub_partner_id IS NOT NULL
              AND (hub_expires_at IS NULL OR hub_expires_at = '' OR DATE(hub_expires_at) > DATE('now'))
              AND course_id = 'EXPIRED1'
        ")->fetchColumn();

        $this->assertEquals(0, $count, 'Expired course should be excluded from the feed query');
    }

    public function testFutureExpirationKeepsCourseOnFeed(): void
    {
        $future = date('Y-m-d', strtotime('+30 days'));
        $this->insertFeedCourse('FUTUREEXP', 'Future Expiration', '1');
        $this->db->prepare("UPDATE courses SET hub_expires_at = ? WHERE course_id = 'FUTUREEXP'")
            ->execute([$future]);

        $count = $this->db->query("
            SELECT COUNT(*) FROM courses
            WHERE status = 'Active' AND hub_published = 1 AND learninghub_partner_id IS NOT NULL
              AND (hub_expires_at IS NULL OR hub_expires_at = '' OR DATE(hub_expires_at) > DATE('now'))
              AND course_id = 'FUTUREEXP'
        ")->fetchColumn();

        $this->assertEquals(1, $count, 'Course with future expiration should stay on the feed');
    }

    private function effectiveDateGateCount(string $courseId): int
    {
        return (int)$this->db->query("
            SELECT COUNT(*) FROM courses
            WHERE status = 'Active' AND hub_published = 1 AND learninghub_partner_id IS NOT NULL
              AND (effective_date IS NULL OR effective_date = '' OR DATE(effective_date) IS NULL OR DATE(effective_date) <= DATE('now'))
              AND course_id = '" . $courseId . "'
        ")->fetchColumn();
    }

    public function testFutureEffectiveDateExcluded(): void
    {
        $future = date('Y-m-d', strtotime('+30 days'));
        $this->insertFeedCourse('EFFFUT', 'Not Yet Effective', '1');
        $this->db->prepare("UPDATE courses SET effective_date = ? WHERE course_id = 'EFFFUT'")
            ->execute([$future]);

        $this->assertEquals(0, $this->effectiveDateGateCount('EFFFUT'), 'Course with a future effective date should be excluded from the feed');
    }

    public function testPastEffectiveDateIncluded(): void
    {
        $past = date('Y-m-d', strtotime('-1 day'));
        $this->insertFeedCourse('EFFPAST', 'Already Effective', '1');
        $this->db->prepare("UPDATE courses SET effective_date = ? WHERE course_id = 'EFFPAST'")
            ->execute([$past]);

        $this->assertEquals(1, $this->effectiveDateGateCount('EFFPAST'), 'Course with a past effective date should stay on the feed');
    }

    public function testUnparseableEffectiveDateIncluded(): void
    {
        $this->insertFeedCourse('EFFJUNK', 'Legacy Free Text Date', '1');
        $this->db->prepare("UPDATE courses SET effective_date = ? WHERE course_id = 'EFFJUNK'")
            ->execute(['asap']);

        $this->assertEquals(1, $this->effectiveDateGateCount('EFFJUNK'), 'Legacy unparseable effective date must not gate the course off the feed');
    }

    // --- Registration URL logic ---

    public function testElmCourseGetsElmRegistrationUrl(): void
    {
        $course = [
            'platform' => 'PSA Learning System',
            'hub_include_sync' => 1,
            'elm_course_id' => '99999',
        ];

        $url = buildFeedRegistrationUrl($course);
        $this->assertStringContainsString('LM_CI_ID=99999', $url);
        $this->assertStringContainsString('learning.gov.bc.ca', $url);
    }

    public function testNonElmCourseGetsCustomRegistrationUrl(): void
    {
        $course = [
            'platform' => 'Moodle',
            'hub_include_sync' => 0,
            'registration_link' => 'https://example.com/register',
        ];

        $this->assertEquals('https://example.com/register', buildFeedRegistrationUrl($course));
    }

    public function testManuallyManagedElmCourseGetsItsRegistrationLink(): void
    {
        // hub_include_sync = 0 on a PSALS course means manually managed: the
        // hand-entered Registration Link is authoritative (e.g. Annual Review
        // links to ELM search results because org-specific variants exist, not
        // to one canonical course). Legacy: HubIncludeSync='no' → RegistrationLink.
        $course = [
            'platform' => 'PSA Learning System',
            'hub_include_sync' => 0,
            'elm_course_id' => '18239',
            'registration_link' => 'https://learning.gov.bc.ca/psc/CHIPSPLM/EMPLOYEE/GBCLMPRD/c/LM_OD_EMPLOYEE_FL.LM_FND_LRN_FL.GBL?Page=LM_FND_LRN_RSLT_FL&Action=U&SEARCH_TEXT=annual%20review',
        ];

        $url = buildFeedRegistrationUrl($course);
        $this->assertStringContainsString('SEARCH_TEXT=annual%20review', $url);
        $this->assertStringNotContainsString('LM_CI_ID=18239', $url, 'manual course must not get the constructed deep link');
    }

    public function testSyncManagedCourseWithoutElmIdFallsBackToRegistrationLink(): void
    {
        // New courses default to sync-managed (#575), including PSALS courses
        // created in LSApp or the partner portal before ELM has assigned them a
        // Course ID. A deep link needs that id — without it the link would point
        // at LM_CI_ID= (nothing), so use the registration link instead.
        foreach (['', '   ', null] as $blank) {
            $course = [
                'platform' => 'PSA Learning System',
                'hub_include_sync' => 1,
                'elm_course_id' => $blank,
                'registration_link' => 'https://example.com/interim',
            ];
            $this->assertSame('https://example.com/interim', buildFeedRegistrationUrl($course), var_export($blank, true));
        }
    }

    public function testManualFlagWorksWithSqliteStringValues(): void
    {
        // PDO/SQLite returns integer columns as numeric strings — '0' must be
        // treated as manual just like int 0 (the original bug compared against
        // the legacy string 'no', which never matches, making every PSALS
        // course get the constructed deep link).
        $manual = [
            'platform' => 'PSA Learning System',
            'hub_include_sync' => '0',
            'elm_course_id' => '17893',
            'registration_link' => 'https://example.com/manual',
        ];
        $synced = [
            'platform' => 'PSA Learning System',
            'hub_include_sync' => '1',
            'elm_course_id' => '17893',
            'registration_link' => 'https://example.com/manual',
        ];

        $this->assertEquals('https://example.com/manual', buildFeedRegistrationUrl($manual));
        $this->assertStringContainsString('LM_CI_ID=17893', buildFeedRegistrationUrl($synced));
    }

    // --- Persistence flags ---

    public function testPersistentCourseFlags(): void
    {
        $this->insertFeedCourse('PERSIST1', 'Persistent Course', '1');

        // Need separate update for columns not in the insert helper
        $this->db->exec("
            UPDATE courses SET hub_persistent = 1,
                hub_persist_state = 'inactive',
                hub_persist_message = 'This course is paused.'
            WHERE course_id = 'PERSIST1'
        ");

        $course = $this->db->query("SELECT * FROM courses WHERE course_id = 'PERSIST1'")->fetch();

        $this->assertEquals(1, (int)$course['hub_persistent']);
        $this->assertEquals('inactive', $course['hub_persist_state']);
        $this->assertEquals('This course is paused.', $course['hub_persist_message']);
    }

    // --- Development partner relationships ---

    public function testDevelopmentPartnerJoinForFeed(): void
    {
        $this->insertFeedCourse('DP1', 'Course With Dev Partner', '1');

        // Link course to development partner (from basic_data fixture, id=1)
        $this->db->exec("
            INSERT INTO courses_development_partners (course_id, development_partner_id)
            VALUES ('DP1', 1)
        ");

        $devPartners = $this->db->prepare("
            SELECT dp.id, dp.name, dp.status, dp.type
            FROM courses_development_partners cdp
            JOIN development_partners dp ON cdp.development_partner_id = dp.id
            WHERE cdp.course_id = ?
        ");
        $devPartners->execute(['DP1']);
        $results = $devPartners->fetchAll();

        $this->assertCount(1, $results);
        $this->assertEquals('Test Dev Partner', $results[0]['name']);
    }

    // --- Partner feed ---

    public function testPartnerFeedExcludesInactive(): void
    {
        // Add an inactive partner
        $this->db->exec("INSERT INTO partners (id, name, slug, status) VALUES (99, 'Inactive Partner', 'inactive', 'inactive')");

        $activePartners = $this->db->query("
            SELECT id, name, slug, description, link, employee_facing_contact, status
            FROM partners WHERE status = 'active'
        ")->fetchAll();

        $this->assertGreaterThan(0, count($activePartners));
        foreach ($activePartners as $p) {
            $this->assertEquals('active', $p['status']);
        }
        // Inactive partner should not be in the result
        $ids = array_column($activePartners, 'id');
        $this->assertNotContains(99, $ids);
    }

    public function testPartnerFeedStripsAdminContacts(): void
    {
        $this->db->exec("
            INSERT INTO partners (id, name, slug, status, employee_facing_contact)
            VALUES (100, 'Feed Partner', 'feed-partner', 'active', 'learner@gov.bc.ca')
        ");
        $this->db->exec("
            INSERT INTO people (id, idir, name, email, title, status, account_type)
            VALUES (770, 'admin001', 'Admin User', 'admin@gov.bc.ca', 'Manager', 'Active', 'partner');
            INSERT INTO partner_contacts (partner_id, person_id, role, added_at)
            VALUES (100, 770, 'Owner', datetime('now'))
        ");

        $stmt = $this->db->query("
            SELECT id, name, slug, description, link, employee_facing_contact, status
            FROM partners WHERE id = 100
        ");
        $partner = $stmt->fetch();

        $this->assertNotFalse($partner);
        $allowedKeys = ['id', 'name', 'slug', 'description', 'link', 'employee_facing_contact', 'status'];
        foreach (array_keys($partner) as $key) {
            $this->assertContains($key, $allowedKeys, "Unexpected key '$key' in partner feed");
        }
        $this->assertSame('learner@gov.bc.ca', $partner['employee_facing_contact']);
        $this->assertFalse(array_key_exists('contacts', $partner));
    }

    // --- UTF-8 encoding ---

    public function testMalformedUtf8SanitizedForJson(): void
    {
        // Insert a course with a byte sequence that's invalid UTF-8
        $badDescription = "Test \x80\x81 bad bytes";
        $this->insertFeedCourse('UTF8BAD', 'Bad UTF-8', '1', [
            'course_description' => $badDescription,
        ]);

        $course = $this->db->query("SELECT course_description FROM courses WHERE course_id = 'UTF8BAD'")->fetch();
        $desc = $course['course_description'];

        // After mb_convert_encoding, should be valid UTF-8 and json_encode should work
        $cleaned = mb_convert_encoding($desc, 'UTF-8', 'UTF-8');
        $this->assertNotFalse(json_encode($cleaned), 'Cleaned description must be valid for JSON');
    }

    // --- Feed date formatting ---

    public function testFeedDateFormatting(): void
    {
        $this->assertEquals('2026-03-20T14:30:00', formatFeedDate('2026-03-20 14:30:00'));
    }

    public function testEmptyDateReturnsEmptyString(): void
    {
        $this->assertSame('', formatFeedDate(''));
        $this->assertSame('', formatFeedDate('not-a-date'));
    }

    // --- PUBLISH_DIR config ---

    public function testPublishDirDefaultsToStoragePublish(): void
    {
        require_once __DIR__ . '/../../includes/config.php';

        $this->assertTrue(defined('PUBLISH_DIR'));
        $this->assertStringContainsString('publish', PUBLISH_DIR);
    }
}
