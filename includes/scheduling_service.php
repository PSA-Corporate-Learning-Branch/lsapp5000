<?php

/**
 * Scheduling Service
 *
 * Business logic for the tentative class scheduling sub-app.
 * Manages terms, tentative classes, facilitator assignments,
 * and the bridge to create real class records.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/class_calendar.php';
// resolvePersonId() is auto-loaded via config.php above; declared explicitly so
// the direct dependency is visible and holds if the bootstrap ever changes.
require_once __DIR__ . '/people_picker_service.php';

function schedulingDurationDays(?string $classDays): int
{
    $classDays = trim((string)$classDays);
    if ($classDays === '') {
        return 1;
    }

    if (ctype_digit($classDays)) {
        return max(1, (int)$classDays);
    }

    preg_match_all('/\b(mon|monday|tue|tues|tuesday|wed|wednesday|thu|thur|thurs|thursday|fri|friday|sat|saturday|sun|sunday)\b/i', $classDays, $matches);
    if (!empty($matches[0])) {
        return max(1, count($matches[0]));
    }

    return 1;
}

function schedulingEndDate(string $startDate, ?string $classDays): string
{
    $durationDays = schedulingDurationDays($classDays);
    if ($durationDays <= 1) {
        return $startDate;
    }

    return date('Y-m-d', strtotime($startDate . ' +' . ($durationDays - 1) . ' day'));
}

/**
 * @return list<string>
 */
function schedulingDatesWithinRange(string $startDate, ?string $classDays, string $rangeStart, string $rangeEnd): array
{
    return classDatesWithinRange($startDate, schedulingEndDate($startDate, $classDays), $rangeStart, $rangeEnd);
}

function getCourseSchedulingDurationDays(PDO $db, string $courseId): int
{
    $stmt = $db->prepare("SELECT class_days FROM courses WHERE course_id = ?");
    $stmt->execute([$courseId]);
    return schedulingDurationDays((string)$stmt->fetchColumn());
}

// ── Term CRUD ────────────────────────────────────────────────────────────

/**
 * @param array<string, mixed> $data
 * @return array{message: string, type: string, id: ?int}
 */
function createSchedulingTerm(PDO $db, array $data, string $userId): array
{
    $errors = requireFields($data, [
        'name' => 'Term name',
        'start_date' => 'Start date',
        'end_date' => 'End date',
    ]);
    if ($errors) {
        return ['message' => implode(' ', $errors), 'type' => 'danger', 'id' => null];
    }

    $personPk = $db->prepare("SELECT id FROM people WHERE idir = :idir COLLATE NOCASE");
    $personPk->execute([':idir' => $userId]);
    $personPkValue = $personPk->fetchColumn();
    if ($personPkValue === false) {
        return ['message' => 'Authenticated user has no people record.', 'type' => 'danger', 'id' => null];
    }

    $stmt = $db->prepare(
        "INSERT INTO scheduling_terms (name, start_date, end_date, notes, created_by_id)"
        . " VALUES (?, ?, ?, ?, ?)"
    );
    $stmt->execute([
        sanitizeText($data['name']),
        $data['start_date'],
        $data['end_date'],
        sanitizeText($data['notes'] ?? ''),
        (int)$personPkValue,
    ]);
    return [
        'message' => 'Term created.',
        'type' => 'success',
        'id' => (int)$db->lastInsertId(),
    ];
}

/**
 * @param array<string, mixed> $data
 * @return array{message: string, type: string}
 */
function updateSchedulingTerm(PDO $db, int $termId, array $data): array
{
    $errors = requireFields($data, ['name' => 'Term name']);
    if ($errors) {
        return ['message' => implode(' ', $errors), 'type' => 'danger'];
    }

    $stmt = $db->prepare(
        "UPDATE scheduling_terms SET name = ?, start_date = ?, end_date = ?,"
        . " notes = ?, updated_at = datetime('now', 'localtime') WHERE id = ?"
    );
    $stmt->execute([
        sanitizeText($data['name']),
        $data['start_date'] ?? '',
        $data['end_date'] ?? '',
        sanitizeText($data['notes'] ?? ''),
        $termId,
    ]);
    return ['message' => 'Term updated.', 'type' => 'success'];
}

/**
 * @return array{message: string, type: string}
 */
function deleteSchedulingTerm(PDO $db, int $termId, string $userId): array
{
    $term = getSchedulingTerm($db, $termId);
    if (!$term) {
        return ['message' => 'Term not found.', 'type' => 'danger'];
    }
    if (in_array($term['status'], ['finalized', 'submitted'], true)) {
        return ['message' => 'Cannot delete a finalized or submitted term.', 'type' => 'danger'];
    }
    if ($term['created_by'] !== $userId && !isSuperUser()) {
        return ['message' => 'Only the term creator or a superadmin can delete a term.', 'type' => 'danger'];
    }
    $db->prepare("DELETE FROM scheduling_terms WHERE id = ?")->execute([$termId]);
    return ['message' => 'Term and all its classes deleted.', 'type' => 'success'];
}

/**
 * @return array{id:int, name:string, start_date:string, end_date:string, status:string, notes:?string, created_by_id:int, created_at:string, updated_at:?string, created_by:?string}|null
 */
