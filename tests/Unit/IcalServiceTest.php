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
        $this->db->exec("
            INSERT INTO classes (class_id, course_id, start_date, end_date, venue_id, status, enrolled, max_enroll, delivery_method) VALUES
            ('FUT-C1', 'COURSE001', '2099-07-15 09:00:00', '2099-07-15 12:00:00', 1, 'Active', 5, 20, 'In Person'),
            ('FUT-C2', 'COURSE002', '2099-08-01 13:00:00', '2099-08-01 16:00:00', 2, 'Active', 0, 25, 'Webinar')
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
        // 2099-07-15 09:00 PDT (UTC-7) => 16:00:00Z
        $this->assertStringContainsString('DTSTART:20990715T160000Z', $ical);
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
