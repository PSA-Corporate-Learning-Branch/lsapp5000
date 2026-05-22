<?php

/**
 * iCalendar Feed for Classes
 *
 * Generates RFC 5545 iCalendar feeds that can be subscribed to from
 * Outlook, Google Calendar, Apple Calendar, etc.
 *
 * Endpoints:
 *   classes-ical.php                — all upcoming classes (firehose)
 *   classes-ical.php?course_id=88   — classes for a specific course
 *   classes-ical.php?team=Operations — classes for courses with team members in a team
 *
 * The feed is public (no auth required) so calendar apps can poll it.
 * No sensitive data is exposed — just course names, dates, and venues.
 */

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/db_connection.php';

$courseId = $_GET['course_id'] ?? '';
$teamId = $_GET['team'] ?? '';

// Build query
$conditions = ["cl.start_date IS NOT NULL"];
$params = [];
$calName = 'Corporate Learning Classes';

if ($courseId) {
    $conditions[] = "cl.course_id = :course_id";
    $params[':course_id'] = $courseId;
    // Get course name for calendar title
    $nameStmt = $db->prepare("SELECT course_name FROM courses WHERE course_id = ?");
    $nameStmt->execute([$courseId]);
    $courseName = $nameStmt->fetchColumn();
    if ($courseName) {
        $calName = $courseName . ' — Classes';
    }
} elseif ($teamId) {
    $conditions[] = "cl.course_id IN (SELECT DISTINCT cp.CourseID FROM courses_people cp JOIN people p ON p.id = cp.person_id WHERE p.Role = :team_id AND p.Status = 'Active' AND cp.ended_at IS NULL)";
    $params[':team_id'] = $teamId;
    $teamStmt = $db->prepare("SELECT name FROM teams WHERE id = ?");
    $teamStmt->execute([$teamId]);
    $teamName = $teamStmt->fetchColumn();
    if ($teamName) {
        $calName = $teamName . ' — Classes';
    }
}

// Only include classes with Active or Pending status, from the last 30 days onward
$conditions[] = "cl.status IN ('Active', 'Pending', 'Requested')";
$conditions[] = "cl.start_date >= date('now', '-30 days')";

$whereClause = 'WHERE ' . implode(' AND ', $conditions);

$stmt = $db->prepare("
    SELECT cl.class_id, cl.item_code, cl.start_date, cl.end_date, cl.status,
           cl.delivery_method, cl.enrolled, cl.max_enroll,
           c.course_id, c.course_name, c.course_description,
           v.venue_name, v.address, v.city, v.state_province
    FROM _classes cl
    JOIN courses c ON cl.course_id = c.course_id
    LEFT JOIN venues v ON cl.venue_id = v.venue_id
    $whereClause
    ORDER BY cl.start_date ASC
");
$stmt->execute($params);
$classes = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Generate iCalendar output
$appUrl = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http')
    . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost')
    . APP_BASE_PATH;

header('Content-Type: text/calendar; charset=utf-8');
header('Cache-Control: public, max-age=900'); // 15 min cache for calendar apps

echo "BEGIN:VCALENDAR\r\n";
echo "VERSION:2.0\r\n";
echo "PRODID:-//Corporate Learning Branch//LSApp//EN\r\n";
echo "CALSCALE:GREGORIAN\r\n";
echo "METHOD:PUBLISH\r\n";
echo "X-WR-CALNAME:" . icalEscape($calName) . "\r\n";
echo "X-WR-TIMEZONE:America/Vancouver\r\n";

foreach ($classes as $cls) {
    $start = $cls['start_date'];
    $end = $cls['end_date'] ?: $cls['start_date'];

    // Format dates — if time component exists use DATETIME, otherwise use DATE (all-day)
    $hasTime = strlen($start) > 10;
    if ($hasTime) {
        $dtStart = gmdate('Ymd\THis\Z', strtotime($start));
        $dtEnd = gmdate('Ymd\THis\Z', strtotime($end));
    } else {
        // All-day event: end date needs to be the next day per RFC 5545
        $dtStart = date('Ymd', strtotime($start));
        $dtEnd = date('Ymd', strtotime($end . ' +1 day'));
    }

    // Build location
    $location = '';
    if ($cls['delivery_method'] && stripos($cls['delivery_method'], 'webinar') !== false) {
        $location = 'Online (Webinar)';
    } elseif ($cls['venue_name']) {
        $parts = array_filter([$cls['venue_name'], $cls['address'], $cls['city'], $cls['state_province']]);
        $location = implode(', ', $parts);
    }

    // Build description
    $descParts = [];
    if ($cls['course_name']) {
        $descParts[] = $cls['course_name'];
    }
    if ($cls['delivery_method']) {
        $descParts[] = 'Delivery: ' . $cls['delivery_method'];
    }
    if ($cls['enrolled'] !== null) {
        $enrolled = $cls['enrolled'] . ($cls['max_enroll'] ? '/' . $cls['max_enroll'] : '');
        $descParts[] = 'Enrolled: ' . $enrolled;
    }
    if ($cls['item_code']) {
        $descParts[] = 'Item Code: ' . $cls['item_code'];
    }
    $descParts[] = $appUrl . '/class.php?id=' . urlencode($cls['class_id']);
    $description = implode('\n', $descParts);

    // Unique ID per class
    $uid = $cls['class_id'] . '@lsapp.corporate-learning.gov.bc.ca';

    echo "BEGIN:VEVENT\r\n";
    echo "UID:" . icalEscape($uid) . "\r\n";
    echo "DTSTAMP:" . gmdate('Ymd\THis\Z') . "\r\n";
    if ($hasTime) {
        echo "DTSTART:" . $dtStart . "\r\n";
        echo "DTEND:" . $dtEnd . "\r\n";
    } else {
        echo "DTSTART;VALUE=DATE:" . $dtStart . "\r\n";
        echo "DTEND;VALUE=DATE:" . $dtEnd . "\r\n";
    }
    echo "SUMMARY:" . icalEscape($cls['course_name'] ?: 'Class ' . $cls['class_id']) . "\r\n";
    if ($description) {
        echo "DESCRIPTION:" . icalEscape($description) . "\r\n";
    }
    if ($location) {
        echo "LOCATION:" . icalEscape($location) . "\r\n";
    }
    echo "URL:" . $appUrl . '/class.php?id=' . urlencode($cls['class_id']) . "\r\n";
    echo "STATUS:" . icalStatus($cls['status']) . "\r\n";
    echo "END:VEVENT\r\n";
}

echo "END:VCALENDAR\r\n";

/**
 * Escape text for iCalendar format (RFC 5545).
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
 * Map class status to iCalendar VEVENT STATUS.
 */
function icalStatus(string $status): string
{
    return match ($status) {
        'Active', 'Closed' => 'CONFIRMED',
        'Cancelled', 'Inactive' => 'CANCELLED',
        default => 'TENTATIVE',
    };
}
