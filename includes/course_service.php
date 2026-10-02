<?php

/**
 * Course Service
 *
 * Business logic for course detail page actions: notes, links, and team members.
 * Links and team members return ['message' => string, 'type' => string] for the
 * caller to display or flash; notes return an outcome status instead (see the
 * Notes section). Authorization checks (ownership, isAdmin) are handled here.
 */

// resolvePersonId() etc. — normally auto-loaded via config.php, but declared
// here too so direct includers (CLI tools, seed scripts, tests) work standalone.
require_once __DIR__ . '/people_picker_service.php';
require_once __DIR__ . '/actor.php';

// ── Notes (#509) ────────────────────────────────────────────────────────────
//
// The note actions take the Actor explicitly and return an outcome status
// instead of a Bootstrap class; course.php maps the status to an alert via
// courseNoteAlertType(). Every outcome carries a message, so no failure is
// silent. Edit/delete are scoped to the course in the URL: a note id from
// another course is not_found, even for an admin.

/**
 * @return array{status: 'success'|'validation_failed'|'not_found', message: string}
 */
function addCourseNote(PDO $db, Actor $actor, string $courseId, string $text): array
{
    $text = sanitizeText($text);
    if ($text === '') {
        return ['status' => 'validation_failed', 'message' => 'Write a note before adding it.'];
    }
    $courseStmt = $db->prepare("SELECT 1 FROM courses WHERE course_id = ?");
    $courseStmt->execute([$courseId]);
    if ($courseStmt->fetchColumn() === false) {
        return ['status' => 'not_found', 'message' => 'That course no longer exists.'];
    }
    $stmt = $db->prepare("INSERT INTO courses_notes (course_id, note, created_by_id) VALUES (?, ?, ?)");
    $stmt->execute([$courseId, $text, $actor->personId]);
    return ['status' => 'success', 'message' => 'Note added.'];
}

/**
 * @return array{status: 'success'|'validation_failed'|'forbidden'|'not_found', message: string}
 */
function editCourseNote(PDO $db, Actor $actor, string $courseId, int $noteId, string $text): array
{
    $denied = courseNoteAccessDenial($db, $actor, $courseId, $noteId);
    if ($denied !== null) {
        return $denied;
    }
    $text = sanitizeText($text);
    if ($text === '') {
        return ['status' => 'validation_failed', 'message' => 'A note cannot be empty. Delete it instead.'];
    }
    $stmt = $db->prepare(
        "UPDATE courses_notes SET note = ?, updated_at = datetime('now', 'localtime') WHERE id = ?"
    );
    $stmt->execute([$text, $noteId]);
    return ['status' => 'success', 'message' => 'Note updated.'];
}

/**
 * @return array{status: 'success'|'forbidden'|'not_found', message: string}
 */
function deleteCourseNote(PDO $db, Actor $actor, string $courseId, int $noteId): array
{
    $denied = courseNoteAccessDenial($db, $actor, $courseId, $noteId);
    if ($denied !== null) {
        return $denied;
    }
    $stmt = $db->prepare("DELETE FROM courses_notes WHERE id = ?");
    $stmt->execute([$noteId]);
    return ['status' => 'success', 'message' => 'Note deleted.'];
}

/**
 * Null when $actor may change the note; otherwise the failure to return.
 * The note must belong to $courseId, and the actor must be its author or an admin.
 *
 * @return array{status: 'forbidden'|'not_found', message: string}|null
 */
function courseNoteAccessDenial(PDO $db, Actor $actor, string $courseId, int $noteId): ?array
{
    $stmt = $db->prepare("SELECT created_by_id FROM courses_notes WHERE id = ? AND course_id = ?");
    $stmt->execute([$noteId, $courseId]);
    $authorId = $stmt->fetchColumn();
    if ($authorId === false) {
        return ['status' => 'not_found', 'message' => 'That note no longer exists.'];
    }
    if ((int)$authorId !== $actor->personId && !$actor->isAdmin()) {
        return ['status' => 'forbidden', 'message' => 'You can only change or delete your own notes.'];
    }
    return null;
}

/**
 * @return array{message: string, type: string}
 */
