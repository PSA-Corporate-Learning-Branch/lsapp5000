<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

class CourseOutcomesRequestTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        // TEST002 is admin (role_level 2); TEST001 is a plain user (role_level 0).
    }

    private function attachedCount(string $courseId = 'COURSE001'): int
    {
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM courses_learning_outcomes WHERE course_id = ?');
        $stmt->execute([$courseId]);
        return (int)$stmt->fetchColumn();
    }

    public function testAdminCanCreateOutcomeOnAdd(): void
    {
        $response = $this->requestPage(
            'course.php',
            ['id' => 'COURSE001'],
            [
                'csrf_token' => 'valid-csrf',
                'action' => 'add_outcome',
                'outcome_id' => '',
                'outcome_new' => 'Recognize key risk areas where fraud can occur',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'valid-csrf']
        );
        $this->assertFlashMessage($response, 'added', 'success');
        $this->assertSame(1, $this->attachedCount());
        $this->assertSame(
            1,
            (int)$this->db->query("SELECT COUNT(*) FROM learning_outcomes WHERE name = 'Recognize key risk areas where fraud can occur'")->fetchColumn()
        );
    }

    public function testAdminCanAddExistingOutcomeById(): void
    {
        $this->db->exec("INSERT INTO learning_outcomes (name, slug) VALUES ('Be privacy aware', 'be-privacy-aware')");
        $id = (string)$this->db->lastInsertId();

        $response = $this->requestPage(
            'course.php',
            ['id' => 'COURSE001'],
            [
                'csrf_token' => 'valid-csrf',
                'action' => 'add_outcome',
                'outcome_id' => $id,
                'outcome_new' => '',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'valid-csrf']
        );
        $this->assertFlashMessage($response, 'added', 'success');
        $this->assertSame(1, $this->attachedCount());
    }

    public function testNonAdminCannotAddOutcome(): void
    {
        $response = $this->requestPage(
            'course.php',
            ['id' => 'COURSE001'],
            [
                'csrf_token' => 'valid-csrf',
                'action' => 'add_outcome',
                'outcome_id' => '',
                'outcome_new' => 'Sneaky outcome',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST001'],
            ['csrf_token' => 'valid-csrf']
        );
        $this->assertSame(0, $this->attachedCount());
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM learning_outcomes')->fetchColumn());
        // Refused out loud, not a silent no-op (#509).
        $this->assertRedirectsTo($response, '/course.php?id=COURSE001');
        $this->assertFlashMessage($response, 'Only admins', 'danger');
    }

    public function testEmptyAddExplainsInsteadOfSilentlyRendering(): void
    {
        $response = $this->requestPage(
            'course.php',
            ['id' => 'COURSE001'],
            ['csrf_token' => 'valid-csrf', 'action' => 'add_outcome', 'outcome_id' => '', 'outcome_new' => ''],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'valid-csrf']
        );
        $this->assertRedirectsTo($response, '/course.php?id=COURSE001');
        $this->assertFlashMessage($response, 'Choose an outcome', 'danger');
    }

    public function testAdminCanRemoveOutcome(): void
    {
        $this->db->exec("INSERT INTO learning_outcomes (name, slug) VALUES ('Be privacy aware', 'be-privacy-aware')");
        $id = (int)$this->db->lastInsertId();
        $this->db->exec("INSERT INTO courses_learning_outcomes (course_id, learning_outcome_id, display_order) VALUES ('COURSE001', {$id}, 10)");

        $response = $this->requestPage(
            'course.php',
            ['id' => 'COURSE001'],
            [
                'csrf_token' => 'valid-csrf',
                'action' => 'remove_outcome',
                'outcome_id' => (string)$id,
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'valid-csrf']
        );
        $this->assertFlashMessage($response, 'removed', 'success');
        $this->assertSame(0, $this->attachedCount());
        // Shared taxonomy row survives the detach.
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM learning_outcomes WHERE id = {$id}")->fetchColumn());
    }

    public function testOutcomesRenderInOrderOnCoursePage(): void
    {
        $this->db->exec("INSERT INTO learning_outcomes (id, name, slug) VALUES (1, 'Zeta outcome', 'zeta-outcome'), (2, 'Alpha outcome', 'alpha-outcome')");
        $this->db->exec("INSERT INTO courses_learning_outcomes (course_id, learning_outcome_id, display_order) VALUES ('COURSE001', 1, 10), ('COURSE001', 2, 20)");

        $html = $this->renderPage('course.php', ['id' => 'COURSE001'], [], ['REMOTE_USER' => 'IDIR\\TEST001']);
        $this->assertStringContainsString('Learning Outcomes', $html);
        $zetaPos = strpos($html, 'Zeta outcome');
        $alphaPos = strpos($html, 'Alpha outcome');
        $this->assertNotFalse($zetaPos);
        $this->assertNotFalse($alphaPos);
        $this->assertLessThan($alphaPos, $zetaPos, 'outcomes must render in display_order, not alphabetically');
    }

    public function testHtmxAddReturnsOutcomesFragmentOnly(): void
    {
        $response = $this->requestPage(
            'course.php',
            ['id' => 'COURSE001'],
            [
                'csrf_token' => 'valid-csrf',
                'action' => 'add_outcome',
                'outcome_id' => '',
                'outcome_new' => 'Fragment outcome',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002', 'HTTP_HX_REQUEST' => 'true'],
            ['csrf_token' => 'valid-csrf']
        );
        $this->assertPageRenders($response);
        $body = $response['body'];
        $this->assertStringContainsString('course-outcomes-section', $body);
        $this->assertStringContainsString('Fragment outcome', $body);
        $this->assertStringNotContainsString('<html', $body, 'htmx response must be a fragment, not the full page');
        $this->assertHtmlContainsOnce($body, 'id="course-outcomes-section"');
        $this->assertStringContainsString('Outcome added.', $body);
        $this->assertStringContainsString('hx-swap-oob', $body, 'screen-reader announcement kept');
        // Nothing from the rest of Course Info rides along in the swap.
        $this->assertStringNotContainsString('id="course-notes-section"', $body);
        $this->assertStringNotContainsString('Course sections', $body);
    }
}
