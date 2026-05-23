<?php

/**
 * Vacation / Leave Calendar Service
 *
 * Business logic for the vacation sub-app: leave entries,
 * team calendar queries, leave types, and holiday management.
 */

require_once __DIR__ . '/config.php';

// ── Leave Entry CRUD ────────────────────────────────────────────────────

function createLeaveEntry(PDO $db, array $data, string $userId): array
{
    $errors = requireFields($data, [
        'leave_type_id' => 'Leave type',
        'start_date' => 'Start date',
        'end_date' => 'End date',
    ]);
    if ($errors) {
        return ['message' => implode(' ', $errors), 'type' => 'danger'];
    }

    $personIdir = $data['person_idir'] ?? $userId;
    $startDate = $data['start_date'];
    $endDate = $data['end_date'];
    $startPortion = $data['start_portion'] ?? 'full';
    $endPortion = $data['end_portion'] ?? 'full';
    $leaveTypeId = (int) $data['leave_type_id'];

    if ($startDate > $endDate) {
        return ['message' => 'Start date cannot be after end date.', 'type' => 'danger'];
    }

    if (!in_array($startPortion, ['full', 'am', 'pm'], true)) {
        $startPortion = 'full';
    }
    if (!in_array($endPortion, ['full', 'am', 'pm'], true)) {
        $endPortion = 'full';
    }

    // For single-day entries, if start_portion is am/pm, sync end_portion
    if ($startDate === $endDate && $startPortion !== 'full') {
        $endPortion = $startPortion;
    }

    // Verify leave type exists and is active
    $type = $db->prepare("SELECT id FROM leave_types WHERE id = ? AND active = 1");
    $type->execute([$leaveTypeId]);
    if (!$type->fetch()) {
        return ['message' => 'Invalid or inactive leave type.', 'type' => 'danger'];
    }

    // Check for overlapping entries for same person
    $overlap = checkLeaveOverlap($db, $personIdir, $startDate, $endDate);
    if ($overlap) {
        return ['message' => 'This overlaps with an existing leave entry (' . $overlap . ').', 'type' => 'danger'];
    }

    $idLookup = $db->prepare("SELECT id FROM _people WHERE idir = :idir COLLATE NOCASE");
    $idLookup->execute([':idir' => $personIdir]);
    $personPkValue = $idLookup->fetchColumn();
    if ($personPkValue === false) {
        return ['message' => 'Person not found.', 'type' => 'danger'];
    }

    $idLookup->execute([':idir' => $userId]);
    $createdByPkValue = $idLookup->fetchColumn();
    $createdByPkValue = $createdByPkValue !== false ? (int)$createdByPkValue : null;

    $stmt = $db->prepare(
        "INSERT INTO leave_entries (person_id, leave_type_id, start_date, end_date,"
        . " start_portion, end_portion, notes, source, created_by_id)"
        . " VALUES (?, ?, ?, ?, ?, ?, ?, 'manual', ?)"
    );
    $stmt->execute([
        (int)$personPkValue,
        $leaveTypeId,
        $startDate,
        $endDate,
        $startPortion,
        $endPortion,
        sanitizeText($data['notes'] ?? ''),
        $createdByPkValue,
    ]);

    return [
        'message' => 'Leave entry added.',
        'type' => 'success',
        'id' => (int) $db->lastInsertId(),
    ];
}

