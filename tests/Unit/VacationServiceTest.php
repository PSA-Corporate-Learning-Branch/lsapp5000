<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/vacation_service.php';

class VacationServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->loadFixture('vacation_data.sql');
    }

    // ── Create Leave Entry ──────────────────────────────────────────────

    public function testCreateLeaveEntryHappyPath(): void
    {
        $result = createLeaveEntry($this->db, [
            'leave_type_id' => 1,
            'start_date' => '2026-06-01',
            'end_date' => '2026-06-05',
        ], 'TEST001');

        $this->assertSame('success', $result['type']);
        $this->assertNotNull($result['id']);

        $entry = getLeaveEntry($this->db, $result['id']);
        $this->assertSame('TEST001', $entry['person_idir']);
        $this->assertSame('2026-06-01', $entry['start_date']);
        $this->assertSame('2026-06-05', $entry['end_date']);
        $this->assertSame('full', $entry['start_portion']);
        $this->assertSame('full', $entry['end_portion']);
        $this->assertSame('manual', $entry['source']);
    }

    public function testCreateLeaveEntryWithHalfDay(): void
    {
        $result = createLeaveEntry($this->db, [
            'leave_type_id' => 1,
            'start_date' => '2026-06-10',
            'end_date' => '2026-06-10',
            'start_portion' => 'pm',
        ], 'TEST001');

        $this->assertSame('success', $result['type']);
        $entry = getLeaveEntry($this->db, $result['id']);
        $this->assertSame('pm', $entry['start_portion']);
        // Single day: end_portion should sync with start_portion
        $this->assertSame('pm', $entry['end_portion']);
    }

    public function testCreateLeaveEntryRequiresFields(): void
    {
        $result = createLeaveEntry($this->db, ['leave_type_id' => 1], 'TEST001');
        $this->assertSame('danger', $result['type']);
        $this->assertStringContainsString('required', $result['message']);
    }

    public function testCreateLeaveEntryRejectsInvalidDates(): void
    {
        $result = createLeaveEntry($this->db, [
            'leave_type_id' => 1,
            'start_date' => '2026-06-10',
            'end_date' => '2026-06-05',
        ], 'TEST001');

        $this->assertSame('danger', $result['type']);
        $this->assertStringContainsString('after', $result['message']);
    }

    public function testCreateLeaveEntryRejectsInactiveType(): void
    {
        // Deactivate leave type 1
        $this->db->exec("UPDATE leave_types SET active = 0 WHERE id = 1");

        $result = createLeaveEntry($this->db, [
            'leave_type_id' => 1,
            'start_date' => '2026-06-01',
            'end_date' => '2026-06-05',
        ], 'TEST001');

        $this->assertSame('danger', $result['type']);
        $this->assertStringContainsString('inactive', $result['message']);
    }

    public function testCreateLeaveEntryRejectsOverlap(): void
    {
        // TEST001 already has leave 2026-04-13 to 2026-04-17 (fixture entry 1)
        $result = createLeaveEntry($this->db, [
            'leave_type_id' => 1,
            'start_date' => '2026-04-15',
            'end_date' => '2026-04-18',
        ], 'TEST001');

        $this->assertSame('danger', $result['type']);
        $this->assertStringContainsString('overlaps', $result['message']);
    }

    public function testCreateLeaveEntryAllowsAdjacentDates(): void
    {
        // TEST001 has leave ending 2026-04-17; this starts 2026-04-21 (Mon after)
        $result = createLeaveEntry($this->db, [
            'leave_type_id' => 1,
            'start_date' => '2026-04-21',
            'end_date' => '2026-04-24',
        ], 'TEST001');

        $this->assertSame('success', $result['type']);
    }

    public function testCreateLeaveEntryForAnotherPerson(): void
    {
        $result = createLeaveEntry($this->db, [
            'person_idir' => 'TEST003',
            'leave_type_id' => 1,
            'start_date' => '2026-06-01',
            'end_date' => '2026-06-05',
        ], 'TEST002');

        $this->assertSame('success', $result['type']);
        $entry = getLeaveEntry($this->db, $result['id']);
        $this->assertSame('TEST003', $entry['person_idir']);
        $this->assertSame(2, (int)$entry['created_by_id']);
    }

    // ── Update Leave Entry ──────────────────────────────────────────────

    public function testUpdateLeaveEntry(): void
    {
        // Force admin for permission check
        $_SESSION['user_role_level'] = 1;

        $result = updateLeaveEntry($this->db, 1, [
            'leave_type_id' => 2,
            'start_date' => '2026-04-13',
            'end_date' => '2026-04-14',
            'notes' => 'Shortened',
        ], 'TEST001');

        $this->assertSame('success', $result['type']);
        $entry = getLeaveEntry($this->db, 1);
        $this->assertSame(2, (int) $entry['leave_type_id']);
        $this->assertSame('2026-04-14', $entry['end_date']);
        $this->assertSame('Shortened', $entry['notes']);
    }

    public function testUpdateRejectsNonOwner(): void
    {
        // TEST003 trying to edit TEST001's entry, not an admin
        $_SESSION['user_role_level'] = 0;
        $result = updateLeaveEntry($this->db, 1, [
            'leave_type_id' => 1,
            'start_date' => '2026-04-13',
            'end_date' => '2026-04-14',
        ], 'TEST003');

        $this->assertSame('danger', $result['type']);
        $this->assertStringContainsString('own', $result['message']);
    }

    public function testUpdateRejectsOverlap(): void
    {
        // Expand entry 1 to overlap with entry 2 (2026-04-20)
        $result = updateLeaveEntry($this->db, 1, [
            'leave_type_id' => 1,
            'start_date' => '2026-04-13',
            'end_date' => '2026-04-20',
        ], 'TEST001');

        $this->assertSame('danger', $result['type']);
        $this->assertStringContainsString('overlaps', $result['message']);
    }

    // ── Delete Leave Entry ──────────────────────────────────────────────

    public function testDeleteLeaveEntry(): void
    {
        $result = deleteLeaveEntry($this->db, 1, 'TEST001');
        $this->assertSame('success', $result['type']);
        $this->assertNull(getLeaveEntry($this->db, 1));
    }

    public function testDeleteRejectsNonOwner(): void
    {
        $_SESSION['user_role_level'] = 0;
        $result = deleteLeaveEntry($this->db, 1, 'TEST003');
        $this->assertSame('danger', $result['type']);
        $this->assertNotNull(getLeaveEntry($this->db, 1));
    }

    public function testDeleteNotFound(): void
    {
        $result = deleteLeaveEntry($this->db, 999, 'TEST001');
        $this->assertSame('danger', $result['type']);
    }

    // ── My Leave Entries ────────────────────────────────────────────────

    public function testGetMyLeaveEntries(): void
    {
        $entries = getMyLeaveEntries($this->db, 'TEST001');
        $this->assertCount(2, $entries);
        // Should include leave type info
        $this->assertArrayHasKey('leave_code', $entries[0]);
        $this->assertArrayHasKey('leave_color', $entries[0]);
    }

    public function testGetMyLeaveEntriesFilteredByYear(): void
    {
        // Add an entry in a different year
        createLeaveEntry($this->db, [
            'leave_type_id' => 1,
            'start_date' => '2027-01-05',
            'end_date' => '2027-01-09',
        ], 'TEST001');

        $entries2026 = getMyLeaveEntries($this->db, 'TEST001', 2026);
        $entries2027 = getMyLeaveEntries($this->db, 'TEST001', 2027);

        $this->assertCount(2, $entries2026);
        $this->assertCount(1, $entries2027);
    }

    // ── Team Calendar ───────────────────────────────────────────────────

    public function testGetTeamLeaveEntries(): void
    {
        $entries = getTeamLeaveEntries($this->db, '2026-04-01', '2026-04-30');
        // Should include entries from TEST001 and TEST003 (both Active)
        $this->assertGreaterThanOrEqual(2, count($entries));
        $this->assertArrayHasKey('person_name', $entries[0]);
    }

    public function testGetTeamLeaveEntriesFilteredByTeam(): void
    {
        // TEST001 and TEST003 are on Operations; TEST002 is on Employees
        $entries = getTeamLeaveEntries($this->db, '2026-04-01', '2026-04-30', 'Employees');
        $idirs = array_unique(array_column($entries, 'person_idir'));
        // No leave entries exist for Employees team members
        $this->assertNotContains('TEST001', $idirs);
        $this->assertNotContains('TEST003', $idirs);

        // Operations filter should include both TEST001 and TEST003
        $opsEntries = getTeamLeaveEntries($this->db, '2026-04-01', '2026-04-30', 'Operations');
        $opsIdirs = array_unique(array_column($opsEntries, 'person_idir'));
        $this->assertContains('TEST001', $opsIdirs);
        $this->assertContains('TEST003', $opsIdirs);
    }

    public function testGetTeamLeaveEntriesDateRangeBoundary(): void
    {
        // Entry 1: 2026-04-13 to 2026-04-17
        // Query only April 1-10: should not include it
        $entries = getTeamLeaveEntries($this->db, '2026-04-01', '2026-04-10');
        $ids = array_column($entries, 'id');
        $this->assertNotContains(1, array_map('intval', $ids));
    }

    // ── Holidays ────────────────────────────────────────────────────────

    public function testGetHolidays(): void
    {
        $holidays = getHolidays($this->db, '2026-04-01', '2026-04-30');
        $this->assertArrayHasKey('2026-04-03', $holidays);
        $this->assertSame('Good Friday', $holidays['2026-04-03']);
    }

    public function testGetHolidaysExcludesOutOfRange(): void
    {
        $holidays = getHolidays($this->db, '2026-06-01', '2026-06-30');
        $this->assertEmpty($holidays);
    }

    public function testCreateHoliday(): void
    {
        $result = createHoliday($this->db, [
            'date' => '2026-08-03',
            'name' => 'BC Day',
        ]);
        $this->assertSame('success', $result['type']);
    }

    public function testCreateHolidayRejectsDuplicate(): void
    {
        $result = createHoliday($this->db, [
            'date' => '2026-04-03',
            'name' => 'Duplicate Good Friday',
        ]);
        $this->assertSame('danger', $result['type']);
    }

    public function testDeleteHoliday(): void
    {
        $result = deleteHoliday($this->db, 100);
        $this->assertSame('success', $result['type']);

        $holidays = getHolidays($this->db, '2026-04-01', '2026-04-30');
        $this->assertArrayNotHasKey('2026-04-03', $holidays);
    }

    // ── Leave Types ─────────────────────────────────────────────────────

    public function testGetLeaveTypesActiveOnly(): void
    {
        $types = getLeaveTypes($this->db);
        $this->assertCount(7, $types);
    }

    public function testGetLeaveTypesIncludesInactive(): void
    {
        $this->db->exec("UPDATE leave_types SET active = 0 WHERE code = 'LWOP'");
        $active = getLeaveTypes($this->db, true);
        $all = getLeaveTypes($this->db, false);
        $this->assertCount(6, $active);
        $this->assertCount(7, $all);
    }

    public function testUpdateLeaveType(): void
    {
        $result = updateLeaveType($this->db, 1, [
            'name' => 'Annual Leave',
            'code' => 'VAC',
            'color' => '#0000ff',
        ]);
        $this->assertSame('success', $result['type']);
        $type = getLeaveType($this->db, 1);
        $this->assertSame('Annual Leave', $type['name']);
        $this->assertSame('#0000ff', $type['color']);
    }

    // ── Helper Functions ────────────────────────────────────────────────

    public function testExpandDateRange(): void
    {
        $dates = expandDateRange('2026-04-13', '2026-04-17');
        $this->assertCount(5, $dates);
        $this->assertSame('2026-04-13', $dates[0]);
        $this->assertSame('2026-04-17', $dates[4]);
    }

    public function testExpandDateRangeSingleDay(): void
    {
        $dates = expandDateRange('2026-04-13', '2026-04-13');
        $this->assertCount(1, $dates);
    }

    public function testIsWeekend(): void
    {
        $this->assertTrue(isWeekend('2026-04-11'));  // Saturday
        $this->assertTrue(isWeekend('2026-04-12'));  // Sunday
        $this->assertFalse(isWeekend('2026-04-13')); // Monday
    }

    public function testGetWorkingDayCount(): void
    {
        // 2026-04-13 (Mon) to 2026-04-17 (Fri) = 5 working days, no holidays
        $this->assertSame(5, getWorkingDayCount('2026-04-13', '2026-04-17'));
    }

    public function testGetWorkingDayCountWithHolidays(): void
    {
        $holidays = ['2026-04-15' => 'Test Holiday'];
        $this->assertSame(4, getWorkingDayCount('2026-04-13', '2026-04-17', $holidays));
    }

    public function testGetWorkingDayCountExcludesWeekends(): void
    {
        // 2026-04-10 (Fri) to 2026-04-14 (Tue) = 3 weekdays
        $this->assertSame(3, getWorkingDayCount('2026-04-10', '2026-04-14'));
    }

    public function testBuildLeaveCalendarData(): void
    {
        $entries = getTeamLeaveEntries($this->db, '2026-04-01', '2026-04-30');
        $calendar = buildLeaveCalendarData($entries);

        // TEST001 has entry from 2026-04-13 to 2026-04-17
        $this->assertArrayHasKey('TEST001', $calendar);
        $this->assertArrayHasKey('2026-04-13', $calendar['TEST001']);
        $this->assertArrayHasKey('2026-04-17', $calendar['TEST001']);
        $this->assertSame('full', $calendar['TEST001']['2026-04-13'][0]['portion']);
    }

    public function testBuildLeaveCalendarDataHalfDayPortions(): void
    {
        $entries = getTeamLeaveEntries($this->db, '2026-04-01', '2026-04-30');
        $calendar = buildLeaveCalendarData($entries);

        // TEST001 has half-day entry on 2026-04-20 (am only)
        $this->assertArrayHasKey('2026-04-20', $calendar['TEST001']);
        $this->assertSame('am', $calendar['TEST001']['2026-04-20'][0]['portion']);

        // TEST003 has entry 2026-04-15 to 2026-04-16, end_portion = pm
        $this->assertArrayHasKey('2026-04-15', $calendar['TEST003']);
        $this->assertSame('full', $calendar['TEST003']['2026-04-15'][0]['portion']);
        $this->assertSame('pm', $calendar['TEST003']['2026-04-16'][0]['portion']);
    }

    public function testCanViewTeamCalendarRequiresBranchTeamMembership(): void
    {
        $this->assertTrue(canViewTeamCalendar($this->db, 'TEST001'));

        $this->db->exec("UPDATE people SET Role = NULL WHERE IDIR = 'TEST001'");

        $this->assertFalse(canViewTeamCalendar($this->db, 'TEST001'));
    }

    // ── Flex Schedule ─────────────────────────────────────────────────────

    public function testIsFlexDayMatchesCorrectDay(): void
    {
        // 2026-04-13 is a Monday, ISO week 16 (even)
        $this->assertTrue(isFlexDay('2026-04-13', 'mon-even'));
        $this->assertFalse(isFlexDay('2026-04-13', 'mon-odd'));
        $this->assertTrue(isFlexDay('2026-04-13', 'mon-every'));
        $this->assertFalse(isFlexDay('2026-04-13', 'fri-even'));
    }

    public function testIsFlexDayNullSchedule(): void
    {
        $this->assertFalse(isFlexDay('2026-04-13', null));
        $this->assertFalse(isFlexDay('2026-04-13', ''));
    }

    public function testIsFlexDayOddWeek(): void
    {
        // 2026-04-20 is a Monday, ISO week 17 (odd)
        $this->assertTrue(isFlexDay('2026-04-20', 'mon-odd'));
        $this->assertFalse(isFlexDay('2026-04-20', 'mon-even'));
    }

    public function testIsFlexDayEveryWeek(): void
    {
        // Both weeks should match with 'every'
        $this->assertTrue(isFlexDay('2026-04-13', 'mon-every'));
        $this->assertTrue(isFlexDay('2026-04-20', 'mon-every'));
    }

    public function testUpdateFlexSchedule(): void
    {
        $result = updateFlexSchedule($this->db, 'TEST001', 'fri-odd');
        $this->assertSame('success', $result['type']);

        $person = $this->db->query("SELECT flex_schedule FROM people WHERE IDIR = 'TEST001'")->fetch();
        $this->assertSame('fri-odd', $person['flex_schedule']);
    }

    public function testUpdateFlexScheduleClear(): void
    {
        $this->db->exec("UPDATE people SET flex_schedule = 'fri-odd' WHERE IDIR = 'TEST001'");
        $result = updateFlexSchedule($this->db, 'TEST001', '');
        $this->assertSame('success', $result['type']);

        $person = $this->db->query("SELECT flex_schedule FROM people WHERE IDIR = 'TEST001'")->fetch();
        $this->assertNull($person['flex_schedule']);
    }

    public function testUpdateFlexScheduleRejectsInvalid(): void
    {
        $result = updateFlexSchedule($this->db, 'TEST001', 'sat-every');
        $this->assertSame('danger', $result['type']);
    }

    // ── Weekly Digest ───────────────────────────────────────────────────

    public function testBuildWeeklyDigestDataStructure(): void
    {
        // Week of 2026-04-13 (Mon) to 2026-04-17 (Fri)
        // TEST001 has VAC 2026-04-13 to 2026-04-17
        // TEST003 has VAC 2026-04-15 to 2026-04-16
        $data = buildWeeklyDigestData($this->db, '2026-04-13');

        $this->assertSame('2026-04-13', $data['week_start']);
        $this->assertSame('2026-04-17', $data['week_end']);
        $this->assertCount(5, $data['days']);
        $this->assertSame('Monday', $data['days'][0]['day_name']);
        $this->assertSame('Friday', $data['days'][4]['day_name']);
        $this->assertGreaterThanOrEqual(1, $data['total_away']);
        $this->assertNotEmpty($data['recipients']);
    }

    public function testBuildWeeklyDigestDataIncludesLeave(): void
    {
        $data = buildWeeklyDigestData($this->db, '2026-04-13');

        // Monday 2026-04-13: TEST001 is on VAC
        $monday = $data['days'][0];
        $awayNames = array_column($monday['people_away'], 'name');
        $this->assertContains('Test User 1', $awayNames);
    }

    public function testBuildWeeklyDigestDataIncludesFlexDays(): void
    {
        // TEST002 has flex_schedule = 'mon-even'
        // 2026-04-13 is ISO week 16 (even), so Monday should be a flex day
        $data = buildWeeklyDigestData($this->db, '2026-04-13');

        $monday = $data['days'][0];
        $flexNames = array_column($monday['flex_people'], 'name');
        $this->assertContains('Test User 2', $flexNames);
    }

    public function testBuildWeeklyDigestDataIncludesHolidays(): void
    {
        // 2026-04-03 is Good Friday (in fixture) — that's a Friday
        // Week of 2026-03-30 contains 2026-04-03
        $data = buildWeeklyDigestData($this->db, '2026-03-30');

        $friday = $data['days'][4]; // Friday = 2026-04-03
        $this->assertSame('Good Friday', $friday['holiday']);
    }

    public function testBuildWeeklyDigestDataEmptyWeek(): void
    {
        // Week far in the future with no leave entries
        $data = buildWeeklyDigestData($this->db, '2028-01-03');

        $this->assertCount(5, $data['days']);
        // Only flex people should appear (if their pattern matches)
        foreach ($data['days'] as $day) {
            $this->assertEmpty($day['people_away']);
        }
    }

    public function testBuildWeeklyDigestDataRecipients(): void
    {
        $data = buildWeeklyDigestData($this->db, '2026-04-13');

        // All 3 test users have emails and are on branch teams
        $this->assertCount(3, $data['recipients']);
        $this->assertContains('test1@example.com', $data['recipients']);
        $this->assertContains('test2@example.com', $data['recipients']);
    }

    public function testRenderDigestHtml(): void
    {
        $data = buildWeeklyDigestData($this->db, '2026-04-13');
        $html = renderDigestHtml($data);

        $this->assertStringContainsString('Monday', $html);
        $this->assertStringContainsString('Test User 1', $html);
        $this->assertStringContainsString('Out of Office', $html);
        $this->assertStringNotContainsString('Vacation', $html);
        $this->assertStringNotContainsString('Parental Leave', $html);
    }

    public function testRenderDigestText(): void
    {
        $data = buildWeeklyDigestData($this->db, '2026-04-13');
        $text = renderDigestText($data);

        $this->assertStringContainsString('Monday', $text);
        $this->assertStringContainsString('Test User 1', $text);
        $this->assertStringContainsString('Out of Office', $text);
        $this->assertStringNotContainsString('Vacation', $text);
    }

    // ── BC Holiday Calculator ───────────────────────────────────────────

    public function testGetBCStatHolidayDates(): void
    {
        $holidays = getBCStatHolidayDates(2026);
        $this->assertCount(12, $holidays);
        $this->assertSame("New Year's Day", $holidays['2026-01-01']);
        $this->assertSame('Family Day', $holidays['2026-02-16']);
        $this->assertSame('Good Friday', $holidays['2026-04-03']);
        $this->assertSame('Victoria Day', $holidays['2026-05-18']);
        $this->assertSame('Canada Day', $holidays['2026-07-01']);
        $this->assertSame('BC Day', $holidays['2026-08-03']);
        $this->assertSame('Labour Day', $holidays['2026-09-07']);
        $this->assertSame('Thanksgiving', $holidays['2026-10-12']);
        $this->assertSame('Christmas Day', $holidays['2026-12-25']);
    }

    public function testSeedBCHolidays(): void
    {
        // 2028 is not seeded in fixtures
        $result = seedBCHolidays($this->db, 2028);
        $this->assertSame('success', $result['type']);
        $this->assertSame(12, $result['count']);

        // Running again should add 0 (all already exist)
        $result2 = seedBCHolidays($this->db, 2028);
        $this->assertSame(0, $result2['count']);
    }

    // ── Leave Directors ─────────────────────────────────────────────────

    public function testIsLeaveDirectorTrueForSuper(): void
    {
        // TEST002 is role_level 2 (super)
        $this->assertTrue(isLeaveDirector($this->db, 'TEST002'));
    }

    public function testIsLeaveDirectorFalseForRegularUser(): void
    {
        $this->assertFalse(isLeaveDirector($this->db, 'TEST001'));
    }

    public function testIsLeaveDirectorTrueForDirectorColumn(): void
    {
        $this->db->exec("UPDATE people SET director = 'Director' WHERE idir = 'TEST001'");
        $this->assertTrue(isLeaveDirector($this->db, 'TEST001'));
    }

    public function testIsLeaveDirectorTrueForExecutiveDirector(): void
    {
        $this->db->exec("UPDATE people SET director = 'Executive Director' WHERE idir = 'TEST003'");
        $this->assertTrue(isLeaveDirector($this->db, 'TEST003'));
    }

    public function testIsLeaveDirectorFalseForExpandedLeadership(): void
    {
        // Expanded Leadership is not granted leave-type visibility.
        $this->db->exec("UPDATE people SET director = 'Expanded Leadership Team' WHERE idir = 'TEST001'");
        $this->assertFalse(isLeaveDirector($this->db, 'TEST001'));
    }

    public function testIsLeaveDirectorIsCaseInsensitiveOnIdir(): void
    {
        $this->assertTrue(isLeaveDirector($this->db, 'test002'));
    }

    // ── Leave entry working-day math ────────────────────────────────────

    public function testLeaveEntryWorkingDaysFullWeek(): void
    {
        // Mon 2026-04-13 .. Fri 2026-04-17 = 5 working days
        $days = leaveEntryWorkingDays([
            'start_date' => '2026-04-13',
            'end_date' => '2026-04-17',
            'start_portion' => 'full',
            'end_portion' => 'full',
        ], []);
        $this->assertSame(5.0, $days);
    }

    public function testLeaveEntryWorkingDaysExcludesWeekends(): void
    {
        // Mon .. Sun spanning a weekend still counts only 5 working days
        $days = leaveEntryWorkingDays([
            'start_date' => '2026-04-13',
            'end_date' => '2026-04-19',
            'start_portion' => 'full',
            'end_portion' => 'full',
        ], []);
        $this->assertSame(5.0, $days);
    }

    public function testLeaveEntryWorkingDaysExcludesHolidays(): void
    {
        // Wed-Fri, where Fri 2026-04-03 is Good Friday → 2 working days
        $days = leaveEntryWorkingDays([
            'start_date' => '2026-04-01',
            'end_date' => '2026-04-03',
            'start_portion' => 'full',
            'end_portion' => 'full',
        ], ['2026-04-03' => 'Good Friday']);
        $this->assertSame(2.0, $days);
    }

    public function testLeaveEntryWorkingDaysSingleHalfDay(): void
    {
        $days = leaveEntryWorkingDays([
            'start_date' => '2026-04-20',
            'end_date' => '2026-04-20',
            'start_portion' => 'am',
            'end_portion' => 'am',
        ], []);
        $this->assertSame(0.5, $days);
    }

    public function testLeaveEntryWorkingDaysHalfDayStartMultiDay(): void
    {
        // Mon pm (0.5) + Tue (1) + Wed (1) = 2.5
        $days = leaveEntryWorkingDays([
            'start_date' => '2026-04-13',
            'end_date' => '2026-04-15',
            'start_portion' => 'pm',
            'end_portion' => 'full',
        ], []);
        $this->assertSame(2.5, $days);
    }

    // ── Vacation summary / progress ─────────────────────────────────────

    public function testGetVacationSummaryComputesTakenAndRemaining(): void
    {
        $summary = getVacationSummary($this->db, 2026);
        $byIdir = [];
        foreach ($summary['people'] as $row) {
            $byIdir[$row['idir']] = $row;
        }

        // TEST001: 5 vacation days (Apr 13-17). The EDO half-day does NOT count.
        $this->assertSame(20, $byIdir['TEST001']['allotment']);
        $this->assertSame(5.0, $byIdir['TEST001']['taken']);
        $this->assertSame(15.0, $byIdir['TEST001']['remaining']);

        // TEST003: 1.5 vacation days (Apr 15 full + Apr 16 pm half)
        $this->assertSame(1.5, $byIdir['TEST003']['taken']);
        $this->assertSame(18.5, $byIdir['TEST003']['remaining']);
    }

    public function testGetVacationSummaryDefaultAllotmentIsTwentyDays(): void
    {
        $summary = getVacationSummary($this->db, 2026);
        foreach ($summary['people'] as $row) {
            $this->assertSame(20, $row['allotment']);
        }
    }

    public function testGetVacationSummaryRespectsCustomAllotment(): void
    {
        $this->db->exec("UPDATE people SET annual_vacation_days = 30 WHERE idir = 'TEST001'");
        $summary = getVacationSummary($this->db, 2026);
        $byIdir = array_column($summary['people'], null, 'idir');
        $this->assertSame(30, $byIdir['TEST001']['allotment']);
        $this->assertSame(25.0, $byIdir['TEST001']['remaining']);
    }

    public function testGetVacationSummaryBreakdownByType(): void
    {
        $summary = getVacationSummary($this->db, 2026);
        // VAC totals: TEST001 5 + TEST003 1.5 = 6.5 working days
        $this->assertArrayHasKey('VAC', $summary['totals']['by_type']);
        $this->assertSame(6.5, $summary['totals']['by_type']['VAC']['days']);
    }

    public function testGetPersonVacationProgress(): void
    {
        $progress = getPersonVacationProgress($this->db, 'TEST001', 2026);
        $this->assertSame(20, $progress['allotment']);
        $this->assertSame(5.0, $progress['taken']);
        $this->assertSame(15.0, $progress['remaining']);
        $this->assertSame(25, $progress['percent']);
    }

    // ── Update allotment ────────────────────────────────────────────────

    public function testUpdateAnnualVacationDays(): void
    {
        $result = updateAnnualVacationDays($this->db, 'TEST001', 25);
        $this->assertSame('success', $result['type']);

        $progress = getPersonVacationProgress($this->db, 'TEST001', 2026);
        $this->assertSame(25, $progress['allotment']);
    }

    public function testUpdateAnnualVacationDaysRejectsNegative(): void
    {
        $result = updateAnnualVacationDays($this->db, 'TEST001', -5);
        $this->assertSame('danger', $result['type']);
    }

    public function testUpdateAnnualVacationDaysRejectsUnreasonablyLarge(): void
    {
        $result = updateAnnualVacationDays($this->db, 'TEST001', 9999);
        $this->assertSame('danger', $result['type']);
    }

    public function testUpdateAnnualVacationDaysRejectsUnknownPerson(): void
    {
        $result = updateAnnualVacationDays($this->db, 'NOBODY', 20);
        $this->assertSame('danger', $result['type']);
    }
}
