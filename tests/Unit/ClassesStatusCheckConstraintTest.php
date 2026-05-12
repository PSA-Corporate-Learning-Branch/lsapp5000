<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDOException;

class ClassesStatusCheckConstraintTest extends TestCase
{
    public function testClassesTableHasCheckConstraintOnStatus(): void
    {
        $sql = $this->db->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='classes'")->fetchColumn();

        $this->assertIsString($sql);
        $this->assertMatchesRegularExpression(
            '/Status\s+TEXT\s+CHECK\s*\(\s*Status\s+IN\s*\(\s*\'Active\'\s*,\s*\'Inactive\'\s*,\s*\'Closed\'\s*,\s*\'Cancelled\'\s*,\s*\'Deleted\'\s*,\s*\'Pending\'\s*,\s*\'Requested\'\s*,\s*\'Concluded\'\s*\)\s*\)/i',
            $sql,
            'classes.Status should have a CHECK constraint limiting it to the 8 valid values'
        );
    }

    /**
     * @dataProvider validStatusProvider
     */
    public function testValidStatusValuesAreAccepted(?string $status): void
    {
        $classId = 'TEST-STATUS-' . bin2hex(random_bytes(4));
        $stmt = $this->db->prepare("INSERT INTO classes (ClassID, Status) VALUES (?, ?)");
        $stmt->execute([$classId, $status]);

        $stored = $this->db->query("SELECT Status FROM classes WHERE ClassID = " . $this->db->quote($classId))->fetchColumn();
        $this->assertSame($status, $stored);

        $this->db->exec("DELETE FROM classes WHERE ClassID = " . $this->db->quote($classId));
    }

    public static function validStatusProvider(): array
    {
        return [
            'Active' => ['Active'],
            'Inactive' => ['Inactive'],
            'Closed' => ['Closed'],
            'Cancelled' => ['Cancelled'],
            'Deleted' => ['Deleted'],
            'Pending' => ['Pending'],
            'Requested' => ['Requested'],
            'Concluded' => ['Concluded'],
            'NULL is allowed' => [null],
        ];
    }

    public function testInvalidStatusIsRejected(): void
    {
        $stmt = $this->db->prepare("INSERT INTO classes (ClassID, Status) VALUES (?, ?)");

        $this->expectException(PDOException::class);
        $this->expectExceptionMessageMatches('/CHECK constraint failed/i');

        $stmt->execute(['TEST-STATUS-BAD', 'Completed']);
    }
}
