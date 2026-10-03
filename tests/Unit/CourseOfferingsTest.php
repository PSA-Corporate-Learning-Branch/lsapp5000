<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

require_once __DIR__ . '/../../includes/course/_offerings.php';
require_once __DIR__ . '/../../includes/course_offering_service.php';

/**
 * eLearning "current offering" (#441): a self-paced course still carries an
 * ELM class, but it is one long-running offering rather than an upcoming
 * session. The offering's code is bumped (ITEM-2740-1 → -2) with each
 * revision, and only one may be active at a time. Request behaviour lives in
 * Integration/CourseOfferingRequestTest.
 */
class CourseOfferingsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->db->exec(
            "INSERT INTO courses (course_id, course_name, status, delivery_method_id, platform, item_code)
             VALUES ('ELRN001', 'Self-paced Course', 'Active', 6, 'PSA Learning System', 'ITEM-2740'),
                    ('KEPL001', 'Kepler Course', 'Active', 6, 'Kepler', 'ITEM-9')"
        );
    }

    private function offering(string $classId, string $code, string $status, string $date): void
    {
        $this->db->prepare(
            "INSERT INTO classes (class_id, course_id, course_name, item_code, status, start_date, end_date, delivery_method)
             VALUES (?, 'ELRN001', 'Self-paced Course', ?, ?, ?, ?, 'eLearning')"
        )->execute([$classId, $code, $status, $date, $date]);
    }

    private function admin(): \Actor
    {
        return new \Actor('TEST002', 2, 2);
    }

    private function user(): \Actor
    {
        return new \Actor('TEST001', 1, 0);
    }

    /** @return array<string, mixed> */
    private function course(array $overrides = []): array
    {
        return $overrides + [
            'course_id' => 'ELRN001',
            'status' => 'Active',
            'platform' => 'PSA Learning System',
            'item_code' => 'ITEM-2740',
            'delivery_method_slug' => 'elearning',
        ];
    }

    /** @return array<string, mixed> */
    private function load(?\Actor $actor = null): array
    {
        $data = courseOfferingsLoad($this->db, $this->course(), $actor ?? $this->admin());
        $this->assertNotNull($data);
        return $data;
    }

    private function render(array $data): string
    {
        ob_start();
        courseOfferingsRender($data, ['base' => '/lsapp', 'courseId' => 'ELRN001', 'csrfToken' => 'tok-123']);
        return (string)ob_get_clean();
    }

    /** @return array<string, string> class_id => status */
    private function statuses(): array
    {
        return $this->db->query("SELECT class_id, status FROM classes WHERE course_id = 'ELRN001' ORDER BY class_id")
            ->fetchAll(\PDO::FETCH_KEY_PAIR);
    }

    // ── Which courses have offerings ───────────────────────────────────────

    public function testOnlySelfPacedElmCoursesHaveOfferings(): void
    {
        $psals = ['platform' => 'PSA Learning System'];
        $this->assertTrue(courseHasOfferings($psals + ['delivery_method_slug' => 'elearning']));
        $this->assertTrue(courseHasOfferings($psals + ['delivery_method_slug' => 'curated-pathway']));
        $this->assertFalse(courseHasOfferings($psals + ['delivery_method_slug' => 'webinar']));
        $this->assertFalse(courseHasOfferings($psals + ['delivery_method_slug' => 'blended']));
        $this->assertFalse(courseHasOfferings([]));
        $this->assertFalse(courseHasOfferings(['delivery_method_slug' => 'elearning', 'platform' => 'Kepler']));
        $this->assertNull(courseOfferingsLoad($this->db, $this->course(['delivery_method_slug' => 'webinar']), $this->admin()));
    }

    // ── Next code ──────────────────────────────────────────────────────────

    public function testFirstOfferingIsSuffixOne(): void
    {
        $this->assertSame('ITEM-2740-1', courseNextOfferingCode('ITEM-2740', []));
    }

    public function testNextCodeIsHighestSuffixPlusOneIgnoringOtherCodes(): void
    {
        // Gaps and out-of-order history: the highest suffix wins, and codes
        // from another item (ITEM-27400-9) or with no suffix never count.
        $codes = ['ITEM-2740-1', 'ITEM-2740-3', '', 'ITEM-27400-9', 'ITEM-2740', 'item-2740-2'];
        $this->assertSame('ITEM-2740-4', courseNextOfferingCode('ITEM-2740', $codes));
    }

    public function testNoCourseItemCodeMeansNoSuggestion(): void
    {
        $this->assertSame('', courseNextOfferingCode('', ['ITEM-2740-1']));
    }

    // ── Current offering and history ───────────────────────────────────────

    public function testCurrentIsTheActiveOfferingAndHistoryIsTheRestNewestFirst(): void
    {
        $this->offering('C1', 'ITEM-2740-1', 'Closed', '2024-01-10');
        $this->offering('C2', 'ITEM-2740-2', 'Active', '2025-03-01');
        $this->offering('C3', 'ITEM-2740-3', 'Pending', '2025-09-01');
        $this->offering('C4', '', 'Deleted', '2025-10-01');

        $data = $this->load();

        $this->assertSame('ITEM-2740-2', $data['current']['item_code']);
        $this->assertSame(['ITEM-2740-3', 'ITEM-2740-1'], array_column($data['earlier'], 'item_code'));
        $this->assertSame('ITEM-2740-4', $data['nextCode']);
        $this->assertFalse($data['warnMultiple']);
        $this->assertFalse($data['warnMissing']);
    }

    public function testMoreThanOneActiveWarnsAndTheNewestIsShownAsCurrent(): void
    {
        $this->offering('C6', 'ITEM-2740-6', 'Active', '2025-07-11');
        $this->offering('C8', 'ITEM-2740-8', 'Active', '2025-08-18');

        $data = $this->load();

        $this->assertSame('ITEM-2740-8', $data['current']['item_code']);
        $this->assertSame(2, $data['activeCount']);
        $this->assertTrue($data['warnMultiple']);
        $this->assertStringContainsString('2 active offerings', $this->render($data));
    }

    public function testActivePsalsCourseWithNoActiveOfferingWarns(): void
    {
        $this->offering('C1', 'ITEM-2740-1', 'Closed', '2024-01-10');

        $this->assertTrue($this->load()['warnMissing']);
    }

    public function testNoWarningWhenTheCourseIsNotActive(): void
    {
        $data = courseOfferingsLoad($this->db, $this->course(['status' => 'Inactive']), $this->admin());
        $this->assertNotNull($data);
        $this->assertFalse($data['warnMissing']);
    }

    public function testOfferingsAreAnElmConceptSoOtherPlatformsShowNothing(): void
    {
        // An offering is an ELM class; a Kepler or LearningHUB course has none.
        foreach (['Kepler', 'LearningHUB', ''] as $platform) {
            $this->assertNull(courseOfferingsLoad($this->db, $this->course(['platform' => $platform]), $this->admin()), $platform);
        }
    }

    // ── Render ─────────────────────────────────────────────────────────────

    public function testRenderShowsTheCurrentCodeWithCopyAndLinksTheClass(): void
    {
        $this->offering('C2', 'ITEM-2740-2', 'Active', '2025-03-01');

        $html = $this->render($this->load());

        $this->assertStringContainsString('<code class="text-body-emphasis">ITEM-2740-2</code>', $html);
        $this->assertStringContainsString('copy-value="ITEM-2740-2"', $html);
        $this->assertStringContainsString('href="/lsapp/class.php?id=C2"', $html);
    }

    public function testOnlyAdminsSeeTheNewOfferingForm(): void
    {
        $this->offering('C2', 'ITEM-2740-2', 'Active', '2025-03-01');

        $adminHtml = $this->render($this->load($this->admin()));
        $userHtml = $this->render($this->load($this->user()));

        $this->assertStringContainsString('name="action" value="add_offering"', $adminHtml);
        $this->assertStringContainsString('value="ITEM-2740-3"', $adminHtml);
        // Closing the current offering is the default.
        $this->assertMatchesRegularExpression('/name="close_current"[^>]*checked/', $adminHtml);
        $this->assertStringNotContainsString('add_offering', $userHtml);
        $this->assertStringNotContainsString('<dialog', $userHtml);
    }

    public function testNewOfferingFormIsANativeModalOpenedWithoutScript(): void
    {
        $this->offering('C2', 'ITEM-2740-2', 'Active', '2025-03-01');

        $html = $this->render($this->load());

        // Invoker commands open and close the <dialog> as a modal in plain HTML.
        $this->assertMatchesRegularExpression('/<dialog id="offering-ELRN001-dialog"[^>]*aria-labelledby="offering-ELRN001-title"/', $html);
        $this->assertMatchesRegularExpression('/<button type="button" commandfor="offering-ELRN001-dialog" command="show-modal"/', $html);
        $this->assertMatchesRegularExpression('/<button type="button" commandfor="offering-ELRN001-dialog" command="close"/', $html);
        $this->assertMatchesRegularExpression('/<dialog[^>]*>.*name="action" value="add_offering".*<\/dialog>/s', $html);
        $this->assertStringNotContainsString('<details class="mt-1">' . "\n" . '            <summary class="text-body-secondary">New offering', $html);
    }

    // ── Service ────────────────────────────────────────────────────────────

    public function testNonAdminIsRefused(): void
    {
        $result = createCourseOffering($this->db, $this->user(), 'ELRN001', 'ITEM-2740-1', '2026-01-05', true);

        $this->assertSame('forbidden', $result['status']);
        $this->assertSame([], $this->statuses());
    }

    public function testNewOfferingClosesEveryActiveOneByDefault(): void
    {
        $this->offering('C6', 'ITEM-2740-6', 'Active', '2025-07-11');
        $this->offering('C8', 'ITEM-2740-8', 'Active', '2025-08-18');

        $result = createCourseOffering($this->db, $this->admin(), 'ELRN001', 'ITEM-2740-9', '2026-01-05', true);

        $this->assertSame('success', $result['status'], $result['message']);
        $row = $this->db->query("SELECT * FROM classes WHERE item_code = 'ITEM-2740-9'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('Active', $row['status']);
        $this->assertSame('2026-01-05', $row['start_date']);
        $this->assertSame('2026-01-05', $row['end_date']);
        $this->assertSame('eLearning', $row['delivery_method']);
        $this->assertSame('Self-paced Course', $row['course_name']);
        $this->assertSame(2, (int)$row['requested_by_person_id']);
        $this->assertSame('Closed', $this->statuses()['C6']);
        $this->assertSame('Closed', $this->statuses()['C8']);
        $this->assertSame(1, $this->load()['activeCount']);
    }

    public function testKeepingTheCurrentOfferingStagesTheNewOneAsPending(): void
    {
        // Never two actives: if the current one stays open, the new one waits.
        $this->offering('C2', 'ITEM-2740-2', 'Active', '2025-03-01');

        $result = createCourseOffering($this->db, $this->admin(), 'ELRN001', 'ITEM-2740-3', '2026-01-05', false);

        $this->assertSame('success', $result['status'], $result['message']);
        $this->assertSame('Active', $this->statuses()['C2']);
        $this->assertSame('Pending', $this->db->query("SELECT status FROM classes WHERE item_code = 'ITEM-2740-3'")->fetchColumn());
    }

    public function testFirstOfferingIsActiveEvenWithoutClosing(): void
    {
        $result = createCourseOffering($this->db, $this->admin(), 'ELRN001', 'ITEM-2740-1', '2026-01-05', false);

        $this->assertSame('success', $result['status'], $result['message']);
        $this->assertSame('Active', $this->db->query("SELECT status FROM classes WHERE item_code = 'ITEM-2740-1'")->fetchColumn());
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function invalidOfferings(): iterable
    {
        yield 'blank code' => ['ELRN001', '  ', '2026-01-05'];
        yield 'bad date' => ['ELRN001', 'ITEM-2740-3', '2026-02-30'];
        yield 'code already used' => ['ELRN001', 'item-2740-2', '2026-01-05'];
        yield 'not a self-paced course' => ['COURSE001', 'ITEM-1-1', '2026-01-05'];
        yield 'not on PSA Learning System' => ['KEPL001', 'ITEM-9-1', '2026-01-05'];
    }

    /**
     * @dataProvider invalidOfferings
     */
    public function testInvalidOfferingsChangeNothing(string $courseId, string $code, string $date): void
    {
        $this->offering('C2', 'ITEM-2740-2', 'Active', '2025-03-01');
        $before = (int)$this->db->query('SELECT COUNT(*) FROM classes')->fetchColumn();

        $result = createCourseOffering($this->db, $this->admin(), $courseId, $code, $date, true);

        $this->assertSame('validation_failed', $result['status']);
        $this->assertSame($before, (int)$this->db->query('SELECT COUNT(*) FROM classes')->fetchColumn());
        $this->assertSame('Active', $this->statuses()['C2']);
    }

    public function testUnknownCourseIsNotFound(): void
    {
        $result = createCourseOffering($this->db, $this->admin(), 'NOPE', 'ITEM-1-1', '2026-01-05', true);

        $this->assertSame('not_found', $result['status']);
    }
}
