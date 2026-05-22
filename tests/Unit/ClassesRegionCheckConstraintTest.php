<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDOException;

class ClassesRegionCheckConstraintTest extends TestCase
{
    public function testClassesTableHasCheckConstraintOnRegion(): void
    {
        // Phase E.2 — storage table is `_classes`; `classes` is a view.
        $sql = $this->db->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='_classes'")->fetchColumn();

        $this->assertIsString($sql);
        $this->assertMatchesRegularExpression(
            '/region\s+TEXT\s+CHECK\s*\(\s*region\s+IN\s*\(\s*\'LM\'\s*,\s*\'NBC\'\s*,\s*\'SBC\'\s*,\s*\'VI\'\s*\)\s*\)/i',
            $sql,
            '_classes.region should have a CHECK constraint limiting it to LM/NBC/SBC/VI'
        );
    }

    /**
     * @dataProvider validRegionProvider
     */
    public function testValidRegionValuesAreAccepted(?string $region): void
    {
        $classId = 'TEST-REGION-' . bin2hex(random_bytes(4));
        $stmt = $this->db->prepare("INSERT INTO _classes (class_id, region) VALUES (?, ?)");
        $stmt->execute([$classId, $region]);

        $stored = $this->db->query("SELECT region FROM _classes WHERE class_id = " . $this->db->quote($classId))->fetchColumn();
        $this->assertSame($region, $stored);

        $this->db->exec("DELETE FROM _classes WHERE class_id = " . $this->db->quote($classId));
    }

    public static function validRegionProvider(): array
    {
        return [
            'LM' => ['LM'],
            'NBC' => ['NBC'],
            'SBC' => ['SBC'],
            'VI' => ['VI'],
            'NULL is allowed' => [null],
        ];
    }

    public function testInvalidRegionIsRejected(): void
    {
        $stmt = $this->db->prepare("INSERT INTO _classes (class_id, region) VALUES (?, ?)");

        $this->expectException(PDOException::class);
        $this->expectExceptionMessageMatches('/CHECK constraint failed/i');

        $stmt->execute(['TEST-REGION-BAD', 'CBC']);
    }
}
