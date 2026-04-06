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

    public function testCreateCourse(): void
    {
        $courseData = [
            'CourseID' => 'NEW001',
            'CourseName' => 'New Test Course',
            'Status' => 'Active',
            'CourseDescription' => 'Test description'
        ];

        $sql = "INSERT INTO courses (CourseID, CourseName, Status, CourseDescription)
                VALUES (:CourseID, :CourseName, :Status, :CourseDescription)";

        $stmt = $this->db->prepare($sql);
        $result = $stmt->execute($courseData);

        $this->assertTrue($result);

        $stmt = $this->db->query("SELECT * FROM courses WHERE CourseID = 'NEW001'");
        $course = $stmt->fetch();

        $this->assertEquals('New Test Course', $course['CourseName']);
        $this->assertEquals('Active', $course['Status']);
    }

    public function testReadCourse(): void
    {
        $stmt = $this->db->query("SELECT * FROM courses WHERE CourseID = 'COURSE001'");
        $course = $stmt->fetch();

        $this->assertNotFalse($course);
        $this->assertEquals('Test Course 1', $course['CourseName']);
        $this->assertEquals('Active', $course['Status']);
    }

    public function testUpdateCourse(): void
    {
        $sql = "UPDATE courses SET CourseName = :name, Status = :status WHERE CourseID = :id";
        $stmt = $this->db->prepare($sql);
        $result = $stmt->execute([
            'name' => 'Updated Course Name',
            'status' => 'Draft',
            'id' => 'COURSE001'
        ]);

        $this->assertTrue($result);

        $stmt = $this->db->query("SELECT * FROM courses WHERE CourseID = 'COURSE001'");
        $course = $stmt->fetch();

        $this->assertEquals('Updated Course Name', $course['CourseName']);
        $this->assertEquals('Draft', $course['Status']);
    }

    public function testDeleteCourse(): void
    {
        // First delete all references to this course
        $this->db->exec("DELETE FROM classes WHERE CourseID = 'COURSE002'");
        $this->db->exec("DELETE FROM courses_people WHERE CourseID = 'COURSE002'");
        $this->db->exec("DELETE FROM courses_development_partners WHERE course_id = 'COURSE002'");

        $sql = "DELETE FROM courses WHERE CourseID = :id";
        $stmt = $this->db->prepare($sql);
        $result = $stmt->execute(['id' => 'COURSE002']);

        $this->assertTrue($result);

        $stmt = $this->db->query("SELECT * FROM courses WHERE CourseID = 'COURSE002'");
        $course = $stmt->fetch();

        $this->assertFalse($course);
    }

    public function testCourseModelDefaults(): void
    {
        $stmt = $this->db->query("SELECT course_model, revoke_access_on_completion FROM courses WHERE CourseID = 'COURSE001'");
        $course = $stmt->fetch();

        $this->assertEquals('catalog', $course['course_model']);
        $this->assertEquals(0, $course['revoke_access_on_completion']);
    }

    public function testCreateCourseWithDeliveryColumns(): void
    {
        $this->db->prepare("INSERT INTO courses (CourseID, CourseName, course_model, folder_path, revoke_access_on_completion) VALUES (?, ?, ?, ?, ?)")
            ->execute(['LMS001', 'SCORM Course', 'advanced', '/learning/scorm-course', 1]);

        $course = $this->db->query("SELECT * FROM courses WHERE CourseID = 'LMS001'")->fetch();

        $this->assertEquals('advanced', $course['course_model']);
        $this->assertEquals('/learning/scorm-course', $course['folder_path']);
        $this->assertEquals(1, $course['revoke_access_on_completion']);
    }

    public function testCourseModelCheckConstraint(): void
    {
        $this->expectException(\PDOException::class);
        $this->db->exec("INSERT INTO courses (CourseID, CourseName, course_model) VALUES ('BAD001', 'Bad', 'invalid')");
    }

    public function testCourseModelAllValidValues(): void
    {
        foreach (['catalog', 'simple', 'advanced', 'cohort'] as $i => $model) {
            $this->db->prepare("INSERT INTO courses (CourseID, CourseName, course_model) VALUES (?, ?, ?)")
                ->execute(["MODEL{$i}", "Model Test {$model}", $model]);
        }

        $count = (int) $this->db->query("SELECT COUNT(*) FROM courses WHERE CourseID LIKE 'MODEL%'")->fetchColumn();
        $this->assertEquals(4, $count);
    }

    public function testCreateClass(): void
    {
        $classData = [
            'ClassID' => 'TEST_CLASS_001',
            'CourseID' => 'COURSE001',
            'StartDate' => '2025-12-01',
            'EndDate' => '2025-12-02',
            'VenueID' => 1
        ];

        $sql = "INSERT INTO classes (ClassID, CourseID, StartDate, EndDate, VenueID)
                VALUES (:ClassID, :CourseID, :StartDate, :EndDate, :VenueID)";

        $stmt = $this->db->prepare($sql);
        $result = $stmt->execute($classData);

        $this->assertTrue($result);

        $stmt = $this->db->query("SELECT * FROM classes WHERE ClassID = 'TEST_CLASS_001'");
        $class = $stmt->fetch();

        $this->assertEquals('2025-12-01', $class['StartDate']);
        $this->assertEquals('COURSE001', $class['CourseID']);
    }

    public function testForeignKeyConstraint(): void
    {
        $sql = "INSERT INTO classes (CourseID, StartDate, VenueID)
                VALUES ('NONEXISTENT', '2025-12-01', 1)";

        $this->expectException(\PDOException::class);
        $this->db->exec($sql);
    }

    public function testTransactionRollback(): void
    {
        $this->db->beginTransaction();

        try {
            $this->db->exec("INSERT INTO courses (CourseID, CourseName) VALUES ('TRANS001', 'Transaction Test')");
            $this->db->exec("INSERT INTO classes (CourseID, VenueID) VALUES ('NONEXISTENT', 1)");
            $this->db->commit();
        } catch (\PDOException $e) {
            $this->db->rollBack();
        }

        $stmt = $this->db->query("SELECT * FROM courses WHERE CourseID = 'TRANS001'");
        $course = $stmt->fetch();

        $this->assertFalse($course, "Transaction should have been rolled back");
    }

    public function testBulkInsert(): void
    {
        $courses = [
            ['BULK001', 'Bulk Course 1', 'Active'],
            ['BULK002', 'Bulk Course 2', 'Draft'],
            ['BULK003', 'Bulk Course 3', 'Active']
        ];

        $sql = "INSERT INTO courses (CourseID, CourseName, Status) VALUES (?, ?, ?)";
        $stmt = $this->db->prepare($sql);

        foreach ($courses as $course) {
            $stmt->execute($course);
        }

        $stmt = $this->db->query("SELECT COUNT(*) as count FROM courses WHERE CourseID LIKE 'BULK%'");
        $result = $stmt->fetch();

        $this->assertEquals(3, $result['count']);
    }

    public function testSearchCourses(): void
    {
        $sql = "SELECT * FROM courses WHERE CourseName LIKE :search";
        $stmt = $this->db->prepare($sql);
        $stmt->execute(['search' => '%Test%']);
        $courses = $stmt->fetchAll();

        $this->assertGreaterThanOrEqual(2, count($courses));
    }

    public function testJoinQuery(): void
    {
        $sql = "SELECT c.*, co.CourseName, v.VenueName
                FROM classes c
                JOIN courses co ON c.CourseID = co.CourseID
                JOIN venues v ON c.VenueID = v.VenueID";

        $stmt = $this->db->query($sql);
        $results = $stmt->fetchAll();

        $this->assertNotEmpty($results);
        $this->assertArrayHasKey('CourseName', $results[0]);
        $this->assertArrayHasKey('VenueName', $results[0]);
    }
}
