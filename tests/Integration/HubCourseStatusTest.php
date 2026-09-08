<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

class HubCourseStatusTest extends TestCase
{
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->db->exec("UPDATE people SET account_type = 'partner' WHERE id = 1");
        $this->db->exec("INSERT INTO partners (id, name, slug, status) VALUES (60, 'Hub Partner', 'hub-partner', 'active')");
        $this->db->exec("INSERT INTO partner_contacts (partner_id, person_id, role) VALUES (60, 1, 'CLP Admin')");
        $this->db->exec("UPDATE courses SET learninghub_partner_id = 60, platform = 'Other', hub_published = 1 WHERE course_id = 'COURSE001'");
    }

    private function postStatus(mixed $status, array $overrides = [], string $user = 'TEST001'): array
    {
        return $this->requestPage(
            'learninghub/partners/dashboard.php',
            ['partnerid' => 60],
            array_merge([
                'action' => 'update',
                'CourseID' => 'COURSE001',
                'CourseName' => 'Updated partner course',
                'Platform' => 'Other',
                'Status' => $status,
                'HubExpirationDate' => '',
                'csrf_token' => 'tok',
            ], $overrides),
            ['REMOTE_USER' => 'IDIR\\' . $user],
            ['csrf_token' => 'tok']
        );
    }

    public function testPartnerCanDeactivateWithoutExpirationAndFindCourseAgain(): void
    {
        $response = $this->postStatus('Inactive');
        $this->assertNull($response['error']);
        $course = $this->db->query("SELECT * FROM courses WHERE course_id = 'COURSE001'")->fetch();
        $this->assertSame('Inactive', $course['status']);
        $this->assertSame('', $course['hub_expires_at']);
        $this->assertSame(1, (int)$course['hub_published']);

        $hidden = $this->requestPage('learninghub/partners/dashboard.php', ['partnerid' => 60], [], ['REMOTE_USER' => 'IDIR\\TEST001']);
        $this->assertPageRenders($hidden);
        $this->assertStringNotContainsString('Updated partner course', $hidden['body']);
        $shown = $this->requestPage('learninghub/partners/dashboard.php', ['partnerid' => 60, 'show_inactive' => ''], [], ['REMOTE_USER' => 'IDIR\\TEST001']);
        $this->assertPageRenders($shown);
        $this->assertStringContainsString('Updated partner course', $shown['body']);
    }

    public static function transitionProvider(): array
    {
        return [
            'reactivate' => ['Inactive', 'Active', 'Active'],
            'keep active' => ['Active', 'Active', 'Active'],
            'keep inactive' => ['Inactive', 'Inactive', 'Inactive'],
            'draft cannot self-approve' => ['Draft', 'Active', 'Draft'],
            'request cannot self-approve' => ['Requested', 'Active', 'Requested'],
            'draft cannot bypass review through inactive' => ['Draft', 'Inactive', 'Draft'],
            'active cannot become deletable draft' => ['Active', 'Draft', 'Active'],
            'unknown status' => ['Active', 'Unexpected', 'Active'],
            'malformed status' => ['Active', ['Inactive'], 'Active'],
            'withdraw request' => ['Requested', 'Draft', 'Draft'],
            'submit draft' => ['Draft', 'Requested', 'Requested'],
        ];
    }

    /** @dataProvider transitionProvider */
    public function testStatusTransitions(string $before, mixed $requested, string $expected): void
    {
        $this->db->prepare("UPDATE courses SET status = ? WHERE course_id = 'COURSE001'")->execute([$before]);
        $response = $this->postStatus($requested);
        $this->assertNull($response['error']);
        $this->assertSame($expected, $this->db->query("SELECT status FROM courses WHERE course_id = 'COURSE001'")->fetchColumn());
    }

    public function testInvalidCsrfCannotDeactivate(): void
    {
        $response = $this->postStatus('Inactive', ['csrf_token' => 'wrong']);
        $this->assertSame(403, $response['status']);
        $this->assertSame('Active', $this->db->query("SELECT status FROM courses WHERE course_id = 'COURSE001'")->fetchColumn());
    }

    public function testUnrelatedUserCannotDeactivate(): void
    {
        $this->postStatus('Inactive', [], 'TEST003');
        $this->assertSame('Active', $this->db->query("SELECT status FROM courses WHERE course_id = 'COURSE001'")->fetchColumn());
    }

    public function testCourseMustBelongToSelectedPartner(): void
    {
        $this->postStatus('Inactive', ['CourseID' => 'COURSE002']);
        $this->assertSame('Active', $this->db->query("SELECT status FROM courses WHERE course_id = 'COURSE002'")->fetchColumn());
    }

    public function testElmCourseCannotBeChangedThroughForgedPost(): void
    {
        $this->db->exec("UPDATE courses SET platform = 'PSA Learning System' WHERE course_id = 'COURSE001'");
        $this->postStatus('Inactive');
        $course = $this->db->query("SELECT * FROM courses WHERE course_id = 'COURSE001'")->fetch();
        $this->assertSame('Active', $course['status']);
        $this->assertSame('PSA Learning System', $course['platform']);
        $this->assertSame('Test Course 1', $course['course_name']);
    }

    public function testEditFormShowsAvailabilityAndGuideForPartnerAccount(): void
    {
        $response = $this->requestPage('learninghub/partners/dashboard.php', ['partnerid' => 60, 'edit' => 'COURSE001'], [], ['REMOTE_USER' => 'IDIR\\TEST001']);
        $this->assertPageRenders($response);
        $this->assertStringContainsString('id="statusInactive" value="Inactive"', $response['body']);
        $this->assertStringContainsString('CLP Admin Guide', $response['body']);
    }

    public function testGuideIsReadableByPartnerAccount(): void
    {
        $response = $this->requestPage('learninghub/clp-admin-guide.php', [], [], ['REMOTE_USER' => 'IDIR\\TEST001']);
        $this->assertPageRenders($response);
        $this->assertStringContainsString('<h1>CLP Admin Guide</h1>', $response['body']);
        $this->assertStringContainsString('Inactive', $response['body']);
    }
}
