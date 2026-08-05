<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

/**
 * class-bulk-insert.php creates many class dates for one course at once, each with
 * its OWN facilitators. Each date row carries a flat RowKey[] tag (order-aligned
 * with StartDate[]) and its facilitators under Facilitating[rowKey][] = people.ids,
 * so a removed middle row never shifts facilitators onto the wrong class. (#108)
 *
 * Submitting is now two-phase: an `action=review` POST validates and stashes a
 * session draft, then an `action=commit` POST inserts. These tests drive both
 * phases, threading the session the review phase returns into the commit phase.
 */
class ClassBulkInsertFacilitatorsTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    /**
     * Run the review→commit flow and return the commit response. $post carries the
     * row fields (StartDate[], RowKey[], Facilitating, Dedicated, …).
     */
    private function submitBulk(array $post, string $remoteUser = 'IDIR\\TEST002'): array
    {
        $reviewPost = array_merge($post, ['csrf_token' => 'bi-csrf', 'action' => 'review']);
        $review = $this->requestPage(
            'class-bulk-insert.php',
            ['courseid' => 'COURSE001'],
            $reviewPost,
            ['REMOTE_USER' => $remoteUser],
            ['csrf_token' => 'bi-csrf']
        );
        $session = $review['session'] ?? [];
        $this->assertArrayHasKey('bulk_insert_draft', $session, 'review should stash a draft when validation passes');
        $nonce = $session['bulk_insert_draft']['nonce'] ?? '';

        return $this->requestPage(
            'class-bulk-insert.php',
            ['courseid' => 'COURSE001'],
            ['csrf_token' => 'bi-csrf', 'action' => 'commit', 'draft_nonce' => $nonce],
            ['REMOTE_USER' => $remoteUser],
            $session
        );
    }

    public function testPerClassFacilitatorsStoredAndAligned(): void
    {
        $d1 = date('Y-m-d', strtotime('+30 days'));
        $d2 = date('Y-m-d', strtotime('+37 days'));

        // Keys 1 and 3 (no 2) simulate a middle date row having been removed in the
        // UI: RowKey[] stays order-aligned with StartDate[].
        $this->submitBulk([
            'StartDate' => [$d1, $d2],
            'RowKey' => ['1', '3'],
            'Facilitating' => [
                '1' => ['2'], // first date  -> Test User 2
                '3' => ['3'], // second date -> Test User 3
            ],
        ]);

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

        $this->assertSame([2], $byDate[$d1] ?? null, 'first date keeps its own facilitator');
        $this->assertSame([3], $byDate[$d2] ?? null, 'second date keeps its own facilitator');
    }

    public function testMultipleFacilitatorsPerDate(): void
    {
        $d1 = date('Y-m-d', strtotime('+40 days'));
        $this->submitBulk([
            'StartDate' => [$d1],
            'RowKey' => ['1'],
            'Facilitating' => ['1' => ['2', '3']],
        ]);

        $ids = $this->db->query("
            SELECT cp.person_id
            FROM classes cl
            JOIN classes_people cp ON cp.class_id = cl.class_id AND cp.role = 'Facilitator'
            WHERE cl.course_id = 'COURSE001' AND cl.start_date = '$d1'
            ORDER BY cp.person_id
        ")->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame([2, 3], array_map('intval', $ids));
    }

    public function testDedicatedFlagIsKeyedByRowNotPosition(): void
    {
        $d1 = date('Y-m-d', strtotime('+30 days'));
        $d2 = date('Y-m-d', strtotime('+37 days'));
        $d3 = date('Y-m-d', strtotime('+44 days'));

        // Only the MIDDLE row is Dedicated. RowKeys deliberately differ from the
        // positional indices so a positional read can't pass by luck. (#108 review)
        $this->submitBulk([
            'StartDate' => [$d1, $d2, $d3],
            'RowKey' => ['10', '20', '30'],
            'Dedicated' => ['20' => 'Dedicated'], // only the middle row, keyed
        ]);

        $byDate = [];
        $rows = $this->db->query("
            SELECT start_date, dedicated
            FROM classes
            WHERE course_id = 'COURSE001' AND status = 'Requested'
        ")->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $byDate[$r['start_date']] = $r['dedicated'];
        }

        $this->assertSame('Dedicated', $byDate[$d2] ?? null, 'the checked middle row is Dedicated');
        $this->assertSame('ELM', $byDate[$d1] ?? null, 'unchecked first row is ELM');
        $this->assertSame('ELM', $byDate[$d3] ?? null, 'unchecked last row is ELM');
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
            // The two-phase submit posts action=review, not a direct insert.
            $this->assertStringContainsString('name="action" value="review"', $response['body']);
            // The legacy per-row datalist + badge controls are gone.
            $this->assertStringNotContainsString('id="people-list"', $response['body']);
            $this->assertStringNotContainsString('AddFacilitating', $response['body']);
        }
    }
}
