<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;

/**
 * Unit tests for saveCourseRequest() — the extracted course-request write path.
 *
 * These call the service directly against a real schema (no page subprocess),
 * which is the coverage the extraction from course_request.php unlocks.
 */
class CourseRequestServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $GLOBALS['db'] = $this->db;
        require_once __DIR__ . '/../../includes/config.php';
        require_once __DIR__ . '/../../includes/course_request_service.php';

        // A CLB partner row for the "valid partner" cases.
        $this->db->exec("INSERT INTO partners (id, name, slug, status) VALUES (59, 'PSA Corporate Learning Branch', 'psa-corporate-learning-branch', 'active')");
    }

    /**
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    private function draft(array $overrides = []): array
    {
        $topicId = (int) $this->db->query("SELECT id FROM topics LIMIT 1")->fetchColumn();
        $audienceId = (int) $this->db->query("SELECT id FROM audiences LIMIT 1")->fetchColumn();
        $deliveryId = (int) $this->db->query("SELECT id FROM delivery_methods LIMIT 1")->fetchColumn();

        return array_merge([
            'course_name' => 'Stats - drop or no drop',
            'course_short' => 'drops',
            'course_description' => 'Desc',
            'course_abstract' => 'Abstract',
            'topic_id' => (string) $topicId,
            'audience_id' => (string) $audienceId,
            'delivery_method_id' => (string) $deliveryId,
            'platform_id' => '',
            'partner_id' => '',
            'completion_model' => 'cohort',
            'keywords' => '',
            'min_enroll' => 5,
            'max_enroll' => 50,
            'class_days' => 1,
            'start_time' => '10:00',
            'end_time' => '12:30',
            'effective_date' => '',
            'registration_link' => '',
            'repository_url' => '',
            'elm_course_id' => '',
            'chefs_form_id' => '',
            'content_folder' => '',
            'content_source' => '',
            'notes' => '',
            'hosting_platforms' => [],
            'course_technologies' => [],
            'team_members' => [],
            'team_roles' => [],
            'links' => [],
        ], $overrides);
    }

    private function courseRow(string $courseId): array
    {
        $stmt = $this->db->prepare("SELECT * FROM courses WHERE course_id = ?");
        $stmt->execute([$courseId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    public function testCreatesRequestedCourse(): void
    {
        $result = saveCourseRequest($this->db, $this->draft(), 'TEST001');

        $this->assertArrayHasKey('course_id', $result);
        $row = $this->courseRow($result['course_id']);
        $this->assertSame('Requested', $row['status']);
        $this->assertSame('Stats - drop or no drop', $row['course_name']);
        // Requester resolved from idir to a people.id FK.
        $this->assertSame(1, (int) $row['requested_by_person_id']);
    }

    public function testBlankPartnerCoercedToNull(): void
    {
        $result = saveCourseRequest($this->db, $this->draft(['partner_id' => '']), 'TEST001');
        $this->assertNull($this->courseRow($result['course_id'])['learninghub_partner_id']);
    }

    public function testBlankOptionalFksCoercedToNull(): void
    {
        // topic/audience/delivery blank (the wizard validates them, but the write
        // path must not choke) — all coerce to NULL rather than '' FK orphans.
        $draft = $this->draft(['topic_id' => '', 'audience_id' => '', 'delivery_method_id' => '']);
        $result = saveCourseRequest($this->db, $draft, 'TEST001');
        $row = $this->courseRow($result['course_id']);
        $this->assertNull($row['topic_id']);
        $this->assertNull($row['audience_id']);
        $this->assertNull($row['delivery_method_id']);
    }

    public function testValidPartnerPersisted(): void
    {
        $result = saveCourseRequest($this->db, $this->draft(['partner_id' => '59']), 'TEST001');
        $this->assertSame(59, (int) $this->courseRow($result['course_id'])['learninghub_partner_id']);
    }

    public function testTeamMembersInsertedAndEmailsReturned(): void
    {
        // Person id 1 (TEST001) has email test1@example.com in the fixture.
        $draft = $this->draft(['team_members' => ['1'], 'team_roles' => ['Developer']]);
        $result = saveCourseRequest($this->db, $draft, 'TEST001');

        $count = (int) $this->db->query(
            "SELECT COUNT(*) FROM courses_people WHERE course_id = '{$result['course_id']}' AND role = 'Developer' AND person_id = 1"
        )->fetchColumn();
        $this->assertSame(1, $count);
        $this->assertContains('test1@example.com', $result['team_emails']);
    }

    public function testTeamMemberWithoutRoleSkipped(): void
    {
        $draft = $this->draft(['team_members' => ['1'], 'team_roles' => ['']]);
        $result = saveCourseRequest($this->db, $draft, 'TEST001');
        $count = (int) $this->db->query(
            "SELECT COUNT(*) FROM courses_people WHERE course_id = '{$result['course_id']}'"
        )->fetchColumn();
        $this->assertSame(0, $count);
        $this->assertSame([], $result['team_emails']);
    }

    public function testLinksInsertedWithResolvedCreator(): void
    {
        $linkTypeId = (int) $this->db->query("SELECT id FROM link_types LIMIT 1")->fetchColumn();
        $draft = $this->draft(['links' => [['url' => 'https://example.com/x', 'link_type_id' => $linkTypeId]]]);
        $result = saveCourseRequest($this->db, $draft, 'TEST001');

        $link = $this->db->query(
            "SELECT url, created_by_id FROM courses_links WHERE course_id = '{$result['course_id']}'"
        )->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('https://example.com/x', $link['url']);
        $this->assertSame(1, (int) $link['created_by_id']);
    }

    // --- URL scheme hardening (F-3: block javascript: URLs) -------------

    public function testUnsafeRegistrationLinkCoercedToNull(): void
    {
        $result = saveCourseRequest(
            $this->db,
            $this->draft(['registration_link' => 'javascript:alert(document.cookie)']),
            'TEST001'
        );
        $this->assertNull($this->courseRow($result['course_id'])['registration_link']);
    }

    public function testHttpsRegistrationLinkPreserved(): void
    {
        $result = saveCourseRequest(
            $this->db,
            $this->draft(['registration_link' => 'https://learning.gov.bc.ca/course/1']),
            'TEST001'
        );
        $this->assertSame(
            'https://learning.gov.bc.ca/course/1',
            $this->courseRow($result['course_id'])['registration_link']
        );
    }

    public function testUnsafeRepositoryUrlCoercedToNull(): void
    {
        $result = saveCourseRequest(
            $this->db,
            $this->draft(['repository_url' => 'javascript:alert(1)']),
            'TEST001'
        );
        $this->assertNull($this->courseRow($result['course_id'])['repository_url']);
    }

    public function testUnsafeLinkUrlSkippedButSafeOnesKept(): void
    {
        $urlTypeId = (int) $this->db->query("SELECT id FROM link_types WHERE url_type = 'url' LIMIT 1")->fetchColumn();
        $draft = $this->draft(['links' => [
            ['url' => 'javascript:alert(1)', 'link_type_id' => $urlTypeId],
            ['url' => 'https://example.com/ok', 'link_type_id' => $urlTypeId],
        ]]);
        $result = saveCourseRequest($this->db, $draft, 'TEST001');

        $urls = $this->db->query(
            "SELECT url FROM courses_links WHERE course_id = '{$result['course_id']}'"
        )->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame(['https://example.com/ok'], $urls);
    }

    public function testPathTypeLinkStillPreserved(): void
    {
        // Path-type links (UNC / drive paths) are validated by url_type, not the
        // http(s) gate, so they must survive the hardening.
        $pathTypeId = (int) $this->db->query("SELECT id FROM link_types WHERE url_type = 'path' LIMIT 1")->fetchColumn();
        $draft = $this->draft(['links' => [
            ['url' => '\\\\server\\share\\course', 'link_type_id' => $pathTypeId],
        ]]);
        $result = saveCourseRequest($this->db, $draft, 'TEST001');

        $urls = $this->db->query(
            "SELECT url FROM courses_links WHERE course_id = '{$result['course_id']}'"
        )->fetchAll(PDO::FETCH_COLUMN);
        $this->assertCount(1, $urls);
        $this->assertStringContainsString('server', $urls[0]);
    }

    public function testRollsBackOnForeignKeyError(): void
    {
        // A non-existent partner id is truthy, so it survives the ?: coercion and
        // violates the FK — the whole transaction must roll back (no orphan row).
        $draft = $this->draft(['course_name' => 'Should Not Persist', 'partner_id' => '999999']);

        try {
            saveCourseRequest($this->db, $draft, 'TEST001');
            $this->fail('Expected a PDOException for the invalid partner FK.');
        } catch (\PDOException $e) {
            $this->assertStringContainsStringIgnoringCase('foreign key', $e->getMessage());
        }

        $this->assertFalse($this->db->inTransaction(), 'Transaction should have been rolled back.');
        $count = (int) $this->db->query(
            "SELECT COUNT(*) FROM courses WHERE course_name = 'Should Not Persist'"
        )->fetchColumn();
        $this->assertSame(0, $count, 'No course row should survive the rolled-back transaction.');
    }
}
