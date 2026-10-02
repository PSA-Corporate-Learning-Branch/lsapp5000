<?php

/**
 * Course Service
 *
 * Business logic for course detail page actions: notes, links, and team members.
 * Each action returns an outcome status ['status' => ..., 'message' => string]
 * (see the Notes section) and enforces its own permission rule against the
 * Actor it is given.
 */

// resolvePersonId() etc. — normally auto-loaded via config.php, but declared
// here too so direct includers (CLI tools, seed scripts, tests) work standalone.
require_once __DIR__ . '/people_picker_service.php';
require_once __DIR__ . '/actor.php';

// ── Notes (#509) ────────────────────────────────────────────────────────────
//
// The note actions take the Actor explicitly and return an outcome status
// instead of a Bootstrap class; course.php maps the status to an alert via
// courseActionAlertType(). Every outcome carries a message, so no failure is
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

// ── Links (#509) ────────────────────────────────────────────────────────────
//
// Same contract as the note actions: an explicit Actor, an outcome status,
// course scoping on edit/delete. Imported links have no recorded author, so
// only admins can change them.

/**
 * @return array{status: 'success'|'validation_failed'|'not_found', message: string}
 */
function addCourseLink(PDO $db, Actor $actor, string $courseId, string $url, int $linkTypeId, string $description): array
{
    $courseStmt = $db->prepare("SELECT 1 FROM courses WHERE course_id = ?");
    $courseStmt->execute([$courseId]);
    if ($courseStmt->fetchColumn() === false) {
        return ['status' => 'not_found', 'message' => 'That course no longer exists.'];
    }
    $value = courseLinkValidValue($db, $url, $linkTypeId);
    if (is_array($value)) {
        return $value;
    }
    $description = sanitizeText($description);
    $stmt = $db->prepare(
        "INSERT INTO courses_links (course_id, url, link_type_id, description, created_by_id) VALUES (?, ?, ?, ?, ?)"
    );
    $stmt->execute([$courseId, $value, $linkTypeId, $description ?: null, $actor->personId]);
    return ['status' => 'success', 'message' => 'Link added.'];
}

/**
 * @return array{status: 'success'|'validation_failed'|'forbidden'|'not_found', message: string}
 */
function editCourseLink(
    PDO $db,
    Actor $actor,
    string $courseId,
    int $linkId,
    string $url,
    int $linkTypeId,
    string $description
): array {
    $denied = courseLinkAccessDenial($db, $actor, $courseId, $linkId);
    if ($denied !== null) {
        return $denied;
    }
    $value = courseLinkValidValue($db, $url, $linkTypeId);
    if (is_array($value)) {
        return $value;
    }
    $description = sanitizeText($description);
    $stmt = $db->prepare(
        "UPDATE courses_links SET url = ?, link_type_id = ?, description = ?,"
        . " updated_at = datetime('now', 'localtime') WHERE id = ?"
    );
    $stmt->execute([$value, $linkTypeId, $description ?: null, $linkId]);
    return ['status' => 'success', 'message' => 'Link updated.'];
}

/**
 * The normalized link value, or the validation failure to return.
 *
 * @return string|array{status: 'validation_failed', message: string}
 */
function courseLinkValidValue(PDO $db, string $url, int $linkTypeId): string|array
{
    $url = trim($url);
    $typeStmt = $db->prepare("SELECT 1 FROM link_types WHERE id = ?");
    $typeStmt->execute([$linkTypeId]);
    if ($url === '' || $typeStmt->fetchColumn() === false) {
        return ['status' => 'validation_failed', 'message' => 'Choose a link type and enter a URL or path.'];
    }
    return validateCourseLinkValue($db, $linkTypeId, $url)
        ?? ['status' => 'validation_failed', 'message' => 'Invalid URL or path for this link type.'];
}

/**
 * Null when $actor may change the link; otherwise the failure to return.
 *
 * @return array{status: 'forbidden'|'not_found', message: string}|null
 */
