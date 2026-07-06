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
 * Mutating functions return ['message' => string, 'type' => string] for the
 * caller to display or flash — they never redirect or exit.
 */

// sanitizeText() — normally auto-loaded via config.php, but declared here too
// so direct includers (CLI tools, tests) work standalone.
require_once __DIR__ . '/text_sanitizer.php';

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
 * Attach an outcome to a course. $newName (the picker's free-text "new
 * outcome" input) takes precedence over $selected (an existing outcome id
 * from the select): a typed name is create-or-attach — matched
 * case-insensitively against existing outcomes so near-duplicates collapse
 * onto the shared row. Empty inputs are a silent no-op (nothing submitted).
 *
 * @return array{message: string, type: string}
 */
function addCourseOutcome(PDO $db, int|string $courseId, string $selected, string $newName): array
{
    $newName = trim(sanitizeText($newName));

    if ($newName !== '') {
        if (mb_strlen($newName) > LEARNING_OUTCOME_MAX_LENGTH) {
            return ['message' => 'Outcome is too long (max ' . LEARNING_OUTCOME_MAX_LENGTH . ' characters).', 'type' => 'danger'];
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
        // Nothing chosen and nothing typed — no-op, not an error (e.g. a bare
        // submit of the picker form).
        return ['message' => '', 'type' => ''];
    }
    if (!ctype_digit($selected)) {
        return ['message' => 'Outcome not found.', 'type' => 'danger'];
    }
    $stmt = $db->prepare('SELECT id FROM learning_outcomes WHERE id = ?');
    $stmt->execute([(int)$selected]);
    if ($stmt->fetchColumn() === false) {
        return ['message' => 'Outcome not found.', 'type' => 'danger'];
    }
    return attachCourseOutcome($db, $courseId, (int)$selected);
}

/**
 * Detach an outcome from a course. The taxonomy row survives — it is shared
 * with other courses.
 *
 * @return array{message: string, type: string}
 */
function removeCourseOutcome(PDO $db, int|string $courseId, string $outcomeId): array
{
    $outcomeId = trim($outcomeId);
    if ($outcomeId === '' || !ctype_digit($outcomeId)) {
        return ['message' => 'Invalid outcome.', 'type' => 'danger'];
    }
    $stmt = $db->prepare('DELETE FROM courses_learning_outcomes WHERE course_id = ? AND learning_outcome_id = ?');
    $stmt->execute([$courseId, (int)$outcomeId]);
    if ($stmt->rowCount() === 0) {
        return ['message' => 'That outcome is not on this course.', 'type' => 'warning'];
    }
    return ['message' => 'Outcome removed.', 'type' => 'success'];
}

/**
 * Insert the junction row, appending to the course's outcome order.
 *
 * @return array{message: string, type: string}
 */
function attachCourseOutcome(PDO $db, int|string $courseId, int $outcomeId): array
{
    $stmt = $db->prepare(
        'INSERT OR IGNORE INTO courses_learning_outcomes (course_id, learning_outcome_id, display_order)
         VALUES (?, ?, (SELECT COALESCE(MAX(display_order), 0) + 10 FROM courses_learning_outcomes WHERE course_id = ?))'
    );
    $stmt->execute([$courseId, $outcomeId, $courseId]);
    if ($stmt->rowCount() === 0) {
        return ['message' => 'That outcome is already on this course.', 'type' => 'info'];
    }
    return ['message' => 'Outcome added.', 'type' => 'success'];
}

/** Slug for a newly created outcome, matching the taxonomy admin convention. */
function learningOutcomeSlug(string $name): string
{
    return trim(strtolower((string)preg_replace('/[^a-z0-9]+/i', '-', $name)), '-');
}
