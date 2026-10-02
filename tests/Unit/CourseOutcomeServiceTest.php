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

    private function admin(): \Actor
    {
        return new \Actor('TEST002', 2, 2);
    }

    private function user(): \Actor
    {
        return new \Actor('TEST001', 1, 0);
    }

    private function countOutcomes(): int
    {
        return (int)$this->db->query('SELECT COUNT(*) FROM learning_outcomes')->fetchColumn();
    }

    // ── addCourseOutcome: create-on-add path ────────────────────────────────

    public function testAddWithNewNameCreatesOutcomeAndAttaches(): void
    {
        $result = attachOrCreateCourseOutcome($this->db, 'COURSE001', '', 'Understand what fraud is');
        $this->assertSame('success', $result['status']);
        $this->assertSame(1, $this->countOutcomes());
        $this->assertSame(1, $this->countAttached());

        $outcomes = getCourseOutcomes($this->db, 'COURSE001');
        $this->assertSame('Understand what fraud is', $outcomes[0]['name']);
    }

    public function testAddWithNewNameGeneratesSlug(): void
    {
        attachOrCreateCourseOutcome($this->db, 'COURSE001', '', 'Self-directed knowledge check(s)!');
        $slug = $this->db->query('SELECT slug FROM learning_outcomes')->fetchColumn();
        $this->assertSame('self-directed-knowledge-check-s', $slug);
    }

    public function testCreateOnAddIsSharedAcrossCourses(): void
    {
        attachOrCreateCourseOutcome($this->db, 'COURSE001', '', 'Be privacy aware');
        $result = attachOrCreateCourseOutcome($this->db, 'COURSE002', '', 'Be privacy aware');
        $this->assertSame('success', $result['status']);
        $this->assertSame(1, $this->countOutcomes());
        $this->assertSame(1, $this->countAttached('COURSE001'));
        $this->assertSame(1, $this->countAttached('COURSE002'));
    }

    public function testAddWithNewNameMatchingExistingCaseInsensitivelyAttachesExisting(): void
    {
        attachOrCreateCourseOutcome($this->db, 'COURSE001', '', 'Be privacy aware');
        $result = attachOrCreateCourseOutcome($this->db, 'COURSE002', '', '  be PRIVACY aware ');
        $this->assertSame('success', $result['status']);
        $this->assertSame(1, $this->countOutcomes());
        $this->assertSame(1, $this->countAttached('COURSE002'));
    }

    public function testAddWithNewNameNormalizesPasteArtifacts(): void
    {
        // Word/Outlook curly apostrophe + non-breaking space normalize via sanitizeText.
        attachOrCreateCourseOutcome($this->db, 'COURSE001', '', "Locate answers to people leaders\u{2019}\u{00a0}questions");
        $name = $this->db->query('SELECT name FROM learning_outcomes')->fetchColumn();
        $this->assertSame("Locate answers to people leaders' questions", $name);
    }

    public function testAddNewNameAlreadyOnCourseIsFriendlyNoop(): void
    {
        attachOrCreateCourseOutcome($this->db, 'COURSE001', '', 'Be privacy aware');
        $result = attachOrCreateCourseOutcome($this->db, 'COURSE001', '', 'Be privacy aware');
        $this->assertSame('unchanged', $result['status']);
        $this->assertSame(1, $this->countOutcomes());
        $this->assertSame(1, $this->countAttached());
    }

    public function testAddRejectsOverlongName(): void
    {
        $result = attachOrCreateCourseOutcome($this->db, 'COURSE001', '', str_repeat('x', 501));
        $this->assertSame('validation_failed', $result['status']);
        $this->assertSame(0, $this->countOutcomes());
        $this->assertSame(0, $this->countAttached());
    }

    // ── addCourseOutcome: attach-existing path ──────────────────────────────

    public function testAddWithSelectedIdAttachesExisting(): void
    {
        $this->db->exec("INSERT INTO learning_outcomes (name, slug) VALUES ('Value different perspectives', 'value-different-perspectives')");
        $id = (string)$this->db->lastInsertId();

        $result = attachOrCreateCourseOutcome($this->db, 'COURSE001', $id, '');
        $this->assertSame('success', $result['status']);
        $this->assertSame(1, $this->countAttached());
    }

    public function testAddWithUnknownSelectedIdRejects(): void
    {
        $result = attachOrCreateCourseOutcome($this->db, 'COURSE001', '99999', '');
        $this->assertSame('not_found', $result['status']);
        $this->assertSame(0, $this->countAttached());
    }

    public function testAddSelectedAlreadyOnCourseIsFriendlyNoop(): void
    {
        attachOrCreateCourseOutcome($this->db, 'COURSE001', '', 'Be privacy aware');
        $id = (string)$this->db->query('SELECT id FROM learning_outcomes')->fetchColumn();

        $result = attachOrCreateCourseOutcome($this->db, 'COURSE001', $id, '');
        $this->assertSame('unchanged', $result['status']);
        $this->assertSame(1, $this->countAttached());
    }

    public function testAddBothEmptyFailsValidationInsteadOfSilentNoop(): void
    {
        $result = attachOrCreateCourseOutcome($this->db, 'COURSE001', '', '');
        $this->assertSame('validation_failed', $result['status']);
        $this->assertNotSame('', $result['message']);
        $this->assertSame(0, $this->countAttached());
    }

    public function testAddToUnknownCourseIsNotFoundAndCreatesNothing(): void
    {
        $result = attachOrCreateCourseOutcome($this->db, 'NO_SUCH_COURSE', '', 'Orphan outcome');
        $this->assertSame('not_found', $result['status']);
        $this->assertSame(0, $this->countOutcomes(), 'no orphan taxonomy row');
    }

    public function testNewNameTakesPrecedenceOverSelected(): void
    {
        $this->db->exec("INSERT INTO learning_outcomes (name, slug) VALUES ('Existing outcome', 'existing-outcome')");
        $id = (string)$this->db->lastInsertId();

        attachOrCreateCourseOutcome($this->db, 'COURSE001', $id, 'Brand new outcome');
        $outcomes = getCourseOutcomes($this->db, 'COURSE001');
        $this->assertCount(1, $outcomes);
        $this->assertSame('Brand new outcome', $outcomes[0]['name']);
    }

    // ── ordering ────────────────────────────────────────────────────────────

    public function testOutcomesKeepInsertionOrder(): void
    {
        attachOrCreateCourseOutcome($this->db, 'COURSE001', '', 'Zeta outcome');
        attachOrCreateCourseOutcome($this->db, 'COURSE001', '', 'Alpha outcome');
        attachOrCreateCourseOutcome($this->db, 'COURSE001', '', 'Mid outcome');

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
        attachOrCreateCourseOutcome($this->db, 'COURSE001', '', 'Be privacy aware');
        $id = (string)$this->db->query('SELECT id FROM learning_outcomes')->fetchColumn();

        $result = removeCourseOutcome($this->db, $this->admin(), 'COURSE001', $id);
        $this->assertSame('success', $result['status']);
        $this->assertSame(0, $this->countAttached());
        $this->assertSame(1, $this->countOutcomes(), 'shared taxonomy row must survive detach');
    }

    public function testRemoveNotAttachedWarns(): void
    {
        $result = removeCourseOutcome($this->db, $this->admin(), 'COURSE001', '424242');
        $this->assertSame('not_found', $result['status']);
    }

    public function testRemoveRejectsNonNumericId(): void
    {
        $result = removeCourseOutcome($this->db, $this->admin(), 'COURSE001', 'abc');
        $this->assertSame('validation_failed', $result['status']);
    }

    // ── page actions: admin-only, enforced in the action (#509) ───────────

    public function testNonAdminCannotAddOutcome(): void
    {
        $result = addCourseOutcome($this->db, $this->user(), 'COURSE001', '', 'Sneaky outcome');
        $this->assertSame('forbidden', $result['status']);
        $this->assertNotSame('', $result['message']);
        $this->assertSame(0, $this->countOutcomes());
        $this->assertSame(0, $this->countAttached());
    }

    public function testNonAdminCannotRemoveOutcome(): void
    {
        attachOrCreateCourseOutcome($this->db, 'COURSE001', '', 'Be privacy aware');
        $id = (string)$this->db->query('SELECT id FROM learning_outcomes')->fetchColumn();

        $result = removeCourseOutcome($this->db, $this->user(), 'COURSE001', $id);
        $this->assertSame('forbidden', $result['status']);
        $this->assertSame(1, $this->countAttached());
    }

    public function testAdminActorAddsWithoutASession(): void
    {
        $_SESSION = [];
        $result = addCourseOutcome($this->db, $this->admin(), 'COURSE001', '', 'Admin outcome');
        $this->assertSame('success', $result['status']);
        $this->assertSame(1, $this->countAttached());
    }

    // ── getAllLearningOutcomes ──────────────────────────────────────────────

    public function testGetAllLearningOutcomesSortsByName(): void
    {
        attachOrCreateCourseOutcome($this->db, 'COURSE001', '', 'Zeta outcome');
        attachOrCreateCourseOutcome($this->db, 'COURSE001', '', 'Alpha outcome');

        $all = getAllLearningOutcomes($this->db);
        $this->assertSame(['Alpha outcome', 'Zeta outcome'], array_column($all, 'name'));
    }
}
