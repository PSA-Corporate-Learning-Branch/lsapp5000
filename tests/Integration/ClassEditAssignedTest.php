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
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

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

    public function testFacilitatorsMultiPickerStoresPeopleIds(): void
    {
        // The multi-picker rows submit Facilitating[] = people.ids. (#108)
        $this->requestPage(
            'class_edit.php',
            ['id' => 'CLASS001'],
            [
                'csrf_token' => 'ce-csrf',
                'Status' => 'Active',
                'StartDate' => '2025-10-01',
                'EndDate' => '2025-10-02',
                'Facilitating' => ['2', '3'],
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'ce-csrf']
        );

        $ids = $this->db->query("
            SELECT person_id FROM classes_people
            WHERE class_id = 'CLASS001' AND role = 'Facilitator'
            ORDER BY person_id
        ")->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame([2, 3], array_map('intval', $ids));
    }

    public function testEmptyFacilitatorsClearsThem(): void
    {
        $this->db->exec(
            "INSERT OR IGNORE INTO classes_people (class_id, person_id, role, date) VALUES ('CLASS001', 2, 'Facilitator', '')"
        );

        $this->requestPage(
            'class_edit.php',
            ['id' => 'CLASS001'],
            [
                'csrf_token' => 'ce-csrf',
                'Status' => 'Active',
                'StartDate' => '2025-10-01',
                'EndDate' => '2025-10-02',
                // Facilitating omitted entirely -> facilitators cleared
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'ce-csrf']
        );

        $count = (int) $this->db->query(
            "SELECT COUNT(*) FROM classes_people WHERE class_id = 'CLASS001' AND role = 'Facilitator'"
        )->fetchColumn();
        $this->assertSame(0, $count);
    }

    public function testEditFormRendersFacilitatorMultiPicker(): void
    {
        $response = $this->requestPage('class_edit.php', ['id' => 'CLASS001'], [], ['REMOTE_USER' => 'IDIR\\TEST002']);
        if ($response['status'] === 200) {
            $this->assertStringContainsString('<people-multi', $response['body']);
            $this->assertStringContainsString('name="Facilitating[]"', $response['body']);
        }
    }
}
