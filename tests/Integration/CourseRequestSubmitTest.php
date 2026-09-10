<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;
use PDO;

/**
 * Regression coverage for the course-request wizard submit (step 7).
 *
 * A non-partner course request leaves the partner dropdown blank, so the draft
 * carries partner_id = '' (empty string, not null). The submit must coerce that
 * to NULL before inserting, or the learninghub_partner_id foreign key rejects it
 * with "FOREIGN KEY constraint failed" and the whole request is lost.
 */
class CourseRequestSubmitTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->db->exec("INSERT OR IGNORE INTO platforms (id, name) VALUES ('psa-learning-system', 'PSA Learning System')");
    }

    public function testNonPartnerRequestSubmitsWithoutForeignKeyViolation(): void
    {
        $topicId = (int) $this->db->query("SELECT id FROM topics LIMIT 1")->fetchColumn();
        $audienceId = (int) $this->db->query("SELECT id FROM audiences LIMIT 1")->fetchColumn();
        $deliveryId = (int) $this->db->query("SELECT id FROM delivery_methods LIMIT 1")->fetchColumn();

        $draft = [
            'course_name' => 'Statistics - drop or no drop',
            'course_short' => 'drops',
            'course_description' => 'Should we drop a class from a record when asked.',
            'course_abstract' => 'Will this make the stats incomplete.',
            'topic_id' => (string) $topicId,
            'audience_id' => (string) $audienceId,
            'delivery_method_id' => (string) $deliveryId,
            'platform_id' => 'psa-learning-system',
            'partner_id' => '',            // non-partner course — the FK trap
            'completion_model' => 'cohort',
            'keywords' => '',
            'min_enroll' => 5,
            'max_enroll' => 50,
            'class_days' => 1,
            'start_time' => '10:00',
            'end_time' => '12:30',
            'effective_date' => '2026-07-02',
            'registration_link' => '',
            'repository_url' => '',
            'elm_course_id' => '',
            'chefs_form_id' => '',
            'content_folder' => '',
            'content_source' => '',
            'notes' => '',
            'hosting_platforms' => [],
            'course_technologies' => [],
            'team_members' => [],
            'team_roles' => [],
            'links' => [],
        ];

        $response = $this->requestPage(
            'course_request.php',
            ['step' => '7'],
            ['current_step' => '7', 'csrf_token' => 'valid-csrf'],
            ['REMOTE_USER' => 'IDIR\\TEST001'],
            ['csrf_token' => 'valid-csrf', 'course_request_draft' => $draft],
        );

        // The submit must not have flashed a DB error back to the wizard.
        $this->assertArrayNotHasKey(
            'error',
            $response['session'] ?? [],
            'Submit failed: ' . ($response['session']['error'] ?? '')
        );

        // The course-request row must exist and its partner FK must be NULL
        // (not the empty string that triggered the violation).
        $row = $this->db->query(
            "SELECT status, learninghub_partner_id FROM courses WHERE course_name = 'Statistics - drop or no drop'"
        )->fetch(PDO::FETCH_ASSOC);

        $this->assertNotFalse($row, 'No course-request row was created — the transaction rolled back.');
        $this->assertSame('Requested', $row['status']);
        $this->assertNull($row['learninghub_partner_id'], 'Partner FK should be NULL for a non-partner request.');
    }
}
