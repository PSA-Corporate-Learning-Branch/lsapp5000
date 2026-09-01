<?php

/**
 * Class Service
 *
 * Business logic for class detail page actions: service requests, notes,
 * facilitator/assigned management. Each function returns
 * ['message' => string, 'type' => string].
 */

// resolvePersonId() etc. — normally auto-loaded via config.php, but declared
// here too so direct includers (CLI tools, seed scripts, tests) work standalone.
require_once __DIR__ . '/people_picker_service.php';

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
            $addedStmt = $db->prepare(
                "INSERT OR IGNORE INTO classes_people (class_id, person_id, role, date) VALUES (?, ?, 'Facilitator', '')"
            );
            $addedStmt->execute([$classId, $personId]);
            if ($addedStmt->rowCount() > 0) {
                return ['message' => 'Facilitator added.', 'type' => 'success'];
            } else {
                return ['message' => 'Facilitator already added.', 'type' => 'warning'];
            }
        }
        $removedStmt = $db->prepare(
            "DELETE FROM classes_people WHERE class_id = ? AND person_id = ? AND role = 'Facilitator'"
        );
        $removedStmt->execute([$classId, $personId]);
        if ($removedStmt->rowCount() === 0) {
            return ['message' => 'That person was not a facilitator on this class.', 'type' => 'warning'];
        }
        return ['message' => 'Facilitator removed.', 'type' => 'warning'];
    }

    // Assigned — single FK column
    if ($mode === 'add') {
        $db->prepare("UPDATE classes SET assigned_person_id = ? WHERE class_id = ?")
           ->execute([$personId, $classId]);
        return ['message' => 'Admin assigned.', 'type' => 'success'];
    }

    $unassignedStmt = $db->prepare(
        "UPDATE classes SET assigned_person_id = NULL WHERE class_id = ? AND assigned_person_id = ?"
    );
    $unassignedStmt->execute([$classId, $personId]);
    if ($unassignedStmt->rowCount() === 0) {
        return ['message' => 'That person was not the assigned admin for this class.', 'type' => 'warning'];
    }
    return ['message' => 'Admin removed.', 'type' => 'warning'];
}

// ── Bulk class-date requests (class-bulk-insert.php) ──────────────────────────
//
// The bulk-insert form submits many class dates for one course at once. Each date
// row carries a flat RowKey[] tag (order-aligned with StartDate[]) plus its own
// keyed fields — Dedicated[rowKey] and Facilitating[rowKey][] — so a removed middle
// row never shifts them onto the wrong class. (#108) These functions parse those
// arrays, validate them against the course's delivery-method rules, and insert the
// valid rows as 'Requested' classes, returning a structured summary for the
// completion view and the requestor confirmation email.

/**
 * Parse the bulk class-date request POST arrays into normalized per-row records.
 *
 * Returns one record per submitted row (including blank ones — validation decides
 * what to keep). Positional fields align by index with RowKey[]; keyed fields ride
 * their own row key.
 *
 * @param array<string, mixed> $post           The raw $_POST array.
 * @param array<string, mixed> $courseDefaults ['start_time'=>, 'end_time'=>, 'min_enroll'=>, 'max_enroll'=>]
 * @return list<array{row_key:string,start_date:string,start_time:string,end_time:string,min_enroll:int,max_enroll:int,dedicated:string,webinar_link:string,venue_city:string,notes:string,facilitators:list<string>}>
 */
function parseBulkClassRequestRows(array $post, array $courseDefaults = []): array
{
    $dates = $post['StartDate'] ?? [];
    if (!is_array($dates)) {
        return [];
    }

    $rowKeys = (array)($post['RowKey'] ?? []);
    $facilitatorsByKey = (array)($post['Facilitating'] ?? []);
    $dedicatedByKey = (array)($post['Dedicated'] ?? []);

    $defStart = (string)($courseDefaults['start_time'] ?? '') ?: '08:30';
    $defEnd = (string)($courseDefaults['end_time'] ?? '') ?: '16:30';
    $defMin = (int)($courseDefaults['min_enroll'] ?? 0);
    $defMax = (int)($courseDefaults['max_enroll'] ?? 0);

    $rows = [];
    foreach ($dates as $i => $startDate) {
        $rowKey = isset($rowKeys[$i]) ? (string)$rowKeys[$i] : (string)$i;

        $facilitators = [];
        if ($rowKey !== '' && isset($facilitatorsByKey[$rowKey])) {
            foreach ((array)$facilitatorsByKey[$rowKey] as $f) {
                $f = trim((string)$f);
                if ($f !== '') {
                    $facilitators[] = $f;
                }
            }
        }

        $dedicated = ($rowKey !== '' && ($dedicatedByKey[$rowKey] ?? '') === 'Dedicated')
            ? 'Dedicated' : 'ELM';

        $rows[] = [
            'row_key' => $rowKey,
            'start_date' => trim((string)$startDate),
            'start_time' => trim((string)($post['StartTime'][$i] ?? $defStart)),
            'end_time' => trim((string)($post['EndTime'][$i] ?? $defEnd)),
            'min_enroll' => (int)($post['MinEnroll'][$i] ?? $defMin),
            'max_enroll' => (int)($post['MaxEnroll'][$i] ?? $defMax),
            'dedicated' => $dedicated,
            'webinar_link' => trim((string)($post['WebinarLink'][$i] ?? '')),
            'venue_city' => sanitizeText((string)($post['VenueCity'][$i] ?? '')),
            'notes' => sanitizeText((string)($post['RequestNotes'][$i] ?? '')),
            'facilitators' => $facilitators,
        ];
    }

    return $rows;
}

