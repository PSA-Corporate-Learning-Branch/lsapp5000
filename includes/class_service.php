<?php

/**
 * Class Service
 *
 * Business logic for class detail page actions: service requests, notes,
 * facilitator/assigned management. Each function returns
 * ['message' => string, 'type' => string].
 */

/**
 * Replace the set of facilitators on a class.
 *
 * Accepts either an array of tokens (the people-picker submits a people.id per
 * facilitating[] row) or a whitespace/comma-separated string (legacy free-text /
 * the claim path). Each token is resolved via resolvePersonId() — a people.id or
 * a legacy idir — then the existing 'Facilitator' rows are hard-deleted and the
 * resolved people re-inserted (deduped). Unknown/blank tokens are silently
 * skipped — the prior text column accepted free-text so we preserve that. (#108)
 *
 * @param string|list<string|int> $facilitators
 */
function setClassFacilitators(PDO $db, string $classId, string|array $facilitators): void
{
    $tokens = is_array($facilitators)
        ? $facilitators
        : (preg_split('/[\s,]+/', trim($facilitators)) ?: []);
    $tokens = array_values(array_filter(
        array_map('trim', array_map('strval', $tokens)),
        fn($s) => $s !== ''
    ));

    $db->prepare("DELETE FROM classes_people WHERE class_id = ? AND role = 'Facilitator'")
       ->execute([$classId]);

    if (empty($tokens)) {
        return;
    }

    $insert = $db->prepare(
        "INSERT OR IGNORE INTO classes_people (class_id, person_id, role, date) VALUES (?, ?, 'Facilitator', '')"
    );
    $seen = [];
    foreach ($tokens as $token) {
        $personId = resolvePersonId($db, $token);
        if ($personId !== null && !isset($seen[$personId])) {
            $seen[$personId] = true;
            $insert->execute([$classId, $personId]);
        }
    }
}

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
        SELECT cl.class_id, c.course_name, cl.start_date, v.city
        FROM classes cl
        JOIN courses c ON cl.course_id = c.course_id
        LEFT JOIN venues v ON cl.venue_id = v.venue_id
        WHERE cl.class_id = ?
    ");
    $clsStmt->execute([$classId]);
    $clsInfo = $clsStmt->fetch();
    if (!$clsInfo) {
        return ['message' => '', 'type' => ''];
    }

    $creqId = date('Ymd-His');
    $stmt = $db->prepare("
        INSERT INTO classes_changes
            (id, class_id, course_name, start_date, city, date_requested,
             requested_by_person_id, status, completed_by_person_id, completed_date,
             request, request_type, response, scheduled)
        VALUES (?, ?, ?, ?, ?, datetime('now', 'localtime'),
                (SELECT id FROM people WHERE idir = ? COLLATE NOCASE), 'Pending', NULL, '',
                ?, ?, '', ?)
    ");
    $stmt->execute([
        $creqId,
        $classId,
        $clsInfo['course_name'],
        $clsInfo['start_date'] ?? '',
        $clsInfo['city'] ?? '',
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
        INSERT INTO classes_notes (id, class_id, date, noted_by_person_id, note)
        VALUES (?, ?, datetime('now', 'localtime'),
                (SELECT id FROM people WHERE idir = ? COLLATE NOCASE), ?)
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
    $stmt = $db->prepare("DELETE FROM classes_changes WHERE id = ? AND class_id = ?");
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
        SET status = 'Completed',
            completed_by_person_id = (SELECT id FROM people WHERE idir = ? COLLATE NOCASE),
            completed_date = datetime('now', 'localtime'),
            response = ?
        WHERE id = ? AND class_id = ?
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
    $stmt = $db->prepare("DELETE FROM classes_notes WHERE id = ? AND class_id = ?");
    $stmt->execute([$noteId, $classId]);
    return ['message' => 'Note deleted.', 'type' => 'warning'];
}

/**
 * Add or remove an IDIR from a person field on the classes table.
 *
 * 'Facilitating' is routed through the classes_people junction (Role='Facilitator')
 * and supports multiple people per class. 'Assigned' is a single FK column
 * (assigned_person_id) — add replaces, remove clears if it matches.
 *
 * @return array{message: string, type: string}
 */
function updateClassIdirList(PDO $db, string $classId, string $field, string $person, string $mode): array
{
    // $person is a people.id (from the picker) or a legacy idir (no-JS fallback);
    // resolvePersonId() (includes/people_picker_service.php) accepts either. (#108)
    $person = trim($person);
    if (!$person || !in_array($field, ['Facilitating', 'Assigned'], true)) {
        return ['message' => '', 'type' => ''];
    }

    $personId = resolvePersonId($db, $person);
    if ($personId === null) {
        return ['message' => 'Person not found.', 'type' => 'danger'];
    }

    if ($field === 'Facilitating') {
        if ($mode === 'add') {
            $db->prepare(
                "INSERT OR IGNORE INTO classes_people (class_id, person_id, role, date) VALUES (?, ?, 'Facilitator', '')"
            )->execute([$classId, $personId]);
            return ['message' => 'Facilitator added.', 'type' => 'success'];
        }
        $db->prepare(
            "DELETE FROM classes_people WHERE class_id = ? AND person_id = ? AND role = 'Facilitator'"
        )->execute([$classId, $personId]);
        return ['message' => 'Facilitator removed.', 'type' => 'warning'];
    }

    // Assigned — single FK column
    if ($mode === 'add') {
        $db->prepare("UPDATE classes SET assigned_person_id = ? WHERE class_id = ?")
           ->execute([$personId, $classId]);
        return ['message' => 'Admin assigned.', 'type' => 'success'];
    }

    $db->prepare("UPDATE classes SET assigned_person_id = NULL WHERE class_id = ? AND assigned_person_id = ?")
       ->execute([$classId, $personId]);
    return ['message' => 'Admin removed.', 'type' => 'warning'];
}
