<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/class_service.php';

/**
 * Bulk class-date requests (class-bulk-insert.php) parse POST arrays into per-row
 * records, validate them against delivery-method rules (past dates blocked,
 * end-after-start, min<=max, conditional required fields), and insert the valid
 * rows as 'Requested' classes with per-row facilitators — returning a structured
 * summary used for the completion view and the requestor email.
 */
class ClassBulkRequestServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    private function futureDate(int $days = 30): string
    {
        return date('Y-m-d', strtotime("+{$days} days"));
    }

    private function pastDate(int $days = 5): string
    {
        return date('Y-m-d', strtotime("-{$days} days"));
    }

    // ── parse ────────────────────────────────────────────────────────────

    public function testParseZipsPositionalAndKeyedFields(): void
    {
        // Keys 1 and 3 (no 2): a middle row was removed; positional arrays stay
        // aligned with RowKey[], keyed fields ride their own key. (#108)
        $rows = parseBulkClassRequestRows([
            'StartDate' => ['2030-01-05', '2030-01-12'],
            'StartTime' => ['08:30', '09:00'],
            'EndTime' => ['16:30', '17:00'],
            'MinEnroll' => ['5', '6'],
            'MaxEnroll' => ['20', '25'],
            'WebinarLink' => ['', 'https://example.com/webinar'],
            'VenueCity' => ['TBD - Victoria', ''],
            'RequestNotes' => ['first note', 'second note'],
            'RowKey' => ['1', '3'],
            'Dedicated' => ['3' => 'Dedicated'],
            'Facilitating' => ['1' => ['2'], '3' => ['3']],
        ]);

        $this->assertCount(2, $rows);
        $this->assertSame('2030-01-05', $rows[0]['start_date']);
        $this->assertSame('ELM', $rows[0]['dedicated'], 'row keyed 1 is not dedicated');
        $this->assertSame(['2'], $rows[0]['facilitators']);
        $this->assertSame('first note', $rows[0]['notes']);

        $this->assertSame('2030-01-12', $rows[1]['start_date']);
        $this->assertSame('Dedicated', $rows[1]['dedicated'], 'row keyed 3 is dedicated by key, not position');
        $this->assertSame(['3'], $rows[1]['facilitators']);
        $this->assertSame('https://example.com/webinar', $rows[1]['webinar_link']);
    }

    public function testBlankRowDetection(): void
    {
        $rows = parseBulkClassRequestRows([
            'StartDate' => [''],
            'RowKey' => ['1'],
        ]);
        $this->assertTrue(bulkClassRequestRowIsBlank($rows[0]));

        $withNote = parseBulkClassRequestRows([
            'StartDate' => [''],
            'RequestNotes' => ['I forgot the date'],
            'RowKey' => ['1'],
        ]);
        $this->assertFalse(bulkClassRequestRowIsBlank($withNote[0]), 'a row with notes is not blank');
    }

    // ── validate ─────────────────────────────────────────────────────────

    private function rule(array $overrides = []): array
    {
        return array_merge([
            'require_times' => true,
            'require_webinar_link' => false,
            'require_venue_city' => false,
            'webinar_label' => 'Webinar',
        ], $overrides);
    }

    private function row(array $overrides = []): array
    {
        return array_merge([
            'row_key' => '1',
            'start_date' => $this->futureDate(),
            'start_time' => '08:30',
            'end_time' => '16:30',
            'min_enroll' => 5,
            'max_enroll' => 20,
            'dedicated' => 'ELM',
            'webinar_link' => '',
            'venue_city' => '',
            'notes' => '',
            'facilitators' => [],
        ], $overrides);
    }

    public function testValidRowPasses(): void
    {
        $result = validateBulkClassRequests([$this->row()], $this->rule());
        $this->assertSame([], $result['errors']);
        $this->assertCount(1, $result['valid']);
    }

    public function testPastDateIsBlocked(): void
    {
        $result = validateBulkClassRequests([$this->row(['start_date' => $this->pastDate()])], $this->rule());
        $this->assertNotEmpty($result['errors']);
        $this->assertStringContainsStringIgnoringCase('past', implode(' ', $result['errors']));
        $this->assertCount(0, $result['valid']);
    }

    public function testEndTimeMustBeAfterStart(): void
    {
        $result = validateBulkClassRequests([$this->row(['start_time' => '10:00', 'end_time' => '09:00'])], $this->rule());
        $this->assertNotEmpty($result['errors']);
        $this->assertStringContainsStringIgnoringCase('end time', implode(' ', $result['errors']));
    }

    public function testEqualStartEndTimeIsBlocked(): void
    {
        $result = validateBulkClassRequests([$this->row(['start_time' => '09:00', 'end_time' => '09:00'])], $this->rule());
        $this->assertNotEmpty($result['errors']);
    }

    public function testMinCannotExceedMax(): void
    {
        $result = validateBulkClassRequests([$this->row(['min_enroll' => 30, 'max_enroll' => 10])], $this->rule());
        $this->assertNotEmpty($result['errors']);
        $this->assertStringContainsStringIgnoringCase('minimum', implode(' ', $result['errors']));
    }

    public function testWebinarLinkRequiredWhenRuleSet(): void
    {
        $result = validateBulkClassRequests(
            [$this->row(['webinar_link' => ''])],
            $this->rule(['require_webinar_link' => true])
        );
        $this->assertNotEmpty($result['errors']);
        $this->assertStringContainsStringIgnoringCase('link', implode(' ', $result['errors']));
    }

    public function testInvalidWebinarLinkIsRejected(): void
    {
        $result = validateBulkClassRequests(
            [$this->row(['webinar_link' => 'not a url'])],
            $this->rule(['require_webinar_link' => true])
        );
        $this->assertNotEmpty($result['errors']);
    }

    public function testOptionalButMalformedWebinarLinkIsRejected(): void
    {
        // Even when a link is not required, a provided value must be a real URL.
        $result = validateBulkClassRequests(
            [$this->row(['webinar_link' => 'not a url'])],
            $this->rule(['require_webinar_link' => false])
        );
        $this->assertNotEmpty($result['errors']);
        $this->assertStringContainsStringIgnoringCase('valid URL', implode(' ', $result['errors']));
    }

    public function testVenueCityRequiredWhenRuleSet(): void
    {
        $result = validateBulkClassRequests(
            [$this->row(['venue_city' => ''])],
            $this->rule(['require_venue_city' => true, 'require_times' => true])
        );
        $this->assertNotEmpty($result['errors']);
        $this->assertStringContainsStringIgnoringCase('city', implode(' ', $result['errors']));
    }

    public function testAllBlankRowsProduceError(): void
    {
        $rows = parseBulkClassRequestRows(['StartDate' => ['', ''], 'RowKey' => ['1', '2']]);
        $result = validateBulkClassRequests($rows, $this->rule());
        $this->assertNotEmpty($result['errors']);
        $this->assertCount(0, $result['valid']);
    }

    public function testPartialRowWithoutDateIsSurfacedNotDropped(): void
    {
        // A row with facilitators/notes but no date must be flagged, not silently
        // skipped — otherwise the created count differs from what was typed.
        $rows = parseBulkClassRequestRows([
            'StartDate' => [$this->futureDate(), ''],
            'RowKey' => ['1', '2'],
            'RequestNotes' => ['', 'I have a facilitator but forgot the date'],
            'Facilitating' => ['2' => ['3']],
        ]);
        $result = validateBulkClassRequests($rows, $this->rule());
        $this->assertNotEmpty($result['errors']);
        $this->assertStringContainsStringIgnoringCase('date', implode(' ', $result['errors']));
    }

    public function testElearningSkipsTimeAndEnrollmentValidation(): void
    {
        // Self-paced deliveries don't render times/enrollment; require_times=false.
        $result = validateBulkClassRequests(
            [$this->row(['start_time' => '', 'end_time' => '', 'min_enroll' => 0, 'max_enroll' => 0])],
            $this->rule(['require_times' => false])
        );
        $this->assertSame([], $result['errors']);
    }

    // ── create ───────────────────────────────────────────────────────────

    public function testCreateInsertsRequestedClassesWithFacilitators(): void
    {
        $course = $this->db->query("SELECT * FROM courses WHERE course_id = 'COURSE001'")->fetch(\PDO::FETCH_ASSOC);
        $rows = [
            $this->row(['start_date' => $this->futureDate(10), 'facilitators' => ['2']]),
            $this->row(['row_key' => '2', 'start_date' => $this->futureDate(17), 'dedicated' => 'Dedicated', 'facilitators' => ['3']]),
        ];

        $result = createBulkClassRequests($this->db, 'COURSE001', $course, $rows, 'TEST002');

        $this->assertSame(2, $result['count']);
        $this->assertSame('success', $result['type']);
        $this->assertCount(2, $result['created']);

        $classes = $this->db->query("
            SELECT class_id, status, dedicated, requested_by_person_id, start_date
            FROM classes WHERE course_id = 'COURSE001' AND status = 'Requested'
            ORDER BY start_date
        ")->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(2, $classes);
        $this->assertSame('Requested', $classes[0]['status']);
        $this->assertSame(2, (int)$classes[0]['requested_by_person_id'], 'requestor resolved from IDIR');
        $this->assertSame('Dedicated', $classes[1]['dedicated']);

        // Facilitators stored per class.
        $facCount = (int)$this->db->query("
            SELECT COUNT(*) FROM classes_people cp
            JOIN classes cl ON cl.class_id = cp.class_id
            WHERE cl.course_id = 'COURSE001' AND cp.role = 'Facilitator'
        ")->fetchColumn();
        $this->assertSame(2, $facCount);

        // Summary carries resolved facilitator names for the completion view/email.
        $names = array_merge(...array_map(fn($c) => $c['facilitator_names'], $result['created']));
        $this->assertContains('Test User 2', $names);
        $this->assertContains('Test User 3', $names);
    }

    // ── email summary builders ───────────────────────────────────────────

    public function testEmailHtmlTableEscapesCellValues(): void
    {
        $created = [[
            'class_id' => 'X-0',
            'start_date' => '2030-01-05',
            'times' => '08:30 - 16:30',
            'dedicated' => 'ELM',
            'venue_city' => '',
            'webinar_link' => '',
            'min_enroll' => 5,
            'max_enroll' => 20,
            'notes' => '<script>alert(1)</script>',
            'facilitator_names' => ['Test User 2'],
        ]];
        $html = buildBulkRequestEmailHtmlTable($created);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html, 'notes must be escaped');
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringContainsString('Test User 2', $html);
    }
}
