<?php

declare(strict_types=1);

/**
 * Database-backed change logging for the ELM/PeopleSoft course sync
 * (Stage 2, elm-course-sync.php).
 *
 * Extracted from the procedural sync script so the logging contract is
 * strict-typed and unit-testable (see tests/Unit/SyncLoggingTest.php). Unlike
 * the pure transforms in sync_helpers.php, these take a PDO and write to the
 * `course_changes` audit table.
 */

/**
 * Append one change row to `course_changes`.
 *
 * $elmCourseId is intentionally int|string|null. Courses are keyed by
 * elm_course_id during the sync, and PHP coerces purely-numeric array keys to
 * int — so a numeric ELM id arrives here as an int when it comes from a foreach
 * key (see the `$existingCourses` loop in elm-course-sync.php). Passing a raw
 * int into a `?string` parameter under declare(strict_types=1) was a latent
 * TypeError. We accept int|string|null (matching $syncId/$oldValue/$newValue,
 * which are already int-tolerant) and normalize to a string for the TEXT column.
 */
function logCourseChange(PDO $db, int|string $syncId, string $courseId, int|string|null $elmCourseId, ?string $courseName, string $changeType, ?string $fieldName = null, int|string|null $oldValue = null, int|string|null $newValue = null, ?string $reason = null): void
{
    $elmCourseId = $elmCourseId === null ? null : (string) $elmCourseId;

    $stmt = $db->prepare("
        INSERT INTO course_changes (
            sync_id, course_id, elm_course_id, course_name,
            change_type, field_name, old_value, new_value, change_reason
        ) VALUES (
            :sync_id, :course_id, :elm_course_id, :course_name,
            :change_type, :field_name, :old_value, :new_value, :reason
        )
    ");
    $stmt->execute([
        ':sync_id' => $syncId,
        ':course_id' => $courseId,
        ':elm_course_id' => $elmCourseId,
        ':course_name' => $courseName,
        ':change_type' => $changeType,
        ':field_name' => $fieldName,
        ':old_value' => $oldValue,
        ':new_value' => $newValue,
        ':reason' => $reason
    ]);
}

/**
 * Log a single field change, but only when the value actually changed
 * (strict `!==`). Returns true if a row was written. $elmCourseId is
 * int|string|null for the same array-key-coercion reason as logCourseChange().
 */
function logFieldChange(PDO $db, int|string $syncId, string $courseId, int|string|null $elmCourseId, ?string $courseName, string $fieldName, int|string|null $oldValue, int|string|null $newValue): bool
{
    if ($oldValue !== $newValue) {
        logCourseChange($db, $syncId, $courseId, $elmCourseId, $courseName, 'updated', $fieldName, $oldValue, $newValue);
        return true;
    }
    return false;
}
