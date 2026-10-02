<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/course/_scheduling.php';

/**
 * Course page Scheduling tab sections: loader and renderers, without
 * course.php or a session (#509).
 */
class CourseSchedulingSectionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->loadFixture('scheduling_data.sql');
    }

    /** @return array<string, mixed> */
    private function load(bool $admin = false): array
    {
        return courseSchedulingLoad($this->db, 'COURSE001', $admin ? new \Actor('TEST002', 2, 2) : new \Actor('TEST001', 1, 0));
    }

    private function render(string $renderer, array $data): string
    {
        ob_start();
        $renderer($data, ['base' => '/lsapp', 'courseId' => 'COURSE001', 'csrfToken' => 'tok-1', 'message' => '', 'messageType' => '']);
        return (string)ob_get_clean();
    }

    public function testNotesCarryAuthorAndOwnership(): void
    {
        $this->db->exec("UPDATE people SET preferred_name = 'Tess', last_name = 'Two' WHERE id = 2");
        $this->db->exec("INSERT INTO course_scheduling_notes (course_id, note, created_by_id, created_at) VALUES ('COURSE001', 'Mine', 1, '2026-01-02 09:00'), ('COURSE001', 'Theirs', 2, '2026-01-01 09:00')");

        $notes = $this->load()['notes'];

        $this->assertSame(['Mine', 'Theirs'], array_column($notes, 'note'));
        $this->assertSame(['Test User 1', 'Tess Two'], array_column($notes, 'author'));
        $this->assertSame([true, false], array_column($notes, 'can_manage'));
        $this->assertSame([true, true], array_column($this->load(true)['notes'], 'can_manage'));
    }

    public function testTermsListOpenTermsAndThoseHoldingTheCourse(): void
    {
        $terms = $this->load()['terms'];

        $this->assertSame(['Open Term Q4 2026', 'Test Term Q3 2026'], array_column($terms, 'name'));
        $this->assertSame([1, 1], array_column($terms, 'classCount'));
        $this->assertSame([true, true], array_column($terms, 'editable'));
    }

    public function testSchedulerNamePrefersPreferredName(): void
    {
        $this->db->exec("UPDATE people SET preferred_name = 'Tri', last_name = 'Three' WHERE id = 3");
        $this->db->exec("INSERT INTO courses_people (course_id, person_id, role, date) VALUES ('COURSE001', 3, 'Scheduler', '2026-01-01')");

        $this->assertSame([['idir' => 'TEST003', 'name' => 'Tri Three', 'title' => 'Operations Lead', 'hasPhoto' => false]], $this->load()['schedulers']);
    }

    public function testConfigFormIsAdminOnlyOthersSeeTheSummary(): void
    {
        saveCourseSchedulingConfig($this->db, 'COURSE001', ['frequency_id' => '', 'webinar_platform' => 'Zoom']);

        $user = $this->render('courseSchedulingConfigRender', $this->load());
        $this->assertStringNotContainsString('save_scheduling_config', $user);
        $this->assertStringContainsString('<dt class="col-sm-4">Webinar Platform</dt>', $user);
        $this->assertStringContainsString('No scheduler assigned.', $user);

        $admin = $this->render('courseSchedulingConfigRender', $this->load(true));
        $this->assertStringContainsString('name="action" value="save_scheduling_config"', $admin);
        $this->assertMatchesRegularExpression('#id="webinar_platform_zoom" value="Zoom"\s*checked#', $admin);
        $this->assertStringContainsString('hx-target="#scheduling-config-section"', $admin);
    }

    public function testNotesSectionEditsWithoutJavaScript(): void
    {
        $this->db->exec("INSERT INTO course_scheduling_notes (course_id, note, created_by_id) VALUES ('COURSE001', 'Mine', 1)");

        $html = $this->render('courseSchedulingNotesRender', $this->load());

        $this->assertStringStartsWith('<div id="scheduling-notes-section"', trim($html));
        $this->assertStringNotContainsString('onclick=', $html);
        $this->assertMatchesRegularExpression('#<details[^>]*>\s*<summary[^>]*>.*?Edit note</summary>.*?value="edit_scheduling_note"#s', $html);
        $this->assertStringContainsString('value="tok-1"', $html);
    }

    public function testSeriesButtonOnlyForAdminsOnEmptyEditableTermsWithAFrequency(): void
    {
        // COURSE003 has no classes in either term.
        $monthly = (int)$this->db->query("SELECT id FROM scheduling_frequencies WHERE slug='monthly'")->fetchColumn();
        saveCourseSchedulingConfig($this->db, 'COURSE003', ['frequency_id' => (string)$monthly]);
        $data = courseSchedulingLoad($this->db, 'COURSE003', new \Actor('TEST002', 2, 2));

        ob_start();
        courseSchedulingTermsRender($data, ['base' => '/lsapp', 'courseId' => 'COURSE003', 'csrfToken' => 't', 'message' => '', 'messageType' => '']);
        $html = (string)ob_get_clean();

        $this->assertSame(2, substr_count($html, 'value="create_scheduling_series"'));
        $this->assertStringContainsString('Create monthly series', $html);
        $this->assertStringContainsString('<option value="3">1st Wednesday of term</option>', $html);

        $data['canManage'] = false;
        ob_start();
        courseSchedulingTermsRender($data, ['base' => '/lsapp', 'courseId' => 'COURSE003', 'csrfToken' => 't', 'message' => '', 'messageType' => '']);
        $this->assertStringNotContainsString('create_scheduling_series', (string)ob_get_clean());
    }
}
