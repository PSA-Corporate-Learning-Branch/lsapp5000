<?php

/**
 * iCalendar (RFC 5545) feed generation for classes.
 *
 * Single source of truth for the class calendar feed, shared by the public,
 * token-gated endpoint (ical/feed.php). Content is intentionally MINIMAL:
 * course name, dates, and venue/city only — never enrolment counts, item
 * codes, street addresses, webinar join links, or attendee names. Keep it
 * that way: the feed is fetched anonymously once a valid token is presented.
 */

require_once __DIR__ . '/config.php';

/**
 * Build an RFC 5545 iCalendar document for a feed scope.
 *
 * @param PDO    $db
 * @param string $scope       'firehose' | 'course:<id>' | 'team:<id>'
 * @param string $linkBaseUrl Absolute base URL for in-event links back to the
 *                            app (e.g. the intranet app URL). Empty omits host.
 * @return string The full VCALENDAR document (CRLF line endings).
 */
function buildClassesIcal(PDO $db, string $scope = 'firehose', string $linkBaseUrl = ''): string
{
    $conditions = ['cl.start_date IS NOT NULL'];
    $params = [];
    $calName = 'Corporate Learning Classes';

    if (preg_match('/^course:([A-Za-z0-9_-]+)$/', $scope, $m) === 1) {
        $conditions[] = 'cl.course_id = :course_id';
        $params[':course_id'] = $m[1];
        $stmt = $db->prepare("SELECT course_name FROM courses WHERE course_id = ?");
        $stmt->execute([$m[1]]);
        $courseName = $stmt->fetchColumn();
        if ($courseName) {
            $calName = $courseName . ' — Classes';
        }
    } elseif (preg_match('/^team:([A-Za-z0-9_-]+)$/', $scope, $m) === 1) {
        $conditions[] = "cl.course_id IN (SELECT DISTINCT cp.course_id FROM courses_people cp JOIN people p ON p.id = cp.person_id WHERE p.role = :team_id AND p.status = 'Active' AND cp.ended_at IS NULL)";
        $params[':team_id'] = $m[1];
        $stmt = $db->prepare("SELECT name FROM teams WHERE id = ?");
        $stmt->execute([$m[1]]);
        $teamName = $stmt->fetchColumn();
        if ($teamName) {
            $calName = $teamName . ' — Classes';
        }
    }

    // Only Active classes, from the last 30 days onward.
    $conditions[] = "cl.status = 'Active'";
    $conditions[] = "cl.start_date >= date('now', '-30 days')";

    $whereClause = 'WHERE ' . implode(' AND ', $conditions);

    $stmt = $db->prepare("
        SELECT cl.class_id, cl.start_date, cl.end_date, cl.start_time, cl.end_time,
               cl.status, cl.delivery_method,
               c.course_id, c.course_name,
               v.venue_name, v.city
        FROM classes cl
        JOIN courses c ON cl.course_id = c.course_id
        LEFT JOIN venues v ON cl.venue_id = v.venue_id
        $whereClause
        ORDER BY cl.start_date ASC
    ");
    $stmt->execute($params);
    $classes = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $linkBaseUrl = rtrim($linkBaseUrl, '/');
    // Parse stored times as Vancouver-local and emit UTC, so the output does
    // not depend on the server's timezone.
    $tzLocal = new DateTimeZone('America/Vancouver');
    $tzUtc = new DateTimeZone('UTC');

    $out = "BEGIN:VCALENDAR\r\n"
        . "VERSION:2.0\r\n"
        . "PRODID:-//Corporate Learning Branch//LSApp//EN\r\n"
        . "CALSCALE:GREGORIAN\r\n"
        . "METHOD:PUBLISH\r\n"
        . 'X-WR-CALNAME:' . icalEscape($calName) . "\r\n"
        . "X-WR-TIMEZONE:America/Vancouver\r\n";

    foreach ($classes as $cls) {
        $classId = (string)$cls['class_id'];
        $startDateRaw = (string)$cls['start_date'];
        $endDateRaw = (string)($cls['end_date'] ?: $cls['start_date']);
        $startDate = substr($startDateRaw, 0, 10);
        $endDate = substr($endDateRaw, 0, 10);

        // Resolve wall-clock times from the dedicated columns (normalizing the
        // messy legacy formats), falling back to a time embedded in the *_date
        // string (legacy rows / fixtures). A class is "timed" only when both
        // ends resolve and the end is after the start; otherwise it stays an
        // all-day event (missing time, junk, or a reversed/invalid pair).
        $startTime = parseClassTime((string)($cls['start_time'] ?? ''))
            ?? (strlen($startDateRaw) > 10 ? parseClassTime(substr($startDateRaw, 11)) : null);
        $endTime = parseClassTime((string)($cls['end_time'] ?? ''))
            ?? (strlen($endDateRaw) > 10 ? parseClassTime(substr($endDateRaw, 11)) : null);
        $timed = $startTime !== null && $endTime !== null && $endTime > $startTime;

        $location = '';
        if ($cls['delivery_method'] && stripos((string)$cls['delivery_method'], 'webinar') !== false) {
            $location = 'Online (Webinar)';
        } elseif ($cls['venue_name']) {
            $location = implode(', ', array_filter([$cls['venue_name'], $cls['city']]));
        }

        $classUrl = $linkBaseUrl . '/class.php?id=' . rawurlencode($classId);

        // Escape each description part, then join with the serialized newline
        // (a literal "\n"). Parts are NOT re-escaped, so the separator stays a
        // real line break rather than a literal backslash-n.
        $descParts = [];
        if ($cls['course_name']) {
            $descParts[] = icalEscape((string)$cls['course_name']);
        }
        if ($cls['delivery_method']) {
            $descParts[] = icalEscape('Delivery: ' . $cls['delivery_method']);
        }
        $descParts[] = icalEscape($classUrl);
        $description = implode('\n', $descParts);

        $summary = (string)($cls['course_name'] ?: 'Class ' . $classId);
        $status = (string)$cls['status'];
        $uidHost = '@lsapp.corporate-learning.gov.bc.ca';

        if ($timed) {
            // One timed VEVENT per calendar day in [startDate, endDate]. The
            // single stored start/end pair applies to each day — the only
            // per-day data we have. Single-day classes keep the bare class UID;
            // multi-day days are suffixed so each event is unique and stable.
            $cursor = new DateTime($startDate, $tzLocal);
            $lastDay = new DateTime($endDate, $tzLocal);
            $multiDay = $startDate !== $endDate;
            while ($cursor <= $lastDay) {
                $day = $cursor->format('Y-m-d');
                $dtStart = (new DateTime($day . ' ' . $startTime, $tzLocal))->setTimezone($tzUtc)->format('Ymd\THis\Z');
                $dtEnd = (new DateTime($day . ' ' . $endTime, $tzLocal))->setTimezone($tzUtc)->format('Ymd\THis\Z');
                $uid = $classId . ($multiDay ? '-' . $cursor->format('Ymd') : '') . $uidHost;
                $out .= icalVevent($uid, $dtStart, $dtEnd, false, $summary, $description, $location, $classUrl, $status);
                $cursor->modify('+1 day');
            }
        } else {
            // All-day, spanning the date range (end date exclusive per RFC 5545).
            $dtStart = (new DateTime($startDate, $tzLocal))->format('Ymd');
            $dtEnd = (new DateTime($endDate . ' +1 day', $tzLocal))->format('Ymd');
            $out .= icalVevent($classId . $uidHost, $dtStart, $dtEnd, true, $summary, $description, $location, $classUrl, $status);
        }
    }

    $out .= "END:VCALENDAR\r\n";

    return $out;
}

/**
 * Escape a single text value for iCalendar (RFC 5545).
 *
 * Call once per atomic value. Do NOT call on an already-escaped, newline-joined
 * string, or the serialized line breaks would be double-escaped.
 */
function icalEscape(string $text): string
{
    $text = str_replace('\\', '\\\\', $text);
    $text = str_replace("\n", '\\n', $text);
    $text = str_replace("\r", '', $text);
    $text = str_replace(',', '\\,', $text);
    $text = str_replace(';', '\\;', $text);
    return $text;
}

/**
 * Map a class status to an iCalendar VEVENT STATUS.
 */
function icalStatus(string $status): string
{
    return match ($status) {
        'Active', 'Closed' => 'CONFIRMED',
        'Cancelled', 'Inactive' => 'CANCELLED',
        default => 'TENTATIVE',
    };
}

/**
 * Render a single VEVENT block. Centralizes the line set so the timed path,
 * the all-day path, and per-day expansion of multi-day classes stay identical
 * apart from the DTSTART/DTEND value type.
 *
 * $uid/$summary/$location/$url are raw and escaped here; pass '' for $location
 * to omit it. $description is pre-built (already escaped and newline-joined) —
 * pass '' to omit. $status is a raw class status, mapped via icalStatus().
 */
function icalVevent(
    string $uid,
    string $dtStart,
    string $dtEnd,
    bool $allDay,
    string $summary,
    string $description,
    string $location,
    string $url,
    string $status
): string {
    $out = "BEGIN:VEVENT\r\n";
    $out .= 'UID:' . icalEscape($uid) . "\r\n";
    $out .= 'DTSTAMP:' . gmdate('Ymd\THis\Z') . "\r\n";
    if ($allDay) {
        $out .= 'DTSTART;VALUE=DATE:' . $dtStart . "\r\n";
        $out .= 'DTEND;VALUE=DATE:' . $dtEnd . "\r\n";
    } else {
        $out .= 'DTSTART:' . $dtStart . "\r\n";
        $out .= 'DTEND:' . $dtEnd . "\r\n";
    }
    $out .= 'SUMMARY:' . icalEscape($summary) . "\r\n";
    if ($description !== '') {
        $out .= 'DESCRIPTION:' . $description . "\r\n";
    }
    if ($location !== '') {
        $out .= 'LOCATION:' . icalEscape($location) . "\r\n";
    }
    $out .= 'URL:' . icalEscape($url) . "\r\n";
    $out .= 'STATUS:' . icalStatus($status) . "\r\n";
    $out .= "END:VEVENT\r\n";
    return $out;
}
