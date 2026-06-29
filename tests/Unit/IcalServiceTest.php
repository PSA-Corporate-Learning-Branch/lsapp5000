<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

/**
 * Unit tests for iCalendar feed generation (buildClassesIcal).
 *
 * Covers scope filtering, the 30-day recency window, deterministic
 * timezone conversion, and content minimization.
 */
class IcalServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        require_once __DIR__ . '/../../includes/ical_service.php';

        // Future-dated Active classes (the fixture's own classes are all in
        // 2025, i.e. >30 days before "now", so they fall outside the window).
        // FUT-C1/C2 carry the time in start_date (legacy/embedded form).
        $this->db->exec("
            INSERT INTO classes (class_id, course_id, start_date, end_date, venue_id, status, enrolled, max_enroll, delivery_method) VALUES
            ('FUT-C1', 'COURSE001', '2099-07-15 09:00:00', '2099-07-15 12:00:00', 1, 'Active', 5, 20, 'In Person'),
            ('FUT-C2', 'COURSE002', '2099-08-01 13:00:00', '2099-08-01 16:00:00', 2, 'Active', 0, 25, 'Webinar')
        ");

        // Real-shape rows: date-only start_date/end_date with times in the
        // dedicated start_time/end_time columns.
        $this->db->exec("
            INSERT INTO classes (class_id, course_id, start_date, end_date, start_time, end_time, venue_id, status, enrolled, max_enroll, delivery_method) VALUES
            ('FUT-T1', 'COURSE001', '2099-07-16', '2099-07-16', '13:30', '15:30', 1, 'Active', 5, 20, 'In Person'),
            ('FUT-M1', 'COURSE001', '2099-07-22', '2099-07-23', '09:00', '16:30', 1, 'Active', 5, 20, 'In Person'),
            ('FUT-A1', 'COURSE001', '2099-07-25', '2099-07-25', NULL, NULL, 1, 'Active', 5, 20, 'In Person'),
            ('FUT-PM', 'COURSE001', '2099-07-20', '2099-07-20', '1:00', '4:30', 1, 'Active', 5, 20, 'In Person')
        ");
    }

    public function testFirehoseIncludesFutureActiveClassWithMinimalDetail(): void
    {
        $ical = buildClassesIcal($this->db, 'firehose', 'https://gww.example.gov.bc.ca/lsapp');

        $this->assertStringStartsWith("BEGIN:VCALENDAR\r\n", $ical);
        $this->assertStringContainsString("END:VCALENDAR\r\n", $ical);
        $this->assertStringContainsString('UID:FUT-C1@lsapp.corporate-learning.gov.bc.ca', $ical);
        $this->assertStringContainsString('SUMMARY:Test Course 1', $ical);
        // Comma is RFC 5545-escaped inside the value.
        $this->assertStringContainsString('LOCATION:Test Venue 1\, Victoria', $ical);
        $this->assertStringContainsString('URL:https://gww.example.gov.bc.ca/lsapp/class.php?id=FUT-C1', $ical);
    }

    public function testTimedEventConvertsVancouverToUtc(): void
    {
        $ical = buildClassesIcal($this->db, 'firehose');
        // 2099-07-15 09:00 PDT (UTC-7) => 16:00:00Z (time embedded in start_date)
        $this->assertStringContainsString('DTSTART:20990715T160000Z', $ical);
    }

    public function testTimedEventFromDedicatedColumns(): void
    {
        $ical = buildClassesIcal($this->db, 'firehose');
        // FUT-T1: date-only date + start_time/end_time columns. Single-day, so
        // it keeps the bare class UID. 13:30 PDT => 20:30Z, 15:30 => 22:30Z.
        $this->assertStringContainsString('UID:FUT-T1@lsapp.corporate-learning.gov.bc.ca', $ical);
        $this->assertStringContainsString('DTSTART:20990716T203000Z', $ical);
        $this->assertStringContainsString('DTEND:20990716T223000Z', $ical);
    }

    public function testMessyLegacyTimesAreNormalizedInFeed(): void
    {
        // FUT-PM stores "1:00"/"4:30" — the feed normalizes to 13:00/16:30 even
        // before any data migration. 13:00 PDT => 20:00Z, 16:30 => 23:30Z.
        $ical = buildClassesIcal($this->db, 'firehose');
        $this->assertStringContainsString('DTSTART:20990720T200000Z', $ical);
        $this->assertStringContainsString('DTEND:20990720T233000Z', $ical);
    }

    public function testMultiDayClassExpandsToOneTimedEventPerDay(): void
    {
        $ical = buildClassesIcal($this->db, 'firehose');
        // FUT-M1 spans two calendar days; each becomes its own timed event with
        // a per-day UID suffix, both at 09:00–16:30 local (=> 16:00Z start).
        $this->assertStringContainsString('UID:FUT-M1-20990722@lsapp.corporate-learning.gov.bc.ca', $ical);
        $this->assertStringContainsString('UID:FUT-M1-20990723@lsapp.corporate-learning.gov.bc.ca', $ical);
        $this->assertStringContainsString('DTSTART:20990722T160000Z', $ical);
        $this->assertStringContainsString('DTSTART:20990723T160000Z', $ical);
        // The undated, bare class UID must not appear for a multi-day class.
        $this->assertStringNotContainsString('UID:FUT-M1@lsapp', $ical);
    }

    public function testAllDayWhenTimesMissing(): void
    {
        $ical = buildClassesIcal($this->db, 'firehose');
        // FUT-A1 has no times => all-day DATE value, end exclusive (next day).
        $this->assertStringContainsString('UID:FUT-A1@lsapp.corporate-learning.gov.bc.ca', $ical);
        $this->assertStringContainsString('DTSTART;VALUE=DATE:20990725', $ical);
        $this->assertStringContainsString('DTEND;VALUE=DATE:20990726', $ical);
    }

    public function testExcludesPastClasses(): void
    {
        $ical = buildClassesIcal($this->db, 'firehose');
        // CLASS001/2/3 are 2025-dated in the fixture — outside the 30-day window.
        $this->assertStringNotContainsString('UID:CLASS001@', $ical);
    }

    public function testCourseScopeFiltersToOneCourse(): void
    {
        $ical = buildClassesIcal($this->db, 'course:COURSE001');
        $this->assertStringContainsString('UID:FUT-C1@', $ical);
        $this->assertStringNotContainsString('UID:FUT-C2@', $ical);
    }

    public function testWebinarLocationIsGeneric(): void
    {
        $ical = buildClassesIcal($this->db, 'course:COURSE002');
        $this->assertStringContainsString('LOCATION:Online (Webinar)', $ical);
    }

    public function testFeedOmitsEnrolmentAndAttendees(): void
    {
        $ical = buildClassesIcal($this->db, 'firehose');
        $this->assertStringNotContainsStringIgnoringCase('enrol', $ical);
        $this->assertStringNotContainsString('ATTENDEE', $ical);
        $this->assertStringNotContainsString('max_enroll', $ical);
    }
}
