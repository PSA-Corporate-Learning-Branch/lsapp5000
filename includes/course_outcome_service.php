<?php

/**
 * Course Learning Outcome Service
 *
 * Business logic for the shared learning-outcomes taxonomy and its per-course
 * attachments (courses_learning_outcomes junction). Outcomes are created on
 * first use straight from the course page ("create-on-add"): typing a name
 * that doesn't exist yet creates the taxonomy row and attaches it in one step,
 * making it available to every other course.
 *
 * Mutating functions return ['status' => ..., 'message' => string] — an
 * outcome status, never a Bootstrap class — and never redirect or exit (#509).
 * The page actions (addCourseOutcome / removeCourseOutcome) take the Actor and
 * enforce admin-only access themselves; attachOrCreateCourseOutcome() is the
 * permission-free core shared with the CLI importer.
 */

// sanitizeText() — normally auto-loaded via config.php, but declared here too
// so direct includers (CLI tools, tests) work standalone.
require_once __DIR__ . '/text_sanitizer.php';
require_once __DIR__ . '/actor.php';

const LEARNING_OUTCOME_MAX_LENGTH = 500;

/**
 * All outcomes, for the picker's option list.
 *
 * @return list<array{id: int, name: string}>
 */
function getAllLearningOutcomes(PDO $db): array
{
    $rows = $db->query('SELECT id, name FROM learning_outcomes ORDER BY name COLLATE NOCASE')->fetchAll(PDO::FETCH_ASSOC);
    return array_map(
        static fn(array $r): array => ['id' => (int)$r['id'], 'name' => (string)$r['name']],
        $rows
    );
}

/**
 * Outcomes attached to one course, in their per-course display order.
 *
 * @return list<array{id: int, name: string, display_order: int}>
 */
function getCourseOutcomes(PDO $db, int|string $courseId): array
{
    $stmt = $db->prepare(
        'SELECT lo.id, lo.name, clo.display_order
         FROM courses_learning_outcomes clo
         JOIN learning_outcomes lo ON lo.id = clo.learning_outcome_id
         WHERE clo.course_id = ?
         ORDER BY clo.display_order, lo.name COLLATE NOCASE'
    );
    $stmt->execute([$courseId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    return array_map(
        static fn(array $r): array => [
            'id' => (int)$r['id'],
            'name' => (string)$r['name'],
            'display_order' => (int)$r['display_order'],
        ],
        $rows
    );
}

/**
 * Page action: attach an outcome to a course. Admin only.
 *
 * @return array{status: 'success'|'unchanged'|'validation_failed'|'forbidden'|'not_found', message: string}
 */
function addCourseOutcome(PDO $db, Actor $actor, string $courseId, string $selected, string $newName): array
{
    if (!$actor->isAdmin()) {
        return ['status' => 'forbidden', 'message' => 'Only admins can change learning outcomes.'];
    }
    return attachOrCreateCourseOutcome($db, $courseId, $selected, $newName);
}

/**
 * Page action: detach an outcome from a course. Admin only. The taxonomy row
 * survives — it is shared with other courses.
 *
 * @return array{status: 'success'|'validation_failed'|'forbidden'|'not_found', message: string}
 */
function removeCourseOutcome(PDO $db, Actor $actor, string $courseId, string $outcomeId): array
{
    if (!$actor->isAdmin()) {
        return ['status' => 'forbidden', 'message' => 'Only admins can change learning outcomes.'];
    }
    $outcomeId = trim($outcomeId);
    if ($outcomeId === '' || !ctype_digit($outcomeId)) {
        return ['status' => 'validation_failed', 'message' => 'Invalid outcome.'];
    }
    $stmt = $db->prepare('DELETE FROM courses_learning_outcomes WHERE course_id = ? AND learning_outcome_id = ?');
    $stmt->execute([$courseId, (int)$outcomeId]);
    if ($stmt->rowCount() === 0) {
        return ['status' => 'not_found', 'message' => 'That outcome is not on this course.'];
    }
    return ['status' => 'success', 'message' => 'Outcome removed.'];
}

/**
 * Attach an outcome to a course, creating it first when needed — no
 * permission check, so only trusted callers (the page action above, the CLI
 * importer). $newName (the picker's free-text "new outcome" input) takes
 * precedence over $selected (an existing outcome id from the select): a typed
 * name is create-or-attach — matched case-insensitively against existing
 * outcomes so near-duplicates collapse onto the shared row.
 *
 * @return array{status: 'success'|'unchanged'|'validation_failed'|'not_found', message: string}
 */
function attachOrCreateCourseOutcome(PDO $db, string $courseId, string $selected, string $newName): array
{
    $courseStmt = $db->prepare('SELECT 1 FROM courses WHERE course_id = ?');
    $courseStmt->execute([$courseId]);
    if ($courseStmt->fetchColumn() === false) {
        return ['status' => 'not_found', 'message' => 'That course no longer exists.'];
    }

    $newName = trim(sanitizeText($newName));
    if ($newName !== '') {
        if (mb_strlen($newName) > LEARNING_OUTCOME_MAX_LENGTH) {
            return [
                'status' => 'validation_failed',
                'message' => 'Outcome is too long (max ' . LEARNING_OUTCOME_MAX_LENGTH . ' characters).',
            ];
        }
        $stmt = $db->prepare('SELECT id FROM learning_outcomes WHERE name = ? COLLATE NOCASE');
        $stmt->execute([$newName]);
        $outcomeId = $stmt->fetchColumn();
        if ($outcomeId === false) {
            $ins = $db->prepare('INSERT INTO learning_outcomes (name, slug) VALUES (?, ?)');
            $ins->execute([$newName, learningOutcomeSlug($newName)]);
            $outcomeId = $db->lastInsertId();
        }
        return attachCourseOutcome($db, $courseId, (int)$outcomeId);
    }

    $selected = trim($selected);
    if ($selected === '') {
        return ['status' => 'validation_failed', 'message' => 'Choose an outcome or type a new one.'];
    }
    if (!ctype_digit($selected)) {
        return ['status' => 'not_found', 'message' => 'Outcome not found.'];
    }
    $stmt = $db->prepare('SELECT id FROM learning_outcomes WHERE id = ?');
    $stmt->execute([(int)$selected]);
    if ($stmt->fetchColumn() === false) {
        return ['status' => 'not_found', 'message' => 'Outcome not found.'];
    }
    return attachCourseOutcome($db, $courseId, (int)$selected);
}

/**
 * Insert the junction row, appending to the course's outcome order.
 *
 * @return array{status: 'success'|'unchanged', message: string}
 */
function attachCourseOutcome(PDO $db, string $courseId, int $outcomeId): array
{
    $stmt = $db->prepare(
        'INSERT OR IGNORE INTO courses_learning_outcomes (course_id, learning_outcome_id, display_order)
         VALUES (?, ?, (SELECT COALESCE(MAX(display_order), 0) + 10 FROM courses_learning_outcomes WHERE course_id = ?))'
    );
    $stmt->execute([$courseId, $outcomeId, $courseId]);
    if ($stmt->rowCount() === 0) {
        return ['status' => 'unchanged', 'message' => 'That outcome is already on this course.'];
    }
    return ['status' => 'success', 'message' => 'Outcome added.'];
}

/** Slug for a newly created outcome, matching the taxonomy admin convention. */
function learningOutcomeSlug(string $name): string
{
    return trim(strtolower((string)preg_replace('/[^a-z0-9]+/i', '-', $name)), '-');
}