function courseLinkAccessDenial(PDO $db, Actor $actor, string $courseId, int $linkId): ?array
{
    $stmt = $db->prepare("SELECT created_by_id FROM courses_links WHERE id = ? AND course_id = ?");
    $stmt->execute([$linkId, $courseId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        return ['status' => 'not_found', 'message' => 'That link no longer exists.'];
    }
    if ((int)$row['created_by_id'] !== $actor->personId && !$actor->isAdmin()) {
        return ['status' => 'forbidden', 'message' => 'You can only change or delete your own links.'];
    }
    return null;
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
 * @return array{status: 'success'|'forbidden'|'not_found', message: string}
 */
function deleteCourseLink(PDO $db, Actor $actor, string $courseId, int $linkId): array
{
    $denied = courseLinkAccessDenial($db, $actor, $courseId, $linkId);
    if ($denied !== null) {
        return $denied;
    }
    $stmt = $db->prepare("DELETE FROM courses_links WHERE id = ?");
    $stmt->execute([$linkId]);
    return ['status' => 'success', 'message' => 'Link deleted.'];
}

// ── Team (#509) ─────────────────────────────────────────────────────────────
//
// Any signed-in user may add a team member (the picker is offered to
// everyone); retiring, reinstating and deleting are admin-only. Each action
// enforces its own rule — the Retire button was admin-only but the action
// never checked. An assignment is identified by (person, role, date) within
// the course in the URL.

/**
 * @return array{status: 'success'|'unchanged'|'validation_failed'|'not_found', message: string}
 */
function addCourseTeamMember(PDO $db, Actor $actor, string $courseId, string $person, string $role): array
{
    // $person is a people.id (from the picker) or a legacy idir (no-JS fallback);
    // resolvePersonId() (includes/people_picker_service.php) accepts either. (#108)
    $role = sanitizeText($role);
    if (trim($person) === '') {
        return ['status' => 'validation_failed', 'message' => 'Pick a person to add.'];
    }
    $courseStmt = $db->prepare("SELECT 1 FROM courses WHERE course_id = ?");
    $courseStmt->execute([$courseId]);
    if ($courseStmt->fetchColumn() === false) {
        return ['status' => 'not_found', 'message' => 'That course no longer exists.'];
    }
    $personId = resolvePersonId($db, $person);
    if ($personId === null) {
        return ['status' => 'not_found', 'message' => 'Person not found.'];
    }
    if ($role === '') {
        // e.g. a crafted POST that bypassed the form's required role select. (#108)
        return ['status' => 'validation_failed', 'message' => 'Select a role for the team member.'];
    }
    // OR IGNORE: idx_courses_people_one_active allows one active row per
    // (course, person, role), so re-adding someone already in the role is a no-op.
    $stmt = $db->prepare(
        "INSERT OR IGNORE INTO courses_people (course_id, person_id, role, date) VALUES (?, ?, ?, date('now'))"
    );
    $stmt->execute([$courseId, $personId, $role]);
    if ($stmt->rowCount() === 0) {
        return ['status' => 'unchanged', 'message' => 'That person is already on the team as ' . $role . '.'];
    }
    return ['status' => 'success', 'message' => $role . ' added.'];
}

/**
 * Retire (soft-remove) an active team assignment by setting ended_at.
 * Preserves the row so the record of service is not lost. Admin only.
 *
 * @return array{status: 'success'|'validation_failed'|'forbidden'|'not_found', message: string}
 */
function retireCourseTeamMember(PDO $db, Actor $actor, string $courseId, string $person, string $role, string $date): array
{
    $target = courseTeamTarget($db, $actor, $person, $role, $date);
    if (isset($target['status'])) {
        return $target;
    }
    $stmt = $db->prepare("
        UPDATE courses_people
        SET ended_at = datetime('now', 'localtime')
        WHERE course_id = ? AND person_id = ? AND role = ? AND date = ? AND ended_at IS NULL
    ");
    $stmt->execute([$courseId, $target['personId'], $target['role'], $target['date']]);
    if ($stmt->rowCount() === 0) {
        return ['status' => 'not_found', 'message' => 'That assignment is no longer active.'];
    }
    return ['status' => 'success', 'message' => 'Team member retired.'];
}

/**
 * Reinstate a previously-retired team assignment by clearing ended_at. Admin only.
 *
 * @return array{status: 'success'|'validation_failed'|'forbidden'|'not_found', message: string}
 */
function reinstateCourseTeamMember(PDO $db, Actor $actor, string $courseId, string $person, string $role, string $date): array
{
    $target = courseTeamTarget($db, $actor, $person, $role, $date);
    if (isset($target['status'])) {
        return $target;
    }
    $stmt = $db->prepare("
        UPDATE courses_people
        SET ended_at = NULL
        WHERE course_id = ? AND person_id = ? AND role = ? AND date = ? AND ended_at IS NOT NULL
    ");

    try {
        $stmt->execute([$courseId, $target['personId'], $target['role'], $target['date']]);
    } catch (\PDOException $e) {
        // idx_courses_people_one_active permits one active row per
        // (course, person, role). Reinstating a retired stint while a later one
        // is active would make the person appear on the team twice — which is
        // what that index exists to prevent. Report it rather than 500.
        return [
            'status' => 'validation_failed',
            'message' => 'That person already holds this role on the course. '
                . 'Retire the current assignment first if you meant to restore the earlier one.',
        ];
    }

    if ($stmt->rowCount() === 0) {
        return ['status' => 'not_found', 'message' => 'That earlier assignment no longer exists.'];
    }
    return ['status' => 'success', 'message' => 'Team member reinstated.'];
}

/**
 * Hard delete — permanently removes a team row. Admin only. Intended for two cases:
 *   1. Undoing a just-added assignment that was a mistake.
 *   2. Scrubbing an obsolete historical row.
 * Retiring (soft-remove) is preferred for normal workflow to preserve history.
 *
 * @return array{status: 'success'|'validation_failed'|'forbidden'|'not_found', message: string}
 */
function deleteCourseTeamHistory(PDO $db, Actor $actor, string $courseId, string $person, string $role, string $date): array
{
    $target = courseTeamTarget($db, $actor, $person, $role, $date);
    if (isset($target['status'])) {
        return $target;
    }
    $stmt = $db->prepare("
        DELETE FROM courses_people
        WHERE course_id = ? AND person_id = ? AND role = ? AND date = ?
    ");
    $stmt->execute([$courseId, $target['personId'], $target['role'], $target['date']]);
    if ($stmt->rowCount() === 0) {
        return ['status' => 'not_found', 'message' => 'That team entry no longer exists.'];
    }
    return ['status' => 'success', 'message' => 'Team entry permanently deleted.'];
}

/**
 * The assignment an admin-only team action targets, or the failure to return.
 *
 * @return array{personId: int, role: string, date: string}|array{status: 'validation_failed'|'forbidden', message: string}
 */
function courseTeamTarget(PDO $db, Actor $actor, string $person, string $role, string $date): array
{
    if (!$actor->isAdmin()) {
        return ['status' => 'forbidden', 'message' => 'Only admins can retire, reinstate or delete team assignments.'];
    }
    $role = trim($role);
    $date = trim($date);
    $personId = resolvePersonId($db, $person);
    if ($personId === null || $role === '' || $date === '') {
        return ['status' => 'validation_failed', 'message' => 'That team assignment could not be identified.'];
    }
    return ['personId' => $personId, 'role' => $role, 'date' => $date];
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
