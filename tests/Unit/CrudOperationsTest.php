<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

class CrudOperationsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    public function testCoursesApiRejectsCreateForOrdinaryUser(): void
    {
        $response = $this->requestPage(
            'api/courses.php',
            [],
            [],
            [
                'REMOTE_USER' => 'IDIR\\TEST001',
                'HTTP_X_CSRF_TOKEN' => 'course-create-csrf',
                'CONTENT_TYPE' => 'application/json',
            ],
            ['csrf_token' => 'course-create-csrf'],
            [],
            'POST',
            json_encode([
                'CourseID' => 'COURSE900',
                'CourseName' => 'Blocked Course',
            ])
        );

        $body = json_decode($response['body'], true);

        $this->assertSame(403, $response['status']);
        $this->assertSame('Admin access required', $body['error']['message'] ?? null);
        $this->assertFalse($this->courseExists('COURSE900'));
    }

    public function testCoursesApiRejectsDuplicateCourseId(): void
    {
        $response = $this->requestPage(
            'api/courses.php',
            [],
            [],
            [
                'REMOTE_USER' => 'IDIR\\TEST002',
                'HTTP_X_CSRF_TOKEN' => 'course-duplicate-csrf',
                'CONTENT_TYPE' => 'application/json',
            ],
            ['csrf_token' => 'course-duplicate-csrf'],
            [],
            'POST',
            json_encode([
                'CourseID' => 'COURSE001',
                'CourseName' => 'Duplicate Course',
            ])
        );

        $body = json_decode($response['body'], true);

        $this->assertSame(409, $response['status']);
        $this->assertSame('CourseID already exists', $body['error']['message'] ?? null);
        $this->assertSame('Test Course 1', $this->getCourseField('COURSE001', 'course_name'));
    }

    public function testCoursesApiListSupportsFilteringAndSorting(): void
    {
        $response = $this->requestPage(
            'api/courses.php',
            [
                'status' => 'Active',
                'sort' => 'course_id',
                'order' => 'desc',
            ],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST001']
        );

        $body = json_decode($response['body'], true);
        $courses = $body['data'] ?? [];

        $this->assertSame(200, $response['status']);
        $this->assertCount(2, $courses);
        $this->assertSame('COURSE002', $courses[0]['CourseID'] ?? null);
        $this->assertSame('COURSE001', $courses[1]['CourseID'] ?? null);
    }

    public function testCoursesApiRejectsPatchWithNoAllowedFields(): void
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
                'CourseID' => 'CHANGED',
                'not_a_field' => 'ignored',
            ])
        );

        $body = json_decode($response['body'], true);

        $this->assertSame(422, $response['status']);
        $this->assertSame('No fields to update', $body['error']['message'] ?? null);
        $this->assertSame('Test Course 1', $this->getCourseField('COURSE001', 'course_name'));
    }

    public function testCoursesApiDeleteReturnsNotFoundForUnknownCourse(): void
    {
        $response = $this->requestPage(
            'api/courses.php',
            ['id' => 'MISSING999'],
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

        $this->assertSame(404, $response['status']);
        $this->assertSame('Course not found', $body['error']['message'] ?? null);
    }

    private function courseExists(string $courseId): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM _courses WHERE course_id = ?');
        $stmt->execute([$courseId]);
        return (bool) $stmt->fetchColumn();
    }

    private function getCourseField(string $courseId, string $field): mixed
    {
        $stmt = $this->db->prepare("SELECT $field FROM _courses WHERE course_id = ?");
        $stmt->execute([$courseId]);
        return $stmt->fetchColumn();
    }
}
