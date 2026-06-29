<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

/**
 * class-bulk-insert.php creates many class dates for one course at once. Its
 * facilitators control is now a single people-multi-picker whose chosen people
 * (Facilitating[] = people.ids) are applied to EVERY class date in the batch. (#108)
 */
class ClassBulkInsertFacilitatorsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    public function testBatchFacilitatorsAppliedToEveryClass(): void
    {
        $response = $this->requestPage(
            'class-bulk-insert.php',
            ['courseid' => 'COURSE001'],
            [
                'csrf_token' => 'bi-csrf',
                'StartDate' => ['2025-11-01', '2025-11-08'],
                'Facilitating' => ['2', '3'], // people.ids applied to all dates
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'bi-csrf']
        );
        $this->assertContains($response['status'], [200, 302, 303]);

        $classes = $this->db->query("
            SELECT class_id FROM classes
            WHERE course_id = 'COURSE001' AND status = 'Requested'
            ORDER BY class_id
        ")->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertCount(2, $classes);

        foreach ($classes as $classId) {
            $stmt = $this->db->prepare("
                SELECT person_id FROM classes_people
                WHERE class_id = ? AND role = 'Facilitator' ORDER BY person_id
            ");
            $stmt->execute([$classId]);
            $ids = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
            $this->assertSame([2, 3], $ids, "class $classId should have both batch facilitators");
        }
    }

    public function testPageRendersBatchMultiPickerNotDatalist(): void
    {
        $response = $this->requestPage(
            'class-bulk-insert.php',
            ['courseid' => 'COURSE001'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002']
        );
        $this->assertContains($response['status'], [200, 302, 303]);
        if ($response['status'] === 200) {
            $this->assertStringContainsString('<people-multi', $response['body']);
            $this->assertStringContainsString('name="Facilitating[]"', $response['body']);
            // The legacy per-row datalist + badge controls are gone.
            $this->assertStringNotContainsString('id="people-list"', $response['body']);
            $this->assertStringNotContainsString('AddFacilitating', $response['body']);
        }
    }
}
