<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

/**
 * class-bulk-insert.php creates many class dates for one course at once, each with
 * its OWN facilitators. Each date row carries a flat RowKey[] tag (order-aligned
 * with StartDate[]) and its facilitators under Facilitating[rowKey][] = people.ids,
 * so a removed middle row never shifts facilitators onto the wrong class. (#108)
 */
class ClassBulkInsertFacilitatorsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    public function testPerClassFacilitatorsStoredAndAligned(): void
    {
        // Keys 1 and 3 (no 2) simulate a middle date row having been removed in the
        // UI: RowKey[] stays order-aligned with StartDate[], so each date maps to
        // its own facilitators even though the keys are non-sequential.
        $response = $this->requestPage(
            'class-bulk-insert.php',
            ['courseid' => 'COURSE001'],
            [
                'csrf_token' => 'bi-csrf',
                'StartDate' => ['2025-11-01', '2025-11-08'],
                'RowKey' => ['1', '3'],
                'Facilitating' => [
                    '1' => ['2'], // first date  -> Test User 2
                    '3' => ['3'], // second date -> Test User 3
                ],
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'bi-csrf']
        );
        $this->assertContains($response['status'], [200, 302, 303]);

        $byDate = [];
        $rows = $this->db->query("
            SELECT cl.start_date, cp.person_id
            FROM classes cl
            JOIN classes_people cp ON cp.class_id = cl.class_id AND cp.role = 'Facilitator'
            WHERE cl.course_id = 'COURSE001' AND cl.status = 'Requested'
            ORDER BY cl.start_date, cp.person_id
        ")->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $byDate[$r['start_date']][] = (int) $r['person_id'];
        }

        $this->assertSame([2], $byDate['2025-11-01'] ?? null, 'first date keeps its own facilitator');
        $this->assertSame([3], $byDate['2025-11-08'] ?? null, 'second date keeps its own facilitator');
    }

    public function testMultipleFacilitatorsPerDate(): void
    {
        $this->requestPage(
            'class-bulk-insert.php',
            ['courseid' => 'COURSE001'],
            [
                'csrf_token' => 'bi-csrf',
                'StartDate' => ['2025-12-01'],
                'RowKey' => ['1'],
                'Facilitating' => ['1' => ['2', '3']],
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'bi-csrf']
        );

        $ids = $this->db->query("
            SELECT cp.person_id
            FROM classes cl
            JOIN classes_people cp ON cp.class_id = cl.class_id AND cp.role = 'Facilitator'
            WHERE cl.course_id = 'COURSE001' AND cl.start_date = '2025-12-01'
            ORDER BY cp.person_id
        ")->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame([2, 3], array_map('intval', $ids));
    }

    public function testDedicatedFlagIsKeyedByRowNotPosition(): void
    {
        // Only the MIDDLE row is Dedicated. RowKeys deliberately differ from the
        // positional indices (0,1,2) so a positional read can't pass by luck.
        // (#108 review: Dedicated[] was a bare checkbox array — unchecked rows are
        // omitted from the POST, so a positional read mis-flagged the wrong class.)
        $this->requestPage(
            'class-bulk-insert.php',
            ['courseid' => 'COURSE001'],
            [
                'csrf_token' => 'bi-csrf',
                'StartDate' => ['2025-11-01', '2025-11-08', '2025-11-15'],
                'RowKey' => ['10', '20', '30'],
                'Dedicated' => ['20' => 'Dedicated'], // only the middle row, keyed
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'bi-csrf']
        );

        $byDate = [];
        $rows = $this->db->query("
            SELECT start_date, dedicated
            FROM classes
            WHERE course_id = 'COURSE001' AND status = 'Requested'
        ")->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $byDate[$r['start_date']] = $r['dedicated'];
        }

        $this->assertSame('Dedicated', $byDate['2025-11-08'] ?? null, 'the checked middle row is Dedicated');
        $this->assertSame('ELM', $byDate['2025-11-01'] ?? null, 'unchecked first row is ELM');
        $this->assertSame('ELM', $byDate['2025-11-15'] ?? null, 'unchecked last row is ELM');
    }

    public function testPageRendersPerRowPickersNotDatalist(): void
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
            $this->assertStringContainsString('name="Facilitating[1][]"', $response['body']);
            $this->assertStringContainsString('name="RowKey[]"', $response['body']);
            // The clone source is a pristine template with the __ROW__ placeholder.
            $this->assertStringContainsString('id="classdate-template"', $response['body']);
            $this->assertStringContainsString('Facilitating[__ROW__]', $response['body']);
            // The legacy per-row datalist + badge controls are gone.
            $this->assertStringNotContainsString('id="people-list"', $response['body']);
            $this->assertStringNotContainsString('AddFacilitating', $response['body']);
        }
    }
}
