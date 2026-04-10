<?php

/**
 * Class Service
 *
 * Business logic for class detail page actions: service requests, notes,
 * facilitator/assigned management. Each function returns
 * ['message' => string, 'type' => string].
 */

/**
 * @return array{message: string, type: string}
 */
function createServiceRequest(
    PDO $db,
    string $classId,
    string $requestType,
    string $requestText,
    string $userId,
    string $scheduled
): array {
    $requestText = sanitizeText($requestText);
    $allowedTypes = ['Cancel', 'Date', 'Venue', 'Other'];
    if (!$requestText || !in_array($requestType, $allowedTypes, true)) {
        return ['message' => '', 'type' => ''];
    }

    $clsStmt = $db->prepare("
        SELECT cl.ClassID, c.CourseName, cl.StartDate, v.City
        FROM classes cl
        JOIN courses c ON cl.CourseID = c.CourseID
        LEFT JOIN venues v ON cl.VenueID = v.VenueID
        WHERE cl.ClassID = ?
    ");
    $clsStmt->execute([$classId]);
    $clsInfo = $clsStmt->fetch();
    if (!$clsInfo) {
        return ['message' => '', 'type' => ''];
    }

    $creqId = date('Ymd-His');
    $stmt = $db->prepare("
        INSERT INTO classes_changes
            (creqID, ClassID, CourseName, StartDate, City, DateRequested,
             RequestedBy, Status, CompletedBy, CompletedDate, Request,
             RequestType, Response, Scheduled)
        VALUES (?, ?, ?, ?, ?, datetime('now', 'localtime'), ?, 'Pending', '', '', ?, ?, '', ?)
    ");
    $stmt->execute([
        $creqId,
        $classId,
        $clsInfo['CourseName'],
        $clsInfo['StartDate'] ?? '',
        $clsInfo['City'] ?? '',
        $userId,
        $requestText,
        $requestType,
        $scheduled,
    ]);
    return ['message' => 'Service request submitted.', 'type' => 'success'];
}

/**
 * @return array{message: string, type: string}
 */
function createClassNote(PDO $db, string $classId, string $text, string $userId): array
{
    $text = sanitizeText($text);
    if (!$text) {
        return ['message' => '', 'type' => ''];
    }
    $noteId = $userId . '-' . date('Ymd-His');
    $stmt = $db->prepare("
        INSERT INTO classes_notes (creqID, ClassID, Date, NotedBy, Note)
        VALUES (?, ?, datetime('now', 'localtime'), ?, ?)
    ");
    $stmt->execute([$noteId, $classId, $userId, $text]);
    return ['message' => 'Note added.', 'type' => 'success'];
}

/**
 * @return array{message: string, type: string}
 */
function deleteServiceRequest(PDO $db, string $classId, string $reqId): array
{
    if (!$reqId) {
        return ['message' => '', 'type' => ''];
    }
    $stmt = $db->prepare("DELETE FROM classes_changes WHERE creqID = ? AND ClassID = ?");
    $stmt->execute([$reqId, $classId]);
    return ['message' => 'Service request deleted.', 'type' => 'warning'];
}

/**
 * @return array{message: string, type: string}
 */
function completeServiceRequest(PDO $db, string $classId, string $reqId, string $response, string $userId): array
{
    if (!$reqId) {
        return ['message' => '', 'type' => ''];
    }
    $response = sanitizeText($response);
    $stmt = $db->prepare("
        UPDATE classes_changes
        SET Status = 'Completed', CompletedBy = ?, CompletedDate = datetime('now', 'localtime'), Response = ?
        WHERE creqID = ? AND ClassID = ?
    ");
    $stmt->execute([$userId, $response, $reqId, $classId]);
    return ['message' => 'Service request marked complete.', 'type' => 'success'];
}

/**
 * @return array{message: string, type: string}
 */
function deleteClassNote(PDO $db, string $classId, string $noteId): array
{
    if (!$noteId) {
        return ['message' => '', 'type' => ''];
    }
    $stmt = $db->prepare("DELETE FROM classes_notes WHERE creqID = ? AND ClassID = ?");
    $stmt->execute([$noteId, $classId]);
    return ['message' => 'Note deleted.', 'type' => 'warning'];
}

/**
 * Add or remove an IDIR from a space-delimited field on the classes table.
 *
 * @return array{message: string, type: string}
 */
function updateClassIdirList(PDO $db, string $classId, string $field, string $idir, string $mode): array
{
    $idir = trim($idir);
    if (!$idir || !in_array($field, ['Facilitating', 'Assigned'], true)) {
        return ['message' => '', 'type' => ''];
    }

    $cur = $db->prepare("SELECT $field FROM classes WHERE ClassID = ?");
    $cur->execute([$classId]);
    $existing = trim($cur->fetchColumn() ?: '');

    if ($mode === 'add') {
        $idirs = ($existing && $existing !== 'Unassigned') ? preg_split('/[\s,]+/', $existing) : [];
        if (!in_array($idir, $idirs)) {
            $idirs[] = $idir;
            $db->prepare("UPDATE classes SET $field = ? WHERE ClassID = ?")->execute([implode(' ', $idirs), $classId]);
        }
        $label = $field === 'Facilitating' ? 'Facilitator added.' : 'Admin assigned.';
        return ['message' => $label, 'type' => 'success'];
    }

    // remove
    $idirs = array_filter(preg_split('/[\s,]+/', $existing), fn($i) => $i !== $idir);
    $db->prepare("UPDATE classes SET $field = ? WHERE ClassID = ?")->execute([implode(' ', $idirs) ?: null, $classId]);
    $label = $field === 'Facilitating' ? 'Facilitator removed.' : 'Admin removed.';
    return ['message' => $label, 'type' => 'warning'];
}
