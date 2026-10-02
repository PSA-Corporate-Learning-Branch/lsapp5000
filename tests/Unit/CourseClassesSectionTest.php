<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/course/_classes.php';

/**
 * Course page Classes section (#509): view parsing, loader and template, each
 * without course.php or a session. Request-level behaviour lives in
 * Integration/CourseNavRequestTest.
 */
class CourseClassesSectionTest extends TestCase
{
    private const TODAY = '2026-10-02';

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        // Fixture classes are 2025 dates; start each test from a clean slate.
        $this->db->exec("DELETE FROM classes_people");
        $this->db->exec("DELETE FROM classes");
        $this->db->exec("UPDATE people SET preferred_name = 'Tess', last_name = 'Two' WHERE id = 2");
    }

    private function insertClass(string $id, ?string $start, string $courseId = 'COURSE001', string $status = 'Active', ?string $itemCode = null): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO classes (class_id, course_id, start_date, status, enrolled, max_enroll, venue_id, item_code) VALUES (?, ?, ?, ?, 5, 20, 1, ?)'
        );
        $stmt->execute([$id, $courseId, $start, $status, $itemCode]);
    }

    private function facilitate(string $classId, int $personId, ?string $endedAt = null): void
    {
        $stmt = $this->db->prepare(
            "INSERT INTO classes_people (class_id, role, person_id, date, ended_at) VALUES (?, 'Facilitator', ?, '2026-01-01', ?)"
        );
        $stmt->execute([$classId, $personId, $endedAt]);
    }

    /**
     * @param array<string, mixed> $get
     * @return array<string, mixed>
     */
    private function load(array $get = []): array
    {
        return courseClassesLoad($this->db, 'COURSE001', courseClassesView($get, self::TODAY), self::TODAY);
    }

    // ── View parsing ─────────────────────────────────────────────────────

    public function testViewDefaultsToUpcomingThisMonth(): void
    {
        $this->assertSame(['tab' => 'upcoming', 'year' => 2026, 'month' => 10], courseClassesView([], self::TODAY));
    }

    public function testViewRejectsUnknownSubTab(): void
    {
        $this->assertSame('upcoming', courseClassesView(['cl_tab' => 'bogus'], self::TODAY)['tab']);
        $this->assertSame('upcoming', courseClassesView(['cl_tab' => ['past']], self::TODAY)['tab']);
    }

    public function testViewWrapsMonthIntoAdjacentYear(): void
    {
        $this->assertSame(
            ['tab' => 'calendar', 'year' => 2025, 'month' => 12],
            courseClassesView(['cl_tab' => 'calendar', 'cl_month' => '0', 'cl_year' => '2026'], self::TODAY)
        );
        $this->assertSame(
            ['tab' => 'calendar', 'year' => 2027, 'month' => 1],
            courseClassesView(['cl_tab' => 'calendar', 'cl_month' => '13', 'cl_year' => '2026'], self::TODAY)
        );
    }

    // ── Loader ───────────────────────────────────────────────────────────

    public function testSplitsUpcomingAscendingAndPastDescending(): void
    {
        $this->insertClass('PAST_OLD', '2026-01-10');
        $this->insertClass('PAST_NEW', '2026-09-01');
        $this->insertClass('TODAY', self::TODAY);
        $this->insertClass('LATER', '2026-12-01');
        $this->insertClass('SOON', '2026-10-15');
        $this->insertClass('OTHER', '2026-11-01', 'COURSE002');

        $data = $this->load();

        $this->assertSame(5, $data['total']);
        $this->assertSame(['TODAY', 'SOON', 'LATER'], array_column($data['upcoming'], 'class_id'));
        $this->assertSame(['PAST_NEW', 'PAST_OLD'], array_column($data['past'], 'class_id'));
        $this->assertNull($data['calendar'], 'calendar grid is only built for the calendar view');
    }

    public function testUndatedClassCountsAsUpcoming(): void
    {
        $this->insertClass('TBD', null);

        $this->assertSame(['TBD'], array_column($this->load()['upcoming'], 'class_id'));
    }

    public function testResolvesCurrentFacilitatorsInOneLoad(): void
    {
        $this->insertClass('C1', '2026-10-20');
        $this->facilitate('C1', 2);
        $this->facilitate('C1', 3, '2026-05-01'); // ended — not shown

        $facilitators = $this->load()['upcoming'][0]['facilitators'];

        $this->assertSame([['idir' => 'TEST002', 'name' => 'Tess T']], $facilitators);
    }

    public function testCalendarGroupsTheMonthsClassesByDay(): void
    {
        $this->insertClass('OCT5A', '2026-10-05');
        $this->insertClass('OCT5B', '2026-10-05');
        $this->insertClass('OCT20', '2026-10-20');
        $this->insertClass('NOV1', '2026-11-01');

        $cal = $this->load(['cl_tab' => 'calendar'])['calendar'];

        $this->assertSame('October 2026', $cal['label']);
        $this->assertSame([5, 20], array_keys($cal['days']));
        $this->assertSame(['OCT5A', 'OCT5B'], array_column($cal['days'][5], 'class_id'));
        $this->assertSame(['year' => 2026, 'month' => 9], $cal['prev']);
        $this->assertSame(['year' => 2026, 'month' => 11], $cal['next']);
        $this->assertSame(4, $cal['firstDow'], 'Oct 1 2026 is a Thursday');
        $this->assertSame(31, $cal['daysInMonth']);
        $this->assertSame(2, $cal['todayDay']);
    }

    public function testCalendarForAnotherMonthHasNoToday(): void
    {
        $cal = $this->load(['cl_tab' => 'calendar', 'cl_month' => '11', 'cl_year' => '2026'])['calendar'];

        $this->assertSame(0, $cal['todayDay']);
    }

    // ── Template ─────────────────────────────────────────────────────────

    /** @param array<string, mixed> $get */
    private function render(array $get = []): string
    {
        $view = courseClassesView($get, self::TODAY);
        $data = courseClassesLoad($this->db, 'COURSE001', $view, self::TODAY);
        ob_start();
        courseClassesRender($data, ['base' => '/lsapp', 'courseId' => 'COURSE001', 'view' => $view]);
        return (string)ob_get_clean();
    }

    public function testRendersSubNavAndUpcomingTable(): void
    {
        $this->insertClass('SOON', '2026-10-15');
        $this->insertClass('PAST', '2026-01-15');
        $this->facilitate('SOON', 2);

        $html = $this->render();

        $this->assertStringStartsWith('<div id="course-classes-tabs">', trim($html));
        $this->assertStringContainsString('<nav aria-label="Class views">', $html);
        $this->assertStringContainsString('href="?id=COURSE001&amp;tab=classes&amp;cl_tab=past"', $html);
        $this->assertMatchesRegularExpression('#id="cl-tab-upcoming"[^>]*aria-current="page"#', $html);
        $this->assertStringContainsString('/lsapp/class.php?id=SOON', $html);
        $this->assertStringNotContainsString('class.php?id=PAST', $html);
        $this->assertStringContainsString('/lsapp/person.php?id=TEST002', $html);
        $this->assertStringContainsString('Tess T', $html);
        $this->assertStringContainsString('Oct 15, 2026', $html);
    }

    public function testTablesLeadWithItemCode(): void
    {
        $this->insertClass('SOON', '2026-10-15', itemCode: 'ITEM-1551-1');
        $this->insertClass('NOCODE', '2026-10-20');
        $this->insertClass('PAST', '2026-01-15', itemCode: 'ITEM-0042-3');

        $this->assertSame('ITEM-1551-1', $this->load()['upcoming'][0]['item_code']);

        foreach (['upcoming' => 'ITEM-1551-1', 'past' => 'ITEM-0042-3'] as $tab => $code) {
            $html = $this->render(['cl_tab' => $tab]);
            $this->assertMatchesRegularExpression(
                '#<thead>\s*<tr>\s*<th scope="col">Item Code</th>\s*<th scope="col">Date</th>#',
                $html,
                "$tab table leads with Item Code"
            );
            $this->assertStringContainsString('<code class="text-body-emphasis">' . $code . '</code>', $html);
        }
        $this->assertMatchesRegularExpression(
            '#<td><span class="text-body-secondary">—</span></td>\s*<td class="text-nowrap">\s*<a href="/lsapp/class.php\?id=NOCODE"#',
            $this->render(),
            'a class without an item code shows a dash'
        );
    }

    public function testRendersEmptyStatePerView(): void
    {
        $this->assertStringContainsString('No upcoming classes.', $this->render());
        $this->assertStringContainsString('No past classes.', $this->render(['cl_tab' => 'past']));
    }

    public function testCalendarKeepsMonthNavigationInsideTheClassesTab(): void
    {
        $this->insertClass('OCT5', '2026-10-05');

        $html = $this->render(['cl_tab' => 'calendar']);

        $this->assertStringContainsString('October 2026', $html);
        $this->assertStringContainsString('href="?id=COURSE001&amp;tab=classes&amp;cl_tab=calendar&amp;cl_month=9&amp;cl_year=2026"', $html);
        $this->assertStringContainsString('href="?id=COURSE001&amp;tab=classes&amp;cl_tab=calendar&amp;cl_month=11&amp;cl_year=2026"', $html);
        $this->assertStringContainsString('/lsapp/class.php?id=OCT5', $html);
    }

    public function testRendersWithoutADatabase(): void
    {
        $data = [
            'total' => 1,
            'upcoming' => [[
                'class_id' => 'X<1>', 'item_code' => 'I<&>', 'start_date' => '2026-10-15', 'location' => 'Hall & Annex',
                'status' => 'Active', 'enrolled' => 3, 'max_enroll' => 0, 'waitlisted' => 2,
                'facilitators' => [],
            ]],
            'past' => [],
            'calendar' => null,
        ];
        $saved = $GLOBALS['db'] ?? null;
        $GLOBALS['db'] = null;
        try {
            ob_start();
            courseClassesRender($data, ['base' => '/lsapp', 'courseId' => 'C1', 'view' => ['tab' => 'upcoming', 'year' => 2026, 'month' => 10]]);
            $html = (string)ob_get_clean();
        } finally {
            $GLOBALS['db'] = $saved;
        }

        $this->assertStringContainsString('class.php?id=X%3C1%3E', $html);
        $this->assertStringContainsString('Hall &amp; Annex', $html);
        $this->assertStringContainsString('3/?', $html);
        $this->assertStringContainsString('2 wait', $html);
        $this->assertStringContainsString('I&lt;&amp;&gt;', $html);
    }
}