/**
 * True when a parsed row carries no meaningful data (an unused template row).
 *
 * @param array<string, mixed> $row A record from parseBulkClassRequestRows().
 */
function bulkClassRequestRowIsBlank(array $row): bool
{
    $hasFacilitator = false;
    foreach ($row['facilitators'] ?? [] as $f) {
        if (trim((string)$f) !== '') {
            $hasFacilitator = true;
            break;
        }
    }

    return trim((string)($row['start_date'] ?? '')) === ''
        && !$hasFacilitator
        && trim((string)($row['notes'] ?? '')) === ''
        && trim((string)($row['webinar_link'] ?? '')) === ''
        && trim((string)($row['venue_city'] ?? '')) === ''
        && ($row['dedicated'] ?? 'ELM') !== 'Dedicated';
}

/**
 * Validate parsed bulk class-date rows against delivery-method rules.
 *
 * Fully-blank rows are dropped; the rest are hard-validated. A partially-filled row
 * (e.g. facilitators but no date) is surfaced as an error rather than silently
 * dropped, so the created count always matches what the requestor sees. Any error
 * means nothing should be committed.
 *
 * @param list<array> $rows  Records from parseBulkClassRequestRows().
 * @param array{require_times?:bool,require_webinar_link?:bool,require_venue_city?:bool,webinar_label?:string} $rules
 * @param string|null $today Override for "today" (Y-m-d); defaults to date('Y-m-d').
 * @return array{valid:list<array>, errors:list<string>}
 */
function validateBulkClassRequests(array $rows, array $rules, ?string $today = null): array
{
    $today ??= date('Y-m-d');
    $requireTimes = !empty($rules['require_times']);
    $requireLink = !empty($rules['require_webinar_link']);
    $requireCity = !empty($rules['require_venue_city']);
    $webinarLabel = (string)($rules['webinar_label'] ?? 'Webinar');

    $candidates = array_values(array_filter($rows, fn($r) => !bulkClassRequestRowIsBlank($r)));

    if (empty($candidates)) {
        return ['valid' => [], 'errors' => ['Add at least one class date to submit.']];
    }

    $errors = [];
    $valid = [];

    foreach ($candidates as $idx => $row) {
        $n = $idx + 1;
        $rowErrors = [];
        $date = trim((string)($row['start_date'] ?? ''));

        if ($date === '') {
            $rowErrors[] = "Class date {$n}: a start date is required.";
        } elseif (!bulkClassRequestValidDate($date)) {
            $rowErrors[] = "Class date {$n}: \"{$date}\" is not a valid date.";
        } elseif ($date < $today) {
            $rowErrors[] = "Class date {$n} ({$date}) is in the past — choose today or a future date.";
        }

        if ($requireTimes) {
            $start = trim((string)($row['start_time'] ?? ''));
            $end = trim((string)($row['end_time'] ?? ''));
            if (!bulkClassRequestValidTime($start) || !bulkClassRequestValidTime($end)) {
                $rowErrors[] = "Class date {$n}: start and end times must be valid times.";
            } elseif ($end <= $start) {
                $rowErrors[] = "Class date {$n}: end time must be after the start time.";
            }

            $min = (int)($row['min_enroll'] ?? 0);
            $max = (int)($row['max_enroll'] ?? 0);
            if ($min < 0 || $max < 0) {
                $rowErrors[] = "Class date {$n}: enrollment counts cannot be negative.";
            } elseif ($max > 0 && $min > $max) {
                $rowErrors[] = "Class date {$n}: minimum enrollment cannot be greater than the maximum.";
            }
        }

        $link = trim((string)($row['webinar_link'] ?? ''));
        if ($requireLink) {
            if ($link === '') {
                $rowErrors[] = "Class date {$n}: a {$webinarLabel} link is required for this delivery method.";
            } elseif (validateUrl($link) === null) {
                $rowErrors[] = "Class date {$n}: the {$webinarLabel} link must be a valid URL.";
            }
        } elseif ($link !== '' && validateUrl($link) === null) {
            // Even when optional, a provided link should be a real URL.
            $rowErrors[] = "Class date {$n}: the {$webinarLabel} link must be a valid URL.";
        }

        if ($requireCity && trim((string)($row['venue_city'] ?? '')) === '') {
            $rowErrors[] = "Class date {$n}: select a city for this in-person delivery.";
        }

        if ($rowErrors) {
            $errors = array_merge($errors, $rowErrors);
        } else {
            $valid[] = $row;
        }
    }

    return ['valid' => $valid, 'errors' => $errors];
}

