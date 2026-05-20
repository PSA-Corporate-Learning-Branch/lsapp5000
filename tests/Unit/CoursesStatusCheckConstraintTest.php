<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;
use PDOException;

class CoursesStatusCheckConstraintTest extends TestCase
{
    public function testCoursesTableHasCheckConstraintOnStatus(): void
    {
        $sql = $this->db->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='_courses'")->fetchColumn();

        $this->assertIsString($sql);
        $this->assertMatchesRegularExpression(
            '/status\s+TEXT\s+CHECK\s*\(\s*status\s+IN\s*\(\s*\'Active\'\s*,\s*\'Inactive\'\s*,\s*\'Draft\'\s*,\s*\'Requested\'\s*\)\s*\)/i',
            $sql,
            '_courses.status should have a CHECK constraint limiting it to Active/Inactive/Draft/Requested'
        );
    }

    /**
     * @dataProvider validStatusProvider
     */
    public function testValidStatusValuesAreAccepted(?string $status): void
    {
        $courseId = 'TEST-STATUS-' . bin2hex(random_bytes(4));
        $stmt = $this->db->prepare("INSERT INTO courses (CourseID, Status, CourseName) VALUES (?, ?, ?)");
        $stmt->execute([$courseId, $status, 'Status check test']);

        $stored = $this->db->query("SELECT Status FROM courses WHERE CourseID = " . $this->db->quote($courseId))->fetchColumn();
        $this->assertSame($status, $stored);

        $this->db->exec("DELETE FROM courses WHERE CourseID = " . $this->db->quote($courseId));
    }

    public static function validStatusProvider(): array
    {
        return [
            'Active' => ['Active'],
            'Inactive' => ['Inactive'],
            'Draft' => ['Draft'],
            'Requested' => ['Requested'],
            'NULL is allowed' => [null],
        ];
    }

    public function testInvalidStatusIsRejected(): void
    {
        $stmt = $this->db->prepare("INSERT INTO courses (CourseID, Status, CourseName) VALUES (?, ?, ?)");

        $this->expectException(PDOException::class);
        $this->expectExceptionMessageMatches('/CHECK constraint failed/i');

        $stmt->execute(['TEST-STATUS-BAD', 'Pending', 'Should be rejected']);
    }
}