function updateLeaveEntry(PDO $db, int $id, array $data, string $userId): array
{
    $entry = getLeaveEntry($db, $id);
    if (!$entry) {
        return ['message' => 'Leave entry not found.', 'type' => 'danger'];
    }

    // Only the person themselves or an admin can edit
    if ($entry['person_idir'] !== $userId && !isAdmin()) {
        return ['message' => 'You can only edit your own leave entries.', 'type' => 'danger'];
    }

    $errors = requireFields($data, [
        'leave_type_id' => 'Leave type',
        'start_date' => 'Start date',
        'end_date' => 'End date',
    ]);
    if ($errors) {
        return ['message' => implode(' ', $errors), 'type' => 'danger'];
    }

    $startDate = $data['start_date'];
    $endDate = $data['end_date'];
    $startPortion = $data['start_portion'] ?? 'full';
    $endPortion = $data['end_portion'] ?? 'full';

    if ($startDate > $endDate) {
        return ['message' => 'Start date cannot be after end date.', 'type' => 'danger'];
    }

    if (!in_array($startPortion, ['full', 'am', 'pm'], true)) {
        $startPortion = 'full';
    }
    if (!in_array($endPortion, ['full', 'am', 'pm'], true)) {
        $endPortion = 'full';
    }

    if ($startDate === $endDate && $startPortion !== 'full') {
        $endPortion = $startPortion;
    }

    // Check overlap excluding this entry
    $overlap = checkLeaveOverlap($db, $entry['person_idir'], $startDate, $endDate, $id);
    if ($overlap) {
        return ['message' => 'This overlaps with an existing leave entry (' . $overlap . ').', 'type' => 'danger'];
    }

    $stmt = $db->prepare(
        "UPDATE leave_entries SET leave_type_id = ?, start_date = ?, end_date = ?,"
        . " start_portion = ?, end_portion = ?, notes = ?,"
        . " updated_at = datetime('now', 'localtime') WHERE id = ?"
    );
    $stmt->execute([
        (int) $data['leave_type_id'],
        $startDate,
        $endDate,
        $startPortion,
        $endPortion,
        sanitizeText($data['notes'] ?? ''),
        $id,
    ]);

    return ['message' => 'Leave entry updated.', 'type' => 'success'];
}

function deleteLeaveEntry(PDO $db, int $id, string $userId): array
{
    $entry = getLeaveEntry($db, $id);
    if (!$entry) {
        return ['message' => 'Leave entry not found.', 'type' => 'danger'];
    }

    if ($entry['person_idir'] !== $userId && !isAdmin()) {
        return ['message' => 'You can only delete your own leave entries.', 'type' => 'danger'];
    }

    $db->prepare("DELETE FROM leave_entries WHERE id = ?")->execute([$id]);
    return ['message' => 'Leave entry deleted.', 'type' => 'success'];
}