/**
 * True when $date is a real calendar date in strict Y-m-d form.
 */
function bulkClassRequestValidDate(string $date): bool
{
    $dt = DateTime::createFromFormat('!Y-m-d', $date);
    return $dt instanceof DateTime && $dt->format('Y-m-d') === $date;
}

/**
 * True when $time is a valid 24-hour HH:MM value.
 */
function bulkClassRequestValidTime(string $time): bool
{
    return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) === 1;
}

/**
 * Insert validated bulk class-date rows as 'Requested' classes with per-row
 * facilitators, returning a structured summary for the completion view + emails.
 *
 * @param array<string, mixed> $course         The course row (needs course_name, class_days).
 * @param list<array> $rows           Validated rows (validateBulkClassRequests()['valid']).
 * @param string      $userIdir       Requestor IDIR (resolved to people.id for the FK).
 * @param string      $deliveryMethod Delivery-method name to snapshot on each class.
 * @return array{count:int, class_ids:list<string>, created:list<array>, message:string, type:string}
 */
function createBulkClassRequests(PDO $db, string $courseId, array $course, array $rows, string $userIdir, string $deliveryMethod = ''): array
{
    if (empty($rows)) {
        return ['count' => 0, 'class_ids' => [], 'created' => [], 'message' => '', 'type' => ''];
    }

    $idPrefix = date('YmdHis');
    $timestamp = date('Y-m-d H:i:s');
    $courseName = (string)($course['course_name'] ?? '');
    $classDays = ((string)($course['class_days'] ?? '')) ?: '1';

    $stmt = $db->prepare("
        INSERT INTO classes
            (class_id, status, requested, requested_by_person_id, dedicated, course_id, course_name,
             item_code, start_date, end_date, times, min_enroll, max_enroll, ship_date,
             webinar_link, webinar_date, course_days, enrolled, reserved_seats,
             pending_approval, waitlisted, dropped, venue_id, venue_name, venue_city,
             venue_address, venue_postal_code, venue_contact_name, venue_phone, venue_email,
             venue_attention, request_notes, modified, modified_by_person_id, delivery_method,
             shipping_status, start_time, end_time)
        VALUES (?, 'Requested', ?, (SELECT id FROM people WHERE idir = ? COLLATE NOCASE), ?, ?, ?,
                '', ?, ?, ?, ?, ?, ?,
                ?, ?, ?, 0, 0,
                0, 0, 0, NULL, '', ?,
                '', '', '', '', '',
                '', ?, ?, (SELECT id FROM people WHERE idir = ? COLLATE NOCASE), ?,
                ?, ?, ?)
    ");

    $created = [];
    $classIds = [];
    $i = 0;
    foreach ($rows as $row) {
        $classId = $idPrefix . '-' . $i;
        $startDate = (string)$row['start_date'];
        $startTime = (string)$row['start_time'];
        $endTime = (string)$row['end_time'];
        $times = $startTime . ' - ' . $endTime;
        $minEnroll = (int)$row['min_enroll'];
        $maxEnroll = (int)$row['max_enroll'];
        $dedicated = ($row['dedicated'] ?? 'ELM') === 'Dedicated' ? 'Dedicated' : 'ELM';
        $webinarLink = (string)$row['webinar_link'];
        $venueCity = (string)$row['venue_city'];
        $notes = (string)$row['notes'];
        $facilitators = $row['facilitators'] ?? [];

        $stmt->execute([
            $classId, $timestamp, $userIdir, $dedicated, $courseId, $courseName,
            $startDate, $startDate, $times, $minEnroll, $maxEnroll, '',
            $webinarLink, $startDate, $classDays,
            $venueCity,
            $notes, $timestamp, $userIdir, $deliveryMethod,
            'No Ship', $startTime, $endTime,
        ]);

        setClassFacilitators($db, $classId, $facilitators);

        $created[] = [
            'class_id' => $classId,
            'start_date' => $startDate,
            'start_time' => $startTime,
            'end_time' => $endTime,
            'times' => $times,
            'min_enroll' => $minEnroll,
            'max_enroll' => $maxEnroll,
            'dedicated' => $dedicated,
            'webinar_link' => $webinarLink,
            'venue_city' => $venueCity,
            'notes' => $notes,
            'facilitator_names' => resolveFacilitatorDisplayNames($db, $facilitators),
        ];
        $classIds[] = $classId;
        $i++;
    }

    $count = count($created);
    $noun = $count === 1 ? 'class date' : 'class dates';

    return [
        'count' => $count,
        'class_ids' => $classIds,
        'created' => $created,
        'message' => "{$count} {$noun} requested successfully.",
        'type' => 'success',
    ];
}

/**
 * Resolve facilitator tokens (people.id or legacy idir) to display names, deduped
 * in input order. Unknown tokens are skipped.
 *
 * @param list<string|int> $tokens
 * @return list<string>
 */
function resolveFacilitatorDisplayNames(PDO $db, array $tokens): array
{
    $names = [];
    $seen = [];
    $lookup = $db->prepare("SELECT Name FROM people WHERE id = ?");
    foreach ($tokens as $token) {
        $token = trim((string)$token);
        if ($token === '') {
            continue;
        }
        $personId = resolvePersonId($db, $token);
        if ($personId === null || isset($seen[$personId])) {
            continue;
        }
        $seen[$personId] = true;
        $lookup->execute([$personId]);
        $name = $lookup->fetchColumn();
        $names[] = ($name !== false && (string)$name !== '') ? (string)$name : ('#' . $personId);
    }
    return $names;
}

/**
 * Build an inline-styled HTML table summarizing created class-date requests for an
 * email body ({{request_summary}}). Every cell value is HTML-escaped.
 *
 * @param list<array> $created Records from createBulkClassRequests()['created'].
 */
function buildBulkRequestEmailHtmlTable(array $created): string
{
    if (empty($created)) {
        return '';
    }
    $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES);
    $body = '';
    foreach ($created as $c) {
        $where = trim((string)($c['venue_city'] ?? ''));
        if ($where === '' && trim((string)($c['webinar_link'] ?? '')) !== '') {
            $where = 'Online';
        }
        $facs = implode(', ', array_map('strval', $c['facilitator_names'] ?? []));
        $type = ($c['dedicated'] ?? '') === 'Dedicated' ? 'Dedicated' : 'ELM';
        $body .= '<tr>'
            . '<td>' . $e($c['start_date'] ?? '') . '</td>'
            . '<td>' . $e($c['times'] ?? '') . '</td>'
            . '<td>' . $e($where) . '</td>'
            . '<td>' . $e($type) . '</td>'
            . '<td>' . $e($facs) . '</td>'
            . '<td>' . $e($c['notes'] ?? '') . '</td>'
            . '</tr>';
    }
    return '<table border="1" cellpadding="8" cellspacing="0" style="border-collapse:collapse;font-family:Arial,sans-serif;">'
        . '<thead><tr><th>Date</th><th>Time</th><th>Location</th><th>Type</th><th>Facilitators</th><th>Notes</th></tr></thead>'
        . '<tbody>' . $body . '</tbody></table>';
}

/**
 * Build a plain-text list summarizing created class-date requests ({{request_list}}).
 *
 * @param list<array> $created Records from createBulkClassRequests()['created'].
 */
function buildBulkRequestEmailTextList(array $created): string
{
    $lines = [];
    foreach ($created as $c) {
        $where = trim((string)($c['venue_city'] ?? ''));
        if ($where === '' && trim((string)($c['webinar_link'] ?? '')) !== '') {
            $where = 'Online';
        }
        $facs = implode(', ', array_map('strval', $c['facilitator_names'] ?? []));
        $parts = array_filter([
            (string)($c['start_date'] ?? ''),
            (string)($c['times'] ?? ''),
            $where,
            ($c['dedicated'] ?? '') === 'Dedicated' ? 'Dedicated' : '',
            $facs !== '' ? 'Facilitators: ' . $facs : '',
        ], fn($s) => $s !== '');
        $lines[] = '- ' . implode(' | ', $parts);
    }
    return $lines ? implode("\n", $lines) . "\n" : '';
}
