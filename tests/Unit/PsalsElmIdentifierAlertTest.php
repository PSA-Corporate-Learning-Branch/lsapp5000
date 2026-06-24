<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;

/**
 * psalsElmIdentifierAlert() — classifies the ELM-identifier readiness of an active
 * PSA Learning System course, distinguishing a *broken* setup (a sync has run since
 * the course went Active yet the ELM Course ID is still empty) from a *pending* one
 * (no sync has had its chance yet, so running the sync should populate it).
 */
class PsalsElmIdentifierAlertTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../includes/helpers.php';
        require_once __DIR__ . '/../../includes/validation.php';
        require_once __DIR__ . '/../../includes/course_edit_service.php';
    }

    /** A PSALS, Active course array with overridable fields. */
    private function psalsCourse(array $overrides = []): array
    {
        return array_merge([
            'course_id'     => 'C-' . bin2hex(random_bytes(4)),
            'status'        => 'Active',
            'platform'      => 'PSA Learning System',
            'item_code'     => 'ITEM-1',
            'elm_course_id' => 'LM123',
            'effective_date' => '',
        ], $overrides);
    }

    /** Record a status -> Active transition in the audit log at a fixed time. */
    private function recordActivation(string $courseId, string $at): void
    {
        $stmt = $this->db->prepare(
            "INSERT INTO audit_log (event_type, entity_type, entity_id, action, changes_json, created_at)
             VALUES ('courses.updated', 'courses', ?, 'update', ?, ?)"
        );
        $stmt->execute([$courseId, '{"status":{"old":"Requested","new":"Active"}}', $at]);
    }

    /** Insert a sync run with an explicit completion time/type/status. */
    private function recordSyncRun(string $completedAt, string $type = 'course', string $status = 'completed'): void
    {
        $stmt = $this->db->prepare(
            "INSERT INTO sync_runs (started_at, completed_at, status, sync_type) VALUES (?, ?, ?, ?)"
        );
        $stmt->execute([$completedAt, $completedAt, $status, $type]);
    }

    // ── Gating: only active PSALS courses are classified ────────────────────────

    public function testNonPsalsCourseIsNotFlagged(): void
    {
        $alert = psalsElmIdentifierAlert($this->db, $this->psalsCourse([
            'platform' => 'Moodle', 'item_code' => '', 'elm_course_id' => '',
        ]));
        $this->assertNull($alert['level']);
        $this->assertNull($alert['reason']);
    }

    public function testInactivePsalsCourseIsNotFlagged(): void
    {
        $alert = psalsElmIdentifierAlert($this->db, $this->psalsCourse([
            'status' => 'Inactive', 'item_code' => '', 'elm_course_id' => '',
        ]));
        $this->assertNull($alert['level']);
    }

    public function testFullyConfiguredCourseIsNotFlagged(): void
    {
        $alert = psalsElmIdentifierAlert($this->db, $this->psalsCourse());
        $this->assertNull($alert['level']);
        $this->assertNull($alert['reason']);
    }

    // ── Item Code missing: always danger (the sync can't help without it) ────────

    public function testBothIdentifiersMissingIsDanger(): void
    {
        $alert = psalsElmIdentifierAlert($this->db, $this->psalsCourse([
            'item_code' => '', 'elm_course_id' => '',
        ]));
        $this->assertSame('danger', $alert['level']);
        $this->assertSame('both', $alert['reason']);
    }

    public function testItemCodeMissingButCourseIdPresentIsDanger(): void
    {
        $alert = psalsElmIdentifierAlert($this->db, $this->psalsCourse([
            'item_code' => '', 'elm_course_id' => 'LM999',
        ]));
        $this->assertSame('danger', $alert['level']);
        $this->assertSame('item_code', $alert['reason']);
    }

    // ── Course ID missing (Item Code present): pending vs broken ─────────────────

    public function testCourseIdMissingAndNeverSyncedIsWarning(): void
    {
        $course = $this->psalsCourse(['elm_course_id' => '']);
        // Made active, but no sync has run at all yet.
        $this->recordActivation($course['course_id'], '2026-03-01 09:00:00');

        $alert = psalsElmIdentifierAlert($this->db, $course);
        $this->assertSame('warning', $alert['level']);
        $this->assertSame('course_id_pending', $alert['reason']);
    }

    public function testCourseIdMissingWithSyncAfterActivationIsDanger(): void
    {
        $course = $this->psalsCourse(['elm_course_id' => '']);
        $this->recordActivation($course['course_id'], '2026-03-01 09:00:00');
        $this->recordSyncRun('2026-03-02 02:00:00'); // a course sync completed *after* activation

        $alert = psalsElmIdentifierAlert($this->db, $course);
        $this->assertSame('danger', $alert['level']);
        $this->assertSame('course_id_broken', $alert['reason']);
    }

    public function testSyncBeforeActivationDoesNotCount(): void
    {
        $course = $this->psalsCourse(['elm_course_id' => '']);
        $this->recordSyncRun('2026-03-01 02:00:00');        // sync ran first...
        $this->recordActivation($course['course_id'], '2026-03-05 09:00:00'); // ...then it went active

        $alert = psalsElmIdentifierAlert($this->db, $course);
        $this->assertSame('warning', $alert['level'], 'A sync before activation should not count as a chance');
    }

    public function testReactivationAnchorsToMostRecentActivation(): void
    {
        $course = $this->psalsCourse(['elm_course_id' => '']);
        // Active -> (Inactive) -> Active again. A sync ran *between* the two activations.
        $this->recordActivation($course['course_id'], '2026-01-01 09:00:00');
        $this->recordSyncRun('2026-02-01 02:00:00');
        $this->recordActivation($course['course_id'], '2026-03-01 09:00:00'); // most recent activation

        // The mid sync predates the current active spell -> still pending (warning).
        $alert = psalsElmIdentifierAlert($this->db, $course);
        $this->assertSame('warning', $alert['level'], 'Sync between the two activations must not count for the current spell');

        // A sync after the re-activation flips it to broken.
        $this->recordSyncRun('2026-03-02 02:00:00');
        $alert = psalsElmIdentifierAlert($this->db, $course);
        $this->assertSame('danger', $alert['level']);
        $this->assertSame('course_id_broken', $alert['reason']);
    }

    public function testErroredSyncDoesNotCount(): void
    {
        $course = $this->psalsCourse(['elm_course_id' => '']);
        $this->recordActivation($course['course_id'], '2026-03-01 09:00:00');
        $this->recordSyncRun('2026-03-02 02:00:00', 'course', 'error'); // ran but failed

        $alert = psalsElmIdentifierAlert($this->db, $course);
        $this->assertSame('warning', $alert['level'], 'An errored sync did not get a real chance');
    }

    public function testEnrolmentSyncDoesNotCount(): void
    {
        $course = $this->psalsCourse(['elm_course_id' => '']);
        $this->recordActivation($course['course_id'], '2026-03-01 09:00:00');
        $this->recordSyncRun('2026-03-02 02:00:00', 'enrolment'); // wrong sync type

        $alert = psalsElmIdentifierAlert($this->db, $course);
        $this->assertSame('warning', $alert['level'], 'Only the course-catalog sync backfills the Course ID');
    }

    public function testLegacyCourseWithNoActivationRowButCompletedSyncIsDanger(): void
    {
        // Imported already-Active: no status->Active transition was ever recorded.
        $course = $this->psalsCourse(['elm_course_id' => '']);
        $this->recordSyncRun('2026-02-01 02:00:00'); // syncs have run during its active life

        $alert = psalsElmIdentifierAlert($this->db, $course);
        $this->assertSame('danger', $alert['level'], 'A long-active course that syncs ignore is broken, not pending');
        $this->assertSame('course_id_broken', $alert['reason']);
    }

    public function testRealUpdateTriggerActivationIsDetected(): void
    {
        // End-to-end: drive the real audit trigger by flipping status, then sync.
        $courseId = 'C-trigger';
        $this->db->prepare(
            "INSERT INTO courses (course_id, status, course_name, platform, item_code, elm_course_id)
             VALUES (?, 'Requested', 'Trigger course', 'PSA Learning System', 'ITEM-T', '')"
        )->execute([$courseId]);
        $this->db->prepare("UPDATE courses SET status = 'Active' WHERE course_id = ?")->execute([$courseId]);

        // A completed course sync an hour after the trigger-recorded activation.
        // Anchor the sync time to SQLite's own clock (the same datetime('now','localtime')
        // the audit trigger stamps the activation with) rather than PHP's. PHP is pinned to
        // America/Vancouver while SQLite's localtime follows the OS zone, so on a UTC CI
        // runner the two clocks diverge by hours — a PHP-derived "+1 hour" can land before
        // the trigger's activation and read as never-synced.
        $this->recordSyncRun($this->db->query("SELECT datetime('now', 'localtime', '+1 hour')")->fetchColumn());

        $course = $this->psalsCourse(['course_id' => $courseId, 'elm_course_id' => '']);
        $alert = psalsElmIdentifierAlert($this->db, $course);
        $this->assertSame('danger', $alert['level']);
        $this->assertSame('course_id_broken', $alert['reason']);
    }
}
