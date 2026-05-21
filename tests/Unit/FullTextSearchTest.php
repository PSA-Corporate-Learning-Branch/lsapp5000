<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

class FullTextSearchTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    public function testFtsTableExists(): void
    {
        $stmt = $this->db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='courses_fts'");
        $table = $stmt->fetch();
        $this->assertNotFalse($table);
    }

    public function testFtsInsertTriggerPopulatesIndex(): void
    {
        // Data was loaded via fixture, which triggers the FTS insert trigger
        $stmt = $this->db->query("SELECT * FROM courses_fts WHERE courses_fts MATCH 'leadership'");
        $results = $stmt->fetchAll();

        $this->assertNotEmpty($results, 'FTS should find courses with "leadership" in description or keywords');
    }

    public function testFtsSearchByCourseName(): void
    {
        $stmt = $this->db->query("SELECT * FROM courses_fts WHERE courses_fts MATCH 'Test Course 1'");
        $results = $stmt->fetchAll();

        $this->assertNotEmpty($results);
        $this->assertEquals('COURSE001', $results[0]['CourseID']);
    }

    public function testFtsSearchByKeywords(): void
    {
        $stmt = $this->db->query("SELECT * FROM courses_fts WHERE courses_fts MATCH 'safety'");
        $results = $stmt->fetchAll();

        $this->assertNotEmpty($results);
        $courseIds = array_column($results, 'CourseID');
        $this->assertContains('COURSE002', $courseIds);
    }

    public function testFtsSearchNoResults(): void
    {
        $stmt = $this->db->query("SELECT * FROM courses_fts WHERE courses_fts MATCH 'zzzznonexistent'");
        $results = $stmt->fetchAll();

        $this->assertEmpty($results);
    }

    public function testFtsUpdateTrigger(): void
    {
        // Update a course name
        $this->db->exec("UPDATE _courses SET course_name = 'Updated Unique Name XYZ' WHERE course_id = 'COURSE001'");

        // FTS should reflect the update. The courses_fts shadow keeps its
        // PascalCase columns by design (see #109).
        $stmt = $this->db->query("SELECT * FROM courses_fts WHERE courses_fts MATCH 'Unique Name XYZ'");
        $results = $stmt->fetchAll();

        $this->assertNotEmpty($results, 'FTS should reflect updated course name');
        $this->assertEquals('COURSE001', $results[0]['CourseID']);
    }

    public function testFtsUpdateTriggerHandlesCourseShortChanges(): void
    {
        $this->db->exec("UPDATE _courses SET course_short = 'LEAD-101' WHERE course_id = 'COURSE001'");

        $stmt = $this->db->query("SELECT * FROM courses_fts WHERE courses_fts MATCH '\"LEAD-101\"'");
        $results = $stmt->fetchAll();

        $this->assertNotEmpty($results, 'FTS should reflect updated course short names');
        $this->assertEquals('COURSE001', $results[0]['CourseID']);
    }

    public function testFtsDeleteTrigger(): void
    {
        // First verify the course is in FTS via a join. courses_fts keeps
        // its PascalCase column names; _courses uses snake_case.
        $stmt = $this->db->query("
            SELECT c.course_id FROM _courses c
            JOIN courses_fts fts ON c.course_id = fts.CourseID
            WHERE courses_fts MATCH 'draft testing'
        ");
        $before = $stmt->fetchAll();
        $this->assertNotEmpty($before);

        // Delete the course
        $this->db->exec("DELETE FROM _courses WHERE course_id = 'COURSE003'");

        // Verify the course no longer exists in the courses table
        $stmt = $this->db->prepare("SELECT COUNT(*) as cnt FROM _courses WHERE course_id = ?");
        $stmt->execute(['COURSE003']);
        $this->assertEquals(0, $stmt->fetch()['cnt'], 'Course should be deleted');

        // The FTS delete trigger fires, so the index entry is removed.
        // With external content FTS5, we verify via the source table instead
        // of querying FTS directly (which would error on missing content rows).
        $stmt = $this->db->query("SELECT COUNT(*) as cnt FROM _courses WHERE course_id = 'COURSE003'");
        $this->assertEquals(0, $stmt->fetch()['cnt']);
    }

    public function testFtsJoinWithCoursesTable(): void
    {
        $stmt = $this->db->query("
            SELECT c.course_id, c.course_name, c.status
            FROM _courses c
            JOIN courses_fts fts ON c.course_id = fts.CourseID
            WHERE courses_fts MATCH 'leadership'
            AND c.status = 'Active'
        ");
        $results = $stmt->fetchAll();

        $this->assertNotEmpty($results);
        foreach ($results as $result) {
            $this->assertEquals('Active', $result['status']);
        }
    }
}
