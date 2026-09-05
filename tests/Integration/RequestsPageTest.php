<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

class RequestsPageTest extends TestCase
{
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->db->exec("UPDATE courses SET platform = 'PSA Learning System', delivery_method_id = 3 WHERE course_id = 'COURSE001'");
        $this->db->exec("UPDATE courses SET platform = 'PSA Learning System', delivery_method_id = 4 WHERE course_id = 'COURSE002'");
        $this->db->exec("UPDATE classes SET status = 'Inactive' WHERE class_id = 'CLASS003'");
        $tomorrow = new \DateTimeImmutable('tomorrow');
        $this->db->prepare('UPDATE classes SET start_date = ?, end_date = ?')
            ->execute([$tomorrow->format('Y-m-d'), $tomorrow->format('Y-m-d')]);
    }

    public function testPageSeparatesCourseAndClassRequests(): void
    {
        $response = $this->requestPage('requests.php');
        $this->assertPageRenders($response);
        $html = $response['body'];
        $this->assertStringContainsString('id="course-requests"', $html);
        $this->assertStringContainsString('id="class-requests"', $html);
        $this->assertStringContainsString('Request a New Course', $html);
        $this->assertStringContainsString('Change a Course', $html);
        $this->assertStringContainsString('New Class Offering', $html);
        $this->assertStringContainsString('Change a Class', $html);
        $this->assertStringNotContainsString('Existing Courses and Classes', $html);

        $dom = new \DOMDocument();
        @$dom->loadHTML($html);
        $xpath = new \DOMXPath($dom);
        $this->assertSame(1, $xpath->query('//select[@id="new-class-course"]//option[@value="COURSE001"]')->length);
        $this->assertSame(0, $xpath->query('//select[@id="new-class-course"]//option[@value="COURSE002"]')->length);
        $this->assertSame(1, $xpath->query('//select[@id="change-course"]//option[@value="COURSE002"]')->length);
        $this->assertSame(1, $xpath->query('//select[@id="change-class-course"]//option[@value="COURSE001"]')->length);
        $this->assertSame(0, $xpath->query('//select[@id="change-class-course"]//option[@value="COURSE002"]')->length);
    }

    public function testCourseSelectionLoadsOnlyItsAvailableClassesInline(): void
    {
        $response = $this->requestPage('requests.php', ['change_course' => 'COURSE001'], [], ['HTTP_HX_REQUEST' => 'true']);
        $this->assertPageRenders($response);
        $this->assertStringContainsString('id="class-change-flow"', $response['body']);
        $this->assertStringContainsString('value="CLASS001"', $response['body']);
        $this->assertStringNotContainsString('value="CLASS002"', $response['body']);
        $this->assertStringNotContainsString('value="CLASS003"', $response['body']);
        $this->assertStringNotContainsString('<!doctype', strtolower($response['body']));
        $this->assertStringNotContainsString('id="sr-form"', $response['body']);
    }

    public function testClassSelectionLoadsSharedFormInline(): void
    {
        $response = $this->requestPage('requests.php', ['change_course' => 'COURSE001', 'classid' => 'CLASS001'], [], ['HTTP_HX_REQUEST' => 'true']);
        $this->assertPageRenders($response);
        $html = $response['body'];
        $this->assertStringNotContainsString('<!doctype', strtolower($html));
        $this->assertStringContainsString('action="/lsapp/class.php?id=CLASS001"', $html);
        $this->assertStringContainsString('name="RequestType"', $html);
        $this->assertStringContainsString('name="Request"', $html);
        $this->assertStringContainsString('name="Scheduled"', $html);
        $this->assertStringContainsString('name="csrf_token"', $html);
    }

    public function testOfferingsTableIncludesOnlyActiveAndRequestedClasses(): void
    {
        $this->db->exec("UPDATE classes SET status = 'Requested' WHERE class_id = 'CLASS003'");
        $this->db->exec("UPDATE classes SET item_code = 'ITEM-001', delivery_method = 'Webinar', webinar_link = 'https://teams.microsoft.com/l/test' WHERE class_id = 'CLASS001'");
        foreach (['Inactive', 'Closed', 'Cancelled', 'Deleted', 'Pending', 'Concluded'] as $status) {
            $this->db->prepare('INSERT INTO classes (class_id, course_id, status, start_date) VALUES (?, ?, ?, ?)')
                ->execute(['EXCLUDED-' . $status, 'COURSE001', $status, (new \DateTimeImmutable('tomorrow'))->format('Y-m-d')]);
        }
        $response = $this->requestPage('requests.php', ['change_course' => 'COURSE001'], [], ['HTTP_HX_REQUEST' => 'true']);
        $this->assertPageRenders($response);
        $dom = new \DOMDocument();
        @$dom->loadHTML($response['body']);
        $xpath = new \DOMXPath($dom);
        $this->assertSame(0, $xpath->query('//select[@name="classid"]')->length);
        $buttons = $xpath->query('//table//button[@name="classid"]');
        $this->assertSame(2, $buttons->length);
        $ids = [];
        foreach ($buttons as $button) {
            $ids[] = $button->getAttribute('value');
        }
        $this->assertEqualsCanonicalizing(['CLASS001', 'CLASS003'], $ids);
        $this->assertSame(1, $xpath->query('//table//th[@scope="col" and text()="Item code"]')->length);
        $this->assertSame(1, $xpath->query('//table//th[@scope="col" and text()="Date"]')->length);
        $this->assertSame(0, $xpath->query('//table//th[@scope="col" and text()="Status"]')->length);
        $activeRow = '//tr[.//button[@value="CLASS001"]]';
        $requestedRow = '//tr[.//button[@value="CLASS003"]]';
        $this->assertSame('ITEM-001', trim($xpath->evaluate('string(' . $activeRow . '/th)')));
        $this->assertSame('Microsoft Teams', trim($xpath->evaluate('string(' . $activeRow . '/td[2])')));
        $this->assertSame(0, $xpath->query($activeRow . '//span[contains(@class,"badge")]')->length);
        $this->assertSame(1, $xpath->query($requestedRow . '/th/span[contains(@class,"badge") and text()="Requested"]')->length);
        $this->assertSame('Test Venue 1, Victoria', trim($xpath->evaluate('string(' . $requestedRow . '/td[2])')));

        $excluded = $this->requestPage('requests.php', ['change_course' => 'COURSE001', 'classid' => 'EXCLUDED-Cancelled']);
        $this->assertPageRenders($excluded);
        $this->assertStringNotContainsString('id="sr-form"', $excluded['body']);
    }

    public function testOfferingsIncludeOnlyTodayAndFutureDatesInAscendingOrder(): void
    {
        $this->db->exec("UPDATE classes SET status = 'Inactive' WHERE course_id = 'COURSE001'");
        $today = new \DateTimeImmutable('today');
        $dates = [
            'OLD' => $today->modify('-30 days')->format('Y-m-d'),
            'FAR' => $today->modify('+30 days')->format('Y-m-d'),
            'UNDATED' => null,
            'YESTERDAY' => $today->modify('-1 day')->format('Y-m-d'),
            'NEAR' => $today->modify('+1 day')->format('Y-m-d'),
            'TODAY' => $today->format('Y-m-d'),
        ];
        $stmt = $this->db->prepare("INSERT INTO classes (class_id, course_id, status, start_date) VALUES (?, 'COURSE001', 'Requested', ?)");
        foreach ($dates as $id => $date) {
            $stmt->execute([$id, $date]);
        }
        $response = $this->requestPage('requests.php', ['change_course' => 'COURSE001'], [], ['HTTP_HX_REQUEST' => 'true']);
        $this->assertPageRenders($response);
        $dom = new \DOMDocument();
        @$dom->loadHTML($response['body']);
        $xpath = new \DOMXPath($dom);
        $ids = [];
        foreach ($xpath->query('//table//button[@name="classid"]') as $button) {
            $ids[] = $button->getAttribute('value');
        }
        $this->assertSame(['TODAY', 'NEAR', 'FAR'], $ids);
        $past = $this->requestPage('requests.php', ['change_course' => 'COURSE001', 'classid' => 'YESTERDAY'], [], ['HTTP_HX_REQUEST' => 'true']);
        $this->assertPageRenders($past);
        $this->assertStringNotContainsString('id="sr-form"', $past['body']);
    }

    public function testSelectionWorksWithoutHtmx(): void
    {
        $response = $this->requestPage('requests.php', ['change_course' => 'COURSE001', 'classid' => 'CLASS001']);
        $this->assertPageRenders($response);
        $this->assertStringContainsString('<!doctype', strtolower($response['body']));
        $this->assertStringContainsString('id="sr-form"', $response['body']);
    }

    public function testChangingCourseDoesNotShowStaleClassForm(): void
    {
        $this->db->exec("UPDATE courses SET delivery_method_id = 5 WHERE course_id = 'COURSE002'");
        $response = $this->requestPage('requests.php', ['change_course' => 'COURSE002', 'classid' => 'CLASS001'], [], ['HTTP_HX_REQUEST' => 'true']);
        $this->assertPageRenders($response);
        $this->assertStringNotContainsString('id="sr-form"', $response['body']);
        $this->assertStringContainsString('value="CLASS002"', $response['body']);
    }

    public function testElearningCourseCannotLoadClassChangeForm(): void
    {
        $response = $this->requestPage('requests.php', ['change_course' => 'COURSE002', 'classid' => 'CLASS002'], [], ['HTTP_HX_REQUEST' => 'true']);
        $this->assertPageRenders($response);
        $this->assertStringNotContainsString('value="CLASS002"', $response['body']);
        $this->assertStringNotContainsString('id="sr-form"', $response['body']);
    }

    public function testHtmxHistoryCacheMissReturnsFullPage(): void
    {
        $response = $this->requestPage('requests.php', ['change_course' => 'COURSE001', 'classid' => 'CLASS001'], [], [
            'HTTP_HX_REQUEST' => 'true', 'HTTP_HX_HISTORY_RESTORE_REQUEST' => 'true',
        ]);
        $this->assertPageRenders($response);
        $this->assertStringContainsString('<!doctype', strtolower($response['body']));
        $this->assertStringContainsString('id="sr-form"', $response['body']);
    }

    public function testNoOfferingsExplainsEmptyState(): void
    {
        $this->db->exec("UPDATE classes SET status = 'Inactive' WHERE course_id = 'COURSE001'");
        $response = $this->requestPage('requests.php', ['change_course' => 'COURSE001']);
        $this->assertPageRenders($response);
        $this->assertStringContainsString('No class offerings are available', $response['body']);
        $this->assertStringNotContainsString('id="sr-form"', $response['body']);
    }

    public function testUnavailableCourseCannotLoadAClass(): void
    {
        $this->db->exec("UPDATE courses SET status = 'Inactive' WHERE course_id = 'COURSE001'");
        $response = $this->requestPage('requests.php', ['change_course' => 'COURSE001', 'classid' => 'CLASS001'], [], ['HTTP_HX_REQUEST' => 'true']);
        $this->assertPageRenders($response);
        $this->assertStringNotContainsString('id="sr-form"', $response['body']);
    }

    public function testNewClassRouteIsPreserved(): void
    {
        $response = $this->requestPage('requests.php', [], ['courseid' => 'COURSE001', 'categoryid' => 'New Class Date', 'csrf_token' => 'tok'], [], ['csrf_token' => 'tok']);
        $this->assertSame('/lsapp/class-bulk-insert.php?courseid=COURSE001', $response['redirect']);
    }

    public function testCourseChangeRouteIsPreserved(): void
    {
        $response = $this->requestPage('requests.php', [], ['courseid' => 'COURSE001', 'categoryid' => 'Course Change', 'csrf_token' => 'tok'], [], ['csrf_token' => 'tok']);
        $this->assertSame('/lsapp/course-changes/create.php?courseid=COURSE001', $response['redirect']);
    }

    public function testSubmittingSharedFormCreatesRequestAndRedirectsToClass(): void
    {
        $response = $this->requestPage('class.php', ['id' => 'CLASS001'], [
            'action' => 'create_sr', 'RequestType' => 'Venue', 'Request' => 'Please use the larger room.',
            'Scheduled' => '2026-10-01', 'csrf_token' => 'tok',
        ], [], ['csrf_token' => 'tok']);
        $this->assertSame('class.php?id=CLASS001', $response['redirect']);
        $row = $this->db->query("SELECT * FROM classes_changes WHERE class_id = 'CLASS001'")->fetch();
        $this->assertSame('Venue', $row['request_type']);
        $this->assertSame('Please use the larger room.', $row['request']);
        $this->assertSame('2026-10-01', $row['scheduled']);
        $this->assertSame(1, (int)$row['requested_by_person_id']);
    }

    public function testSharedFormStillRendersOnClassPage(): void
    {
        $response = $this->requestPage('class.php', ['id' => 'CLASS001']);
        $this->assertPageRenders($response);
        $this->assertStringContainsString('id="sr-form"', $response['body']);
        $this->assertSame(1, substr_count($response['body'], 'name="Request"'));
    }

    public function testInvalidCsrfCannotCreateServiceRequest(): void
    {
        $response = $this->requestPage('class.php', ['id' => 'CLASS001'], [
            'action' => 'create_sr', 'RequestType' => 'Cancel', 'Request' => 'Cancel this class.', 'csrf_token' => 'wrong',
        ], [], ['csrf_token' => 'tok']);
        $this->assertSame(403, $response['status']);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM classes_changes')->fetchColumn());
    }
}
