<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

/**
 * The course page Scheduling tab through course.php (#509): the feature-flag
 * and live-delivery guard on scheduling POSTs, the three htmx sections, and
 * scheduling-note ownership.
 */
class CourseSchedulingRequestTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        // COURSE001 is a webinar (live sessions); TEST001 plain user, TEST002 super.
        $this->db->exec("UPDATE courses SET delivery_method_id = 5 WHERE course_id = 'COURSE001'");
    }

    private function enableScheduling(): void
    {
        $this->db->exec("INSERT OR REPLACE INTO app_settings (key, value) VALUES ('scheduling_enabled', '1')");
    }

    /**
     * @param array<string, string> $post
     * @return array<string, mixed>
     */
    private function post(array $post, string $user, bool $htmx = false, string $courseId = 'COURSE001'): array
    {
        $server = ['REMOTE_USER' => 'IDIR\\' . $user];
        if ($htmx) {
            $server['HTTP_HX_REQUEST'] = 'true';
        }
        return $this->requestPage('course.php', ['id' => $courseId, 'tab' => 'scheduling'], $post + ['csrf_token' => 'valid-csrf'], $server, ['csrf_token' => 'valid-csrf']);
    }

    private function noteCount(): int
    {
        return (int)$this->db->query('SELECT COUNT(*) FROM course_scheduling_notes')->fetchColumn();
    }

    // ── Feature guard ────────────────────────────────────────────────────

    public function testHiddenFeatureRefusesScheduling(): void
    {
        // Flag off: a plain user cannot reach scheduling, so a crafted POST must not write.
        $response = $this->post(['action' => 'add_scheduling_note', 'note' => 'Sneaky'], 'TEST001');

        $this->assertFlashMessage($response, 'Scheduling is not available', 'danger');
        $this->assertSame(0, $this->noteCount());
    }

    public function testSuperCanPreviewWhileTheFeatureIsHidden(): void
    {
        $response = $this->post(['action' => 'add_scheduling_note', 'note' => 'Preview note'], 'TEST002');

        $this->assertFlashMessage($response, 'Scheduling note added.', 'success');
        $this->assertSame(1, $this->noteCount());
    }

    public function testCourseWithoutLiveSessionsRefusesScheduling(): void
    {
        $this->enableScheduling();
        $this->db->exec("UPDATE courses SET delivery_method_id = 6 WHERE course_id = 'COURSE002'"); // eLearning

        $response = $this->post(['action' => 'add_scheduling_note', 'note' => 'Nope'], 'TEST002', false, 'COURSE002');

        $this->assertFlashMessage($response, 'Scheduling is not available', 'danger');
        $this->assertSame(0, $this->noteCount());
    }

    public function testRedirectLandsBackOnTheSchedulingTab(): void
    {
        $this->enableScheduling();
        $response = $this->post(['action' => 'add_scheduling_note', 'note' => 'Back to tab'], 'TEST001');

        $this->assertRedirectsTo($response, '/course.php?id=COURSE001&tab=scheduling');
    }

    public function testBlockedHtmxRequestRevealsNoSchedulingData(): void
    {
        $this->db->exec("INSERT INTO course_scheduling_notes (course_id, note, created_by_id) VALUES ('COURSE001', 'Hidden plan', 2)");

        $response = $this->post(['action' => 'add_scheduling_note', 'note' => 'Probe'], 'TEST001', true);

        $this->assertPageRenders($response);
        $this->assertStringContainsString('Scheduling is not available', $response['body']);
        $this->assertStringNotContainsString('Hidden plan', $response['body']);
        $this->assertStringNotContainsString('scheduling-notes-section', $response['body']);
    }

    // ── Permissions ──────────────────────────────────────────────────────

    public function testNonAdminCannotSaveConfigOrScheduleASeries(): void
    {
        $this->enableScheduling();

        $config = $this->post(['action' => 'save_scheduling_config', 'frequency_id' => '', 'webinar_platform' => 'Zoom'], 'TEST001');
        $this->assertFlashMessage($config, 'Only admins', 'danger');
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM course_scheduling_config')->fetchColumn());

        $series = $this->post(['action' => 'create_scheduling_series', 'term_id' => '2'], 'TEST001');
        $this->assertFlashMessage($series, 'Only admins', 'danger');
    }

    public function testAuthorSeesManageControlsOnOwnSchedulingNoteOnly(): void
    {
        $this->enableScheduling();
        $this->db->exec("INSERT INTO course_scheduling_notes (course_id, note, created_by_id) VALUES ('COURSE001', 'Mine', 1), ('COURSE001', 'Theirs', 3)");
        $mine = (int)$this->db->query("SELECT id FROM course_scheduling_notes WHERE note = 'Mine'")->fetchColumn();
        $theirs = (int)$this->db->query("SELECT id FROM course_scheduling_notes WHERE note = 'Theirs'")->fetchColumn();

        $html = $this->renderPage('course.php', ['id' => 'COURSE001', 'tab' => 'scheduling'], [], ['REMOTE_USER' => 'IDIR\\TEST001']);

        $this->assertStringContainsString('name="note_id" value="' . $mine . '"', $html);
        $this->assertStringNotContainsString('name="note_id" value="' . $theirs . '"', $html);
        $this->assertStringNotContainsString('onclick=', $html, 'note editing works without JavaScript');
    }

    // ── htmx sections ────────────────────────────────────────────────────

    public function testHtmxConfigSaveReturnsOnlyTheConfigSection(): void
    {
        $this->enableScheduling();
        $response = $this->post(['action' => 'save_scheduling_config', 'frequency_id' => '', 'webinar_platform' => 'Zoom', 'tech_support' => '', 'facilitator_signup' => ''], 'TEST002', true);

        $this->assertPageRenders($response);
        $body = $response['body'];
        $this->assertStringStartsWith('<div id="scheduling-config-section"', trim($body));
        $this->assertHtmlContainsOnce($body, 'id="scheduling-config-section"');
        $this->assertStringContainsString('Scheduling configuration saved.', $body);
        $this->assertStringNotContainsString('scheduling-notes-section', $body);
        $this->assertStringNotContainsString('<html', $body);
    }

    public function testHtmxNoteAddReturnsOnlyTheNotesSection(): void
    {
        $this->enableScheduling();
        $response = $this->post(['action' => 'add_scheduling_note', 'note' => 'Htmx note'], 'TEST001', true);

        $this->assertPageRenders($response);
        $body = $response['body'];
        $this->assertStringStartsWith('<div id="scheduling-notes-section"', trim($body));
        $this->assertStringContainsString('Htmx note', $body);
        $this->assertStringContainsString('Scheduling note added.', $body);
        $this->assertStringNotContainsString('scheduling-config-section', $body);
    }

    public function testHtmxSeriesReturnsOnlyTheTermsSection(): void
    {
        $this->enableScheduling();
        $this->loadFixture('scheduling_data.sql');

        $response = $this->post(['action' => 'create_scheduling_series', 'term_id' => '2'], 'TEST002', true);

        $this->assertPageRenders($response);
        $body = $response['body'];
        $this->assertStringStartsWith('<div id="scheduling-terms-section"', trim($body));
        $this->assertStringContainsString('no frequency set', $body, 'COURSE001 has no scheduling frequency');
        $this->assertStringContainsString('Open Term Q4 2026', $body);
    }
}
