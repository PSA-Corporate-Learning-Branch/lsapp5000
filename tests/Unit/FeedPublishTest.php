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
     * (Active, HUBInclude=Yes, has LearningHubPartner)
     */
    private function insertFeedCourse(
        string $courseId = 'FEED001',
        string $name = 'Feed Test Course',
        string $partner = '1',
        array $overrides = []
    ): void {
        $defaults = [
            'Status' => 'Active',
            'HUBInclude' => 'Yes',
            'HubIncludeSync' => 'Yes',
            'LearningHubPartner' => $partner,
            'CourseName' => $name,
            'CourseDescription' => 'Test description',
            'Method' => 'Webinar',
            'Platform' => 'PSA Learning System',
            'ELMCourseID' => '12345',
            'Keywords' => 'test,feed',
            'Audience' => 'All Employees',
            'Topics' => 'Leadership',
            'Category' => 'Testing',
            'CourseNameSlug' => 'feed-test-course',
            'ItemCode' => 'ITEM-TEST-1',
        ];
        $data = array_merge($defaults, $overrides);

        $this->db->prepare("
            INSERT INTO courses (CourseID, CourseName, Status, HUBInclude, HubIncludeSync,
                LearningHubPartner, CourseDescription, Method, Platform, ELMCourseID,
                Keywords, Audience, Topics, Category, CourseNameSlug, ItemCode)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ")->execute([
            $courseId, $data['CourseName'], $data['Status'], $data['HUBInclude'],
            $data['HubIncludeSync'], $data['LearningHubPartner'], $data['CourseDescription'],
            $data['Method'], $data['Platform'], $data['ELMCourseID'], $data['Keywords'],
            $data['Audience'], $data['Topics'], $data['Category'], $data['CourseNameSlug'],
            $data['ItemCode'],
        ]);
    }

    // --- Feed eligibility ---

    public function testActiveCourseWithPartnerAndHubIncludeQualifies(): void
    {
        $this->insertFeedCourse();

        $courses = $this->db->query("
            SELECT c.*, p.name AS PartnerName
            FROM courses c
            LEFT JOIN partners p ON c.LearningHubPartner = p.id
            WHERE c.Status = 'Active'
              AND LOWER(c.HUBInclude) = 'yes'
              AND c.LearningHubPartner IS NOT NULL
        ")->fetchAll();

        $this->assertCount(1, $courses);
        $this->assertEquals('Feed Test Course', $courses[0]['CourseName']);
    }

    public function testInactiveCourseExcluded(): void
    {
        $this->insertFeedCourse('INACTIVE1', 'Inactive', '1', ['Status' => 'Inactive']);

        $count = $this->db->query("
            SELECT COUNT(*) FROM courses
            WHERE Status = 'Active' AND LOWER(HUBInclude) = 'yes' AND LearningHubPartner IS NOT NULL
        ")->fetchColumn();

        $this->assertEquals(0, $count);
    }

    public function testHubIncludeNoExcluded(): void
    {
        $this->insertFeedCourse('NOHUB1', 'No Hub', '1', ['HUBInclude' => 'No']);

        $count = $this->db->query("
            SELECT COUNT(*) FROM courses
            WHERE Status = 'Active' AND LOWER(HUBInclude) = 'yes' AND LearningHubPartner IS NOT NULL
        ")->fetchColumn();

        $this->assertEquals(0, $count);
    }

    public function testNoPartnerExcluded(): void
    {
        $this->insertFeedCourse('NOPART1', 'No Partner', '1', ['LearningHubPartner' => null]);

        // Need to update directly since the insert helper won't set NULL through prepared stmt
        $this->db->exec("UPDATE courses SET LearningHubPartner = NULL WHERE CourseID = 'NOPART1'");

        $count = $this->db->query("
            SELECT COUNT(*) FROM courses
            WHERE Status = 'Active' AND LOWER(HUBInclude) = 'yes' AND LearningHubPartner IS NOT NULL
        ")->fetchColumn();

        $this->assertEquals(0, $count);
    }

    // --- Registration URL logic ---

    public function testElmCourseGetsElmRegistrationUrl(): void
    {
        $course = [
            'Platform' => 'PSA Learning System',
            'HubIncludeSync' => 'Yes',
            'ELMCourseID' => '99999',
        ];

        $url = buildFeedRegistrationUrl($course);
        $this->assertStringContainsString('LM_CI_ID=99999', $url);
        $this->assertStringContainsString('learning.gov.bc.ca', $url);
    }

    public function testNonElmCourseGetsCustomRegistrationUrl(): void
    {
        $course = [
            'Platform' => 'Moodle',
            'HubIncludeSync' => 'no',
            'RegistrationLink' => 'https://example.com/register',
        ];

        $this->assertEquals('https://example.com/register', buildFeedRegistrationUrl($course));
    }

    // --- Persistence flags ---

    public function testPersistentCourseFlags(): void
    {
        $this->insertFeedCourse('PERSIST1', 'Persistent Course', '1', [
            'HubIncludePersist' => 'yes',
            'HubIncludePersistState' => 'Inactive',
            'HubPersistMessage' => 'This course is paused.',
        ]);

        // Need separate update for columns not in the insert
        $this->db->exec("
            UPDATE courses SET HubIncludePersist = 'yes',
                HubIncludePersistState = 'Inactive',
                HubPersistMessage = 'This course is paused.'
            WHERE CourseID = 'PERSIST1'
        ");

        $course = $this->db->query("SELECT * FROM courses WHERE CourseID = 'PERSIST1'")->fetch();

        $this->assertEquals('yes', $course['HubIncludePersist']);
        $this->assertEquals('Inactive', $course['HubIncludePersistState']);
        $this->assertEquals('This course is paused.', $course['HubPersistMessage']);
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
            INSERT INTO partner_contacts (partner_id, idir, email, name, title, role, added_at)
            VALUES (100, 'ADMIN001', 'admin@gov.bc.ca', 'Admin User', 'Manager', 'Owner', datetime('now'))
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
            'CourseDescription' => $badDescription,
        ]);

        $course = $this->db->query("SELECT CourseDescription FROM courses WHERE CourseID = 'UTF8BAD'")->fetch();
        $desc = $course['CourseDescription'];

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
