<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

require_once __DIR__ . '/../../includes/class_calendar.php';

class ClassCalendarTest extends TestCase
{
    public function testClassEffectiveEndDateFallsBackToStartDate(): void
    {
        $this->assertSame('2026-04-28', classEffectiveEndDate('2026-04-28', ''));
    }

    public function testClassOverlapsDateRangeUsesEndDate(): void
    {
        $this->assertTrue(classOverlapsDateRange('2026-04-28', '2026-04-29', '2026-04-29', '2026-04-29'));
        $this->assertFalse(classOverlapsDateRange('2026-04-28', '2026-04-29', '2026-04-30', '2026-04-30'));
    }

    public function testClassDatesWithinRangeExpandsEachDay(): void
    {
        $this->assertSame(
            ['2026-04-28', '2026-04-29'],
            classDatesWithinRange('2026-04-28', '2026-04-29', '2026-04-28', '2026-04-30')
        );
    }

    public function testFormatClassDateRangeShowsSpan(): void
    {
        // Same-year range shows no year suffix. Compute the expected weekday
        // labels for the current year so the assertion is year-agnostic.
        $year = (int)date('Y');
        $start = "$year-04-28";
        $end = "$year-04-29";
        $this->assertSame(
            date('D M j', strtotime($start)) . ' - ' . date('D M j', strtotime($end)),
            formatClassDateRange($start, $end)
        );
    }

    public function testFormatClassDateRangeOmitsYearForCurrentYear(): void
    {
        $year = (int)date('Y');
        $single = formatClassDateRange("$year-06-15", "$year-06-15");
        $this->assertSame(date('D M j', strtotime("$year-06-15")), $single);
        $this->assertStringNotContainsString("'", $single);
    }

    public function testFormatClassDateRangeAppendsTwoDigitYearForOtherYears(): void
    {
        $year = (int)date('Y');
        $other = $year + 2;
        $yy = substr((string)$other, -2);

        // Single day gets the two-digit year suffix (e.g. "Mon Jun 15 '27").
        $single = formatClassDateRange("$other-06-15", "$other-06-15");
        $this->assertSame(date('D M j', strtotime("$other-06-15")) . " '$yy", $single);

        // A same-year span shows the year once, at the end.
        $spanStart = "$other-04-28";
        $spanEnd = "$other-04-29";
        $this->assertSame(
            date('D M j', strtotime($spanStart)) . ' - ' . date('D M j', strtotime($spanEnd)) . " '$yy",
            formatClassDateRange($spanStart, $spanEnd)
        );
    }

    public function testFormatClassDateRangeAcrossYearBoundaryShowsBothYears(): void
    {
        $year = (int)date('Y');
        $start = ($year + 1) . '-12-31';
        $end = ($year + 2) . '-01-01';
        $result = formatClassDateRange($start, $end);
        $this->assertStringContainsString("'" . substr((string)($year + 1), -2), $result);
        $this->assertStringContainsString("'" . substr((string)($year + 2), -2), $result);
    }
}
