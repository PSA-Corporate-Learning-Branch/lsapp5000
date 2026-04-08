<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

class CourseEditRequestTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->db->exec("UPDATE people SET role_level = 2, Super = '1' WHERE IDIR = 'TEST002'");
        $this->db->exec("INSERT INTO partners (id, name, slug, status) VALUES (1, 'Learning Partner', 'learning-partner', 'active')");
    }

    public function testCourseEditPersistsExpandedCourseInputs(): void
    {
        $response = $this->requestPage(
            'course_edit.php',
            ['id' => 'COURSE001'],
            [
                'csrf_token' => 'valid-csrf',
                'course_name' => 'Updated Test Course 1',
                'course_short' => 'UTC1',
                'item_code' => 'ITEM-101',
                'status' => 'Active',
                'course_description' => 'Updated description',
                'course_abstract' => 'Updated abstract',
                'topic_id' => '13',
                'audience_id' => '1',
                'delivery_method_id' => '1',
                'prerequisites' => 'Bring context',
                'keywords' => 'leadership,testing',
                'category' => 'Leadership',
                'platform' => 'PSA Learning System',
                'course_steward_id' => '',
                'developer_id' => 'TEST002',
                'min_enroll' => '5',
                'max_enroll' => '25',
                'class_days' => 'Mon Tue',
                'start_time' => '09:00',
                'end_time' => '16:00',
                'hub_include' => 'Yes',
                'registration_link' => 'https://example.com/register',
                'repository_url' => 'https://github.com/bcgov/lsapp5000',
                'legacy_content_folder' => 'BRIW/Module1',
                'legacy_content_source' => 'not-a-real-source',
                'hub_expiration_date' => '2026-12-31',
                'open_access_optin' => 'Yes',
                'course_name_slug' => 'updated-test-course-1',
                'chefs_form_id' => 'CHEFS-22',
                'learning_hub_partner' => '1',
                'elm_course_id' => 'ELM-123',
                'hub_include_persist' => 'Yes',
                'hub_persist_message' => 'Keep visible after archive',
                'elearning' => 'https://example.com/elearning',
                'course_model' => 'invalid-model',
                'is_moodle' => '1',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'valid-csrf']
        );

        $course = $this->db->query("
            SELECT CourseName, CourseShort, ItemCode, Status, CourseDescription, CourseAbstract,
                   topic_id, audience_id, delivery_method_id, Prerequisites, Keywords, Category,
                   Platform, MinEnroll, MaxEnroll, ClassDays, StartTime, EndTime, HUBInclude,
                   RegistrationLink, repository_url, legacy_content_folder, legacy_content_source,
                   HubExpirationDate, OpenAccessOptin, CourseNameSlug, CHEFSFormID,
                   LearningHubPartner, ELMCourseID, HubIncludePersist, HubPersistMessage,
                   elearning, course_model, isMoodle
            FROM courses
            WHERE CourseID = 'COURSE001'
        ")->fetch();

        $developer = $this->db->query("
            SELECT IDIR
            FROM courses_people
            WHERE CourseID = 'COURSE001' AND Role = 'Developer'
        ")->fetchColumn();

        $this->assertSame(200, $response['status']);
        $this->assertStringNotContainsString('Error updating course:', $response['body']);
        $this->assertSame('Updated Test Course 1', $course['CourseName']);
        $this->assertSame('UTC1', $course['CourseShort']);
        $this->assertSame('ITEM-101', $course['ItemCode']);
        $this->assertSame('Updated description', $course['CourseDescription']);
        $this->assertSame('Updated abstract', $course['CourseAbstract']);
        $this->assertSame(13, (int) $course['topic_id']);
        $this->assertSame(1, (int) $course['audience_id']);
        $this->assertSame(1, (int) $course['delivery_method_id']);
        $this->assertSame('Bring context', $course['Prerequisites']);
        $this->assertSame('leadership,testing', $course['Keywords']);
        $this->assertSame('Leadership', $course['Category']);
        $this->assertSame('PSA Learning System', $course['Platform']);
        $this->assertSame(5, (int) $course['MinEnroll']);
        $this->assertSame(25, (int) $course['MaxEnroll']);
        $this->assertSame('Mon Tue', $course['ClassDays']);
        $this->assertSame('09:00', $course['StartTime']);
        $this->assertSame('16:00', $course['EndTime']);
        $this->assertSame('Yes', $course['HUBInclude']);
        $this->assertSame('https://example.com/register', $course['RegistrationLink']);
        $this->assertSame('https://github.com/bcgov/lsapp5000', $course['repository_url']);
        $this->assertSame('BRIW/Module1', $course['legacy_content_folder']);
        $this->assertSame('learning', $course['legacy_content_source']);
        $this->assertSame('2026-12-31', $course['HubExpirationDate']);
        $this->assertSame('Yes', $course['OpenAccessOptin']);
        $this->assertSame('updated-test-course-1', $course['CourseNameSlug']);
        $this->assertSame('CHEFS-22', $course['CHEFSFormID']);
        $this->assertSame('1', (string) $course['LearningHubPartner']);
        $this->assertSame('ELM-123', $course['ELMCourseID']);
        $this->assertSame('Yes', $course['HubIncludePersist']);
        $this->assertSame('Keep visible after archive', $course['HubPersistMessage']);
        $this->assertSame('https://example.com/elearning', $course['elearning']);
        $this->assertSame('catalog', $course['course_model']);
        $this->assertSame('1', (string) $course['isMoodle']);
        $this->assertSame('TEST002', $developer);
    }
}
