<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../sync/includes/enrolment_sync_service.php';

/**
 * Unit coverage for the pure parts of the enrolment sync service (#375):
 * the offering->course join-key derivation and the collapse of the raw
 * status-per-row feed into one record per offering with all buckets.
 */
class EnrolmentSyncServiceTest extends TestCase
{
    /**
     * @dataProvider courseItemCodeCases
     */
    public function testDeriveCourseItemCodeStripsTheOfferingSuffix(string $input, string $expected): void
    {
        $this->assertSame($expected, elmDeriveCourseItemCode($input));
    }

    /**
     * @return array<string, array{0:string, 1:string}>
     */
    public static function courseItemCodeCases(): array
    {
        return [
            'standard offering'      => ['ITEM-2804-4', 'ITEM-2804'],
            'multi-digit offering'   => ['ITEM-141-303', 'ITEM-141'],
            'already course-grain'   => ['ITEM-2804', 'ITEM-2804'],
            'surrounding whitespace' => ['  ITEM-500-1 ', 'ITEM-500'],
            'empty'                  => ['', ''],
        ];
    }

    public function testCollapseCapturesEveryBucketAndKeepsFeedOrder(): void
    {
        // Two offerings, each split across several status rows — plus a blank
        // item code that must be skipped.
        $rows = [
            ['Course A', 'ITEM-10-1', '2026/08/01', '', 'Webinar', 'Teams', 'Active', '5', '30', 'Enrolled', '2', '12', '', '', '', '', 'Victoria'],
            ['Course A', 'ITEM-10-1', '2026/08/01', '', 'Webinar', 'Teams', 'Active', '5', '30', 'Denied', '2', '1', '', '', '', '', 'Victoria'],
            ['Course A', 'ITEM-10-1', '2026/08/01', '', 'Webinar', 'Teams', 'Active', '5', '30', 'In-Progress', '2', '3', '', '', '', '', 'Victoria'],
            ['', '', '', '', '', '', '', '', '', 'Enrolled', '0', '99'],
            ['Course B', 'ITEM-20-2', '2026/09/01', '', 'Classroom', '', 'Active', '0', '40', 'Waived', '0', '4', '', '', '', '', 'Nanaimo'],
        ];

        $offerings = elmCollapseEnrolmentRows($rows);

        $this->assertSame(['ITEM-10-1', 'ITEM-20-2'], array_keys($offerings), 'blank code skipped, feed order kept');

        $a = $offerings['ITEM-10-1'];
        $this->assertSame('ITEM-10', $a['course_item_code']);
        $this->assertSame('Course A', $a['course_name']);
        $this->assertSame('2026/08/01', $a['start_date']);
        $this->assertSame('Victoria', $a['city']);
        $this->assertSame(2, $a['reserved_seats']);
        $this->assertSame(12, $a['enrolled']);
        $this->assertSame(1, $a['denied']);
        $this->assertSame(3, $a['in_progress']);
        $this->assertSame(0, $a['waived']);
        $this->assertCount(3, $a['raw_rows']);

        $b = $offerings['ITEM-20-2'];
        $this->assertSame(4, $b['waived']);
        $this->assertSame(0, $b['enrolled']);
    }
}
