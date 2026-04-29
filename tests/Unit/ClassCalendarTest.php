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
        $this->assertSame('Tue Apr 28 - Wed Apr 29', formatClassDateRange('2026-04-28', '2026-04-29'));
    }
}
