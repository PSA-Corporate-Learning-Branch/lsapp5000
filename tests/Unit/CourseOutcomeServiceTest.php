<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/course_outcome_service.php';

class CourseOutcomeServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    private function countAttached(string $courseId = 'COURSE001'): int
    {
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM courses_learning_outcomes WHERE course_id = ?');
        $stmt->execute([$courseId]);
        return (int)$stmt->fetchColumn();
    }

    private function countOutcomes(): int
    {
        return (int)$this->db->query('SELECT COUNT(*) FROM learning_outcomes')->fetchColumn();
    }

    // ── addCourseOutcome: create-on-add path ────────────────────────────────

    public function testAddWithNewNameCreatesOutcomeAndAttaches(): void
    {
        $result = addCourseOutcome($this->db, 'COURSE001', '', 'Understand what fraud is');
        $this->assertSame('success', $result['type']);
        $this->assertSame(1, $this->countOutcomes());
        $this->assertSame(1, $this->countAttached());

        $outcomes = getCourseOutcomes($this->db, 'COURSE001');
        $this->assertSame('Understand what fraud is', $outcomes[0]['name']);
    }

    public function testAddWithNewNameGeneratesSlug(): void
    {
        addCourseOutcome($this->db, 'COURSE001', '', 'Self-directed knowledge check(s)!');
        $slug = $this->db->query('SELECT slug FROM learning_outcomes')->fetchColumn();
        $this->assertSame('self-directed-knowledge-check-s', $slug);
    }

    public function testCreateOnAddIsSharedAcrossCourses(): void
    {
        addCourseOutcome($this->db, 'COURSE001', '', 'Be privacy aware');
        $result = addCourseOutcome($this->db, 'COURSE002', '', 'Be privacy aware');
        $this->assertSame('success', $result['type']);
        $this->assertSame(1, $this->countOutcomes());
        $this->assertSame(1, $this->countAttached('COURSE001'));
        $this->assertSame(1, $this->countAttached('COURSE002'));
    }

    public function testAddWithNewNameMatchingExistingCaseInsensitivelyAttachesExisting(): void
    {
        addCourseOutcome($this->db, 'COURSE001', '', 'Be privacy aware');
        $result = addCourseOutcome($this->db, 'COURSE002', '', '  be PRIVACY aware ');
        $this->assertSame('success', $result['type']);
        $this->assertSame(1, $this->countOutcomes());
        $this->assertSame(1, $this->countAttached('COURSE002'));
    }

    public function testAddWithNewNameNormalizesPasteArtifacts(): void
    {
        // Word/Outlook curly apostrophe + non-breaking space normalize via sanitizeText.
        addCourseOutcome($this->db, 'COURSE001', '', "Locate answers to people leaders\u{2019}\u{00a0}questions");
        $name = $this->db->query('SELECT name FROM learning_outcomes')->fetchColumn();
        $this->assertSame("Locate answers to people leaders' questions", $name);
    }

    public function testAddNewNameAlreadyOnCourseIsFriendlyNoop(): void
    {
        addCourseOutcome($this->db, 'COURSE001', '', 'Be privacy aware');
        $result = addCourseOutcome($this->db, 'COURSE001', '', 'Be privacy aware');
        $this->assertSame('info', $result['type']);
        $this->assertSame(1, $this->countOutcomes());
        $this->assertSame(1, $this->countAttached());
    }

    public function testAddRejectsOverlongName(): void
    {
        $result = addCourseOutcome($this->db, 'COURSE001', '', str_repeat('x', 501));
        $this->assertSame('danger', $result['type']);
        $this->assertSame(0, $this->countOutcomes());
        $this->assertSame(0, $this->countAttached());
    }

    // ── addCourseOutcome: attach-existing path ──────────────────────────────

    public function testAddWithSelectedIdAttachesExisting(): void
    {
        $this->db->exec("INSERT INTO learning_outcomes (name, slug) VALUES ('Value different perspectives', 'value-different-perspectives')");
        $id = (string)$this->db->lastInsertId();

        $result = addCourseOutcome($this->db, 'COURSE001', $id, '');
        $this->assertSame('success', $result['type']);
        $this->assertSame(1, $this->countAttached());
    }

    public function testAddWithUnknownSelectedIdRejects(): void
    {
        $result = addCourseOutcome($this->db, 'COURSE001', '99999', '');
        $this->assertSame('danger', $result['type']);
        $this->assertSame(0, $this->countAttached());
    }

    public function testAddSelectedAlreadyOnCourseIsFriendlyNoop(): void
    {
        addCourseOutcome($this->db, 'COURSE001', '', 'Be privacy aware');
        $id = (string)$this->db->query('SELECT id FROM learning_outcomes')->fetchColumn();

        $result = addCourseOutcome($this->db, 'COURSE001', $id, '');
        $this->assertSame('info', $result['type']);
        $this->assertSame(1, $this->countAttached());
    }

    public function testAddBothEmptyIsSilentNoop(): void
    {
        $result = addCourseOutcome($this->db, 'COURSE001', '', '');
        $this->assertSame('', $result['message']);
        $this->assertSame('', $result['type']);
        $this->assertSame(0, $this->countAttached());
    }

    public function testNewNameTakesPrecedenceOverSelected(): void
    {
        $this->db->exec("INSERT INTO learning_outcomes (name, slug) VALUES ('Existing outcome', 'existing-outcome')");
        $id = (string)$this->db->lastInsertId();

        addCourseOutcome($this->db, 'COURSE001', $id, 'Brand new outcome');
        $outcomes = getCourseOutcomes($this->db, 'COURSE001');
        $this->assertCount(1, $outcomes);
        $this->assertSame('Brand new outcome', $outcomes[0]['name']);
    }

    // ── ordering ────────────────────────────────────────────────────────────

    public function testOutcomesKeepInsertionOrder(): void
    {
        addCourseOutcome($this->db, 'COURSE001', '', 'Zeta outcome');
        addCourseOutcome($this->db, 'COURSE001', '', 'Alpha outcome');
        addCourseOutcome($this->db, 'COURSE001', '', 'Mid outcome');

        $outcomes = getCourseOutcomes($this->db, 'COURSE001');
        $this->assertSame(['Zeta outcome', 'Alpha outcome', 'Mid outcome'], array_column($outcomes, 'name'));

        $orders = array_map('intval', array_column($outcomes, 'display_order'));
        $this->assertSame($orders, array_values(array_unique($orders)));
        $sorted = $orders;
        sort($sorted);
        $this->assertSame($sorted, $orders, 'display_order must be strictly increasing');
    }

    // ── removeCourseOutcome ─────────────────────────────────────────────────

    public function testRemoveDetachesButKeepsTaxonomyRow(): void
    {
        addCourseOutcome($this->db, 'COURSE001', '', 'Be privacy aware');
        $id = (string)$this->db->query('SELECT id FROM learning_outcomes')->fetchColumn();

        $result = removeCourseOutcome($this->db, 'COURSE001', $id);
        $this->assertSame('success', $result['type']);
        $this->assertSame(0, $this->countAttached());
        $this->assertSame(1, $this->countOutcomes(), 'shared taxonomy row must survive detach');
    }

    public function testRemoveNotAttachedWarns(): void
    {
        $result = removeCourseOutcome($this->db, 'COURSE001', '424242');
        $this->assertSame('warning', $result['type']);
    }

    public function testRemoveRejectsNonNumericId(): void
    {
        $result = removeCourseOutcome($this->db, 'COURSE001', 'abc');
        $this->assertSame('danger', $result['type']);
    }

    // ── getAllLearningOutcomes ──────────────────────────────────────────────

    public function testGetAllLearningOutcomesSortsByName(): void
    {
        addCourseOutcome($this->db, 'COURSE001', '', 'Zeta outcome');
        addCourseOutcome($this->db, 'COURSE001', '', 'Alpha outcome');

        $all = getAllLearningOutcomes($this->db);
        $this->assertSame(['Alpha outcome', 'Zeta outcome'], array_column($all, 'name'));
    }
}
