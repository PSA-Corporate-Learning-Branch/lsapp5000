<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Unit tests for parseClassTime() — the canonical normalizer that rescues the
 * messy legacy class/course time strings into 24h "HH:MM".
 *
 * Pure function: no database, so this extends PHPUnit's base TestCase directly.
 * The heuristic for bare (no AM/PM) low hours is grounded in the real data:
 * the only bare low-hour values that exist are afternoons (e.g. "04:30" = 527
 * end-times meaning 16:30, "1:00" starts meaning 13:00), never small-hours AM.
 */
class ParseClassTimeTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../../includes/helpers.php';
    }

    /**
     * @return array<string, array{0: ?string, 1: ?string}>
     */
    public static function timeProvider(): array
    {
        return [
            // Already-clean 24h.
            'padded morning'      => ['09:00', '09:00'],
            'afternoon 24h'       => ['13:30', '13:30'],
            'late 24h'            => ['16:30', '16:30'],
            'noon'                => ['12:00', '12:00'],
            'midnight 24h'        => ['00:00', '00:00'],

            // Unpadded hour.
            'unpadded morning'    => ['9:00', '09:00'],
            'unpadded 8:30'       => ['8:30', '08:30'],

            // Explicit AM/PM, any case / spacing.
            'AM no space'         => ['10:00AM', '10:00'],
            'PM no space'         => ['1:00PM', '13:00'],
            'pm lowercase'        => ['4:00pm', '16:00'],
            'am with space'       => ['8:30 am', '08:30'],
            'PM 3:30'             => ['3:30PM', '15:30'],
            'noon PM'             => ['12:00PM', '12:00'],
            'midnight AM'         => ['12:00AM', '00:00'],
            '11 AM stays'         => ['11:00AM', '11:00'],
            'dotted p.m.'         => ['1:00 p.m.', '13:00'],

            // Bare low hours -> afternoon (the core legacy-data fix).
            'bare 1:00 -> PM'     => ['1:00', '13:00'],
            'bare 01:15 -> PM'    => ['01:15', '13:15'],
            'bare 1:15 -> PM'     => ['1:15', '13:15'],
            'bare 2:30 -> PM'     => ['2:30', '14:30'],
            'bare 3:30 -> PM'     => ['3:30', '15:30'],
            'bare 04:30 -> PM'    => ['04:30', '16:30'],
            'bare 4:15 -> PM'     => ['4:15', '16:15'],
            'bare 6:00 -> PM'     => ['6:00', '18:00'],

            // Boundary: 7+ left as-is (a 7am start is more plausible than 7pm).
            'bare 7:00 stays AM'  => ['7:00', '07:00'],
            'bare 8:00 stays AM'  => ['8:00', '08:00'],

            // Hour-only (no colon) — rescue to top of the hour.
            'hour only 11'        => ['11', '11:00'],
            'hour only 9'         => ['9', '09:00'],
            'hour only 1 -> PM'   => ['1', '13:00'],

            // Seconds tolerated (time embedded in a *_date string).
            'with seconds'        => ['09:00:00', '09:00'],
            'afternoon seconds'   => ['13:00:00', '13:00'],

            // Surrounding whitespace.
            'surrounding spaces'  => ['  09:00  ', '09:00'],

            // Junk -> null (caller treats as "no time" -> all-day).
            'N/A'                 => ['N/A', null],
            'empty'               => ['', null],
            'spaces only'         => ['   ', null],
            'word'                => ['noon', null],
            'TBD'                 => ['TBD', null],
            'hour out of range'   => ['25:00', null],
            'minute out of range' => ['12:60', null],
            'PM with 24h hour'    => ['13:00PM', null],
        ];
    }

    /**
     * @dataProvider timeProvider
     */
    public function testParseClassTime(?string $input, ?string $expected): void
    {
        $this->assertSame($expected, parseClassTime($input));
    }

    public function testNullInputReturnsNull(): void
    {
        $this->assertNull(parseClassTime(null));
    }
}
