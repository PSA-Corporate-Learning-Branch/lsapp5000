<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/scheduling_service.php';

class SchedulingServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->loadFixture('scheduling_data.sql');
    }

    // ── Term CRUD ────────────────────────────────────────────────────────

    public function testCreateSchedulingTerm(): void
    {
        $result = createSchedulingTerm($this->db, [
            'name' => 'New Term',
            'start_date' => '2027-01-01',
            'end_date' => '2027-04-30',
        ], 'TEST002');

        $this->assertSame('success', $result['type']);
        $this->assertNotNull($result['id']);

        $term = getSchedulingTerm($this->db, $result['id']);
        $this->assertSame('New Term', $term['name']);
        $this->assertSame('draft', $term['status']);
    }

    public function testCreateTermRequiresFields(): void
    {
        $result = createSchedulingTerm($this->db, ['name' => ''], 'TEST002');
        $this->assertSame('danger', $result['type']);
        $this->assertStringContainsString('required', $result['message']);
    }

    public function testUpdateSchedulingTerm(): void
    {
        $result = updateSchedulingTerm($this->db, 1, [
            'name' => 'Renamed Term',
            'start_date' => '2026-05-01',
            'end_date' => '2026-08-31',
            'notes' => 'Updated notes',
        ]);
        $this->assertSame('success', $result['type']);

        $term = getSchedulingTerm($this->db, 1);
        $this->assertSame('Renamed Term', $term['name']);
    }

    public function testDeleteDraftTermByCreator(): void
    {
        // Term 1 created by TEST002
        $result = deleteSchedulingTerm($this->db, 1, 'TEST002');
        $this->assertSame('success', $result['type']);
        $this->assertNull(getSchedulingTerm($this->db, 1));
    }

    public function testDeleteDeniedForNonCreator(): void
    {
        $result = deleteSchedulingTerm($this->db, 1, 'TEST001');
        $this->assertSame('danger', $result['type']);
        $this->assertNotNull(getSchedulingTerm($this->db, 1));
    }

    public function testDeleteCascadesClasses(): void
    {
        deleteSchedulingTerm($this->db, 1, 'TEST002');
        $count = $this->db->query("SELECT COUNT(*) FROM scheduling_classes WHERE term_id = 1")->fetchColumn();
        $this->assertSame(0, (int)$count);
    }

    public function testListTermsWithCounts(): void
    {
        $terms = listSchedulingTerms($this->db);
        $this->assertGreaterThanOrEqual(2, count($terms));

        $draftTerm = array_values(array_filter($terms, fn ($t) => $t['id'] == 1))[0];
        $this->assertSame(2, (int)$draftTerm['class_count']);
        $this->assertSame(2, (int)$draftTerm['assignment_count']);
    }

    // ── Status Transitions ───────────────────────────────────────────────

    public function testOpenDraftTerm(): void
    {
        $result = openTerm($this->db, 1);
        $this->assertSame('success', $result['type']);

        $term = getSchedulingTerm($this->db, 1);
        $this->assertSame('open', $term['status']);

        $queued = $this->db->query(
            "SELECT COUNT(*) FROM email_queue WHERE context_json LIKE '%scheduling.term_opened%'"
        )->fetchColumn();
        $this->assertGreaterThanOrEqual(1, (int)$queued);
    }

    public function testCannotOpenNonDraftTerm(): void
    {
        $result = openTerm($this->db, 2); // already open
        $this->assertSame('warning', $result['type']);
    }

    public function testFinalizeOpenTerm(): void
    {
        $result = finalizeTerm($this->db, 2);
        $this->assertSame('success', $result['type']);

        $term = getSchedulingTerm($this->db, 2);
        $this->assertSame('finalized', $term['status']);
    }

    public function testCannotFinalizeDraftTerm(): void
    {
        $result = finalizeTerm($this->db, 1);
        $this->assertSame('warning', $result['type']);
    }

    public function testCannotSubmitNonFinalizedTerm(): void
    {
        $result = submitTerm($this->db, 1, 'TEST002'); // draft
        $this->assertSame('warning', $result['type']);
    }

    public function testSubmitFinalizedTermCreatesClasses(): void
    {
        // Finalize term 2 (open) and confirm the facilitator
        finalizeTerm($this->db, 2);
        respondToAssignment($this->db, 3, 'confirmed', '', 'TEST001');

        $result = submitTerm($this->db, 2, 'TEST002');
        $this->assertSame('success', $result['type']);
        $this->assertSame(1, $result['count']);

        // Verify a real class was created
        $cls = $this->db->query(
            "SELECT * FROM classes WHERE status = 'Requested' ORDER BY class_id DESC LIMIT 1"
        )->fetch();
        $this->assertNotNull($cls);
        $this->assertSame('COURSE001', $cls['course_id']);
        $this->assertSame('2026-09-07', $cls['start_date']);

        // Facilitator should be linked via classes_people junction (role=Facilitator)
        $facilStmt = $this->db->prepare(
            "SELECT p.IDIR FROM classes_people cp JOIN people p ON p.id = cp.person_id"
            . " WHERE cp.class_id = ? AND cp.role = 'Facilitator'"
        );
        $facilStmt->execute([$cls['class_id']]);
        $this->assertContains('TEST001', $facilStmt->fetchAll(\PDO::FETCH_COLUMN));

        // Verify term is now submitted
        $term = getSchedulingTerm($this->db, 2);
        $this->assertSame('submitted', $term['status']);
    }

    public function testSubmitFinalizedTermSetsEndDateForMultiDayCourse(): void
    {
        $this->db->exec("UPDATE courses SET class_days = 'Mon Tue' WHERE course_id = 'COURSE001'");
        finalizeTerm($this->db, 2);
        respondToAssignment($this->db, 3, 'confirmed', '', 'TEST001');

        $result = submitTerm($this->db, 2, 'TEST002');
        $this->assertSame('success', $result['type']);

        $cls = $this->db->query(
            "SELECT start_date, end_date, course_days FROM classes WHERE status = 'Requested' ORDER BY class_id DESC LIMIT 1"
        )->fetch();
        $this->assertSame('2026-09-07', $cls['start_date']);
        $this->assertSame('2026-09-08', $cls['end_date']);
        $this->assertSame('Mon Tue', $cls['course_days']);
    }

    public function testCannotDeleteFinalizedTerm(): void
    {
        finalizeTerm($this->db, 2);
        $result = deleteSchedulingTerm($this->db, 2, 'TEST002');
        $this->assertSame('danger', $result['type']);
    }

    public function testCannotDeleteSubmittedTerm(): void
    {
        finalizeTerm($this->db, 2);
        submitTerm($this->db, 2, 'TEST002');

        $result = deleteSchedulingTerm($this->db, 2, 'TEST002');
        $this->assertSame('danger', $result['type']);
    }

    // ── Class CRUD ───────────────────────────────────────────────────────

    public function testAddSchedulingClass(): void
    {
        $result = addSchedulingClass($this->db, 1, [
            'course_id' => 'COURSE001',
            'start_date' => '2026-05-05',
            'start_time' => '09:00',
            'end_time' => '16:30',
            'time_slot' => 1,
            'platform' => 'Teams',
        ], 'TEST002');

        $this->assertSame('success', $result['type']);
        $this->assertNotNull($result['id']);
    }

    public function testAddClassRequiresCourseAndDate(): void
    {
        $result = addSchedulingClass($this->db, 1, [
            'course_id' => '',
            'start_date' => '',
        ], 'TEST002');
        $this->assertSame('danger', $result['type']);
    }

    public function testDeleteSchedulingClass(): void
    {
        $result = deleteSchedulingClass($this->db, 1);
        $this->assertSame('success', $result['type']);

        $count = $this->db->query("SELECT COUNT(*) FROM scheduling_classes WHERE id = 1")->fetchColumn();
        $this->assertSame(0, (int)$count);
    }

    public function testDeleteClassCascadesAssignments(): void
    {
        deleteSchedulingClass($this->db, 1);
        $count = $this->db->query("SELECT COUNT(*) FROM scheduling_assignments WHERE scheduling_class_id = 1")->fetchColumn();
        $this->assertSame(0, (int)$count);
    }

    public function testGetClassesForWeek(): void
    {
        $classes = getSchedulingClassesForWeek($this->db, 1, '2026-05-04');
        $this->assertArrayHasKey('2026-05-04', $classes);
        $this->assertCount(1, $classes['2026-05-04'][1]); // slot 1
        $this->assertCount(1, $classes['2026-05-04'][2]); // slot 2
    }

    public function testGetClassesForWeekExpandsMultiDayClassAcrossCoveredDays(): void
    {
        $this->db->exec("UPDATE courses SET class_days = 'Mon Tue' WHERE course_id = 'COURSE001'");
        $classes = getSchedulingClassesForWeek($this->db, 1, '2026-05-04');

        $this->assertArrayHasKey('2026-05-05', $classes);
        $this->assertCount(1, $classes['2026-05-05'][1]);
        $this->assertSame(1, (int)$classes['2026-05-05'][1][0]['id']);
    }

    // ── Recurrence ──────────────────────────────────────────────────────

    public function testGenerateWeeklyDates(): void
    {
        $dates = generateRecurrenceDates('2026-05-04', 'weekly', '2026-05-31');
        // May 4 (Mon), 11, 18, 25 = 4 Mondays
        $this->assertCount(4, $dates);
        $this->assertSame('2026-05-04', $dates[0]);
        $this->assertSame('2026-05-25', $dates[3]);
    }

    public function testGenerateDailySkipsWeekends(): void
    {
        // Thu May 7 through Tue May 12 = Thu, Fri, Mon, Tue (skip Sat+Sun)
        $dates = generateRecurrenceDates('2026-05-07', 'daily', '2026-05-12');
        $this->assertCount(4, $dates);
        $this->assertSame('2026-05-07', $dates[0]); // Thu
        $this->assertSame('2026-05-08', $dates[1]); // Fri
        $this->assertSame('2026-05-11', $dates[2]); // Mon
        $this->assertSame('2026-05-12', $dates[3]); // Tue
    }

    public function testGenerateBiweeklyDates(): void
    {
        $dates = generateRecurrenceDates('2026-05-04', 'biweekly', '2026-06-30');
        // May 4, May 18, Jun 1, Jun 15, Jun 29 = 5
        $this->assertCount(5, $dates);
        $this->assertSame('2026-06-29', $dates[4]);
    }

    public function testGenerateMonthlyDatesByDayOfWeek(): void
    {
        // May 4 2026 is a Monday — the 1st Monday of May
        // Monthly = 1st Monday of each month: Jun 1, Jul 6, Aug 3
        $dates = generateRecurrenceDates('2026-05-04', 'monthly', '2026-08-31');
        $this->assertCount(4, $dates);
        $this->assertSame('2026-05-04', $dates[0]); // 1st Mon May
        $this->assertSame('2026-06-01', $dates[1]); // 1st Mon Jun
        $this->assertSame('2026-07-06', $dates[2]); // 1st Mon Jul
        $this->assertSame('2026-08-03', $dates[3]); // 1st Mon Aug
        // All should be Mondays
        foreach ($dates as $d) {
            $this->assertSame(1, (int)date('N', strtotime($d)), "$d should be Monday");
        }
    }

    public function testGenerateMonthlyThursdayNeverSkips(): void
    {
        // May 7 2026 is a Thursday — the 1st Thursday of May
        // Should give 1st Thursday of Jun (4), Jul (2), Aug (6)
        $dates = generateRecurrenceDates('2026-05-07', 'monthly', '2026-08-31');
        $this->assertCount(4, $dates);
        $this->assertSame('2026-05-07', $dates[0]);
        $this->assertSame('2026-06-04', $dates[1]);
        $this->assertSame('2026-07-02', $dates[2]);
        $this->assertSame('2026-08-06', $dates[3]);
        foreach ($dates as $d) {
            $this->assertSame(4, (int)date('N', strtotime($d)), "$d should be Thursday");
        }
    }

    public function testGenerateEmptyForPastEnd(): void
    {
        $dates = generateRecurrenceDates('2026-09-01', 'weekly', '2026-05-31');
        $this->assertEmpty($dates);
    }

    public function testAddSchedulingClassAutoBumpsTakenSlot(): void
    {
        // Seed fixture has id=1 in term 1 on 2026-05-04 slot 1 and id=2 slot 2.
        // Adding another class on the same day asking for slot 1 should get
        // bumped to the first free slot (3).
        $result = addRecurringSchedulingClasses($this->db, 1, [
            'course_id' => 'COURSE003',
            'start_date' => '2026-05-04',
            'start_time' => '13:00',
            'end_time' => '16:00',
            'time_slot' => 1,
        ], 'none', '2026-05-04', 'TEST002');

        $this->assertSame('success', $result['type']);
        $this->assertSame(1, $result['count']);

        $slot = (int)$this->db->query(
            "SELECT time_slot FROM scheduling_classes
             WHERE term_id=1 AND course_id='COURSE003' AND start_date='2026-05-04'"
        )->fetchColumn();
        $this->assertSame(3, $slot);
    }

    public function testAddRecurringAutoBumpsSlotPerDate(): void
    {
        // Seed fixture has 2026-05-04 slot 1 (COURSE001) and slot 2 (COURSE002).
        // Pre-fill 2026-05-11 slot 1 too, but leave 2026-05-18 and 2026-05-25 alone.
        $this->db->exec(
            "INSERT INTO scheduling_classes (term_id, course_id, start_date, start_time, end_time, time_slot, platform, created_by)
             VALUES (1, 'COURSE001', '2026-05-11', '09:00', '12:00', 1, 'Teams', 'TEST002')"
        );

        $result = addRecurringSchedulingClasses($this->db, 1, [
            'course_id' => 'COURSE003',
            'start_date' => '2026-05-04',
            'start_time' => '09:00',
            'end_time' => '12:00',
            'time_slot' => 1,
        ], 'weekly', '2026-05-31', 'TEST002');

        $this->assertSame('success', $result['type']);
        $this->assertSame(4, $result['count']);

        // 2026-05-04: slots 1,2 taken → new class in slot 3
        // 2026-05-11: slot 1 taken → new class in slot 2
        // 2026-05-18: empty → slot 1
        // 2026-05-25: empty → slot 1
        $rows = $this->db->query(
            "SELECT start_date, time_slot FROM scheduling_classes
             WHERE id IN (" . implode(',', $result['ids']) . ")
             ORDER BY start_date"
        )->fetchAll();
        $this->assertSame(
            ['2026-05-04' => 3, '2026-05-11' => 2, '2026-05-18' => 1, '2026-05-25' => 1],
            array_combine(array_column($rows, 'start_date'), array_map('intval', array_column($rows, 'time_slot')))
        );
    }

    public function testAddRecurringFailsWhenAllSlotsOnADateAreTaken(): void
    {
        // Fill every slot on 2026-05-11 so the weekly series can't place there.
        for ($s = 1; $s <= 5; $s++) {
            $this->db->exec(
                "INSERT INTO scheduling_classes (term_id, course_id, start_date, start_time, end_time, time_slot, platform, created_by)
                 VALUES (1, 'COURSE001', '2026-05-11', '09:00', '12:00', $s, 'Teams', 'TEST002')"
            );
        }

        $result = addRecurringSchedulingClasses($this->db, 1, [
            'course_id' => 'COURSE003',
            'start_date' => '2026-05-04',
            'start_time' => '09:00',
            'end_time' => '12:00',
            'time_slot' => 1,
        ], 'weekly', '2026-05-31', 'TEST002');

        $this->assertSame('danger', $result['type']);
        $this->assertStringContainsString('2026-05-11', $result['message']);

        // And nothing should be left over in the DB for COURSE003 in term 1
        $count = (int)$this->db->query(
            "SELECT COUNT(*) FROM scheduling_classes WHERE term_id=1 AND course_id='COURSE003'"
        )->fetchColumn();
        $this->assertSame(0, $count);
    }

    public function testAddRecurringCreatesMultipleClasses(): void
    {
        $result = addRecurringSchedulingClasses($this->db, 1, [
            'course_id' => 'COURSE001',
            'start_date' => '2026-05-04',
            'start_time' => '09:00',
            'end_time' => '12:00',
            'time_slot' => 3,
        ], 'weekly', '2026-05-31', 'TEST002');

        $this->assertSame('success', $result['type']);
        $this->assertSame(4, $result['count']);
        $this->assertCount(4, $result['ids']);

        // Verify all created
        $count = $this->db->query(
            "SELECT COUNT(*) FROM scheduling_classes WHERE term_id = 1 AND time_slot = 3"
        )->fetchColumn();
        $this->assertSame(4, (int)$count);
    }

    public function testRecurringClassesShareSeriesId(): void
    {
        $result = addRecurringSchedulingClasses($this->db, 1, [
            'course_id' => 'COURSE001',
            'start_date' => '2026-06-01',
            'start_time' => '09:00',
            'end_time' => '12:00',
            'time_slot' => 3,
        ], 'weekly', '2026-06-30', 'TEST002');

        $this->assertSame('success', $result['type']);
        $this->assertGreaterThan(1, $result['count']);

        // All should have the same series_id
        $stmt = $this->db->prepare("SELECT DISTINCT series_id FROM scheduling_classes WHERE id IN ("
            . implode(',', $result['ids']) . ")");
        $stmt->execute();
        $seriesIds = $stmt->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertCount(1, $seriesIds);
        $this->assertStringStartsWith('SER-', $seriesIds[0]);
    }

    public function testShiftSeriesForward(): void
    {
        $result = addRecurringSchedulingClasses($this->db, 1, [
            'course_id' => 'COURSE001',
            'start_date' => '2026-05-04',
            'start_time' => '09:00',
            'end_time' => '12:00',
            'time_slot' => 3,
        ], 'weekly', '2026-05-25', 'TEST002');

        $seriesId = $this->db->prepare("SELECT series_id FROM scheduling_classes WHERE id = ?");
        $seriesId->execute([$result['ids'][0]]);
        $seriesId = $seriesId->fetchColumn();

        // Shift Mon→Tue (+1 day)
        $shiftResult = shiftSeries($this->db, $seriesId, 1);
        $this->assertSame('success', $shiftResult['type']);
        $this->assertSame(4, $shiftResult['count']);

        // First date should now be Tuesday May 5
        $classes = getSeriesClasses($this->db, $seriesId);
        $this->assertSame('2026-05-05', $classes[0]['start_date']);
        // All should be Tuesdays (dow=2)
        foreach ($classes as $cls) {
            $this->assertSame(2, (int)date('N', strtotime($cls['start_date'])));
        }
    }

    public function testShiftSeriesResetsConfirmations(): void
    {
        $result = addRecurringSchedulingClasses($this->db, 1, [
            'course_id' => 'COURSE001',
            'start_date' => '2026-06-01',
            'start_time' => '09:00',
            'end_time' => '12:00',
            'time_slot' => 3,
        ], 'weekly', '2026-06-22', 'TEST002');

        $sid = $this->db->prepare("SELECT series_id FROM scheduling_classes WHERE id = ?");
        $sid->execute([$result['ids'][0]]);
        $sid = $sid->fetchColumn();

        // Assign and confirm a facilitator
        assignFacilitator($this->db, $result['ids'][0], 'TEST001', 'facilitator', 'TEST002');
        $aId = (int)$this->db->lastInsertId();
        respondToAssignment($this->db, $aId, 'confirmed', '', 'TEST001');

        // Verify confirmed
        $status = $this->db->prepare("SELECT status FROM scheduling_assignments WHERE id = ?");
        $status->execute([$aId]);
        $this->assertSame('confirmed', $status->fetchColumn());

        // Shift the series
        shiftSeries($this->db, $sid, 1);

        // Should be reset to pending
        $status->execute([$aId]);
        $this->assertSame('pending', $status->fetchColumn());
    }

    public function testUpdateSeriesTimesResetsConfirmations(): void
    {
        $result = addRecurringSchedulingClasses($this->db, 1, [
            'course_id' => 'COURSE001',
            'start_date' => '2026-07-06',
            'start_time' => '09:00',
            'end_time' => '12:00',
            'time_slot' => 3,
        ], 'weekly', '2026-07-27', 'TEST002');

        $sid = $this->db->prepare("SELECT series_id FROM scheduling_classes WHERE id = ?");
        $sid->execute([$result['ids'][0]]);
        $sid = $sid->fetchColumn();

        assignFacilitator($this->db, $result['ids'][0], 'TEST001', 'facilitator', 'TEST002');
        $aId = (int)$this->db->lastInsertId();
        respondToAssignment($this->db, $aId, 'confirmed', '', 'TEST001');

        updateSeriesTimes($this->db, $sid, '13:00', '16:30');

        $status = $this->db->prepare("SELECT status FROM scheduling_assignments WHERE id = ?");
        $status->execute([$aId]);
        $this->assertSame('pending', $status->fetchColumn());
    }

    public function testShiftSeriesSkipsWeekend(): void
    {
        // Create a Friday series
        $result = addRecurringSchedulingClasses($this->db, 1, [
            'course_id' => 'COURSE001',
            'start_date' => '2026-05-08',
            'start_time' => '09:00',
            'end_time' => '12:00',
            'time_slot' => 3,
        ], 'weekly', '2026-05-22', 'TEST002');

        $seriesId = $this->db->prepare("SELECT series_id FROM scheduling_classes WHERE id = ?");
        $seriesId->execute([$result['ids'][0]]);
        $seriesId = $seriesId->fetchColumn();

        // Shift +1 day (Fri→lands on Sat→auto-adjusts to Mon)
        shiftSeries($this->db, $seriesId, 1);

        $classes = getSeriesClasses($this->db, $seriesId);
        foreach ($classes as $cls) {
            $dow = (int)date('N', strtotime($cls['start_date']));
            $this->assertLessThanOrEqual(5, $dow, "Date {$cls['start_date']} is a weekend");
        }
    }

    public function testDeleteSeries(): void
    {
        $result = addRecurringSchedulingClasses($this->db, 1, [
            'course_id' => 'COURSE001',
            'start_date' => '2026-07-06',
            'start_time' => '09:00',
            'end_time' => '12:00',
            'time_slot' => 3,
        ], 'weekly', '2026-07-27', 'TEST002');

        $seriesId = $this->db->prepare("SELECT series_id FROM scheduling_classes WHERE id = ?");
        $seriesId->execute([$result['ids'][0]]);
        $seriesId = $seriesId->fetchColumn();

        $deleteResult = deleteSeries($this->db, $seriesId);
        $this->assertSame('success', $deleteResult['type']);
        $this->assertSame(4, $deleteResult['count']);

        $remaining = getSeriesClasses($this->db, $seriesId);
        $this->assertEmpty($remaining);
    }

    public function testUpdateSeriesTimes(): void
    {
        $result = addRecurringSchedulingClasses($this->db, 1, [
            'course_id' => 'COURSE001',
            'start_date' => '2026-06-01',
            'start_time' => '09:00',
            'end_time' => '12:00',
            'time_slot' => 4,
        ], 'weekly', '2026-06-22', 'TEST002');

        $seriesId = $this->db->prepare("SELECT series_id FROM scheduling_classes WHERE id = ?");
        $seriesId->execute([$result['ids'][0]]);
        $seriesId = $seriesId->fetchColumn();

        $timeResult = updateSeriesTimes($this->db, $seriesId, '13:00', '16:30');
        $this->assertSame('success', $timeResult['type']);

        $classes = getSeriesClasses($this->db, $seriesId);
        foreach ($classes as $cls) {
            $this->assertSame('13:00', $cls['start_time']);
            $this->assertSame('16:30', $cls['end_time']);
        }
    }

    public function testAddRecurringNoneCreatesSingle(): void
    {
        $result = addRecurringSchedulingClasses($this->db, 1, [
            'course_id' => 'COURSE001',
            'start_date' => '2026-05-04',
            'start_time' => '09:00',
            'end_time' => '12:00',
            'time_slot' => 4,
        ], 'none', '2026-08-31', 'TEST002');

        $this->assertSame('success', $result['type']);
        $this->assertSame(1, $result['count']);
    }

    // ── Assignments ──────────────────────────────────────────────────────

    public function testAssignFacilitator(): void
    {
        $result = assignFacilitator($this->db, 2, 'TEST001', 'facilitator', 'TEST002');
        $this->assertSame('success', $result['type']);

        $assignments = getClassAssignments($this->db, 2);
        $this->assertCount(1, $assignments);
        $this->assertSame('TEST001', $assignments[0]['idir']);
        $this->assertSame('pending', $assignments[0]['status']);
    }

    public function testAssignDuplicateReturnsWarning(): void
    {
        $result = assignFacilitator($this->db, 1, 'TEST001', 'facilitator', 'TEST002');
        $this->assertSame('warning', $result['type']); // already assigned in fixture
    }

    public function testRemoveFacilitator(): void
    {
        removeFacilitator($this->db, 1, 'TEST001', 'facilitator');
        $assignments = getClassAssignments($this->db, 1);
        $idirs = array_column($assignments, 'IDIR');
        $this->assertNotContains('TEST001', $idirs);
    }

    public function testRespondConfirm(): void
    {
        $result = respondToAssignment($this->db, 1, 'confirmed', 'Looks good', 'TEST001');
        $this->assertSame('success', $result['type']);

        $stmt = $this->db->prepare("SELECT status, response_note FROM scheduling_assignments WHERE id = 1");
        $stmt->execute();
        $row = $stmt->fetch();
        $this->assertSame('confirmed', $row['status']);
        $this->assertSame('Looks good', $row['response_note']);
    }

    public function testRespondDecline(): void
    {
        $result = respondToAssignment($this->db, 1, 'declined', 'Conflict that day', 'TEST001');
        $this->assertSame('warning', $result['type']);
    }

    public function testCannotRespondForOtherUser(): void
    {
        $result = respondToAssignment($this->db, 1, 'confirmed', '', 'TEST002');
        $this->assertSame('danger', $result['type']);
    }

    public function testGetMyAssignments(): void
    {
        $assignments = getMyAssignments($this->db, 'TEST001');
        // TEST001 has assignment in term 2 (open), not term 1 (draft)
        $this->assertCount(1, $assignments);
        $this->assertSame('Open Term Q4 2026', $assignments[0]['term_name']);
    }

    public function testGetTermAssignmentSummary(): void
    {
        respondToAssignment($this->db, 1, 'confirmed', '', 'TEST001');

        $summary = getTermAssignmentSummary($this->db, 1);
        $this->assertSame(1, $summary['confirmed']);
        $this->assertSame(1, $summary['pending']); // TEST003 still pending
        $this->assertSame(2, $summary['total']);
    }

    // ── Audit Triggers ───────────────────────────────────────────────────

    public function testTermInsertAuditLog(): void
    {
        createSchedulingTerm($this->db, [
            'name' => 'Audit Test',
            'start_date' => '2027-01-01',
            'end_date' => '2027-04-30',
        ], 'TEST002');

        $audit = $this->db->query(
            "SELECT * FROM audit_log WHERE entity_type = 'scheduling_terms' ORDER BY id DESC LIMIT 1"
        )->fetch();
        $this->assertSame('insert', $audit['action']);
        $this->assertStringContainsString('Audit Test', $audit['context_json']);
    }

    public function testAssignmentUpdateAuditLog(): void
    {
        respondToAssignment($this->db, 1, 'confirmed', '', 'TEST001');

        $audit = $this->db->query(
            "SELECT * FROM audit_log WHERE entity_type = 'scheduling_assignments'"
            . " AND action = 'update' ORDER BY id DESC LIMIT 1"
        )->fetch();
        $this->assertNotNull($audit);
    }
}