function addCourseLink(
    PDO $db,
    int|string $courseId,
    string $url,
    int $linkTypeId,
    string $description,
    string $userId
): array {
    $url = trim($url);
    $description = sanitizeText($description);
    if (!$url || $linkTypeId < 1) {
        return ['message' => '', 'type' => ''];
    }
    $url = validateCourseLinkValue($db, $linkTypeId, $url);
    if ($url === null) {
        return ['message' => 'Invalid URL or path for this link type.', 'type' => 'danger'];
    }
    $personIdStmt = $db->prepare("SELECT id FROM people WHERE idir = ? COLLATE NOCASE");
    $personIdStmt->execute([$userId]);
    $personId = $personIdStmt->fetchColumn();
    $createdById = $personId !== false ? (int)$personId : null;
    $stmt = $db->prepare(
        "INSERT INTO courses_links (course_id, url, link_type_id, description, created_by_id) VALUES (?, ?, ?, ?, ?)"
    );
    $stmt->execute([$courseId, $url, $linkTypeId, $description ?: null, $createdById]);
    return ['message' => 'Link added.', 'type' => 'success'];
}

/**
 * @return array{message: string, type: string}
 */
function editCourseLink(PDO $db, int $linkId, string $url, int $linkTypeId, string $description, string $userId): array
{
    $url = trim($url);
    $description = sanitizeText($description);
    if (!$linkId || !$url || $linkTypeId < 1) {
        return ['message' => '', 'type' => ''];
    }
    $url = validateCourseLinkValue($db, $linkTypeId, $url);
    if ($url === null) {
        return ['message' => 'Invalid URL or path for this link type.', 'type' => 'danger'];
    }
    $ownerStmt = $db->prepare("
        SELECT p.idir FROM courses_links cl
        LEFT JOIN people p ON p.id = cl.created_by_id
        WHERE cl.id = ?
    ");
    $ownerStmt->execute([$linkId]);
    $owner = $ownerStmt->fetchColumn();
    if ($owner === $userId || isAdmin()) {
        $stmt = $db->prepare(
            "UPDATE courses_links SET url = ?, link_type_id = ?, description = ?,"
            . " updated_at = datetime('now', 'localtime') WHERE id = ?"
        );
        $stmt->execute([$url, $linkTypeId, $description ?: null, $linkId]);
        return ['message' => 'Link updated.', 'type' => 'success'];
    }
    return ['message' => '', 'type' => ''];
}

/**
 * Validate and normalize a course link value based on the link type's url_type.
 * Returns the normalized value, or null if invalid.
 */
function validateCourseLinkValue(PDO $db, int $linkTypeId, string $value): ?string
{
    $stmt = $db->prepare("SELECT url_type FROM link_types WHERE id = ?");
    $stmt->execute([$linkTypeId]);
    $urlType = $stmt->fetchColumn();

    if ($urlType === 'path') {
        // Normalize drive letter paths to forward-slash-free UNC where possible,
        // but accept both UNC (\\server\share) and drive letters (X:\path)
        $value = str_replace('/', '\\', $value);
        if (preg_match('/^[A-Za-z]:\\\\/', $value) || str_starts_with($value, '\\\\')) {
            return $value;
        }
        return null;
    }

    // URL type: must be http or https
    if (preg_match('#^https?://#i', $value)) {
        return $value;
    }
    return null;
}

/**
 * @return array{message: string, type: string}
 */
function deleteCourseLink(PDO $db, int $linkId, string $userId): array
{
    if (!$linkId) {
        return ['message' => '', 'type' => ''];
    }
    $ownerStmt = $db->prepare("
        SELECT p.idir FROM courses_links cl
        LEFT JOIN people p ON p.id = cl.created_by_id
        WHERE cl.id = ?
    ");
    $ownerStmt->execute([$linkId]);
    $owner = $ownerStmt->fetchColumn();
    if ($owner === $userId || isAdmin()) {
        $stmt = $db->prepare("DELETE FROM courses_links WHERE id = ?");
        $stmt->execute([$linkId]);
        return ['message' => 'Link deleted.', 'type' => 'warning'];
    }
    return ['message' => '', 'type' => ''];
}

/**
 * @return array{message: string, type: string}
 */
function addCourseTeamMember(PDO $db, int|string $courseId, string $person, string $role): array
{
    // $person is a people.id (from the picker) or a legacy idir (no-JS fallback);
    // resolvePersonId() (includes/people_picker_service.php) accepts either. (#108)
    $role = sanitizeText($role);
    $personId = resolvePersonId($db, $person);
    if ($personId === null) {
        // Non-empty but unresolved = bad token; empty = nothing submitted (no-op).
        return trim($person) !== ''
            ? ['message' => 'Person not found.', 'type' => 'danger']
            : ['message' => '', 'type' => ''];
    }
    if (!$role) {
        // A person was chosen without a role — surface it rather than no-op silently
        // (e.g. a crafted POST that bypassed the form's required role select). (#108)
        return ['message' => 'Select a role for the team member.', 'type' => 'warning'];
    }
    $stmt = $db->prepare(
        "INSERT OR IGNORE INTO courses_people (course_id, person_id, role, date) VALUES (?, ?, ?, date('now'))"
    );
    $stmt->execute([$courseId, $personId, $role]);
    return ['message' => $role . ' added.', 'type' => 'success'];
}

/**
 * Retire (soft-remove) an active team assignment by setting ended_at.
 * Preserves the row so the record of service is not lost.
 *
 * @return array{message: string, type: string}
 */
function retireCourseTeamMember(PDO $db, int|string $courseId, string $person, string $role, string $date): array
{
    $role = trim($role);
    $date = trim($date);
    $personId = resolvePersonId($db, $person);
    if ($personId === null || !$role) {
        return ['message' => '', 'type' => ''];
    }
    $stmt = $db->prepare("
        UPDATE courses_people
        SET ended_at = datetime('now', 'localtime')
        WHERE course_id = ?
          AND person_id = ?
          AND role = ? AND date = ? AND ended_at IS NULL
    ");
    $stmt->execute([$courseId, $personId, $role, $date]);
    if ($stmt->rowCount() > 0) {
        return ['message' => 'Team member retired.', 'type' => 'success'];
    }
    return ['message' => '', 'type' => ''];
}

/**
 * Reinstate a previously-retired team assignment by clearing ended_at.
 *
 * @return array{message: string, type: string}
 */
function reinstateCourseTeamMember(PDO $db, int|string $courseId, string $person, string $role, string $date): array
{
    $role = trim($role);
    $date = trim($date);
    $personId = resolvePersonId($db, $person);
    if ($personId === null || !$role) {
        return ['message' => '', 'type' => ''];
    }
    $stmt = $db->prepare("
        UPDATE courses_people
        SET ended_at = NULL
        WHERE course_id = ?
          AND person_id = ?
          AND role = ? AND date = ?
    ");

    try {
        $stmt->execute([$courseId, $personId, $role, $date]);
    } catch (\PDOException $e) {
        // idx_courses_people_one_active permits one active row per
        // (course, person, role). Reinstating a retired stint while a later one
        // is active would make the person appear on the team twice — which is
        // what that index exists to prevent. Report it rather than 500.
        return [
            'message' => 'That person already holds this role on the course. '
                . 'Retire the current assignment first if you meant to restore the earlier one.',
            'type' => 'warning',
        ];
    }

    if ($stmt->rowCount() > 0) {
        return ['message' => 'Team member reinstated.', 'type' => 'success'];
    }
    return ['message' => '', 'type' => ''];
}

/**
 * Hard delete — permanently removes a team row. Intended for two cases:
 *   1. Undoing a just-added assignment that was a mistake.
 *   2. Scrubbing an obsolete historical row (admin-only).
 * Retiring (soft-remove) is preferred for normal workflow to preserve history.
 *
 * @return array{message: string, type: string}
 */
function deleteCourseTeamHistory(PDO $db, int|string $courseId, string $person, string $role, string $date): array
{
    $role = trim($role);
    $date = trim($date);
    $personId = resolvePersonId($db, $person);
    if ($personId === null || !$role) {
        return ['message' => '', 'type' => ''];
    }
    $stmt = $db->prepare("
        DELETE FROM courses_people
        WHERE course_id = ?
          AND person_id = ?
          AND role = ? AND date = ?
    ");
    $stmt->execute([$courseId, $personId, $role, $date]);
    return ['message' => 'Team entry permanently deleted.', 'type' => 'danger'];
}

/**
 * Active courses that do not yet have a legacy content folder assigned — the candidate
 * list for assigning a content-inventory folder to a course.
 *
 * @return list<array{course_id: string, course_name: ?string, course_short: ?string, status: ?string}>
 */
function coursesWithoutLegacyContentFolder(PDO $db): array
{
    $stmt = $db->query(
        "SELECT course_id, course_name, course_short, status
         FROM courses
         WHERE status = 'Active'
           AND (legacy_content_folder IS NULL OR legacy_content_folder = '')
         ORDER BY course_name COLLATE NOCASE"
    );
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Courses currently pointing at a given content folder within a source.
 *
 * @return list<array{course_id: string, course_name: ?string, course_short: ?string, status: ?string}>
 */
function coursesAssignedToFolder(PDO $db, string $folder, string $source): array
{
    $stmt = $db->prepare(
        "SELECT course_id, course_name, course_short, status
         FROM courses
         WHERE legacy_content_folder = :folder AND legacy_content_source = :source
         ORDER BY course_name COLLATE NOCASE"
    );
    $stmt->execute([':folder' => $folder, ':source' => $source]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Courses pointing at a given content folder NAME across *all* sources (each row carries
 * its own legacy_content_source). A root-folder name can legitimately exist in more than
 * one content source, so surfacing every assignment — regardless of which source the
 * folder view is scoped to — keeps admins from double-assigning a folder blindly.
 *
 * @return list<array{course_id: string, course_name: ?string, course_short: ?string, status: ?string, legacy_content_source: ?string}>
 */
function coursesAssignedToFolderAnySource(PDO $db, string $folder): array
{
    $stmt = $db->prepare(
        "SELECT course_id, course_name, course_short, status, legacy_content_source
         FROM courses
         WHERE legacy_content_folder = :folder AND legacy_content_folder != ''
         ORDER BY course_name COLLATE NOCASE"
    );
    $stmt->execute([':folder' => $folder]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Assign a content-inventory folder to a course (sets courses.legacy_content_folder
 * and legacy_content_source). The source is validated/normalized by the caller; a blank
 * source falls back to the default 'learning'.
 *
 * @return array{message: string, type: string}
 */
function assignLegacyContentFolder(PDO $db, string $courseId, string $folder, string $source, string $actorIdir): array
{
    $courseId = trim($courseId);
    $folder = trim($folder);
    $source = trim($source) !== '' ? trim($source) : 'learning';

    if ($courseId === '') {
        return ['message' => 'Select a course to assign this folder to.', 'type' => 'warning'];
    }
    if ($folder === '') {
        return ['message' => 'No folder specified.', 'type' => 'warning'];
    }

    $lookup = $db->prepare("SELECT course_name FROM courses WHERE course_id = ?");
    $lookup->execute([$courseId]);
    $courseName = $lookup->fetchColumn();
    if ($courseName === false) {
        return ['message' => 'Course not found.', 'type' => 'danger'];
    }

    $stmt = $db->prepare(
        "UPDATE courses SET
            legacy_content_folder = :folder,
            legacy_content_source = :source,
            modified_at = datetime('now', 'localtime'),
            modified_by_person_id = (SELECT id FROM people WHERE idir = :idir COLLATE NOCASE)
         WHERE course_id = :course_id"
    );
    $stmt->execute([
        ':folder' => $folder,
        ':source' => $source,
        ':idir' => $actorIdir,
        ':course_id' => $courseId,
    ]);

    $label = (string) $courseName !== '' ? (string) $courseName : $courseId;
    return ['message' => 'Assigned folder to ' . $label . '.', 'type' => 'success'];
}

/**
 * Clear a course's legacy content folder assignment.
 *
 * @return array{message: string, type: string}
 */
function unassignLegacyContentFolder(PDO $db, string $courseId, string $actorIdir): array
{
    $courseId = trim($courseId);
    if ($courseId === '') {
        return ['message' => 'No course specified.', 'type' => 'warning'];
    }

    $lookup = $db->prepare("SELECT course_name FROM courses WHERE course_id = ?");
    $lookup->execute([$courseId]);
    $courseName = $lookup->fetchColumn();
    if ($courseName === false) {
        return ['message' => 'Course not found.', 'type' => 'danger'];
    }

    $stmt = $db->prepare(
        "UPDATE courses SET
            legacy_content_folder = '',
            modified_at = datetime('now', 'localtime'),
            modified_by_person_id = (SELECT id FROM people WHERE idir = :idir COLLATE NOCASE)
         WHERE course_id = :course_id"
    );
    $stmt->execute([':idir' => $actorIdir, ':course_id' => $courseId]);

    $label = (string) $courseName !== '' ? (string) $courseName : $courseId;
    return ['message' => 'Removed the folder assignment from ' . $label . '.', 'type' => 'success'];
}
