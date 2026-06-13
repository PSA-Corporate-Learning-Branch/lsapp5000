<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Tests\TestCase;

/**
 * Regression + contract tests for sync/includes/sync_logging.php.
 *
 * Guards the bug where a numeric ELM course id reached logCourseChange() as an
 * int (PHP coerces purely-numeric array keys to int, and elm-course-sync.php
 * iterates courses keyed by elm_course_id). Under declare(strict_types=1) the
 * old `?string $elmCourseId` signature threw:
 *
 *   logCourseChange(): Argument #4 ($elmCourseId) must be of type ?string,
 *   int given, called in .../sync/elm-course-sync.php
 *
 * These functions previously lived inside the monolithic CLI sync script with
 * no test seam, so nothing exercised this path. They are now extracted here and
 * pinned.
 *
 * NOTE: the `declare(strict_types=1)` at the top of this file is load-bearing.
 * strict_types is enforced at the *call site*, not the function definition, and
 * elm-course-sync.php is strict. Without it here the int->string coercion would
 * happen silently and these tests could not reproduce the original TypeError.
 */
class SyncLoggingTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../sync/includes/sync_logging.php';
    }

    protected function setUp(): void
    {
        parent::setUp();
        // course_changes has FKs to sync_runs and courses (FKs are ON in the
        // test harness), so seed the parents the logging rows reference.
        $this->db->exec("DELETE FROM course_changes");
        $this->db->exec("INSERT INTO sync_runs (sync_id, started_at, status) VALUES (1, '2026-01-01 00:00:00', 'running')");
        $this->db->exec("INSERT INTO courses (course_id, course_name) VALUES ('CRS-1', 'Test Course')");
    }

    private function fetchOnlyChange(): array
    {
        $rows = $this->db->query("SELECT * FROM course_changes")->fetchAll();
        $this->assertCount(1, $rows, 'Expected exactly one logged change');
        return $rows[0];
    }

    /**
     * The exact regression: passing a native int for elm_course_id must not
     * throw and must persist as the string form in the TEXT column.
     */
    public function testLogCourseChangeAcceptsNumericIntElmId(): void
    {
        logCourseChange($this->db, 1, 'CRS-1', 123456, 'Numeric ELM Course', 'removed_from_hub', 'hub_include_sync', 1, 0, 'kept active');

        $row = $this->fetchOnlyChange();
        $this->assertSame('123456', $row['elm_course_id']);
        $this->assertIsString($row['elm_course_id']);
    }

    /**
     * Reproduces the original defect path end-to-end: iterating an array keyed
     * by a numeric ELM id yields an int key, which is what the sync script feeds
     * to logCourseChange(). Before the fix this raised the TypeError above.
     */
    public function testLogCourseChangeFromNumericArrayKeyDoesNotThrow(): void
    {
        $existingCourses = [];
        $existingCourses['123456'] = ['course_id' => 'CRS-1', 'course_name' => 'Numeric ELM Course'];

        foreach ($existingCourses as $elmId => $existing) {
            // PHP has coerced the '123456' key to an int — this is the root cause.
            $this->assertIsInt($elmId);
            logCourseChange($this->db, 1, $existing['course_id'], $elmId, $existing['course_name'], 'removed_from_hub', 'hub_published', 1, 0, 'kept active');
        }

        $row = $this->fetchOnlyChange();
        $this->assertSame('123456', $row['elm_course_id']);
        $this->assertSame('CRS-1', $row['course_id']);
        $this->assertSame('removed_from_hub', $row['change_type']);
    }

    public function testLogCourseChangeAcceptsStringElmId(): void
    {
        logCourseChange($this->db, 1, 'CRS-1', 'ABC-123', 'Alpha ELM Course', 'new', null, null, null, 'New course');

        $row = $this->fetchOnlyChange();
        $this->assertSame('ABC-123', $row['elm_course_id']);
    }

    public function testLogCourseChangeAcceptsNullElmId(): void
    {
        logCourseChange($this->db, 1, 'CRS-1', null, 'No ELM Id', 'new');

        $row = $this->fetchOnlyChange();
        $this->assertNull($row['elm_course_id']);
    }

    public function testLogFieldChangeWritesRowOnlyWhenValueChanged(): void
    {
        $changed = logFieldChange($this->db, 1, 'CRS-1', 'ABC-123', 'Course', 'status', 'Inactive', 'Active');
        $this->assertTrue($changed);

        $unchanged = logFieldChange($this->db, 1, 'CRS-1', 'ABC-123', 'Course', 'status', 'Active', 'Active');
        $this->assertFalse($unchanged);

        // Only the first (genuine) change should have been written.
        $row = $this->fetchOnlyChange();
        $this->assertSame('updated', $row['change_type']);
        $this->assertSame('status', $row['field_name']);
        $this->assertSame('Inactive', $row['old_value']);
        $this->assertSame('Active', $row['new_value']);
    }

    /**
     * logFieldChange() carries the same int|string|null elm id tolerance.
     */
    public function testLogFieldChangeAcceptsNumericIntElmId(): void
    {
        $changed = logFieldChange($this->db, 1, 'CRS-1', 654321, 'Numeric ELM Course', 'hub_published', 1, 0);

        $this->assertTrue($changed);
        $row = $this->fetchOnlyChange();
        $this->assertSame('654321', $row['elm_course_id']);
    }
}
