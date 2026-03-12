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
        // Insert enough courses to span multiple pages
        for ($i = 1; $i <= 5; $i++) {
            $this->db->exec("INSERT INTO courses (CourseID, CourseName, Status) VALUES ('PAGE$i', 'Pagination Course $i', 'Active')");
        }

        $perPage = 2;

        // Page 1
        $stmt = $this->db->prepare("SELECT * FROM courses WHERE Status = 'Active' ORDER BY CourseID LIMIT :limit OFFSET :offset");
        $stmt->bindValue(':limit', $perPage, \PDO::PARAM_INT);
        $stmt->bindValue(':offset', 0, \PDO::PARAM_INT);
        $stmt->execute();
        $page1 = $stmt->fetchAll();

        // Page 2
        $stmt = $this->db->prepare("SELECT * FROM courses WHERE Status = 'Active' ORDER BY CourseID LIMIT :limit OFFSET :offset");
        $stmt->bindValue(':limit', $perPage, \PDO::PARAM_INT);
        $stmt->bindValue(':offset', 2, \PDO::PARAM_INT);
        $stmt->execute();
        $page2 = $stmt->fetchAll();

        $this->assertCount(2, $page1);
        $this->assertCount(2, $page2);
        $this->assertNotEquals($page1[0]['CourseID'], $page2[0]['CourseID'], 'Pages should return different courses');
    }

    public function testFilterByKeywords(): void
    {
        // Filter by a keyword that matches only one course
        $keyword = 'leadership';

        $stmt = $this->db->prepare("
            SELECT * FROM courses
            WHERE (Keywords LIKE :keyword OR CourseDescription LIKE :keyword)
            AND Status = 'Active'
        ");
        $stmt->execute(['keyword' => "%$keyword%"]);
        $courses = $stmt->fetchAll();

        $this->assertNotEmpty($courses);
        foreach ($courses as $course) {
            $matchesKeyword = stripos($course['Keywords'] ?? '', $keyword) !== false;
            $matchesDescription = stripos($course['CourseDescription'] ?? '', $keyword) !== false;
            $this->assertTrue($matchesKeyword || $matchesDescription, 'Each result should match the keyword in Keywords or CourseDescription');
        }

        // Filter by a keyword that should not match any active course
        $stmt->execute(['keyword' => '%zzz_nonexistent_keyword%']);
        $noResults = $stmt->fetchAll();
        $this->assertEmpty($noResults, 'Non-matching keyword should return no results');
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
        // CLASS001 is at venue 1, 2025-10-01 to 2025-10-02
        // CLASS003 is at venue 1, 2025-10-01 to 2025-10-03
        // Check for conflicts at venue 1 on 2025-10-01 to 2025-10-02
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

        $this->assertNotEmpty($conflicts, 'Should detect overlapping classes at the same venue');
        $this->assertCount(2, $conflicts, 'Both CLASS001 and CLASS003 overlap at venue 1');
        foreach ($conflicts as $conflict) {
            $this->assertEquals($venueId, $conflict['VenueID']);
        }

        // No conflict at venue 2 on those dates
        $stmt->execute([
            'venue' => 2,
            'start' => '2025-10-01',
            'end' => '2025-10-02'
        ]);
        $noConflicts = $stmt->fetchAll();
        $this->assertEmpty($noConflicts, 'Should not detect conflicts at a different venue');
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
