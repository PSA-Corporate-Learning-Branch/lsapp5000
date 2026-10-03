<?php

/**
 * eLearning offerings (#441).
 *
 * A self-paced course (eLearning, Curated Pathway) still needs an ELM class
 * for learners to enrol in, but that class is one long-running *offering*
 * rather than a dated session. Each revision of the course gets a new
 * offering whose code increments the course's item code (ITEM-2740-1, -2, …),
 * and only one offering is ever active. Offerings are ordinary `classes` rows;
 * what differs is how they are read and rolled over.
 */

require_once __DIR__ . '/actor.php';

/** Delivery methods whose classes are long-running offerings, not sessions. */
const COURSE_OFFERING_DELIVERY_SLUGS = ['elearning', 'curated-pathway'];

/**
 * An offering is an ELM class, so only a self-paced course registered on the
 * PSA Learning System has one; on Kepler, LearningHUB etc. the idea is moot.
 *
 * @param array<string, mixed> $course Needs delivery_method_slug and platform.
 */
function courseHasOfferings(array $course): bool
{
    return ($course['platform'] ?? '') === 'PSA Learning System'
        && in_array($course['delivery_method_slug'] ?? '', COURSE_OFFERING_DELIVERY_SLUGS, true);
}

/**
 * The code a new offering would get: the course item code plus one more than
 * the highest numeric suffix already used. Codes from another item (a longer
 * item code sharing the prefix) or without a suffix never count.
 *
 * @param list<string> $existingCodes
 */
function courseNextOfferingCode(string $courseItemCode, array $existingCodes): string
{
    $courseItemCode = trim($courseItemCode);
    if ($courseItemCode === '') {
        return '';
    }
    $pattern = '/^' . preg_quote($courseItemCode, '/') . '-(\d+)$/i';
    $highest = 0;
    foreach ($existingCodes as $code) {
        if (preg_match($pattern, trim($code), $m)) {
            $highest = max($highest, (int)$m[1]);
        }
    }
    return $courseItemCode . '-' . ($highest + 1);
}

/**
 * Record a new offering for a self-paced course. Admin only.
 *
 * With $closeCurrent (the default in the form) every active offering is
 * closed and the new one becomes active, in one transaction. Without it the
 * current offering stays open and the new one is staged as Pending, so there
 * is never more than one active offering. A course with no active offering
 * gets an active one either way.
 *
 * @return array{status: string, message: string}
 */
function createCourseOffering(PDO $db, Actor $actor, string $courseId, string $itemCode, string $startDate, bool $closeCurrent): array
{
    if (!$actor->isAdmin()) {
        return ['status' => 'forbidden', 'message' => 'Only admins can record a new offering.'];
    }

    $stmt = $db->prepare(
        "SELECT c.course_id, c.course_name, c.platform, dm.slug AS delivery_method_slug, dm.name AS delivery_method_name
         FROM courses c LEFT JOIN delivery_methods dm ON dm.id = c.delivery_method_id
         WHERE c.course_id = ?"
    );
    $stmt->execute([$courseId]);
    $course = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$course) {
        return ['status' => 'not_found', 'message' => 'Course not found.'];
    }
    if (!courseHasOfferings($course)) {
        return ['status' => 'validation_failed', 'message' => 'Only eLearning and Curated Pathway courses on the PSA Learning System have offerings.'];
    }

    $itemCode = trim($itemCode);
    if ($itemCode === '') {
        return ['status' => 'validation_failed', 'message' => 'Enter the offering’s ELM class code.'];
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $startDate);
    if ($date === false || $date->format('Y-m-d') !== $startDate) {
        return ['status' => 'validation_failed', 'message' => 'Enter a valid start date.'];
    }

    $dupe = $db->prepare(
        "SELECT COUNT(*) FROM classes
         WHERE course_id = ? AND item_code = ? COLLATE NOCASE AND COALESCE(status, '') <> 'Deleted'"
    );
    $dupe->execute([$courseId, $itemCode]);
    if ((int)$dupe->fetchColumn() > 0) {
        return ['status' => 'validation_failed', 'message' => "{$itemCode} is already an offering of this course."];
    }

    $now = date('Y-m-d H:i:s');
    $db->beginTransaction();
    try {
        $active = $db->prepare("SELECT item_code FROM classes WHERE course_id = ? AND status = 'Active'");
        $active->execute([$courseId]);
        $activeCodes = array_map('strval', $active->fetchAll(PDO::FETCH_COLUMN));

        if ($closeCurrent && $activeCodes !== []) {
            $db->prepare(
                "UPDATE classes SET status = 'Closed', modified = ?, modified_by_person_id = ?
                 WHERE course_id = ? AND status = 'Active'"
            )->execute([$now, $actor->personId, $courseId]);
        }
        $status = ($closeCurrent || $activeCodes === []) ? 'Active' : 'Pending';

        $classId = date('YmdHis') . '-' . bin2hex(random_bytes(2));
        $db->prepare(
            "INSERT INTO classes
                (class_id, status, requested, requested_by_person_id, dedicated, course_id, course_name,
                 item_code, start_date, end_date, times, course_days, enrolled, reserved_seats,
                 pending_approval, waitlisted, dropped, modified, modified_by_person_id, delivery_method,
                 shipping_status)
             VALUES (?, ?, ?, ?, 'ELM', ?, ?, ?, ?, ?, 'Self-paced', '1', 0, 0, 0, 0, 0, ?, ?, ?, 'No Ship')"
        )->execute([
            $classId, $status, $now, $actor->personId, $courseId, (string)$course['course_name'],
            $itemCode, $startDate, $startDate, $now, $actor->personId, (string)$course['delivery_method_name'],
        ]);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }

    $closedCodes = array_filter($activeCodes, static fn (string $code): bool => $code !== '');
    $closed = match (true) {
        !$closeCurrent || $activeCodes === [] => '',
        $closedCodes === [] => ' The previous offering was closed.',
        default => ' Closed ' . implode(', ', $closedCodes) . '.',
    };
    $message = $status === 'Active'
        ? "{$itemCode} is now the current offering.{$closed}"
        : "{$itemCode} added as a pending offering; the current offering stays active.";
    return ['status' => 'success', 'message' => $message];
}
