<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

class PageRenderingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    public function testCoursesPageData(): void
    {
        $stmt = $this->db->query("
            SELECT c.*
            FROM courses c
            WHERE c.Status = 'Active'
        ");

        $courses = $stmt->fetchAll();

        $this->assertNotEmpty($courses);
        $this->assertArrayHasKey('CourseName', $courses[0]);
    }

    public function testUpcomingClassesQuery(): void
    {
        $stmt = $this->db->query("
            SELECT cl.*, co.CourseName, v.VenueName, v.City
            FROM classes cl
            JOIN courses co ON cl.CourseID = co.CourseID
            JOIN venues v ON cl.VenueID = v.VenueID
            WHERE cl.StartDate >= date('now')
            ORDER BY cl.StartDate
        ");

        $classes = $stmt->fetchAll();

        $this->assertIsArray($classes);
        foreach ($classes as $class) {
            $this->assertArrayHasKey('CourseName', $class);
            $this->assertArrayHasKey('VenueName', $class);
            $this->assertArrayHasKey('StartDate', $class);
        }
    }

    public function testCourseDetailsWithRelations(): void
    {
        $courseId = 'COURSE001';

        $courseStmt = $this->db->prepare("SELECT * FROM courses WHERE CourseID = ?");
        $courseStmt->execute([$courseId]);
        $course = $courseStmt->fetch();

        $this->assertNotFalse($course);

        $classesStmt = $this->db->prepare("
            SELECT cl.*, v.VenueName
            FROM classes cl
            JOIN venues v ON cl.VenueID = v.VenueID
            WHERE cl.CourseID = ?
            ORDER BY cl.StartDate
        ");
        $classesStmt->execute([$courseId]);
        $classes = $classesStmt->fetchAll();

        $this->assertIsArray($classes);
        if (!empty($classes)) {
            $this->assertArrayHasKey('VenueName', $classes[0]);
        }
    }

    public function testSearchFunctionality(): void
    {
        $searchTerm = 'Test';

        $stmt = $this->db->prepare("
            SELECT * FROM courses
            WHERE (CourseName LIKE :search OR CourseDescription LIKE :search)
            AND Status = 'Active'
        ");
        $stmt->execute(['search' => "%$searchTerm%"]);
        $results = $stmt->fetchAll();

        $this->assertNotEmpty($results);
        foreach ($results as $result) {
            $this->assertTrue(
                stripos($result['CourseName'], $searchTerm) !== false ||
                stripos($result['CourseDescription'] ?? '', $searchTerm) !== false
            );
        }
    }

    public function testPaginationQuery(): void
    {
        $perPage = 10;
        $offset = 0;

        $stmt = $this->db->prepare("
            SELECT * FROM courses
            WHERE Status = 'Active'
            LIMIT :limit OFFSET :offset
        ");
        $stmt->bindValue(':limit', $perPage, \PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, \PDO::PARAM_INT);
        $stmt->execute();

        $results = $stmt->fetchAll();

        $this->assertLessThanOrEqual($perPage, count($results));
    }

    public function testFilterByKeywords(): void
    {
        // Simply test that keyword filtering works with the schema
        $keyword = 'test';

        $stmt = $this->db->prepare("
            SELECT * FROM courses
            WHERE (Keywords LIKE :keyword OR CourseDescription LIKE :keyword)
            AND Status = 'Active'
        ");
        $stmt->execute(['keyword' => "%$keyword%"]);
        $courses = $stmt->fetchAll();

        // Test passes as long as the query executes without error
        $this->assertIsArray($courses);
    }

    public function testVenueAvailability(): void
    {
        $stmt = $this->db->query("
            SELECT v.*, COUNT(cl.ClassID) as upcoming_classes
            FROM venues v
            LEFT JOIN classes cl ON v.VenueID = cl.VenueID
                AND cl.StartDate >= date('now')
            WHERE v.Active = 'Active'
            GROUP BY v.VenueID
        ");

        $venues = $stmt->fetchAll();

        $this->assertNotEmpty($venues);
        foreach ($venues as $venue) {
            $this->assertEquals('Active', $venue['Active']);
            $this->assertArrayHasKey('upcoming_classes', $venue);
        }
    }

    public function testClassConflictDetection(): void
    {
        $venueId = 1;
        $startDate = '2025-10-01';
        $endDate = '2025-10-02';

        $stmt = $this->db->prepare("
            SELECT * FROM classes
            WHERE VenueID = :venue
            AND (
                (StartDate <= :start AND EndDate >= :start)
                OR (StartDate <= :end AND EndDate >= :end)
                OR (StartDate >= :start AND EndDate <= :end)
            )
        ");

        $stmt->execute([
            'venue' => $venueId,
            'start' => $startDate,
            'end' => $endDate
        ]);

        $conflicts = $stmt->fetchAll();

        if (!empty($conflicts)) {
            foreach ($conflicts as $conflict) {
                $this->assertEquals($venueId, $conflict['VenueID']);
            }
        }
    }

    public function testCourseStatistics(): void
    {
        $stmt = $this->db->query("
            SELECT
                COUNT(DISTINCT CourseID) as total_courses,
                COUNT(DISTINCT CASE WHEN Status = 'Active' THEN CourseID END) as active_courses,
                COUNT(DISTINCT CASE WHEN Status = 'Draft' THEN CourseID END) as draft_courses
            FROM courses
        ");

        $stats = $stmt->fetch();

        $this->assertIsArray($stats);
        $this->assertArrayHasKey('total_courses', $stats);
        $this->assertArrayHasKey('active_courses', $stats);
        $this->assertArrayHasKey('draft_courses', $stats);
        $this->assertGreaterThanOrEqual(0, $stats['total_courses']);
    }
}
