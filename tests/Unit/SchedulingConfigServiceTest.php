<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/scheduling_service.php';
require_once __DIR__ . '/../../includes/scheduling_config_service.php';

class SchedulingConfigServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    // ── getCourseSchedulingConfig / saveCourseSchedulingConfig ──────────────

    public function testSaveCourseSchedulingConfigInsertsWhenMissing(): void
    {
        $freqId = $this->weeklyFrequencyId();

        $result = saveCourseSchedulingConfig($this->db, 'COURSE001', [
            'frequency_id' => (string)$freqId,
            'webinar_platform' => 'MS Teams',
            'tech_support' => 'Full session',
            'facilitator_signup' => 'Open rotation',
        ]);

        $this->assertSame('success', $result['status']);

        $row = getCourseSchedulingConfig($this->db, 'COURSE001');
        $this->assertNotNull($row);
        $this->assertSame($freqId, (int)$row['frequency_id']);
        $this->assertSame('MS Teams', $row['webinar_platform']);
        $this->assertSame('Full session', $row['tech_support']);
        $this->assertSame('Open rotation', $row['facilitator_signup']);
        $this->assertNotEmpty($row['updated_at']);
    }

    public function testSaveCourseSchedulingConfigUpdatesWhenPresent(): void
    {
        $freqId = $this->weeklyFrequencyId();
        saveCourseSchedulingConfig($this->db, 'COURSE001', [
            'frequency_id' => (string)$freqId,
            'webinar_platform' => 'Zoom',
            'tech_support' => 'Start only',
            'facilitator_signup' => 'Sign-up sheet',
        ]);

        $result = saveCourseSchedulingConfig($this->db, 'COURSE001', [
            'frequency_id' => '',
            'webinar_platform' => 'Teams',
            'tech_support' => 'None',
            'facilitator_signup' => 'Assigned by lead',
        ]);
        $this->assertSame('success', $result['status']);

        $row = getCourseSchedulingConfig($this->db, 'COURSE001');
        $this->assertNull($row['frequency_id']);
        $this->assertSame('Teams', $row['webinar_platform']);
    }

    public function testSaveCourseSchedulingConfigSanitizesFreeText(): void
    {
        // Smart quotes should be normalized by sanitizeText()
        $smart = "Start \xE2\x80\x9Cand\xE2\x80\x9D end";
        $result = saveCourseSchedulingConfig($this->db, 'COURSE001', [
            'frequency_id' => '',
            'webinar_platform' => $smart,
            'tech_support' => $smart,
            'facilitator_signup' => $smart,
        ]);
        $this->assertSame('success', $result['status']);

        $row = getCourseSchedulingConfig($this->db, 'COURSE001');
        $this->assertStringNotContainsString("\xE2\x80\x9C", $row['webinar_platform']);
        $this->assertStringContainsString('"and"', $row['webinar_platform']);
        $this->assertStringContainsString('"and"', $row['tech_support']);
        $this->assertStringContainsString('"and"', $row['facilitator_signup']);
    }

    public function testSaveCourseSchedulingConfigRejectsUnknownFrequencyId(): void
    {
        $result = saveCourseSchedulingConfig($this->db, 'COURSE001', [
            'frequency_id' => '9999',
            'webinar_platform' => '',
            'tech_support' => '',
            'facilitator_signup' => '',
        ]);
        $this->assertSame('validation_failed', $result['status']);
        $this->assertStringContainsString('frequency', strtolower($result['message']));
    }

    public function testGetCourseSchedulingConfigJoinsFrequency(): void
    {
        $freqId = $this->weeklyFrequencyId();
        saveCourseSchedulingConfig($this->db, 'COURSE001', [
            'frequency_id' => (string)$freqId,
            'webinar_platform' => 'Teams',
            'tech_support' => '',
            'facilitator_signup' => '',
        ]);

        $row = getCourseSchedulingConfig($this->db, 'COURSE001');
        $this->assertSame('Weekly', $row['frequency_label'] ?? null);
        $this->assertSame('weekly', $row['recurrence_pattern'] ?? null);
    }

    public function testGetCourseSchedulersReturnsPeopleWithSchedulerRole(): void
    {
        $this->db->exec(
            "INSERT INTO courses_people (course_id, person_id, role, date) VALUES ('COURSE001', 3, 'Scheduler', '2026-01-01')"
        );
        $schedulers = getCourseSchedulers($this->db, 'COURSE001');
        $this->assertCount(1, $schedulers);
        $this->assertSame('TEST003', $schedulers[0]['idir']);
        $this->assertSame('Test User 3', $schedulers[0]['name']);
    }

    public function testGetCourseSchedulersReturnsEmptyWhenNone(): void
    {
        $this->assertEmpty(getCourseSchedulers($this->db, 'COURSE001'));
    }

    public function testGetCourseSchedulingConfigReturnsNullWhenMissing(): void
    {
        $this->assertNull(getCourseSchedulingConfig($this->db, 'COURSE999'));
    }

    // ── Frequencies ─────────────────────────────────────────────────────────

    public function testListSchedulingFrequenciesActiveOrdered(): void
    {
        $all = listSchedulingFrequencies($this->db, false);
        $this->assertNotEmpty($all);

        $slugs = array_column($all, 'slug');
        $this->assertContains('weekly', $slugs);
        $this->assertContains('biweekly', $slugs);
        $this->assertContains('monthly', $slugs);

        // Deactivate monthly → should vanish from active-only list
        $monthlyId = (int)$this->db->query("SELECT id FROM scheduling_frequencies WHERE slug='monthly'")->fetchColumn();
        toggleSchedulingFrequencyActive($this->db, $monthlyId);

        $active = listSchedulingFrequencies($this->db, true);
        $activeSlugs = array_column($active, 'slug');
        $this->assertNotContains('monthly', $activeSlugs);

        // Ordering: display_order ascending
        $orders = array_column($active, 'display_order');
        $sorted = $orders;
        sort($sorted);
        $this->assertSame($sorted, $orders);
    }

    public function testSeededRecurrencePatternsAreSupportedByGenerateRecurrenceDates(): void
    {
        $patterns = array_column(listSchedulingFrequencies($this->db, false), 'recurrence_pattern');
        $supported = ['daily', 'weekly', 'biweekly', 'monthly'];
        foreach ($patterns as $p) {
            $this->assertContains(
                $p,
                $supported,
                "Seeded frequency has recurrence_pattern '$p' not supported by generateRecurrenceDates()"
            );
            // Smoke test: generateRecurrenceDates returns at least one date for the pattern
            $dates = generateRecurrenceDates('2026-05-04', $p, '2026-07-31');
            $this->assertNotEmpty($dates);
        }
    }

    public function testCreateUpdateReorderToggleFrequency(): void
    {
        $create = createSchedulingFrequency($this->db, [
            'slug' => 'daily-custom',
            'label' => 'Daily (Mon-Fri)',
            'recurrence_pattern' => 'daily',
            'description' => 'Every weekday',
        ]);
        $this->assertSame('success', $create['type']);
        $id = (int)$create['id'];

        $update = updateSchedulingFrequency($this->db, $id, [
            'slug' => 'daily-custom',
            'label' => 'Daily (Weekdays)',
            'recurrence_pattern' => 'daily',
            'description' => 'Every weekday',
        ]);
        $this->assertSame('success', $update['type']);

        $row = $this->db->query("SELECT * FROM scheduling_frequencies WHERE id=$id")->fetch();
        $this->assertSame('Daily (Weekdays)', $row['label']);

        $before = (int)$row['display_order'];
        reorderSchedulingFrequency($this->db, $id, -1);
        $after = (int)$this->db->query("SELECT display_order FROM scheduling_frequencies WHERE id=$id")->fetchColumn();
        $this->assertLessThan($before, $after);

        toggleSchedulingFrequencyActive($this->db, $id);
        $active = (int)$this->db->query("SELECT is_active FROM scheduling_frequencies WHERE id=$id")->fetchColumn();
        $this->assertSame(0, $active);
    }

    public function testCreateFrequencyRejectsInvalidPattern(): void
    {
        $result = createSchedulingFrequency($this->db, [
            'slug' => 'bad',
            'label' => 'Bad',
            'recurrence_pattern' => 'yearly',
        ]);
        $this->assertSame('danger', $result['type']);
    }

    // ── course_scheduling_notes CRUD (#509: Actor, course scoping, statuses) ──

    private function plainUser(): \Actor
    {
        return new \Actor('TEST001', 1, 0);
    }

    private function otherUser(): \Actor
    {
        return new \Actor('TEST003', 3, 0);
    }

    private function adminUser(): \Actor
    {
        return new \Actor('TEST002', 2, 2);
    }

    private function lastSchedulingNoteId(): int
    {
        return (int)$this->db->query("SELECT id FROM course_scheduling_notes ORDER BY id DESC LIMIT 1")->fetchColumn();
    }

    public function testAddCourseSchedulingNoteInsertsAndSanitizes(): void
    {
        $result = addCourseSchedulingNote($this->db, $this->plainUser(), 'COURSE001', "Schedules for Q4 \xE2\x80\x93 watch holidays");
        $this->assertSame('success', $result['status']);

        $notes = listCourseSchedulingNotes($this->db, 'COURSE001');
        $this->assertCount(1, $notes);
        $this->assertStringContainsString('Q4', $notes[0]['note']);
        $this->assertStringNotContainsString("\xE2\x80\x93", $notes[0]['note']);
        $this->assertSame(1, (int)$notes[0]['created_by_id']);
    }

    public function testAddCourseSchedulingNoteEmptyFailsValidation(): void
    {
        $result = addCourseSchedulingNote($this->db, $this->plainUser(), 'COURSE001', '   ');
        $this->assertSame('validation_failed', $result['status']);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM course_scheduling_notes')->fetchColumn());
    }

    public function testEditCourseSchedulingNoteOwnerCanEdit(): void
    {
        addCourseSchedulingNote($this->db, $this->plainUser(), 'COURSE001', 'Original');
        $id = $this->lastSchedulingNoteId();

        $result = editCourseSchedulingNote($this->db, $this->plainUser(), 'COURSE001', $id, 'Edited');
        $this->assertSame('success', $result['status']);

        $note = $this->db->query("SELECT note, updated_at FROM course_scheduling_notes WHERE id=$id")->fetch();
        $this->assertSame('Edited', $note['note']);
        $this->assertNotNull($note['updated_at']);
    }

    public function testEditCourseSchedulingNoteNonOwnerNonAdminIsForbidden(): void
    {
        addCourseSchedulingNote($this->db, $this->plainUser(), 'COURSE001', 'Original');
        $id = $this->lastSchedulingNoteId();

        $result = editCourseSchedulingNote($this->db, $this->otherUser(), 'COURSE001', $id, 'Hacked');
        $this->assertSame('forbidden', $result['status']);

        $note = $this->db->query("SELECT note FROM course_scheduling_notes WHERE id=$id")->fetchColumn();
        $this->assertSame('Original', $note);
    }

    public function testSchedulingNoteOnAnotherCourseIsNotFoundEvenForAdmin(): void
    {
        addCourseSchedulingNote($this->db, $this->plainUser(), 'COURSE002', 'Elsewhere');
        $id = $this->lastSchedulingNoteId();

        $this->assertSame('not_found', editCourseSchedulingNote($this->db, $this->adminUser(), 'COURSE001', $id, 'Cross')['status']);
        $this->assertSame('not_found', deleteCourseSchedulingNote($this->db, $this->adminUser(), 'COURSE001', $id)['status']);
        $this->assertSame('Elsewhere', $this->db->query("SELECT note FROM course_scheduling_notes WHERE id=$id")->fetchColumn());
    }

    public function testDeleteCourseSchedulingNoteOwner(): void
    {
        addCourseSchedulingNote($this->db, $this->plainUser(), 'COURSE001', 'To remove');
        $id = $this->lastSchedulingNoteId();

        $result = deleteCourseSchedulingNote($this->db, $this->plainUser(), 'COURSE001', $id);
        $this->assertSame('success', $result['status']);

        $count = (int)$this->db->query("SELECT COUNT(*) FROM course_scheduling_notes WHERE id=$id")->fetchColumn();
        $this->assertSame(0, $count);
    }

    // ── Page actions: admin gates (#509) ────────────────────────────────────

    public function testOnlyAdminsCanUpdateTheConfig(): void
    {
        $input = ['frequency_id' => '', 'webinar_platform' => 'Teams', 'tech_support' => '', 'facilitator_signup' => ''];

        $this->assertSame('forbidden', updateCourseSchedulingConfig($this->db, $this->plainUser(), 'COURSE001', $input)['status']);
        $this->assertNull(getCourseSchedulingConfig($this->db, 'COURSE001'));

        $_SESSION = [];
        $this->assertSame('success', updateCourseSchedulingConfig($this->db, $this->adminUser(), 'COURSE001', $input)['status']);
    }

    public function testSaveConfigForUnknownCourseIsNotFound(): void
    {
        $result = saveCourseSchedulingConfig($this->db, 'NO_SUCH_COURSE', ['frequency_id' => '']);
        $this->assertSame('not_found', $result['status']);
    }

    public function testOnlyAdminsCanScheduleASeries(): void
    {
        $this->loadFixture('scheduling_data.sql');
        $result = scheduleCourseSeries($this->db, $this->plainUser(), 'COURSE003', '2', '');
        $this->assertSame('forbidden', $result['status']);
    }

    public function testScheduleSeriesWithoutATermFailsValidationInsteadOfSilentNoop(): void
    {
        $this->assertSame('validation_failed', scheduleCourseSeries($this->db, $this->adminUser(), 'COURSE003', '', '')['status']);
    }

    public function testScheduleSeriesMapsEngineOutcomes(): void
    {
        $this->loadFixture('scheduling_data.sql');
        $this->assertSame('not_found', scheduleCourseSeries($this->db, $this->adminUser(), 'COURSE003', '99', '')['status'], 'unknown term');
        $this->assertSame('validation_failed', scheduleCourseSeries($this->db, $this->adminUser(), 'COURSE003', '2', '')['status'], 'no frequency set');

        $monthlyId = (int)$this->db->query("SELECT id FROM scheduling_frequencies WHERE slug='monthly'")->fetchColumn();
        saveCourseSchedulingConfig($this->db, 'COURSE003', ['frequency_id' => (string)$monthlyId]);
        $result = scheduleCourseSeries($this->db, $this->adminUser(), 'COURSE003', '2', '3');
        $this->assertSame('success', $result['status']);
        $this->assertStringContainsString('created', $result['message']);
    }

    public function testSchedulingIsOnlyAvailableForLiveDeliveryWhenVisible(): void
    {
        $this->db->exec("UPDATE courses SET delivery_method_id = 5 WHERE course_id = 'COURSE001'"); // Webinar
        $this->db->exec("UPDATE courses SET delivery_method_id = 6 WHERE course_id = 'COURSE002'"); // eLearning

        $this->assertTrue(courseSchedulingAvailable($this->db, 'COURSE001', true));
        $this->assertFalse(courseSchedulingAvailable($this->db, 'COURSE001', false), 'feature hidden from this viewer');
        $this->assertFalse(courseSchedulingAvailable($this->db, 'COURSE002', true), 'no live sessions');
        $this->assertFalse(courseSchedulingAvailable($this->db, 'NO_SUCH_COURSE', true));
    }

    // ── Audit triggers ──────────────────────────────────────────────────────

    public function testAuditTriggerFiresOnSchedulingConfigUpdate(): void
    {
        $freqId = $this->weeklyFrequencyId();
        saveCourseSchedulingConfig($this->db, 'COURSE001', [
            'frequency_id' => (string)$freqId,
            'webinar_platform' => 'Teams',
            'tech_support' => '',
            'facilitator_signup' => '',
        ]);
        saveCourseSchedulingConfig($this->db, 'COURSE001', [
            'frequency_id' => (string)$freqId,
            'webinar_platform' => 'Zoom',
            'tech_support' => '',
            'facilitator_signup' => '',
        ]);

        $row = $this->db->query(
            "SELECT changes_json FROM audit_log WHERE entity_type='course_scheduling_config' AND action='update' ORDER BY id DESC LIMIT 1"
        )->fetch();
        $this->assertNotEmpty($row);
        $changes = json_decode($row['changes_json'], true);
        $this->assertArrayHasKey('webinar_platform', $changes);
        $this->assertSame('Teams', $changes['webinar_platform']['old']);
        $this->assertSame('Zoom', $changes['webinar_platform']['new']);
    }

    public function testAuditTriggerFiresOnSchedulingNoteInsertAndDelete(): void
    {
        addCourseSchedulingNote($this->db, $this->plainUser(), 'COURSE001', 'Audit this');
        $id = (int)$this->db->query("SELECT id FROM course_scheduling_notes ORDER BY id DESC LIMIT 1")->fetchColumn();

        $ins = $this->db->query(
            "SELECT context_json FROM audit_log WHERE entity_type='course_scheduling_notes' AND action='insert' ORDER BY id DESC LIMIT 1"
        )->fetchColumn();
        $this->assertNotNull($ins);
        $this->assertStringContainsString('Audit this', $ins);

        deleteCourseSchedulingNote($this->db, $this->plainUser(), 'COURSE001', $id);
        $del = $this->db->query(
            "SELECT context_json FROM audit_log WHERE entity_type='course_scheduling_notes' AND action='delete' ORDER BY id DESC LIMIT 1"
        )->fetchColumn();
        $this->assertNotNull($del);
        $this->assertStringContainsString('Audit this', $del);
    }

    // ── createCourseSeriesInTerm (tier 2 one-click auto-scheduling) ─────────

    public function testCreateCourseSeriesInTermHappyPath(): void
    {
        $this->loadFixture('scheduling_data.sql');
        $monthlyId = (int)$this->db->query("SELECT id FROM scheduling_frequencies WHERE slug='monthly'")->fetchColumn();

        // Course with monthly frequency, assigned to term 2 (Sep 1 - Dec 31)
        saveCourseSchedulingConfig($this->db, 'COURSE003', [
            'frequency_id' => (string)$monthlyId,
            'webinar_platform' => 'Teams',
            'tech_support' => '',
            'facilitator_signup' => '',
        ]);

        $result = createCourseSeriesInTerm($this->db, 'COURSE003', 2, 'TEST002');

        $this->assertSame('success', $result['type']);
        $this->assertGreaterThan(0, $result['count']);
        $this->assertNotEmpty($result['ids']);

        // All created rows share one series_id and belong to this course + term
        $rows = $this->db->query(
            "SELECT series_id, course_id, term_id, start_date FROM scheduling_classes
             WHERE id IN (" . implode(',', $result['ids']) . ")"
        )->fetchAll();
        $seriesIds = array_unique(array_column($rows, 'series_id'));
        $this->assertCount(1, $seriesIds);
        foreach ($rows as $r) {
            $this->assertSame('COURSE003', $r['course_id']);
            $this->assertSame(2, (int)$r['term_id']);
            // Within term window
            $this->assertGreaterThanOrEqual('2026-09-01', $r['start_date']);
            $this->assertLessThanOrEqual('2026-12-31', $r['start_date']);
        }
    }

    public function testCreateCourseSeriesInTermUsesCourseDefaultsAndAssignsFacilitators(): void
    {
        $this->loadFixture('scheduling_data.sql');
        $weeklyId = (int)$this->db->query("SELECT id FROM scheduling_frequencies WHERE slug='weekly'")->fetchColumn();

        // Add a Facilitator on the course team
        $this->db->exec(
            "INSERT INTO courses_people (course_id, person_id, role, date) VALUES ('COURSE003', 1, 'Facilitator', '2026-01-01')"
        );

        // Course times
        $this->db->exec(
            "UPDATE courses SET start_time='10:00', end_time='11:30', min_enroll=5, max_enroll=25 WHERE course_id='COURSE003'"
        );

        saveCourseSchedulingConfig($this->db, 'COURSE003', [
            'frequency_id' => (string)$weeklyId,
            'webinar_platform' => 'Zoom',
            'tech_support' => '',
            'facilitator_signup' => '',
        ]);

        $result = createCourseSeriesInTerm($this->db, 'COURSE003', 2, 'TEST002');
        $this->assertSame('success', $result['type']);

        $firstId = (int)$result['ids'][0];
        $row = $this->db->query("SELECT * FROM scheduling_classes WHERE id = $firstId")->fetch();
        $this->assertSame('10:00', $row['start_time']);
        $this->assertSame('11:30', $row['end_time']);
        $this->assertSame(5, (int)$row['min_enroll']);
        $this->assertSame(25, (int)$row['max_enroll']);

        // Facilitator TEST001 assigned to every class in the series
        $assignCount = (int)$this->db->query(
            "SELECT COUNT(*) FROM scheduling_assignments sa
             JOIN people p ON p.id = sa.person_id
             WHERE sa.scheduling_class_id IN (" . implode(',', $result['ids']) . ")
             AND p.IDIR = 'TEST001' COLLATE NOCASE AND sa.role = 'facilitator'"
        )->fetchColumn();
        $this->assertSame(count($result['ids']), $assignCount);
    }

    public function testCreateCourseSeriesInTermRejectsMissingFrequency(): void
    {
        $this->loadFixture('scheduling_data.sql');

        saveCourseSchedulingConfig($this->db, 'COURSE003', [
            'frequency_id' => '',
            'webinar_platform' => '',
            'tech_support' => '',
            'facilitator_signup' => '',
        ]);

        $result = createCourseSeriesInTerm($this->db, 'COURSE003', 2, 'TEST002');
        $this->assertSame('danger', $result['type']);
        $this->assertSame('no_frequency', $result['error_code']);
    }

    public function testCreateCourseSeriesInTermRejectsMissingConfig(): void
    {
        $this->loadFixture('scheduling_data.sql');
        $result = createCourseSeriesInTerm($this->db, 'COURSE003', 2, 'TEST002');
        $this->assertSame('danger', $result['type']);
        $this->assertSame('no_frequency', $result['error_code']);
    }

    public function testCreateCourseSeriesInTermRejectsFinalizedTerm(): void
    {
        $this->loadFixture('scheduling_data.sql');
        $this->db->exec("UPDATE scheduling_terms SET status='finalized' WHERE id=2");

        $weeklyId = (int)$this->db->query("SELECT id FROM scheduling_frequencies WHERE slug='weekly'")->fetchColumn();
        saveCourseSchedulingConfig($this->db, 'COURSE003', [
            'frequency_id' => (string)$weeklyId,
            'webinar_platform' => '',
            'tech_support' => '',
            'facilitator_signup' => '',
        ]);

        $result = createCourseSeriesInTerm($this->db, 'COURSE003', 2, 'TEST002');
        $this->assertSame('danger', $result['type']);
        $this->assertSame('term_locked', $result['error_code']);
    }

    public function testPickDefaultSeriesStartDateSkipsWeekend(): void
    {
        // 2026-05-02 is a Saturday → should advance to Monday 2026-05-04
        $this->assertSame('2026-05-04', pickDefaultSeriesStartDate('2026-05-02'));
        // Weekday stays put
        $this->assertSame('2026-05-04', pickDefaultSeriesStartDate('2026-05-04'));
        // Sunday → Monday
        $this->assertSame('2026-05-04', pickDefaultSeriesStartDate('2026-05-03'));
    }

    public function testPickDefaultSeriesStartDateWithPreferredWeekday(): void
    {
        // Term starts Mon 2026-05-04. First Wed on/after = 2026-05-06.
        $this->assertSame('2026-05-06', pickDefaultSeriesStartDate('2026-05-04', 3));
        // Same day if already matching: first Mon on/after Mon = same date.
        $this->assertSame('2026-05-04', pickDefaultSeriesStartDate('2026-05-04', 1));
        // Term starts Fri 2026-05-01. First Mon = 2026-05-04.
        $this->assertSame('2026-05-04', pickDefaultSeriesStartDate('2026-05-01', 1));
        // Term starts Sat 2026-05-02. First Thu = 2026-05-07.
        $this->assertSame('2026-05-07', pickDefaultSeriesStartDate('2026-05-02', 4));
    }

    public function testCreateCourseSeriesInTermHonorsPreferredWeekday(): void
    {
        $this->loadFixture('scheduling_data.sql');
        $weeklyId = (int)$this->db->query("SELECT id FROM scheduling_frequencies WHERE slug='weekly'")->fetchColumn();

        // Term 2 starts Tue 2026-09-01. Pick Thursday (dow=4) — first Thu in
        // that term is 2026-09-03. Weekly series should run Thursdays.
        saveCourseSchedulingConfig($this->db, 'COURSE003', [
            'frequency_id' => (string)$weeklyId,
            'webinar_platform' => 'Teams',
            'tech_support' => '',
            'facilitator_signup' => '',
        ]);

        $result = createCourseSeriesInTerm($this->db, 'COURSE003', 2, 'TEST002', 4);
        $this->assertSame('success', $result['type']);

        $dates = $this->db->query(
            "SELECT start_date FROM scheduling_classes
             WHERE id IN (" . implode(',', $result['ids']) . ")
             ORDER BY start_date"
        )->fetchAll(\PDO::FETCH_COLUMN);

        $this->assertSame('2026-09-03', $dates[0]);
        foreach ($dates as $d) {
            $this->assertSame(4, (int)date('N', strtotime($d)), "$d is not a Thursday");
        }
    }

    // ── Tier 3: smart placement helpers ─────────────────────────────────────

    public function testIsHolidayDate(): void
    {
        // tests/setup.sql creates the holiday_calendar table but does not
        // seed stat holidays — seed one inline.
        $this->db->exec("INSERT OR IGNORE INTO holiday_calendar (date, name) VALUES ('2026-07-01', 'Canada Day')");
        $this->assertTrue(isHolidayDate($this->db, '2026-07-01'));
        // Regular Wednesday is not
        $this->assertFalse(isHolidayDate($this->db, '2026-07-08'));
    }

    public function testFindNearestBusinessDayBumpsPastHoliday(): void
    {
        // 2026-09-07 is Labour Day (Monday) — must bump. Next business day is
        // 2026-09-08 (Tuesday).
        $this->db->exec("INSERT OR IGNORE INTO holiday_calendar (date, name) VALUES ('2026-09-07', 'Labour Day')");
        $this->assertSame('2026-09-08', findNearestBusinessDay($this->db, '2026-09-07'));
    }

    public function testFindNearestBusinessDayBumpsPastWeekend(): void
    {
        // Saturday 2026-05-02 → Monday 2026-05-04 (nearest business day, +2)
        $this->assertSame('2026-05-04', findNearestBusinessDay($this->db, '2026-05-02'));
        // Sunday 2026-05-03 → Monday 2026-05-04 (nearest business day, +1)
        $this->assertSame('2026-05-04', findNearestBusinessDay($this->db, '2026-05-03'));
    }

    public function testFindNearestBusinessDayPrefersCloserOffset(): void
    {
        // Block Monday 2026-07-06; nearest business day should be Tuesday (+1)
        // rather than Friday 2026-07-03 (-1 weekday) — wait, -1 day is Sunday.
        // So it must find Tuesday.
        $this->db->exec("INSERT OR IGNORE INTO holiday_calendar (date, name) VALUES ('2026-07-06', 'Synthetic')");
        $this->assertSame('2026-07-07', findNearestBusinessDay($this->db, '2026-07-06'));
    }

    public function testFindNearestBusinessDayReturnsNullWhenAllBlocked(): void
    {
        // Block five consecutive weekdays around 2026-07-13
        foreach (['2026-07-13','2026-07-14','2026-07-15','2026-07-16','2026-07-17'] as $d) {
            $this->db->exec("INSERT OR IGNORE INTO holiday_calendar (date, name) VALUES ('$d', 'Fake')");
        }
        $this->assertNull(findNearestBusinessDay($this->db, '2026-07-15', 3));
    }

    public function testFindAvailableSlotPrefersRequested(): void
    {
        $this->loadFixture('scheduling_data.sql');
        // 2026-09-15 is empty in term 2 — slot 1 should be free
        $this->assertSame(1, findAvailableSlot($this->db, 2, '2026-09-15', 1));
    }

    public function testFindAvailableSlotFallsBackToFirstFree(): void
    {
        $this->loadFixture('scheduling_data.sql');
        // Seed slot 1 on 2026-09-15 in term 2
        $this->db->exec(
            "INSERT INTO scheduling_classes (term_id, course_id, start_date, start_time, end_time, time_slot, platform, created_by)
             VALUES (2, 'COURSE001', '2026-09-15', '09:00', '12:00', 1, 'Teams', 'TEST002')"
        );
        // Preferred slot 1 is taken → next free is 2
        $this->assertSame(2, findAvailableSlot($this->db, 2, '2026-09-15', 1));
    }

    public function testFindAvailableSlotReturnsNullWhenAllTaken(): void
    {
        $this->loadFixture('scheduling_data.sql');
        for ($s = 1; $s <= 5; $s++) {
            $this->db->exec(
                "INSERT INTO scheduling_classes (term_id, course_id, start_date, start_time, end_time, time_slot, platform, created_by)
                 VALUES (2, 'COURSE001', '2026-09-15', '09:00', '12:00', $s, 'Teams', 'TEST002')"
            );
        }
        $this->assertNull(findAvailableSlot($this->db, 2, '2026-09-15', 1));
    }

    public function testFindAvailableSlotTreatsSecondDayOfMultiDayClassAsOccupied(): void
    {
        $this->loadFixture('scheduling_data.sql');
        $this->db->exec("UPDATE courses SET class_days = 'Mon Tue' WHERE course_id = 'COURSE001'");
        $this->db->exec(
            "INSERT INTO scheduling_classes (term_id, course_id, start_date, start_time, end_time, time_slot, platform, created_by)
             VALUES (2, 'COURSE001', '2026-09-15', '09:00', '12:00', 1, 'Teams', 'TEST002')"
        );

        $this->assertSame(2, findAvailableSlot($this->db, 2, '2026-09-16', 1, 1));
    }

    // ── Tier 3: createCourseSeriesInTerm smart placement ────────────────────

    public function testCreateCourseSeriesBumpsSeriesDateOffHoliday(): void
    {
        $this->loadFixture('scheduling_data.sql');
        $weeklyId = (int)$this->db->query("SELECT id FROM scheduling_frequencies WHERE slug='weekly'")->fetchColumn();

        // Term 2: 2026-09-01..2026-12-31. Series start defaults to 9/1 (Tue),
        // so weekly dates are Tuesdays. Seed a synthetic holiday on the second
        // Tuesday so the series has to bump it forward.
        $this->db->exec("INSERT OR IGNORE INTO holiday_calendar (date, name) VALUES ('2026-09-08', 'Synthetic Tue')");

        saveCourseSchedulingConfig($this->db, 'COURSE003', [
            'frequency_id' => (string)$weeklyId,
            'webinar_platform' => 'Teams',
            'tech_support' => '',
            'facilitator_signup' => '',
        ]);

        $result = createCourseSeriesInTerm($this->db, 'COURSE003', 2, 'TEST002');
        $this->assertSame('success', $result['type']);

        $dates = $this->db->query(
            "SELECT start_date FROM scheduling_classes
             WHERE id IN (" . implode(',', $result['ids']) . ")
             ORDER BY start_date"
        )->fetchAll(\PDO::FETCH_COLUMN);

        $this->assertNotContains('2026-09-08', $dates, 'Holiday date must not have a class');
        // Bumped day should be Wednesday 2026-09-09
        $this->assertContains('2026-09-09', $dates);
        $this->assertArrayHasKey('bumped', $result);
        $this->assertSame(1, $result['bumped']);
    }

    public function testCreateCourseSeriesAvoidsExistingSlotConflict(): void
    {
        $this->loadFixture('scheduling_data.sql');
        $weeklyId = (int)$this->db->query("SELECT id FROM scheduling_frequencies WHERE slug='weekly'")->fetchColumn();

        // Term 2 weekly series lands on Tuesdays from 2026-09-01. Pre-fill
        // slot 1 on Tue 2026-09-08 with an unrelated course so the new series
        // has to pick a different slot for that date.
        $this->db->exec(
            "INSERT INTO scheduling_classes (term_id, course_id, start_date, start_time, end_time, time_slot, platform, created_by)
             VALUES (2, 'COURSE001', '2026-09-08', '09:00', '12:00', 1, 'Teams', 'TEST002')"
        );

        saveCourseSchedulingConfig($this->db, 'COURSE003', [
            'frequency_id' => (string)$weeklyId,
            'webinar_platform' => 'Teams',
            'tech_support' => '',
            'facilitator_signup' => '',
        ]);

        $result = createCourseSeriesInTerm($this->db, 'COURSE003', 2, 'TEST002');
        $this->assertSame('success', $result['type']);

        // The 2026-09-08 class for COURSE003 should have been placed in slot 2+
        $row = $this->db->query(
            "SELECT time_slot FROM scheduling_classes
             WHERE term_id=2 AND course_id='COURSE003' AND start_date='2026-09-08'"
        )->fetch();
        $this->assertNotEmpty($row);
        $this->assertGreaterThan(1, (int)$row['time_slot']);
    }

    public function testCreateCourseSeriesAvoidsConflictOnSecondDayOfMultiDayCourse(): void
    {
        $this->loadFixture('scheduling_data.sql');
        $weeklyId = (int)$this->db->query("SELECT id FROM scheduling_frequencies WHERE slug='weekly'")->fetchColumn();

        $this->db->exec("UPDATE courses SET class_days = 'Mon Tue' WHERE course_id = 'COURSE003'");
        $this->db->exec(
            "INSERT INTO scheduling_classes (term_id, course_id, start_date, start_time, end_time, time_slot, platform, created_by)
             VALUES (2, 'COURSE001', '2026-09-02', '09:00', '12:00', 1, 'Teams', 'TEST002')"
        );

        saveCourseSchedulingConfig($this->db, 'COURSE003', [
            'frequency_id' => (string)$weeklyId,
            'webinar_platform' => 'Teams',
            'tech_support' => '',
            'facilitator_signup' => '',
        ]);

        $result = createCourseSeriesInTerm($this->db, 'COURSE003', 2, 'TEST002');
        $this->assertSame('success', $result['type']);

        $row = $this->db->query(
            "SELECT time_slot FROM scheduling_classes
             WHERE term_id = 2 AND course_id = 'COURSE003' AND start_date = '2026-09-01'"
        )->fetch();
        $this->assertNotEmpty($row);
        $this->assertGreaterThan(1, (int)$row['time_slot']);
    }

    public function testCreateCourseSeriesSkipsWhenNoSlotsAvailable(): void
    {
        $this->loadFixture('scheduling_data.sql');
        $weeklyId = (int)$this->db->query("SELECT id FROM scheduling_frequencies WHERE slug='weekly'")->fetchColumn();

        // Fill every slot on 2026-09-07 with unrelated classes AND block the
        // adjacent business days so there's no bump target.
        for ($s = 1; $s <= 5; $s++) {
            $this->db->exec(
                "INSERT INTO scheduling_classes (term_id, course_id, start_date, start_time, end_time, time_slot, platform, created_by)
                 VALUES (2, 'COURSE001', '2026-09-07', '09:00', '12:00', $s, 'Teams', 'TEST002')"
            );
        }
        foreach (['2026-09-04','2026-09-08','2026-09-09','2026-09-10'] as $d) {
            for ($s = 1; $s <= 5; $s++) {
                $this->db->exec(
                    "INSERT INTO scheduling_classes (term_id, course_id, start_date, start_time, end_time, time_slot, platform, created_by)
                     VALUES (2, 'COURSE002', '$d', '09:00', '12:00', $s, 'Zoom', 'TEST002')"
                );
            }
        }

        saveCourseSchedulingConfig($this->db, 'COURSE003', [
            'frequency_id' => (string)$weeklyId,
            'webinar_platform' => 'Teams',
            'tech_support' => '',
            'facilitator_signup' => '',
        ]);

        $result = createCourseSeriesInTerm($this->db, 'COURSE003', 2, 'TEST002');
        $this->assertSame('success', $result['type']);
        $this->assertArrayHasKey('skipped', $result);
        $this->assertGreaterThanOrEqual(1, $result['skipped']);

        // Specifically: no class for COURSE003 on 2026-09-07
        $count = (int)$this->db->query(
            "SELECT COUNT(*) FROM scheduling_classes
             WHERE term_id=2 AND course_id='COURSE003' AND start_date='2026-09-07'"
        )->fetchColumn();
        $this->assertSame(0, $count);
    }

    // ── helpers ─────────────────────────────────────────────────────────────

    private function weeklyFrequencyId(): int
    {
        $id = $this->db->query("SELECT id FROM scheduling_frequencies WHERE slug='weekly'")->fetchColumn();
        return (int)$id;
    }
}
