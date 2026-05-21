<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

class ApiCoursesRequestTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->db->exec("
            UPDATE people
            SET role_level = CASE IDIR
                WHEN 'TEST001' THEN 0
                WHEN 'TEST002' THEN 1
                ELSE role_level
            END,
            Super = CASE IDIR
                WHEN 'TEST002' THEN '0'
                ELSE Super
            END
        ");
    }

    public function testGetCourseReturnsRelatedPeopleAndDevelopmentPartners(): void
    {
        $response = $this->requestPage(
            'api/courses.php',
            ['id' => 'COURSE001'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST001']
        );
        $body = json_decode($response['body'], true);
        $course = $body['data'] ?? [];

        $this->assertSame(200, $response['status']);
        $this->assertSame('COURSE001', $course['CourseID'] ?? null);
        $this->assertArrayHasKey('people', $course);
        $this->assertArrayHasKey('development_partners', $course);
        $this->assertCount(2, $course['people']);
        $this->assertSame('Test Dev Partner', $course['development_partners'][0]['name'] ?? null);
    }

    public function testAdminCanCreateCourseViaJsonPost(): void
    {
        $response = $this->requestPage(
            'api/courses.php',
            [],
            [],
            [
                'REMOTE_USER' => 'IDIR\\TEST002',
                'HTTP_X_CSRF_TOKEN' => 'course-create-csrf',
                'CONTENT_TYPE' => 'application/json',
            ],
            ['csrf_token' => 'course-create-csrf'],
            [],
            'POST',
            json_encode([
                'CourseID' => 'COURSE900',
                'CourseName' => 'Advanced Testing',
                'Status' => 'Active',
                'CourseDescription' => 'Integration-heavy test course',
                'Platform' => 'Moodle',
                'HUBInclude' => 'Yes',
            ])
        );
        $body = json_decode($response['body'], true);
        $course = $this->db->query("
            SELECT course_name, status, course_description, platform, hub_published
            FROM _courses
            WHERE course_id = 'COURSE900'
        ")->fetch();

        $this->assertSame(200, $response['status']);
        $this->assertSame('COURSE900', $body['data']['CourseID'] ?? null);
        $this->assertSame('Advanced Testing', $course['course_name'] ?? null);
        $this->assertSame('Active', $course['status'] ?? null);
        $this->assertSame('Integration-heavy test course', $course['course_description'] ?? null);
        $this->assertSame('Moodle', $course['platform'] ?? null);
        $this->assertSame(1, (int)$course['hub_published']);
    }

    public function testAdminCanPatchCourseFields(): void
    {
        $response = $this->requestPage(
            'api/courses.php',
            ['id' => 'COURSE001'],
            [],
            [
                'REMOTE_USER' => 'IDIR\\TEST002',
                'HTTP_X_CSRF_TOKEN' => 'course-patch-csrf',
                'CONTENT_TYPE' => 'application/json',
            ],
            ['csrf_token' => 'course-patch-csrf'],
            [],
            'PATCH',
            json_encode([
                'CourseName' => 'Updated Course 1',
                'CourseDescription' => 'Updated description',
                'Platform' => 'Teams',
                'HUBInclude' => 'No',
            ])
        );
        $body = json_decode($response['body'], true);
        $course = $this->db->query("
            SELECT course_name, course_description, platform, hub_published
            FROM _courses WHERE course_id = 'COURSE001'
        ")->fetch();

        $this->assertSame(200, $response['status']);
        $this->assertSame('Updated Course 1', $body['data']['CourseName'] ?? null);
        $this->assertSame('Updated Course 1', $course['course_name'] ?? null);
        $this->assertSame('Updated description', $course['course_description'] ?? null);
        $this->assertSame('Teams', $course['platform'] ?? null);
        $this->assertSame(0, (int)$course['hub_published']);
    }

    public function testCreateAcceptsLegacyHubIncludeKeyAsBackCompat(): void
    {
        // External clients may still send the pre-rename JSON key 'HUBInclude'
        // (the column is now hub_published). The shim in createCourse should
        // translate the legacy key transparently.
        $response = $this->requestPage(
            'api/courses.php',
            [],
            [],
            [
                'REMOTE_USER' => 'IDIR\\TEST002',
                'HTTP_X_CSRF_TOKEN' => 'hub-create-csrf',
                'CONTENT_TYPE' => 'application/json',
            ],
            ['csrf_token' => 'hub-create-csrf'],
            [],
            'POST',
            json_encode([
                'CourseID' => 'BACKCOMPAT1',
                'CourseName' => 'Back-compat test',
                'HUBInclude' => 'Yes',
            ])
        );

        $this->assertSame(200, $response['status']);
        $val = $this->db->query("SELECT hub_published FROM _courses WHERE course_id = 'BACKCOMPAT1'")->fetchColumn();
        $this->assertSame(1, (int)$val);
    }

    public function testDeleteCourseSoftDeletesBySettingInactiveStatus(): void
    {
        $response = $this->requestPage(
            'api/courses.php',
            ['id' => 'COURSE002'],
            [],
            [
                'REMOTE_USER' => 'IDIR\\TEST002',
                'HTTP_X_CSRF_TOKEN' => 'course-delete-csrf',
                'CONTENT_TYPE' => 'application/json',
            ],
            ['csrf_token' => 'course-delete-csrf'],
            [],
            'DELETE'
        );
        $body = json_decode($response['body'], true);
        $status = $this->db->query("SELECT status FROM _courses WHERE course_id = 'COURSE002'")->fetchColumn();

        $this->assertSame(200, $response['status']);
        $this->assertSame('Course set to Inactive', $body['data']['message'] ?? null);
        $this->assertSame('Inactive', $status);
    }
}
