<?php

/**
 * Course Relationship Service
 *
 * Typed, directed pairwise relationships between courses via the
 * `courses_related_courses` junction, categorised by the CRUD-managed
 * `relationship_types` taxonomy (seeded with Prerequisite + Series).
 *
 * An edge (course_id -> related_course_id) is OWNED by course_id. For a
 * DIRECTIONAL type it reads one way on each course (course_id has prerequisite
 * related_course_id; related_course_id is a "Prerequisite for" course_id). For
 * a SYMMETRIC type (e.g. Series) a single canonical row is stored with the pair
 * ordered course_id < related_course_id, so an unordered pair is never
 * duplicated and reads identically from both ends.
 *
 * The mutating actions take the Actor, are admin-only, and return an outcome
 * status ['status' => ..., 'message' => ...] — never a Bootstrap class — and
 * never redirect or exit (the #509 contract shared with course_service.php).
 */

require_once __DIR__ . '/actor.php';

/**
 * All relationship types, ordered for display / select menus.
 *
 * @return array<int, array<string, mixed>>
 */
function listRelationshipTypes(PDO $db): array
{
    return $db->query(
        "SELECT * FROM relationship_types ORDER BY display_order, name"
    )->fetchAll(PDO::FETCH_ASSOC);
}

/** @return array<string, mixed>|null */
function getRelationshipType(PDO $db, int $id): ?array
{
    $stmt = $db->prepare("SELECT * FROM relationship_types WHERE id = ?");
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/** Whether a course_id exists (used to reject dangling relationships). */
function relationshipCourseExists(PDO $db, string $courseId): bool
{
    $stmt = $db->prepare("SELECT 1 FROM courses WHERE course_id = ?");
    $stmt->execute([$courseId]);
    return (bool)$stmt->fetchColumn();
}

/**
 * Order a course-id pair so symmetric edges have a single canonical form.
 *
 * @return array{0: string, 1: string}
 */
function canonicalizeCoursePair(string $a, string $b): array
{
    return $a <= $b ? [$a, $b] : [$b, $a];
}

/**
 * Related courses for a course, in BOTH directions, joined to titles and type.
 *
 * Each row carries `direction` ('outgoing' = this course owns the edge,
 * 'incoming' = the far course owns it) plus the type's `directionality` and
 * labels so the view can render directional edges under forward/inverse
 * headings and symmetric edges under one heading.
 *
 * @return array<int, array<string, mixed>>
 */
function getRelatedCoursesForCourse(PDO $db, string $courseId): array
{
    $sql = "
        SELECT rt.id AS relationship_type_id, rt.name AS type_name, rt.inverse_name,
               rt.directionality, rt.display_order,
               'outgoing' AS direction,
               crc.related_course_id AS other_course_id,
               c.course_name AS other_course_title,
               c.status AS other_course_status
        FROM courses_related_courses crc
        JOIN relationship_types rt ON rt.id = crc.relationship_type_id
        JOIN courses c ON c.course_id = crc.related_course_id
        WHERE crc.course_id = :cid
        UNION ALL
        SELECT rt.id, rt.name, rt.inverse_name,
               rt.directionality, rt.display_order,
               'incoming',
               crc.course_id,
               c.course_name,
               c.status
        FROM courses_related_courses crc
        JOIN relationship_types rt ON rt.id = crc.relationship_type_id
        JOIN courses c ON c.course_id = crc.course_id
        WHERE crc.related_course_id = :cid2
        ORDER BY display_order, type_name, other_course_title
    ";
    $stmt = $db->prepare($sql);
    $stmt->execute([':cid' => $courseId, ':cid2' => $courseId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Add a relationship owned by $courseId to $relatedCourseId of the given type.
 * Symmetric types are stored in canonical (min, max) order. Admin only.
 *
 * @return array{status: 'success'|'unchanged'|'validation_failed'|'forbidden'|'not_found', message: string}
 */
function addCourseRelationship(PDO $db, Actor $actor, string $courseId, string $relatedCourseId, int $relationshipTypeId): array
{
    if (!$actor->isAdmin()) {
        return ['status' => 'forbidden', 'message' => 'Only admins can change related courses.'];
    }
    $courseId = trim($courseId);
    $relatedCourseId = trim($relatedCourseId);

    if ($relatedCourseId === '' || $relationshipTypeId <= 0) {
        return ['status' => 'validation_failed', 'message' => 'Choose a relationship and a course.'];
    }
    if ($courseId === $relatedCourseId) {
        return ['status' => 'validation_failed', 'message' => 'A course cannot relate to itself.'];
    }

    $type = getRelationshipType($db, $relationshipTypeId);
    if ($type === null) {
        return ['status' => 'validation_failed', 'message' => 'Unknown relationship type.'];
    }
    if (!relationshipCourseExists($db, $courseId)) {
        return ['status' => 'not_found', 'message' => 'Course not found.'];
    }
    if (!relationshipCourseExists($db, $relatedCourseId)) {
        return ['status' => 'not_found', 'message' => 'The selected related course could not be found.'];
    }

    [$storeCourse, $storeRelated] = ($type['directionality'] === 'symmetric')
        ? canonicalizeCoursePair($courseId, $relatedCourseId)
        : [$courseId, $relatedCourseId];

    $stmt = $db->prepare(
        "INSERT OR IGNORE INTO courses_related_courses (course_id, related_course_id, relationship_type_id)
         VALUES (?, ?, ?)"
    );
    $stmt->execute([$storeCourse, $storeRelated, $relationshipTypeId]);

    if ($stmt->rowCount() === 0) {
        return ['status' => 'unchanged', 'message' => 'That relationship already exists.'];
    }
    return ['status' => 'success', 'message' => $type['name'] . ' relationship added.'];
}

/**
 * Remove a relationship. Admin only. Directional edges are removed only by
 * their owner ($courseId); symmetric edges can be removed from either endpoint
 * (the pair is canonicalized first).
 *
 * @return array{status: 'success'|'validation_failed'|'forbidden'|'not_found', message: string}
 */
function removeCourseRelationship(PDO $db, Actor $actor, string $courseId, string $relatedCourseId, int $relationshipTypeId): array
{
    if (!$actor->isAdmin()) {
        return ['status' => 'forbidden', 'message' => 'Only admins can change related courses.'];
    }
    $courseId = trim($courseId);
    $relatedCourseId = trim($relatedCourseId);
    if ($relatedCourseId === '' || $relationshipTypeId <= 0) {
        return ['status' => 'validation_failed', 'message' => 'That relationship could not be identified.'];
    }

    $type = getRelationshipType($db, $relationshipTypeId);
    if ($type === null) {
        return ['status' => 'not_found', 'message' => 'That relationship no longer exists.'];
    }

    [$targetCourse, $targetRelated] = ($type['directionality'] === 'symmetric')
        ? canonicalizeCoursePair($courseId, $relatedCourseId)
        : [$courseId, $relatedCourseId];

    $stmt = $db->prepare(
        "DELETE FROM courses_related_courses
         WHERE course_id = ? AND related_course_id = ? AND relationship_type_id = ?"
    );
    $stmt->execute([$targetCourse, $targetRelated, $relationshipTypeId]);

    if ($stmt->rowCount() === 0) {
        return ['status' => 'not_found', 'message' => 'That relationship no longer exists.'];
    }
    return ['status' => 'success', 'message' => 'Relationship removed.'];
}
