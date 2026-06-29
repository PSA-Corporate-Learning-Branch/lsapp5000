<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

/**
 * class_edit.php's "Assigned" admin control is now the people-picker (was a
 * <select> whose value was an idir). The picker submits a people.id, which the
 * UPDATE resolves into classes.assigned_person_id via resolvePersonId(). (#108)
 */
class ClassEditAssignedTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    public function testAssignedPickerStoresResolvedPersonId(): void
    {
        $response = $this->requestPage(
            'class_edit.php',
            ['id' => 'CLASS001'],
            [
                'csrf_token' => 'ce-csrf',
                'Status' => 'Active',
                'StartDate' => '2025-10-01',
                'EndDate' => '2025-10-02',
                'Assigned' => '2', // people.id from the picker
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'ce-csrf']
        );
        $this->assertContains($response['status'], [200, 302, 303]);

        $assigned = $this->db->query(
            "SELECT assigned_person_id FROM classes WHERE class_id = 'CLASS001'"
        )->fetchColumn();
        $this->assertSame(2, (int) $assigned);
    }

    public function testBlankAssignedClearsToNull(): void
    {
        // Pre-assign, then submit an empty pick — the class becomes unassigned.
        $this->db->exec("UPDATE classes SET assigned_person_id = 2 WHERE class_id = 'CLASS001'");

        $this->requestPage(
            'class_edit.php',
            ['id' => 'CLASS001'],
            [
                'csrf_token' => 'ce-csrf',
                'Status' => 'Active',
                'StartDate' => '2025-10-01',
                'EndDate' => '2025-10-02',
                'Assigned' => '',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'ce-csrf']
        );

        $assigned = $this->db->query(
            "SELECT assigned_person_id FROM classes WHERE class_id = 'CLASS001'"
        )->fetchColumn();
        $this->assertNull($assigned);
    }

    public function testEditFormRendersPickerNotSelect(): void
    {
        $response = $this->requestPage('class_edit.php', ['id' => 'CLASS001'], [], ['REMOTE_USER' => 'IDIR\\TEST002']);
        $this->assertContains($response['status'], [200, 302, 303]);
        if ($response['status'] === 200) {
            $this->assertStringContainsString('<people-picker', $response['body']);
            $this->assertStringContainsString('name="Assigned"', $response['body']);
            $this->assertStringContainsString('data-autosubmit="off"', $response['body']);
        }
    }
}
