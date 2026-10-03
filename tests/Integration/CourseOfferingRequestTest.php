<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

/**
 * course.php for a self-paced course (#441): the current offering shows in
 * the Registration card, and admins roll it over with a new offering.
 */
class CourseOfferingRequestTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        // TEST002 is admin (role_level 2); TEST001 is a plain user (role_level 0).
        $this->db->exec(
            "INSERT INTO courses (course_id, course_name, status, delivery_method_id, platform, item_code, elm_course_id)
             VALUES ('ELRN001', 'Self-paced Course', 'Active', 6, 'PSA Learning System', 'ITEM-2740', '19977')"
        );
        $this->db->exec(
            "INSERT INTO classes (class_id, course_id, course_name, item_code, status, start_date, end_date, delivery_method)
             VALUES ('ELC1', 'ELRN001', 'Self-paced Course', 'ITEM-2740-1', 'Active', '2025-12-12', '2025-12-12', 'eLearning')"
        );
    }

    /** @param array<string, string> $post */
    private function post(string $user, array $post): array
    {
        return $this->requestPage(
            'course.php',
            ['id' => 'ELRN001'],
            $post + ['csrf_token' => 'valid-csrf', 'action' => 'add_offering'],
            ['REMOTE_USER' => 'IDIR\\' . $user],
            ['csrf_token' => 'valid-csrf']
        );
    }

    public function testCourseInfoShowsTheCurrentOffering(): void
    {
        $response = $this->requestPage('course.php', ['id' => 'ELRN001'], [], ['REMOTE_USER' => 'IDIR\\TEST001']);

        $this->assertPageRenders($response);
        $this->assertStringContainsString('Current offering', $response['body']);
        $this->assertStringContainsString('<code class="text-body-emphasis">ITEM-2740-1</code>', $response['body']);
        $this->assertStringNotContainsString('add_offering', $response['body']);
    }

    public function testAdminRollsOverToANewOffering(): void
    {
        $response = $this->post('TEST002', [
            'offering_code' => 'ITEM-2740-2',
            'offering_start_date' => '2026-01-05',
            'close_current' => '1',
        ]);

        $this->assertRedirectsTo($response, '/course.php?id=ELRN001');
        $this->assertFlashMessage($response, 'ITEM-2740-2 is now the current offering', 'success');
        $statuses = $this->db->query("SELECT item_code, status FROM classes WHERE course_id = 'ELRN001'")->fetchAll(\PDO::FETCH_KEY_PAIR);
        $this->assertSame(['ITEM-2740-1' => 'Closed', 'ITEM-2740-2' => 'Active'], $statuses);
    }

    public function testNonAdminIsRefusedOutLoud(): void
    {
        $response = $this->post('TEST001', [
            'offering_code' => 'ITEM-2740-2',
            'offering_start_date' => '2026-01-05',
            'close_current' => '1',
        ]);

        $this->assertFlashMessage($response, 'Only admins', 'danger');
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM classes WHERE course_id = 'ELRN001'")->fetchColumn());
    }
}