function getLeaveEntry(PDO $db, int $id): ?array
{
    $stmt = $db->prepare(
        "SELECT le.*, p.idir AS person_idir,"
        . " lt.code AS leave_code, lt.name AS leave_name, lt.color AS leave_color"
        . " FROM leave_entries le"
        . " JOIN _people p ON p.id = le.person_id"
        . " JOIN leave_types lt ON lt.id = le.leave_type_id"
        . " WHERE le.id = ?"
    );
    $stmt->execute([$id]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

function getMyLeaveEntries(PDO $db, string $idir, ?int $year = null): array
{
    $sql = "SELECT le.*, p.idir AS person_idir,"
        . " lt.code AS leave_code, lt.name AS leave_name, lt.color AS leave_color"
        . " FROM leave_entries le"
        . " JOIN _people p ON p.id = le.person_id"
        . " JOIN leave_types lt ON lt.id = le.leave_type_id"
        . " WHERE p.idir = ? COLLATE NOCASE";
    $params = [$idir];

    if ($year !== null) {
        $sql .= " AND (le.start_date BETWEEN ? AND ? OR le.end_date BETWEEN ? AND ?)";
        $yearStart = "$year-01-01";
        $yearEnd = "$year-12-31";
        $params = array_merge($params, [$yearStart, $yearEnd, $yearStart, $yearEnd]);
    }

    $sql .= " ORDER BY le.start_date DESC";

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// ── Team Calendar ───────────────────────────────────────────────────────

function getTeamLeaveEntries(PDO $db, string $startDate, string $endDate, ?string $teamId = null): array
{
    $sql = "SELECT le.*, p.idir AS person_idir,"
        . " lt.code AS leave_code, lt.name AS leave_name, lt.color AS leave_color,"
        . " p.name AS person_name, p.role AS person_team, p.preferred_name"
        . " FROM leave_entries le"
        . " JOIN leave_types lt ON lt.id = le.leave_type_id"
        . " JOIN _people p ON p.id = le.person_id"
        . " JOIN teams t ON t.id = p.role AND t.is_branch = 1"
        . " WHERE le.start_date <= ? AND le.end_date >= ?"
        . " AND p.status = 'Active'";
    $params = [$endDate, $startDate];

    if ($teamId !== null && $teamId !== '') {
        $sql .= " AND p.role = ?";
        $params[] = $teamId;
    }

    $sql .= " ORDER BY p.name, le.start_date";

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Get active people for the team calendar, optionally filtered by team.
 */
function getCalendarPeople(PDO $db, ?string $teamId = null): array
{
    $sql = "SELECT p.idir, p.name, p.preferred_name, p.last_name, p.role, p.flex_schedule, p.email"
        . " FROM _people p"
        . " JOIN teams t ON t.id = p.role AND t.is_branch = 1"
        . " WHERE p.status = 'Active'";
    $params = [];

    if ($teamId !== null && $teamId !== '') {
        $sql .= " AND p.role = ?";
        $params[] = $teamId;
    }

    $sql .= " ORDER BY p.name";

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function canViewTeamCalendar(PDO $db, string $idir): bool
{
    $stmt = $db->prepare(
        "SELECT 1"
        . " FROM _people p"
        . " JOIN teams t ON t.id = p.role"
        . " WHERE p.idir = ? AND p.status = 'Active' AND t.is_branch = 1"
        . " LIMIT 1"
    );
    $stmt->execute([$idir]);
    return (bool) $stmt->fetchColumn();
}

function getHolidays(PDO $db, string $startDate, string $endDate): array
{
    $stmt = $db->prepare(
        "SELECT date, name FROM holiday_calendar WHERE date BETWEEN ? AND ? AND active = 1 ORDER BY date"
    );
    $stmt->execute([$startDate, $endDate]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Return as date => name lookup
    $lookup = [];
    foreach ($rows as $row) {
        $lookup[$row['date']] = $row['name'];
    }
    return $lookup;
}

function getAllHolidays(PDO $db): array
{
    $stmt = $db->query("SELECT * FROM holiday_calendar ORDER BY date");
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// ── Leave Types ─────────────────────────────────────────────────────────

function getLeaveTypes(PDO $db, bool $activeOnly = true): array
{
    $sql = "SELECT * FROM leave_types";
    if ($activeOnly) {
        $sql .= " WHERE active = 1";
    }
    $sql .= " ORDER BY display_order, name";
    return $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
}

function getLeaveType(PDO $db, int $id): ?array
{
    $stmt = $db->prepare("SELECT * FROM leave_types WHERE id = ?");
    $stmt->execute([$id]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

function updateLeaveType(PDO $db, int $id, array $data): array
{
    $type = getLeaveType($db, $id);
    if (!$type) {
        return ['message' => 'Leave type not found.', 'type' => 'danger'];
    }

    $stmt = $db->prepare(
        "UPDATE leave_types SET name = ?, code = ?, color = ?,"
        . " counts_against_vacation = ?, active = ?, display_order = ? WHERE id = ?"
    );
    $stmt->execute([
        sanitizeText(trim($data['name'] ?? $type['name'])),
        trim($data['code'] ?? $type['code']),
        trim($data['color'] ?? $type['color']),
        (int) ($data['counts_against_vacation'] ?? $type['counts_against_vacation']),
        (int) ($data['active'] ?? $type['active']),
        (int) ($data['display_order'] ?? $type['display_order']),
        $id,
    ]);
    return ['message' => 'Leave type updated.', 'type' => 'success'];
}

// ── Holidays ────────────────────────────────────────────────────────────

function createHoliday(PDO $db, array $data): array
{
    $errors = requireFields($data, [
        'date' => 'Date',
        'name' => 'Holiday name',
    ]);
    if ($errors) {
        return ['message' => implode(' ', $errors), 'type' => 'danger'];
    }

    // Check for duplicate date
    $existing = $db->prepare("SELECT id FROM holiday_calendar WHERE date = ?");
    $existing->execute([$data['date']]);
    if ($existing->fetch()) {
        return ['message' => 'A holiday already exists on that date.', 'type' => 'danger'];
    }

    $stmt = $db->prepare("INSERT INTO holiday_calendar (date, name) VALUES (?, ?)");
    $stmt->execute([
        $data['date'],
        sanitizeText(trim($data['name'])),
    ]);
    return ['message' => 'Holiday added.', 'type' => 'success', 'id' => (int) $db->lastInsertId()];
}

function deleteHoliday(PDO $db, int $id): array
{
    $stmt = $db->prepare("SELECT id FROM holiday_calendar WHERE id = ?");
    $stmt->execute([$id]);
    if (!$stmt->fetch()) {
        return ['message' => 'Holiday not found.', 'type' => 'danger'];
    }

    $db->prepare("DELETE FROM holiday_calendar WHERE id = ?")->execute([$id]);
    return ['message' => 'Holiday deleted.', 'type' => 'success'];
}

/**
 * Seed BC stat holidays for a given year.
 * Returns count of holidays added (skips duplicates).
 */
function seedBCHolidays(PDO $db, int $year): array
{
    $holidays = getBCStatHolidayDates($year);
    $stmt = $db->prepare("INSERT OR IGNORE INTO holiday_calendar (date, name) VALUES (?, ?)");
    $added = 0;
    foreach ($holidays as $date => $name) {
        $stmt->execute([$date, $name]);
        if ($stmt->rowCount() > 0) {
            $added++;
        }
    }
    return ['message' => "$added holidays added for $year.", 'type' => 'success', 'count' => $added];
}

// ── Helpers ─────────────────────────────────────────────────────────────

/**
 * Check if a person has overlapping leave entries for a date range.
 * Optionally exclude a specific entry (for updates).
 * Returns a description of the overlap, or null if none.
 */
function checkLeaveOverlap(PDO $db, string $idir, string $startDate, string $endDate, ?int $excludeId = null): ?string
{
    $sql = "SELECT le.start_date, le.end_date, lt.name AS leave_name"
        . " FROM leave_entries le"
        . " JOIN _people p ON p.id = le.person_id"
        . " JOIN leave_types lt ON lt.id = le.leave_type_id"
        . " WHERE p.idir = ? COLLATE NOCASE AND le.start_date <= ? AND le.end_date >= ?";
    $params = [$idir, $endDate, $startDate];

    if ($excludeId !== null) {
        $sql .= " AND le.id != ?";
        $params[] = $excludeId;
    }

    $sql .= " LIMIT 1";
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        return null;
    }

    return $row['leave_name'] . ': ' . $row['start_date'] . ' to ' . $row['end_date'];
}

/**
 * Expand a date range into an array of Y-m-d strings.
 */
function expandDateRange(string $startDate, string $endDate): array
{
    $dates = [];
    $current = new DateTime($startDate);
    $end = new DateTime($endDate);
    while ($current <= $end) {
        $dates[] = $current->format('Y-m-d');
        $current->modify('+1 day');
    }
    return $dates;
}

/**
 * Check if a date string is a weekend (Saturday or Sunday).
 */
function isWeekend(string $date): bool
{
    $dow = (int) (new DateTime($date))->format('N');
    return $dow >= 6;
}

/**
 * Count working days in a range, excluding weekends and holidays.
 */
function getWorkingDayCount(string $startDate, string $endDate, array $holidays = []): int
{
    $count = 0;
    $dates = expandDateRange($startDate, $endDate);
    foreach ($dates as $date) {
        if (!isWeekend($date) && !isset($holidays[$date])) {
            $count++;
        }
    }
    return $count;
}

/**
 * Return the best text color (black or white) for a given background hex color.
 * Uses relative luminance calculation per WCAG 2.1.
 */
function contrastTextColor(string $hexColor): string
{
    $hex = ltrim($hexColor, '#');
    if (strlen($hex) === 3) {
        $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
    }
    $r = hexdec(substr($hex, 0, 2)) / 255;
    $g = hexdec(substr($hex, 2, 2)) / 255;
    $b = hexdec(substr($hex, 4, 2)) / 255;

    // sRGB to linear
    $r = $r <= 0.03928 ? $r / 12.92 : pow(($r + 0.055) / 1.055, 2.4);
    $g = $g <= 0.03928 ? $g / 12.92 : pow(($g + 0.055) / 1.055, 2.4);
    $b = $b <= 0.03928 ? $b / 12.92 : pow(($b + 0.055) / 1.055, 2.4);

    $luminance = 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    return $luminance > 0.179 ? '#000' : '#fff';
}

/**
 * Build a date-indexed lookup of leave entries for calendar rendering.
 * Returns: [person_idir => [date => [entry, ...]]]
 */
function buildLeaveCalendarData(array $entries): array
{
    $calendar = [];
    foreach ($entries as $entry) {
        $dates = expandDateRange($entry['start_date'], $entry['end_date']);
        foreach ($dates as $i => $date) {
            $portion = 'full';
            if ($i === 0 && $entry['start_portion'] !== 'full') {
                $portion = $entry['start_portion'];
            } elseif ($i === count($dates) - 1 && $entry['end_portion'] !== 'full') {
                $portion = $entry['end_portion'];
            }

            $calendar[$entry['person_idir']][$date][] = [
                'id' => $entry['id'],
                'code' => $entry['leave_code'],
                'name' => $entry['leave_name'],
                'color' => $entry['leave_color'],
                'portion' => $portion,
                'notes' => $entry['notes'] ?? '',
            ];
        }
    }
    return $calendar;
}

/**
 * Get teams that have active people (for filter dropdown).
 */
function getTeamsWithActivePeople(PDO $db): array
{
    $stmt = $db->query(
        "SELECT DISTINCT t.id, t.name FROM teams t"
        . " JOIN _people p ON p.role = t.id"
        . " WHERE p.status = 'Active' AND t.is_branch = 1"
        . " ORDER BY t.sort_order, t.name"
    );
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// ── Weekly Digest ───────────────────────────────────────────────────────

/**
 * Build structured data for the weekly leave digest email.
 *
 * Returns an array with:
 *  - 'days' => array of day data (Mon-Fri) each with date, day_name, holiday, people_away, flex_people
 *  - 'total_away' => count of unique people away across the week
 *  - 'recipients' => array of email addresses for all active branch-team people
 *  - 'week_start' => Y-m-d (Monday)
 *  - 'week_end' => Y-m-d (Friday)
 */
function buildWeeklyDigestData(PDO $db, string $weekStart): array
{
    $monday = new DateTime($weekStart);
    // Ensure it's a Monday
    if ((int) $monday->format('N') !== 1) {
        $monday->modify('next monday');
    }

    $friday = clone $monday;
    $friday->modify('+4 days');

    $startDate = $monday->format('Y-m-d');
    $endDate = $friday->format('Y-m-d');

    // Get all data for the week
    $entries = getTeamLeaveEntries($db, $startDate, $endDate);
    $holidays = getHolidays($db, $startDate, $endDate);
    $people = getCalendarPeople($db);
    $calendarData = buildLeaveCalendarData($entries);

    // Build per-day breakdown (Mon-Fri)
    $days = [];
    $allAwayIdirs = [];

    for ($i = 0; $i < 5; $i++) {
        $dt = clone $monday;
        $dt->modify("+$i days");
        $dateStr = $dt->format('Y-m-d');
        $dayName = $dt->format('l');
        $holidayName = $holidays[$dateStr] ?? null;

        $peopleAway = [];
        $flexPeople = [];

        foreach ($people as $person) {
            $idir = $person['idir'];
            $name = displayName($person);
            $personLeave = $calendarData[$idir][$dateStr] ?? [];

            if ($personLeave) {
                $leave = $personLeave[0];
                $peopleAway[] = [
                    'name' => $name,
                    'code' => $leave['code'],
                    'color' => $leave['color'],
                    'portion' => $leave['portion'],
                ];
                $allAwayIdirs[$idir] = true;
            } elseif (!$holidayName && isFlexDay($dateStr, $person['flex_schedule'] ?? null)) {
                $flexPeople[] = ['name' => $name];
                $allAwayIdirs[$idir] = true;
            }
        }

        $days[] = [
            'date' => $dateStr,
            'day_name' => $dayName,
            'holiday' => $holidayName,
            'people_away' => $peopleAway,
            'flex_people' => $flexPeople,
            'total' => count($peopleAway) + count($flexPeople),
        ];
    }

    // Recipient list: all active branch-team people with email
    $recipients = [];
    foreach ($people as $person) {
        $email = trim($person['email'] ?? '');
        if ($email && str_contains($email, '@')) {
            $recipients[] = $email;
        }
    }

    return [
        'days' => $days,
        'total_away' => count($allAwayIdirs),
        'recipients' => array_unique($recipients),
        'week_start' => $startDate,
        'week_end' => $endDate,
    ];
}

/**
 * Render the digest data into HTML for the email body.
 */
function renderDigestHtml(array $digestData): string
{
    $html = '';
    foreach ($digestData['days'] as $day) {
        $dateFormatted = date('l, M j', strtotime($day['date']));

        if ($day['holiday']) {
            $html .= '<p style="margin:12px 0 4px;font-weight:600;color:#b45309;">'
                . htmlspecialchars($dateFormatted) . ' — ' . htmlspecialchars($day['holiday']) . ' (Stat Holiday)</p>';
            if (empty($day['people_away']) && empty($day['flex_people'])) {
                continue;
            }
        } else {
            $html .= '<p style="margin:12px 0 4px;font-weight:600;">' . htmlspecialchars($dateFormatted) . '</p>';
        }

        if (empty($day['people_away']) && empty($day['flex_people'])) {
            $html .= '<p style="margin:0;color:#6c757d;font-size:0.9em;">Everyone in</p>';
            continue;
        }

        $html .= '<ul style="margin:0;padding-left:20px;">';
        foreach ($day['people_away'] as $pa) {
            $portion = $pa['portion'] !== 'full' ? ' (' . strtoupper($pa['portion']) . ' only)' : '';
            $html .= '<li><span style="display:inline-block;width:10px;height:10px;border-radius:3px;background-color:'
                . htmlspecialchars($pa['color']) . ';margin-right:6px;"></span>'
                . htmlspecialchars($pa['name']) . ' — Out of Office'
                . htmlspecialchars($portion) . '</li>';
        }
        foreach ($day['flex_people'] as $fp) {
            $html .= '<li><span style="display:inline-block;width:10px;height:10px;border-radius:3px;background-color:#6f42c1;margin-right:6px;"></span>'
                . htmlspecialchars($fp['name']) . ' — EDO / Flex Day</li>';
        }
        $html .= '</ul>';
    }

    return $html;
}

/**
 * Render the digest data into plain text for the email body.
 */
function renderDigestText(array $digestData): string
{
    $text = '';
    foreach ($digestData['days'] as $day) {
        $dateFormatted = date('l, M j', strtotime($day['date']));

        if ($day['holiday']) {
            $text .= "\n$dateFormatted — {$day['holiday']} (Stat Holiday)\n";
            if (empty($day['people_away']) && empty($day['flex_people'])) {
                continue;
            }
        } else {
            $text .= "\n$dateFormatted\n";
        }

        if (empty($day['people_away']) && empty($day['flex_people'])) {
            $text .= "  Everyone in\n";
            continue;
        }

        foreach ($day['people_away'] as $pa) {
            $portion = $pa['portion'] !== 'full' ? ' (' . strtoupper($pa['portion']) . ' only)' : '';
            $text .= "  - {$pa['name']} — Out of Office{$portion}\n";
        }
        foreach ($day['flex_people'] as $fp) {
            $text .= "  - {$fp['name']} — EDO / Flex Day\n";
        }
    }

    return $text;
}

// ── Flex Schedule ───────────────────────────────────────────────────────

/**
 * Check if a date is a person's flex day (EDO).
 *
 * flex_schedule format: "{day}-{week}" where:
 *   day = mon|tue|wed|thu|fri
 *   week = odd|even|every  (based on ISO week number parity)
 *
 * Returns true if the date matches the person's flex day.
 */
function isFlexDay(string $date, ?string $flexSchedule): bool
{
    if (!$flexSchedule) {
        return false;
    }

    $parts = explode('-', $flexSchedule, 2);
    if (count($parts) !== 2) {
        return false;
    }

    [$dayCode, $weekType] = $parts;

    $dayMap = ['mon' => 1, 'tue' => 2, 'wed' => 3, 'thu' => 4, 'fri' => 5];
    $targetDow = $dayMap[$dayCode] ?? null;
    if ($targetDow === null) {
        return false;
    }

    $dt = new DateTime($date);
    $actualDow = (int) $dt->format('N');
    if ($actualDow !== $targetDow) {
        return false;
    }

    if ($weekType === 'every') {
        return true;
    }

    $isoWeek = (int) $dt->format('W');
    $isOdd = ($isoWeek % 2) === 1;

    return ($weekType === 'odd' && $isOdd) || ($weekType === 'even' && !$isOdd);
}

/**
 * Get the EDO leave type record (for rendering flex days on the calendar).
 */
function getEdoLeaveType(PDO $db): ?array
{
    $stmt = $db->prepare("SELECT * FROM leave_types WHERE code = 'EDO' LIMIT 1");
    $stmt->execute();
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/**
 * Update a person's flex schedule.
 */
function updateFlexSchedule(PDO $db, string $idir, ?string $flexSchedule): array
{
    $valid = [null, '', 'mon-odd', 'mon-even', 'mon-every',
        'tue-odd', 'tue-even', 'tue-every',
        'wed-odd', 'wed-even', 'wed-every',
        'thu-odd', 'thu-even', 'thu-every',
        'fri-odd', 'fri-even', 'fri-every'];

    if (!in_array($flexSchedule, $valid, true)) {
        return ['message' => 'Invalid flex schedule value.', 'type' => 'danger'];
    }

    $flexSchedule = $flexSchedule ?: null;
    // Target `_people` directly: PDO::rowCount() returns 0 for UPDATEs routed
    // through the `people` compatibility view's INSTEAD OF trigger, which
    // would mis-report "Person not found." (Phase E #83).
    $stmt = $db->prepare("UPDATE _people SET flex_schedule = ? WHERE idir = ?");
    $stmt->execute([$flexSchedule, $idir]);

    if ($stmt->rowCount() === 0) {
        return ['message' => 'Person not found.', 'type' => 'danger'];
    }
    return ['message' => 'Flex schedule updated.', 'type' => 'success'];
}

/**
 * Get all active branch-team people with their flex schedules (for admin).
 */
function getPeopleFlexSchedules(PDO $db): array
{
    $stmt = $db->query(
        "SELECT p.idir, p.name, p.preferred_name, p.last_name, p.role, p.flex_schedule, t.name AS team_name"
        . " FROM _people p"
        . " JOIN teams t ON t.id = p.role AND t.is_branch = 1"
        . " WHERE p.status = 'Active'"
        . " ORDER BY t.sort_order, p.name"
    );
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Compute BC stat holiday dates for a given year.
 * Returns [date => name] array.
 */
function getBCStatHolidayDates(int $year): array
{
    $holidays = [];

    // New Year's Day: Jan 1
    $holidays["$year-01-01"] = "New Year's Day";

    // Family Day: 3rd Monday of February
    $holidays[nthWeekday($year, 2, 1, 3)] = 'Family Day';

    // Good Friday: Friday before Easter Sunday.
    // Use easter_days() with a calendar date instead of easter_date() so the
    // result is deterministic across environments and timezones.
    $easter = new DateTime("$year-03-21");
    $easter->modify('+' . easter_days($year) . ' days');
    $goodFriday = clone $easter;
    $goodFriday->modify('-2 days');
    $holidays[$goodFriday->format('Y-m-d')] = 'Good Friday';

    // Victoria Day: last Monday on or before May 24
    $may24 = new DateTime("$year-05-24");
    while ((int) $may24->format('N') !== 1) {
        $may24->modify('-1 day');
    }
    $holidays[$may24->format('Y-m-d')] = 'Victoria Day';

    // Canada Day: Jul 1
    $holidays["$year-07-01"] = 'Canada Day';

    // BC Day: 1st Monday of August
    $holidays[nthWeekday($year, 8, 1, 1)] = 'BC Day';

    // Labour Day: 1st Monday of September
    $holidays[nthWeekday($year, 9, 1, 1)] = 'Labour Day';

    // National Day for Truth and Reconciliation: Sep 30
    $holidays["$year-09-30"] = 'National Day for Truth and Reconciliation';

    // Thanksgiving: 2nd Monday of October
    $holidays[nthWeekday($year, 10, 1, 2)] = 'Thanksgiving';

    // Remembrance Day: Nov 11
    $holidays["$year-11-11"] = 'Remembrance Day';

    // Christmas: Dec 25
    $holidays["$year-12-25"] = 'Christmas Day';

    // Boxing Day: Dec 26
    $holidays["$year-12-26"] = 'Boxing Day';

    ksort($holidays);
    return $holidays;
}

/**
 * Find the Nth occurrence of a weekday in a given month.
 * $weekday: 1=Monday ... 7=Sunday (ISO 8601)
 */
function nthWeekday(int $year, int $month, int $weekday, int $n): string
{
    $date = new DateTime("$year-" . str_pad((string)$month, 2, '0', STR_PAD_LEFT) . "-01");
    $count = 0;
    while (true) {
        if ((int) $date->format('N') === $weekday) {
            $count++;
            if ($count === $n) {
                return $date->format('Y-m-d');
            }
        }
        $date->modify('+1 day');
    }
}
