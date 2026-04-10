<?php

/**
 * Course Service
 *
 * Business logic for course detail page actions: notes, links, and team members.
 * Each function returns ['message' => string, 'type' => string] for the caller
 * to display or flash. Authorization checks (ownership, isAdmin) are handled here.
 */

/**
 * @return array{message: string, type: string}
 */
function addCourseNote(PDO $db, int|string $courseId, string $text, string $userId): array
{
    $text = sanitizeText($text);
    if (!$text) {
        return ['message' => '', 'type' => ''];
    }
    $stmt = $db->prepare("INSERT INTO courses_notes (CourseID, Note, created_by) VALUES (?, ?, ?)");
    $stmt->execute([$courseId, $text, $userId]);
    return ['message' => 'Note added.', 'type' => 'success'];
}

/**
 * @return array{message: string, type: string}
 */
function editCourseNote(PDO $db, int $noteId, string $text, string $userId): array
{
    $text = sanitizeText($text);
    if (!$noteId || !$text) {
        return ['message' => '', 'type' => ''];
    }
    $ownerStmt = $db->prepare("SELECT created_by FROM courses_notes WHERE id = ?");
    $ownerStmt->execute([$noteId]);
    $owner = $ownerStmt->fetchColumn();
    if ($owner === $userId || isAdmin()) {
        $stmt = $db->prepare(
            "UPDATE courses_notes SET Note = ?, updated_at = datetime('now', 'localtime') WHERE id = ?"
        );
        $stmt->execute([$text, $noteId]);
        return ['message' => 'Note updated.', 'type' => 'success'];
    }
    return ['message' => '', 'type' => ''];
}

/**
 * @return array{message: string, type: string}
 */
function deleteCourseNote(PDO $db, int $noteId, string $userId): array
{
    if (!$noteId) {
        return ['message' => '', 'type' => ''];
    }
    $ownerStmt = $db->prepare("SELECT created_by FROM courses_notes WHERE id = ?");
    $ownerStmt->execute([$noteId]);
    $owner = $ownerStmt->fetchColumn();
    if ($owner === $userId || isAdmin()) {
        $stmt = $db->prepare("DELETE FROM courses_notes WHERE id = ?");
        $stmt->execute([$noteId]);
        return ['message' => 'Note deleted.', 'type' => 'warning'];
    }
    return ['message' => '', 'type' => ''];
}

/**
 * @return array{message: string, type: string}
 */
function addCourseLink(
    PDO $db,
    int|string $courseId,
    string $url,
    string $title,
    string $description,
    string $userId
): array {
    $url = trim($url);
    $title = sanitizeText($title);
    $description = sanitizeText($description);
    if (!$url || !$title) {
        return ['message' => '', 'type' => ''];
    }
    $stmt = $db->prepare(
        "INSERT INTO courses_links (CourseID, url, title, description, created_by) VALUES (?, ?, ?, ?, ?)"
    );
    $stmt->execute([$courseId, $url, $title, $description ?: null, $userId]);
    return ['message' => 'Link added.', 'type' => 'success'];
}

/**
 * @return array{message: string, type: string}
 */
function editCourseLink(PDO $db, int $linkId, string $url, string $title, string $description, string $userId): array
{
    $url = trim($url);
    $title = sanitizeText($title);
    $description = sanitizeText($description);
    if (!$linkId || !$url || !$title) {
        return ['message' => '', 'type' => ''];
    }
    $ownerStmt = $db->prepare("SELECT created_by FROM courses_links WHERE id = ?");
    $ownerStmt->execute([$linkId]);
    $owner = $ownerStmt->fetchColumn();
    if ($owner === $userId || isAdmin()) {
        $stmt = $db->prepare(
            "UPDATE courses_links SET url = ?, title = ?, description = ?,"
            . " updated_at = datetime('now', 'localtime') WHERE id = ?"
        );
        $stmt->execute([$url, $title, $description ?: null, $linkId]);
        return ['message' => 'Link updated.', 'type' => 'success'];
    }
    return ['message' => '', 'type' => ''];
}

/**
 * @return array{message: string, type: string}
 */
function deleteCourseLink(PDO $db, int $linkId, string $userId): array
{
    if (!$linkId) {
        return ['message' => '', 'type' => ''];
    }
    $ownerStmt = $db->prepare("SELECT created_by FROM courses_links WHERE id = ?");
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
function addCourseTeamMember(PDO $db, int|string $courseId, string $idir, string $role): array
{
    $idir = trim($idir);
    $role = sanitizeText($role);
    if (!$idir || !$role) {
        return ['message' => '', 'type' => ''];
    }
    $personCheck = $db->prepare("SELECT IDIR FROM people WHERE IDIR = ?");
    $personCheck->execute([$idir]);
    if ($personCheck->fetchColumn()) {
        $stmt = $db->prepare(
            "INSERT OR IGNORE INTO courses_people (CourseID, IDIR, Role, Date) VALUES (?, ?, ?, date('now'))"
        );
        $stmt->execute([$courseId, $idir, $role]);
        return ['message' => $role . ' added.', 'type' => 'success'];
    }
    return ['message' => 'Person not found.', 'type' => 'danger'];
}

/**
 * Hard delete — permanently removes a person from the team history.
 *
 * @return array{message: string, type: string}
 */
function deleteCourseTeamHistory(PDO $db, int|string $courseId, string $idir, string $role, string $date): array
{
    $idir = trim($idir);
    $role = trim($role);
    $date = trim($date);
    if (!$idir || !$role) {
        return ['message' => '', 'type' => ''];
    }
    $stmt = $db->prepare("DELETE FROM courses_people WHERE CourseID = ? AND IDIR = ? AND Role = ? AND Date = ?");
    $stmt->execute([$courseId, $idir, $role, $date]);
    return ['message' => 'Team history entry permanently deleted.', 'type' => 'danger'];
}
