<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDOException;

class ClassesStatusCheckConstraintTest extends TestCase
{
    public function testClassesTableHasCheckConstraintOnStatus(): void
    {
        // Phase E.2 — storage table is `_classes`; `classes` is a view.
        $sql = $this->db->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='_classes'")->fetchColumn();

        $this->assertIsString($sql);
        $this->assertMatchesRegularExpression(
            '/status\s+TEXT\s+CHECK\s*\(\s*status\s+IN\s*\(\s*\'Active\'\s*,\s*\'Inactive\'\s*,\s*\'Closed\'\s*,\s*\'Cancelled\'\s*,\s*\'Deleted\'\s*,\s*\'Pending\'\s*,\s*\'Requested\'\s*,\s*\'Concluded\'\s*\)\s*\)/i',
            $sql,
            '_classes.status should have a CHECK constraint limiting it to the 8 valid values'
        );
    }

    /**
     * @dataProvider validStatusProvider
     */
    public function testValidStatusValuesAreAccepted(?string $status): void
    {
        $classId = 'TEST-STATUS-' . bin2hex(random_bytes(4));
        $stmt = $this->db->prepare("INSERT INTO _classes (class_id, status) VALUES (?, ?)");
        $stmt->execute([$classId, $status]);

        $stored = $this->db->query("SELECT status FROM _classes WHERE class_id = " . $this->db->quote($classId))->fetchColumn();
        $this->assertSame($status, $stored);

        $this->db->exec("DELETE FROM _classes WHERE class_id = " . $this->db->quote($classId));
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
        $stmt = $this->db->prepare("INSERT INTO _classes (class_id, status) VALUES (?, ?)");

        $this->expectException(PDOException::class);
        $this->expectExceptionMessageMatches('/CHECK constraint failed/i');

        $stmt->execute(['TEST-STATUS-BAD', 'Completed']);
    }
}
