<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDOException;

class CoursesLevelsCheckConstraintTest extends TestCase
{
    public function testCoursesTableHasCheckConstraintOnLevels(): void
    {
        $sql = $this->db->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='_courses'")->fetchColumn();

        $this->assertIsString($sql);
        $this->assertMatchesRegularExpression(
            '/levels\s+TEXT\s+CHECK\s*\(\s*levels\s+IN\s*\(\s*\'All Employees\'\s*,\s*\'Complementary\'\s*,\s*\'Core\'\s*,\s*\'Executive\'\s*,\s*\'Mandatory\'\s*\)\s*\)/i',
            $sql,
            '_courses.levels should have a CHECK constraint limiting it to the 5 valid values'
        );
    }

    /**
     * @dataProvider validLevelsProvider
     */
    public function testValidLevelsValuesAreAccepted(?string $level): void
    {
        $courseId = 'TEST-LEVEL-' . bin2hex(random_bytes(4));
        $stmt = $this->db->prepare("INSERT INTO _courses (course_id, levels, course_name) VALUES (?, ?, ?)");
        $stmt->execute([$courseId, $level, 'Levels check test']);

        $stored = $this->db->query("SELECT levels FROM _courses WHERE course_id = " . $this->db->quote($courseId))->fetchColumn();
        $this->assertSame($level, $stored);

        $this->db->exec("DELETE FROM _courses WHERE course_id = " . $this->db->quote($courseId));
    }

    public static function validLevelsProvider(): array
    {
        return [
            'All Employees' => ['All Employees'],
            'Complementary' => ['Complementary'],
            'Core' => ['Core'],
            'Executive' => ['Executive'],
            'Mandatory' => ['Mandatory'],
            'NULL is allowed' => [null],
        ];
    }

    public function testInvalidLevelsIsRejected(): void
    {
        $stmt = $this->db->prepare("INSERT INTO _courses (course_id, levels, course_name) VALUES (?, ?, ?)");

        $this->expectException(PDOException::class);
        $this->expectExceptionMessageMatches('/CHECK constraint failed/i');

        $stmt->execute(['TEST-LEVEL-BAD', 'Advanced', 'Should be rejected']);
    }
}
