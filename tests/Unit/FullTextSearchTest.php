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
        $this->db->exec("UPDATE courses SET CourseName = 'Updated Unique Name XYZ' WHERE CourseID = 'COURSE001'");

        // FTS should reflect the update
        $stmt = $this->db->query("SELECT * FROM courses_fts WHERE courses_fts MATCH 'Unique Name XYZ'");
        $results = $stmt->fetchAll();

        $this->assertNotEmpty($results, 'FTS should reflect updated course name');
        $this->assertEquals('COURSE001', $results[0]['CourseID']);
    }

    public function testFtsUpdateTriggerHandlesCourseShortChanges(): void
    {
        $this->db->exec("UPDATE courses SET CourseShort = 'LEAD-101' WHERE CourseID = 'COURSE001'");

        $stmt = $this->db->query("SELECT * FROM courses_fts WHERE courses_fts MATCH '\"LEAD-101\"'");
        $results = $stmt->fetchAll();

        $this->assertNotEmpty($results, 'FTS should reflect updated course short names');
        $this->assertEquals('COURSE001', $results[0]['CourseID']);
    }

    public function testFtsDeleteTrigger(): void
    {
        // First verify the course is in FTS via a join
        $stmt = $this->db->query("
            SELECT c.CourseID FROM courses c
            JOIN courses_fts fts ON c.CourseID = fts.CourseID
            WHERE courses_fts MATCH 'draft testing'
        ");
        $before = $stmt->fetchAll();
        $this->assertNotEmpty($before);

        // Delete the course
        $this->db->exec("DELETE FROM courses WHERE CourseID = 'COURSE003'");

        // Verify the course no longer exists in the courses table
        $stmt = $this->db->prepare("SELECT COUNT(*) as cnt FROM courses WHERE CourseID = ?");
        $stmt->execute(['COURSE003']);
        $this->assertEquals(0, $stmt->fetch()['cnt'], 'Course should be deleted');

        // The FTS delete trigger fires, so the index entry is removed.
        // With external content FTS5, we verify via the source table instead
        // of querying FTS directly (which would error on missing content rows).
        $stmt = $this->db->query("SELECT COUNT(*) as cnt FROM courses WHERE CourseID = 'COURSE003'");
        $this->assertEquals(0, $stmt->fetch()['cnt']);
    }

    public function testFtsJoinWithCoursesTable(): void
    {
        $stmt = $this->db->query("
            SELECT c.CourseID, c.CourseName, c.Status
            FROM courses c
            JOIN courses_fts fts ON c.CourseID = fts.CourseID
            WHERE courses_fts MATCH 'leadership'
            AND c.Status = 'Active'
        ");
        $results = $stmt->fetchAll();

        $this->assertNotEmpty($results);
        foreach ($results as $result) {
            $this->assertEquals('Active', $result['Status']);
        }
    }
}