function getSchedulingTerm(PDO $db, int $termId): ?array
{
    $stmt = $db->prepare("
        SELECT t.id, t.name, t.start_date, t.end_date, t.status, t.notes,
               t.created_by_id, t.created_at, t.updated_at,
               p.idir AS created_by
        FROM scheduling_terms t
        LEFT JOIN people p ON p.id = t.created_by_id
        WHERE t.id = ?
    ");
    $stmt->execute([$termId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * @return list<array{id:int, name:string, start_date:string, end_date:string, status:string, notes:?string, created_by_id:int, created_at:string, updated_at:?string, class_count:int, assignment_count:int, confirmed_count:int}>
 */
function listSchedulingTerms(PDO $db): array
{
    return $db->query(
        "SELECT t.*, "
        . "(SELECT COUNT(*) FROM scheduling_classes WHERE term_id = t.id) AS class_count, "
        . "(SELECT COUNT(*) FROM scheduling_assignments sa "
        . "  JOIN scheduling_classes sc ON sa.scheduling_class_id = sc.id "
        . "  WHERE sc.term_id = t.id) AS assignment_count, "
        . "(SELECT COUNT(*) FROM scheduling_assignments sa "
        . "  JOIN scheduling_classes sc ON sa.scheduling_class_id = sc.id "
        . "  WHERE sc.term_id = t.id AND sa.status = 'confirmed') AS confirmed_count "
        . "FROM scheduling_terms t ORDER BY t.start_date DESC"
    )->fetchAll();
}

// ── Status Transitions ───────────────────────────────────────────────────

/**
 * @return array{message: string, type: string}
 */
function openTerm(PDO $db, int $termId): array
{
    $term = getSchedulingTerm($db, $termId);
    if (!$term) {
        return ['message' => 'Term not found.', 'type' => 'danger'];
    }
    if ($term['status'] !== 'draft') {
        return ['message' => 'Only draft terms can be opened.', 'type' => 'warning'];
    }
    $db->prepare(
        "UPDATE scheduling_terms SET status = 'open', updated_at = datetime('now', 'localtime') WHERE id = ?"
    )->execute([$termId]);

    // Notify all assigned facilitators via email template
    $notified = notifyTermFacilitators($db, $termId, $term['name']);

    $msg = 'Term opened for facilitator responses.';
    if ($notified > 0) {
        $noun = $notified === 1 ? 'facilitator' : 'facilitators';
        $msg .= " Notification queued for $notified $noun.";
    }
    return ['message' => $msg, 'type' => 'success'];
}

/**
 * Fire the scheduling.term_opened email event to notify assigned facilitators.
 *
 * @return int Number of facilitators notified
 */
function notifyTermFacilitators(PDO $db, int $termId, string $termName): int
{
    $stmt = $db->prepare(
        "SELECT DISTINCT p.email"
        . " FROM scheduling_assignments sa"
        . " JOIN scheduling_classes sc ON sa.scheduling_class_id = sc.id"
        . " JOIN people p ON p.id = sa.person_id"
        . " WHERE sc.term_id = ? AND p.email IS NOT NULL AND p.email != ''"
    );
    $stmt->execute([$termId]);
    $emails = array_column($stmt->fetchAll(), 'email');

    if (empty($emails)) {
        return 0;
    }

    require_once __DIR__ . '/email_service.php';

    $context = [
        'term_name' => $termName,
        'term_id' => $termId,
        'schedule_url' => absoluteUrl(APP_BASE_PATH . '/scheduling/my-schedule.php'),
    ];

    try {
        triggerEmailEvent('scheduling.term_opened', $context, $emails, $db);
    } catch (\Throwable $e) {
        app_log('warning', 'Scheduling email notification failed', ['error' => $e->getMessage()]);
    }

    return count($emails);
}

/**
 * @return array{message: string, type: string}
 */
function finalizeTerm(PDO $db, int $termId): array
{
    $term = getSchedulingTerm($db, $termId);
    if (!$term) {
        return ['message' => 'Term not found.', 'type' => 'danger'];
    }
    if ($term['status'] !== 'open') {
        return ['message' => 'Only open terms can be finalized.', 'type' => 'warning'];
    }
    $db->prepare(
        "UPDATE scheduling_terms SET status = 'finalized', updated_at = datetime('now', 'localtime') WHERE id = ?"
    )->execute([$termId]);
    return ['message' => 'Term finalized.', 'type' => 'success'];
}

/**
 * Submit all tentative classes in a finalized term as real Requested classes.
 *
 * @return array{message: string, type: string, count?: int}
 */
function submitTerm(PDO $db, int $termId, string $userId): array
{
    $term = getSchedulingTerm($db, $termId);
    if (!$term) {
        return ['message' => 'Term not found.', 'type' => 'danger'];
    }
    if ($term['status'] !== 'finalized') {
        return ['message' => 'Only finalized terms can be submitted.', 'type' => 'warning'];
    }

    $classes = $db->prepare(
        "SELECT sc.*, c.course_name, c.class_days, dm.name AS method"
        . " FROM scheduling_classes sc"
        . " JOIN courses c ON sc.course_id = c.course_id"
        . " LEFT JOIN delivery_methods dm ON dm.id = c.delivery_method_id"
        . " WHERE sc.term_id = ?"
        . " ORDER BY sc.start_date, sc.time_slot"
    );
    $classes->execute([$termId]);
    $rows = $classes->fetchAll();

    if (empty($rows)) {
        return ['message' => 'No classes to submit.', 'type' => 'warning'];
    }

    require_once __DIR__ . '/class_service.php';

    $idPrefix = date('YmdHis');
    $timestamp = date('Y-m-d H:i:s');
    $insertStmt = $db->prepare(
        "INSERT INTO classes"
        . " (class_id, status, requested, requested_by_person_id, dedicated, course_id, course_name,"
        . "  item_code, start_date, end_date, times, min_enroll, max_enroll, ship_date,"
        . "  webinar_link, webinar_date, course_days, enrolled, reserved_seats,"
        . "  pending_approval, waitlisted, dropped, venue_id, venue_name, venue_city,"
        . "  venue_address, venue_postal_code, venue_contact_name, venue_phone, venue_email,"
        . "  venue_attention, request_notes, modified, modified_by_person_id, delivery_method,"
        . "  shipping_status, start_time, end_time)"
        . " VALUES (?, 'Requested', ?, (SELECT id FROM people WHERE idir = ? COLLATE NOCASE),"
        . "         ?, ?, ?,"
        . "         '', ?, ?, ?, ?, ?, ?,"
        . "         ?, ?, ?, 0, 0,"
        . "         0, 0, 0, NULL, '', ?,"
        . "         '', '', '', '', '',"
        . "         '', ?, ?, (SELECT id FROM people WHERE idir = ? COLLATE NOCASE), ?,"
        . "         ?, ?, ?)"
    );

    $db->beginTransaction();
    try {
        $count = 0;
        foreach ($rows as $i => $sc) {
            // Collect confirmed facilitator IDIRs (via the FK to people.id, not the
            // legacy IDIR column — phase 4 will drop the legacy column).
            $facStmt = $db->prepare(
                "SELECT p.idir FROM scheduling_assignments sa"
                . " JOIN people p ON p.id = sa.person_id"
                . " WHERE sa.scheduling_class_id = ? AND sa.role = 'facilitator'"
                . " AND sa.status = 'confirmed'"
            );
            $facStmt->execute([$sc['id']]);
            $facilitators = implode(' ', array_column($facStmt->fetchAll(), 'idir'));

            $classId = $idPrefix . '-' . $count;
            $times = ($sc['start_time'] ?? '09:00') . ' - ' . ($sc['end_time'] ?? '12:00');
            $deliveryMethod = $sc['delivery_method'] ?: ($sc['method'] ?? '');
            $shipDate = '';
            $shippingStatus = 'No Ship';

            $endDate = schedulingEndDate($sc['start_date'], (string)($sc['class_days'] ?? ''));

            $insertStmt->execute([
                $classId, $timestamp, $userId, $sc['dedicated'] ?? 'ELM',
                $sc['course_id'], $sc['course_name'],
                $sc['start_date'], $endDate, $times,
                $sc['min_enroll'] ?? 1, $sc['max_enroll'] ?? 1000, $shipDate,
                $sc['webinar_link'] ?? '', $sc['start_date'],
                $sc['class_days'] ?: '1',
                $sc['venue_city'] ?? '',
                $sc['notes'] ?? '', $timestamp, $userId, $deliveryMethod,
                $shippingStatus, $sc['start_time'] ?? '09:00', $sc['end_time'] ?? '12:00',
            ]);
            setClassFacilitators($db, $classId, $facilitators);
            $count++;
        }

        $db->prepare(
            "UPDATE scheduling_terms SET status = 'submitted',"
            . " updated_at = datetime('now', 'localtime') WHERE id = ?"
        )->execute([$termId]);

        $db->commit();

        $noun = $count === 1 ? 'class' : 'classes';
        return ['message' => "$count $noun submitted as Requested.", 'type' => 'success', 'count' => $count];
    } catch (\Throwable $e) {
        $db->rollBack();
        return ['message' => 'Submit failed: ' . $e->getMessage(), 'type' => 'danger'];
    }
}

// ── Recurrence ───────────────────────────────────────────────────────────

/**
 * Generate recurrence dates from a start date within a term range.
 *
 * @param string $startDate  First occurrence (Y-m-d)
 * @param string $pattern    'daily'|'weekly'|'biweekly'|'monthly'
 * @param string $termEnd    Last allowed date (Y-m-d)
 * @return string[] Array of Y-m-d date strings (includes the start date)
 */
function generateRecurrenceDates(
    string $startDate,
    string $pattern,
    string $termEnd
): array {
    $dates = [];
    $current = strtotime($startDate);
    $end = strtotime($termEnd);

    if ($current === false || $end === false || $current > $end) {
        return [];
    }

    // For monthly: find which week-of-month occurrence this is (1st Thursday, 2nd Monday, etc.)
    $monthlyDayName = strtolower(date('l', $current)); // e.g. "thursday"
    $monthlyWeekOccurrence = (int)ceil((int)date('j', $current) / 7); // 1st, 2nd, 3rd, 4th

    while ($current <= $end) {
        $dow = (int)date('N', $current); // 1=Mon, 7=Sun
        if ($dow <= 5) { // weekdays only
            $dates[] = date('Y-m-d', $current);
        }

        if ($pattern === 'monthly') {
            // Advance to the same week-occurrence of the same weekday next month
            $month = (int)date('n', $current);
            $year = (int)date('Y', $current);
            $month++;
            if ($month > 12) {
                $month = 1;
                $year++;
            }
            $ordinal = match ($monthlyWeekOccurrence) {
                1 => 'first',
                2 => 'second',
                3 => 'third',
                4 => 'fourth',
                default => 'last',
            };
            $current = strtotime("$ordinal $monthlyDayName of $year-" . str_pad((string)$month, 2, '0', STR_PAD_LEFT));
            if ($current === false) {
                break;
            }
        } else {
            $current = match ($pattern) {
                'daily' => strtotime('+1 day', $current),
                'weekly' => strtotime('+1 week', $current),
                'biweekly' => strtotime('+2 weeks', $current),
                default => false,
            };
            if ($current === false) {
                break;
            }
        }
    }

    return $dates;
}

/**
 * Find an available time slot (1..5) for a given (term, date), preferring
 * $preferredSlot. Slots are positional ordinals — they don't correspond to
 * wall-clock times, so two simultaneous classes simply occupy different
 * slots. Returns null if every slot on that day is taken.
 */
function findAvailableSlot(PDO $db, int $termId, string $date, int $preferredSlot = 1, int $durationDays = 1): ?int
{
    $rangeEnd = schedulingEndDate($date, (string)$durationDays);
    $stmt = $db->prepare(
        "SELECT sc.start_date, sc.time_slot, c.class_days
         FROM scheduling_classes sc
         JOIN courses c ON sc.course_id = c.course_id
         WHERE sc.term_id = ?
           AND sc.start_date <= ?"
    );
    $stmt->execute([$termId, $rangeEnd]);
    $taken = [];
    foreach ($stmt->fetchAll() as $row) {
        $existingEndDate = schedulingEndDate((string)$row['start_date'], (string)($row['class_days'] ?? ''));
        if ((string)$row['start_date'] <= $rangeEnd && $existingEndDate >= $date) {
            $taken[] = (int)$row['time_slot'];
        }
    }

    if ($preferredSlot >= 1 && $preferredSlot <= 5 && !in_array($preferredSlot, $taken, true)) {
        return $preferredSlot;
    }
    for ($s = 1; $s <= 5; $s++) {
        if (!in_array($s, $taken, true)) {
            return $s;
        }
    }
    return null;
}

/**
 * Add a class with optional recurrence, creating one entry per date.
 *
 * Before each insert, the requested time_slot is resolved against existing
 * classes on that date — if the preferred slot is already taken, the class
 * is placed in the first free slot 1..5. If every slot is full for a date,
 * the whole operation rolls back with an error identifying the date.
 *
 * @param array<string, mixed> $data
 * @return array{message: string, type: string, count: int, ids: int[]}
 */
function addRecurringSchedulingClasses(
    PDO $db,
    int $termId,
    array $data,
    string $recurrence,
    string $termEndDate,
    string $userId
): array {
    $preferredSlot = (int)($data['time_slot'] ?? 1);
    $durationDays = getCourseSchedulingDurationDays($db, (string)($data['course_id'] ?? ''));

    if ($recurrence === '' || $recurrence === 'none') {
        $slot = findAvailableSlot($db, $termId, (string)($data['start_date'] ?? ''), $preferredSlot, $durationDays);
        if ($slot === null) {
            return [
                'message' => 'No available slot on ' . $data['start_date'] . ' — all 5 slots are taken.',
                'type' => 'danger',
                'count' => 0,
                'ids' => [],
            ];
        }
        $data['time_slot'] = $slot;
        $result = addSchedulingClass($db, $termId, $data, $userId);
        $id = $result['id'] ?? null;
        return [
            'message' => $result['message']
                . ($slot !== $preferredSlot ? " (moved to slot $slot)" : ''),
            'type' => $result['type'],
            'count' => $result['type'] === 'success' ? 1 : 0,
            'ids' => $id ? [$id] : [],
        ];
    }

    $dates = generateRecurrenceDates($data['start_date'], $recurrence, $termEndDate);
    if (empty($dates)) {
        return ['message' => 'No valid dates in term range.', 'type' => 'warning', 'count' => 0, 'ids' => []];
    }

    $seriesId = 'SER-' . date('YmdHis') . '-' . bin2hex(random_bytes(4));

    $ids = [];
    $bumpedSlots = 0;
    $db->beginTransaction();
    try {
        foreach ($dates as $date) {
            $slot = findAvailableSlot($db, $termId, $date, $preferredSlot, $durationDays);
            if ($slot === null) {
                $db->rollBack();
                return [
                    'message' => "No available slot on $date — all 5 slots are taken.",
                    'type' => 'danger',
                    'count' => 0,
                    'ids' => [],
                ];
            }
            if ($slot !== $preferredSlot) {
                $bumpedSlots++;
            }
            $classData = $data;
            $classData['start_date'] = $date;
            $classData['time_slot'] = $slot;
            $classData['series_id'] = $seriesId;
            $result = addSchedulingClass($db, $termId, $classData, $userId);
            if ($result['type'] !== 'success') {
                $db->rollBack();
                return [
                    'message' => "Failed on $date: " . $result['message'],
                    'type' => 'danger',
                    'count' => 0,
                    'ids' => [],
                ];
            }
            $ids[] = $result['id'];
        }
        $db->commit();
    } catch (\Throwable $e) {
        $db->rollBack();
        return ['message' => 'Error: ' . $e->getMessage(), 'type' => 'danger', 'count' => 0, 'ids' => []];
    }

    $label = match ($recurrence) {
        'daily' => 'daily (weekdays)',
        'weekly' => 'weekly',
        'biweekly' => 'bi-weekly',
        'monthly' => 'monthly',
        default => $recurrence,
    };
    $count = count($ids);
    $noun = $count === 1 ? 'class' : 'classes';
    $bumpNote = $bumpedSlots > 0 ? " ($bumpedSlots moved to next free slot)" : '';
    return [
        'message' => "$count $noun added ($label through " . end($dates) . ")$bumpNote.",
        'type' => 'success',
        'count' => $count,
        'ids' => $ids,
    ];
}

// ── Tentative Class CRUD ─────────────────────────────────────────────────

/**
 * @param array<string, mixed> $data
 * @return array{message: string, type: string, id: ?int}
 */
function addSchedulingClass(PDO $db, int $termId, array $data, string $userId): array
{
    $errors = requireFields($data, [
        'course_id' => 'Course',
        'start_date' => 'Date',
    ]);
    if ($errors) {
        return ['message' => implode(' ', $errors), 'type' => 'danger', 'id' => null];
    }

    $stmt = $db->prepare(
        "INSERT INTO scheduling_classes"
        . " (term_id, course_id, start_date, start_time, end_time, time_slot,"
        . "  delivery_method, dedicated, venue_city, webinar_link, platform,"
        . "  min_enroll, max_enroll, notes, series_id, created_by)"
        . " VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    $stmt->execute([
        $termId,
        $data['course_id'],
        $data['start_date'],
        $data['start_time'] ?? '09:00',
        $data['end_time'] ?? '12:00',
        (int)($data['time_slot'] ?? 1),
        $data['delivery_method'] ?? null,
        $data['dedicated'] ?? 'ELM',
        $data['venue_city'] ?? null,
        $data['webinar_link'] ?? null,
        $data['platform'] ?? null,
        $data['min_enroll'] ?? null,
        $data['max_enroll'] ?? null,
        sanitizeText($data['notes'] ?? ''),
        $data['series_id'] ?? null,
        $userId,
    ]);
    return [
        'message' => 'Class added to schedule.',
        'type' => 'success',
        'id' => (int)$db->lastInsertId(),
    ];
}

/**
 * @param array<string, mixed> $data
 * @return array{message: string, type: string}
 */
function updateSchedulingClass(PDO $db, int $classId, array $data): array
{
    $stmt = $db->prepare(
        "UPDATE scheduling_classes SET"
        . " course_id = ?, start_date = ?, start_time = ?, end_time = ?, time_slot = ?,"
        . " delivery_method = ?, dedicated = ?, venue_city = ?, webinar_link = ?, platform = ?,"
        . " min_enroll = ?, max_enroll = ?, notes = ?,"
        . " updated_at = datetime('now', 'localtime')"
        . " WHERE id = ?"
    );
    $stmt->execute([
        $data['course_id'] ?? '',
        $data['start_date'] ?? '',
        $data['start_time'] ?? '09:00',
        $data['end_time'] ?? '12:00',
        (int)($data['time_slot'] ?? 1),
        $data['delivery_method'] ?? null,
        $data['dedicated'] ?? 'ELM',
        $data['venue_city'] ?? null,
        $data['webinar_link'] ?? null,
        $data['platform'] ?? null,
        $data['min_enroll'] ?? null,
        $data['max_enroll'] ?? null,
        sanitizeText($data['notes'] ?? ''),
        $classId,
    ]);
    return ['message' => 'Class updated.', 'type' => 'success'];
}

/**
 * @return array{message: string, type: string}
 */
function deleteSchedulingClass(PDO $db, int $classId): array
{
    $db->prepare("DELETE FROM scheduling_classes WHERE id = ?")->execute([$classId]);
    return ['message' => 'Class removed from schedule.', 'type' => 'success'];
}

// ── Series Operations ────────────────────────────────────────────────────

/**
 * Get all classes in a series.
 *
 * @return list<array{id:int, term_id:int, course_id:string, start_date:string, start_time:string, end_time:string, time_slot:int, delivery_method:?string, dedicated:?string, venue_city:?string, webinar_link:?string, platform:?string, min_enroll:?int, max_enroll:?int, notes:?string, series_id:?string, created_by:string, created_at:string, updated_at:?string, course_name:?string, course_short:?string}>
 */
function getSeriesClasses(PDO $db, string $seriesId): array
{
    $stmt = $db->prepare(
        "SELECT sc.*, c.course_name, c.course_short"
        . " FROM scheduling_classes sc"
        . " JOIN courses c ON sc.course_id = c.course_id"
        . " WHERE sc.series_id = ?"
        . " ORDER BY sc.start_date"
    );
    $stmt->execute([$seriesId]);
    return $stmt->fetchAll();
}

/**
 * Shift all classes in a series by a number of days.
 * Skips weekends: if a shifted date lands on Sat/Sun, moves to the next Monday.
 *
 * @return array{message: string, type: string, count: int}
 */
function shiftSeries(PDO $db, string $seriesId, int $dayOffset): array
{
    if ($dayOffset === 0) {
        return ['message' => 'No shift applied.', 'type' => 'info', 'count' => 0];
    }

    $classes = getSeriesClasses($db, $seriesId);
    if (empty($classes)) {
        return ['message' => 'Series not found.', 'type' => 'danger', 'count' => 0];
    }

    $sign = $dayOffset > 0 ? '+' : '';
    $db->beginTransaction();
    try {
        $stmt = $db->prepare(
            "UPDATE scheduling_classes SET start_date = ?,"
            . " updated_at = datetime('now', 'localtime') WHERE id = ?"
        );
        $count = 0;
        foreach ($classes as $cls) {
            $newTs = strtotime("{$sign}{$dayOffset} days", strtotime($cls['start_date']));
            // Skip to Monday if landed on weekend
            $dow = (int)date('N', $newTs);
            if ($dow === 6) {
                $newTs = strtotime('+2 days', $newTs);
            } elseif ($dow === 7) {
                $newTs = strtotime('+1 day', $newTs);
            }
            $stmt->execute([date('Y-m-d', $newTs), $cls['id']]);
            $count++;
        }
        // Reset any confirmed/declined assignments back to pending
        $db->prepare(
            "UPDATE scheduling_assignments SET status = 'pending',"
            . " responded_at = NULL, response_note = NULL"
            . " WHERE status != 'pending' AND scheduling_class_id IN"
            . " (SELECT id FROM scheduling_classes WHERE series_id = ?)"
        )->execute([$seriesId]);

        $db->commit();
    } catch (\Throwable $e) {
        $db->rollBack();
        return ['message' => 'Shift failed: ' . $e->getMessage(), 'type' => 'danger', 'count' => 0];
    }

    $direction = $dayOffset > 0 ? 'forward' : 'back';
    $absDays = abs($dayOffset);
    $noun = $absDays === 1 ? 'day' : 'days';
    return [
        'message' => "Shifted $count classes $direction by $absDays $noun. Facilitator confirmations reset to pending.",
        'type' => 'success',
        'count' => $count,
    ];
}

/**
 * Update times for all classes in a series.
 *
 * @return array{message: string, type: string, count: int}
 */
function updateSeriesTimes(PDO $db, string $seriesId, string $startTime, string $endTime): array
{
    $stmt = $db->prepare(
        "UPDATE scheduling_classes SET start_time = ?, end_time = ?,"
        . " updated_at = datetime('now', 'localtime') WHERE series_id = ?"
    );
    $stmt->execute([$startTime, $endTime, $seriesId]);
    $count = $stmt->rowCount();

    // Reset confirmations since the schedule changed
    $db->prepare(
        "UPDATE scheduling_assignments SET status = 'pending',"
        . " responded_at = NULL, response_note = NULL"
        . " WHERE status != 'pending' AND scheduling_class_id IN"
        . " (SELECT id FROM scheduling_classes WHERE series_id = ?)"
    )->execute([$seriesId]);

    return [
        'message' => "Updated times for $count classes. Facilitator confirmations reset to pending.",
        'type' => 'success',
        'count' => $count,
    ];
}

/**
 * Add a facilitator to every class in a series.
 *
 * @return array{message: string, type: string, count: int}
 */
function assignFacilitatorToSeries(
    PDO $db,
    string $seriesId,
    string $idir,
    string $role,
    string $assignedBy,
    ?string $techType = null,
    ?float $techHours = null
): array {
    $idir = trim($idir);
    if (!$idir) {
        return ['message' => '', 'type' => '', 'count' => 0];
    }

    $classes = getSeriesClasses($db, $seriesId);
    if (empty($classes)) {
        return ['message' => 'Series not found.', 'type' => 'danger', 'count' => 0];
    }

    $added = 0;
    foreach ($classes as $cls) {
        $result = assignFacilitator($db, (int)$cls['id'], $idir, $role, $assignedBy, $techType, $techHours);
        if ($result['type'] === 'success') {
            $added++;
        }
    }

    return [
        'message' => "Assigned to $added of " . count($classes) . " classes.",
        'type' => 'success',
        'count' => $added,
    ];
}

/**
 * Remove a facilitator from every class in a series.
 *
 * @return array{message: string, type: string, count: int}
 */
function removeFacilitatorFromSeries(
    PDO $db,
    string $seriesId,
    string $idir,
    string $role
): array {
    // Resolve the token (a people.id or a legacy idir) to a person_id. The IDIR
    // column was dropped in #78 — assignments key on person_id, like the sibling
    // assignFacilitator()/removeFacilitator(). (#108)
    $personId = resolvePersonId($db, $idir);
    if ($personId === null) {
        return ['message' => 'Person not found.', 'type' => 'danger', 'count' => 0];
    }

    $db->prepare(
        "DELETE FROM scheduling_assignments"
        . " WHERE person_id = ? AND role = ? AND scheduling_class_id IN"
        . " (SELECT id FROM scheduling_classes WHERE series_id = ?)"
    )->execute([$personId, $role, $seriesId]);

    return ['message' => 'Removed from series.', 'type' => 'success', 'count' => 0];
}

/**
 * Delete all classes in a series (cascades assignments).
 *
 * @return array{message: string, type: string, count: int}
 */
function deleteSeries(PDO $db, string $seriesId): array
{
    $stmt = $db->prepare("DELETE FROM scheduling_classes WHERE series_id = ?");
    $stmt->execute([$seriesId]);
    $count = $stmt->rowCount();
    $noun = $count === 1 ? 'class' : 'classes';
    return ['message' => "Deleted series ($count $noun removed).", 'type' => 'success', 'count' => $count];
}

/**
 * Get tentative classes for a given week, grouped by date and time_slot.
 *
 * @return array<string, array<int, list<array{id:int, term_id:int, course_id:string, start_date:string, start_time:string, end_time:string, time_slot:int, delivery_method:?string, dedicated:?string, venue_city:?string, webinar_link:?string, platform:?string, min_enroll:?int, max_enroll:?int, notes:?string, series_id:?string, created_by:string, created_at:string, updated_at:?string, course_name:?string, course_short:?string, class_days:?string}>>> Keyed by date string, then by time_slot
 */
function getSchedulingClassesForWeek(PDO $db, int $termId, string $weekStart): array
{
    $weekEnd = date('Y-m-d', strtotime($weekStart . ' +4 days'));
    $stmt = $db->prepare(
        "SELECT sc.*, c.course_name, c.course_short, c.class_days"
        . " FROM scheduling_classes sc"
        . " JOIN courses c ON sc.course_id = c.course_id"
        . " WHERE sc.term_id = ? AND sc.start_date <= ?"
        . " ORDER BY sc.start_date, sc.time_slot"
    );
    $stmt->execute([$termId, $weekEnd]);

    $grouped = [];
    foreach ($stmt->fetchAll() as $row) {
        foreach (schedulingDatesWithinRange($row['start_date'], (string)($row['class_days'] ?? ''), $weekStart, $weekEnd) as $date) {
            $grouped[$date][$row['time_slot']][] = $row;
        }
    }
    return $grouped;
}

/**
 * Get all classes for a term with their assignment data.
 *
 * @return list<array{id:int, term_id:int, course_id:string, start_date:string, start_time:string, end_time:string, time_slot:int, delivery_method:?string, dedicated:?string, venue_city:?string, webinar_link:?string, platform:?string, min_enroll:?int, max_enroll:?int, notes:?string, series_id:?string, created_by:string, created_at:string, updated_at:?string, course_name:?string, course_short:?string}>
 */
function getSchedulingClassesForTerm(PDO $db, int $termId): array
{
    $stmt = $db->prepare(
        "SELECT sc.*, c.course_name, c.course_short"
        . " FROM scheduling_classes sc"
        . " JOIN courses c ON sc.course_id = c.course_id"
        . " WHERE sc.term_id = ?"
        . " ORDER BY sc.start_date, sc.time_slot"
    );
    $stmt->execute([$termId]);
    return $stmt->fetchAll();
}

// ── Assignments ──────────────────────────────────────────────────────────

/**
 * @return array{message: string, type: string}
 */
function assignFacilitator(
    PDO $db,
    int $classId,
    string $idir,
    string $role,
    string $assignedBy,
    ?string $techType = null,
    ?float $techHours = null
): array {
    $idir = trim($idir);
    if (!$idir) {
        return ['message' => '', 'type' => ''];
    }
    if (!in_array($role, ['facilitator', 'tech', 'onboard'], true)) {
        return ['message' => 'Invalid role.', 'type' => 'danger'];
    }

    // Only store tech fields for tech role
    if ($role !== 'tech') {
        $techType = null;
        $techHours = null;
    }

    // Accept the people-picker's people.id or a legacy idir. (#108)
    $personPkValue = resolvePersonId($db, $idir);
    if ($personPkValue === null) {
        return ['message' => 'Person not found.', 'type' => 'danger'];
    }

    try {
        $stmt = $db->prepare(
            "INSERT INTO scheduling_assignments"
            . " (scheduling_class_id, person_id, role, tech_type, tech_hours, assigned_by)"
            . " VALUES (?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([$classId, $personPkValue, $role, $techType, $techHours, $assignedBy]);
        return ['message' => 'Facilitator assigned.', 'type' => 'success'];
    } catch (\PDOException $e) {
        if (str_contains($e->getMessage(), 'UNIQUE constraint')) {
            return ['message' => 'Already assigned.', 'type' => 'warning'];
        }
        throw $e;
    }
}

/**
 * @return array{message: string, type: string}
 */
function removeFacilitator(PDO $db, int $classId, string $idir, string $role): array
{
    $db->prepare(
        "DELETE FROM scheduling_assignments"
        . " WHERE scheduling_class_id = ?"
        . "   AND person_id = (SELECT id FROM people WHERE idir = ? COLLATE NOCASE)"
        . "   AND role = ?"
    )->execute([$classId, $idir, $role]);
    return ['message' => 'Assignment removed.', 'type' => 'success'];
}

/**
 * @return array{message: string, type: string}
 */
function respondToAssignment(PDO $db, int $assignmentId, string $status, string $note, string $idir): array
{
    if (!in_array($status, ['confirmed', 'declined'], true)) {
        return ['message' => 'Invalid response.', 'type' => 'danger'];
    }

    // Verify the assignment belongs to this user (resolve owner via the FK to
    // people.id rather than the legacy IDIR string).
    $stmt = $db->prepare(
        "SELECT p.idir FROM scheduling_assignments sa"
        . " JOIN people p ON p.id = sa.person_id"
        . " WHERE sa.id = ?"
    );
    $stmt->execute([$assignmentId]);
    $owner = $stmt->fetchColumn();
    if ($owner !== $idir) {
        return ['message' => 'You can only respond to your own assignments.', 'type' => 'danger'];
    }

    $db->prepare(
        "UPDATE scheduling_assignments SET status = ?, response_note = ?,"
        . " responded_at = datetime('now', 'localtime') WHERE id = ?"
    )->execute([$status, sanitizeText($note), $assignmentId]);

    $label = $status === 'confirmed' ? 'Confirmed.' : 'Declined.';
    return ['message' => $label, 'type' => $status === 'confirmed' ? 'success' : 'warning'];
}

/**
 * Respond to all of a user's assignments in a series at once.
 *
 * @return array{message: string, type: string, count: int}
 */
function respondToSeriesAssignments(
    PDO $db,
    string $seriesId,
    string $status,
    string $idir
): array {
    if (!in_array($status, ['confirmed', 'declined'], true)) {
        return ['message' => 'Invalid response.', 'type' => 'danger', 'count' => 0];
    }

    $stmt = $db->prepare(
        "UPDATE scheduling_assignments SET status = ?,"
        . " responded_at = datetime('now', 'localtime')"
        . " WHERE person_id = (SELECT id FROM people WHERE idir = ? COLLATE NOCASE)"
        . "   AND scheduling_class_id IN"
        . " (SELECT id FROM scheduling_classes WHERE series_id = ?)"
    );
    $stmt->execute([$status, $idir, $seriesId]);
    $count = $stmt->rowCount();

    if ($count === 0) {
        return ['message' => 'No assignments found in this series.', 'type' => 'warning', 'count' => 0];
    }

    $label = $status === 'confirmed' ? 'Confirmed' : 'Declined';
    $noun = $count === 1 ? 'class' : 'classes';
    return [
        'message' => "$label $count $noun in series.",
        'type' => $status === 'confirmed' ? 'success' : 'warning',
        'count' => $count,
    ];
}

/**
 * Get all assignments for a person across open/finalized terms.
 *
 * @return list<array{id:int, scheduling_class_id:int, person_id:int, role:string, status:string, responded_at:?string, response_note:?string, tech_type:?string, tech_hours:?float, assigned_by:string, assigned_at:string, start_date:string, start_time:string, end_time:string, platform:?string, series_id:?string, course_name:?string, course_short:?string, term_name:string, term_id:int, term_status:string}>
 */
function getMyAssignments(PDO $db, string $idir): array
{
    $stmt = $db->prepare(
        "SELECT sa.*, sc.start_date, sc.start_time, sc.end_time, sc.platform, sc.series_id,"
        . " c.course_name, c.course_short, t.name AS term_name, t.id AS term_id, t.status AS term_status"
        . " FROM scheduling_assignments sa"
        . " JOIN people p ON p.id = sa.person_id"
        . " JOIN scheduling_classes sc ON sa.scheduling_class_id = sc.id"
        . " JOIN courses c ON sc.course_id = c.course_id"
        . " JOIN scheduling_terms t ON sc.term_id = t.id"
        . " WHERE p.idir = ? COLLATE NOCASE AND t.status IN ('open', 'finalized')"
        . " ORDER BY sc.start_date, sc.time_slot"
    );
    $stmt->execute([$idir]);
    return $stmt->fetchAll();
}

/**
 * Get assignments for a specific scheduling class.
 *
 * @return list<array{id:int, scheduling_class_id:int, person_id:int, role:string, status:string, responded_at:?string, response_note:?string, tech_type:?string, tech_hours:?float, assigned_by:string, assigned_at:string, idir:string, person_name:?string, preferred_name:?string}>
 */
function getClassAssignments(PDO $db, int $classId): array
{
    $stmt = $db->prepare(
        "SELECT sa.*, p.idir, p.name AS person_name, p.preferred_name"
        . " FROM scheduling_assignments sa"
        . " JOIN people p ON p.id = sa.person_id"
        . " WHERE sa.scheduling_class_id = ?"
        . " ORDER BY sa.role, p.name"
    );
    $stmt->execute([$classId]);
    return $stmt->fetchAll();
}

/**
 * @return array{pending:int, confirmed:int, declined:int, total:int}
 */
function getTermAssignmentSummary(PDO $db, int $termId): array
{
    $stmt = $db->prepare(
        "SELECT sa.status, COUNT(*) AS cnt"
        . " FROM scheduling_assignments sa"
        . " JOIN scheduling_classes sc ON sa.scheduling_class_id = sc.id"
        . " WHERE sc.term_id = ?"
        . " GROUP BY sa.status"
    );
    $stmt->execute([$termId]);
    $result = ['pending' => 0, 'confirmed' => 0, 'declined' => 0, 'total' => 0];
    foreach ($stmt->fetchAll() as $row) {
        $result[$row['status']] = (int)$row['cnt'];
        $result['total'] += (int)$row['cnt'];
    }
    return $result;
}

/**
 * Get tech workload summary for a term — hours per tech person.
 *
 * @return array<int, array{IDIR: string, person_name: string, total_hours: float, class_count: int}>
 */
function getTermTechSummary(PDO $db, int $termId): array
{
    $stmt = $db->prepare(
        "SELECT p.idir, p.name AS person_name,"
        . " COALESCE(SUM(sa.tech_hours), 0) AS total_hours,"
        . " COUNT(*) AS class_count"
        . " FROM scheduling_assignments sa"
        . " JOIN scheduling_classes sc ON sa.scheduling_class_id = sc.id"
        . " JOIN people p ON p.id = sa.person_id"
        . " WHERE sc.term_id = ? AND sa.role = 'tech'"
        . " GROUP BY sa.person_id"
        . " ORDER BY total_hours DESC, p.name"
    );
    $stmt->execute([$termId]);
    return $stmt->fetchAll();
}
