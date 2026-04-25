<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

class OpenAccessTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->setOpenAccessCode('testcode99');
    }

    public function testOpenAccessPageRejectsInvalidCode(): void
    {
        $response = $this->requestPage(
            'openaccess/index.php',
            ['course' => 'test-course-1', 'accesscode' => 'wrong-code'],
            [],
            ['REMOTE_USER' => '']
        );

        $this->assertSame(403, $response['status']);
        $this->assertStringContainsString('Access Denied', $response['body']);
        $this->assertStringContainsString('do not have access', $response['body']);
    }

    public function testOpenAccessPageRequiresCourseSlug(): void
    {
        $response = $this->requestPage(
            'openaccess/index.php',
            ['accesscode' => 'testcode99'],
            [],
            ['REMOTE_USER' => '']
        );

        $this->assertSame(400, $response['status']);
        $this->assertStringContainsString('Missing Course', $response['body']);
        $this->assertStringContainsString('No course specified.', $response['body']);
    }

    public function testOpenAccessPageRendersOptedInCourseDetailsAndPrework(): void
    {
        $this->db->exec("
            UPDATE courses
            SET OpenAccessOptin = 'Yes',
                CourseShort = 'Test Course 1',
                CourseDescription = 'External-friendly description',
                PreWork = 'https://example.com/prework'
            WHERE CourseID = 'COURSE001'
        ");

        $response = $this->requestPage(
            'openaccess/index.php',
            ['course' => 'test-course-1', 'accesscode' => 'testcode99'],
            [],
            ['REMOTE_USER' => '']
        );

        $this->assertSame(200, $response['status']);
        $this->assertStringContainsString('Test Course 1', $response['body']);
        $this->assertStringContainsString('External-friendly description', $response['body']);
        $this->assertStringContainsString('https://example.com/prework', $response['body']);
        $this->assertStringContainsString('Pre-work Link', $response['body']);
    }

    public function testOpenAccessPageExcludesNonOptedCourse(): void
    {
        $this->db->exec("
            UPDATE courses
            SET OpenAccessOptin = 'No',
                CourseShort = 'Test Course 1'
            WHERE CourseID = 'COURSE001'
        ");

        $response = $this->requestPage(
            'openaccess/index.php',
            ['course' => 'test-course-1', 'accesscode' => 'testcode99'],
            [],
            ['REMOTE_USER' => '']
        );

        $this->assertSame(404, $response['status']);
        $this->assertStringContainsString('Course Not Found', $response['body']);
    }

    public function testOpenAccessPageShowsOnlyFutureActiveClassesAndTodayJoinLinks(): void
    {
        $today = date('Y-m-d');
        $future = date('Y-m-d', strtotime('+7 days'));
        $past = date('Y-m-d', strtotime('-7 days'));

        $this->db->exec("
            UPDATE courses
            SET OpenAccessOptin = 'Yes',
                CourseShort = 'Test Course 1'
            WHERE CourseID = 'COURSE001'
        ");

        $this->db->exec("
            INSERT INTO classes (
                ClassID, CourseID, Status, StartDate, StartTime, EndTime, Enrolled, MaxEnroll, WebinarLink, DeliveryMethod
            ) VALUES
                ('OA-TODAY', 'COURSE001', 'Active', '$today', '9:00 AM', '10:00 AM', 5, 20, 'https://teams.microsoft.com/l/meetup-join/today', 'Webinar'),
                ('OA-FUTURE', 'COURSE001', 'Active', '$future', '1:00 PM', '2:00 PM', 10, 20, 'https://teams.microsoft.com/l/meetup-join/future', 'Webinar'),
                ('OA-PAST', 'COURSE001', 'Active', '$past', '3:00 PM', '4:00 PM', 15, 20, 'https://teams.microsoft.com/l/meetup-join/past', 'Webinar'),
                ('OA-CANCELLED', 'COURSE001', 'Cancelled', '$future', '3:00 PM', '4:00 PM', 0, 20, 'https://teams.microsoft.com/l/meetup-join/cancelled', 'Webinar')
        ");

        $response = $this->requestPage(
            'openaccess/index.php',
            ['course' => 'test-course-1', 'accesscode' => 'testcode99'],
            [],
            ['REMOTE_USER' => '']
        );

        $this->assertSame(200, $response['status']);
        $this->assertStringContainsString('https://teams.microsoft.com/l/meetup-join/today', $response['body']);
        $this->assertStringContainsString('Available on the day', $response['body']);
        $this->assertStringNotContainsString('https://teams.microsoft.com/l/meetup-join/past', $response['body']);
        $this->assertStringNotContainsString('https://teams.microsoft.com/l/meetup-join/cancelled', $response['body']);
    }

    private function setOpenAccessCode(string $code): void
    {
        $stmt = $this->db->prepare("
            INSERT INTO app_settings (key, value)
            VALUES ('open_access_code', ?)
            ON CONFLICT(key) DO UPDATE SET value = excluded.value
        ");
        $stmt->execute([$code]);
    }
}
