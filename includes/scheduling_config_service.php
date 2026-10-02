<?php

/**
 * Course Scheduling Config Service
 *
 * Business logic for the per-course scheduling configuration, the
 * scheduling frequencies lookup, and historical scheduling notes.
 *
 * Each function returns ['message' => string, 'type' => string, ...].
 * Authorization (ownership, isAdmin) is enforced inside the service.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/scheduling_service.php';

// ── course_scheduling_config ────────────────────────────────────────────────

require_once __DIR__ . '/actor.php';

/**
 * Whether the course page's scheduling features apply to this course for this
 * viewer: the feature must be visible to them (schedulingVisibleToCurrentUser()
 * — live, or a super previewing it) and the course must have live sessions.
 * The single rule behind both the Scheduling tab and course.php's guard on
 * scheduling POSTs (#509) — before it, a crafted POST bypassed the hidden tab.
 */
function courseSchedulingAvailable(PDO $db, string $courseId, bool $featureVisible): bool
{
    if (!$featureVisible) {
        return false;
    }
    $stmt = $db->prepare(
        "SELECT dm.slug FROM courses c LEFT JOIN delivery_methods dm ON dm.id = c.delivery_method_id WHERE c.course_id = ?"
    );
    $stmt->execute([$courseId]);
    return in_array($stmt->fetchColumn(), ['classroom', 'webinar', 'blended'], true);
}

/**
 * Fetch the scheduling config row joined with frequency labels.
 * Returns null when no row exists for this course.
 */
function getCourseSchedulingConfig(PDO $db, string $courseId): ?array
{
    $stmt = $db->prepare("
        SELECT csc.*,
               f.slug           AS frequency_slug,
               f.label          AS frequency_label,
               f.recurrence_pattern
        FROM course_scheduling_config csc
        LEFT JOIN scheduling_frequencies f ON f.id = csc.frequency_id
        WHERE csc.course_id = ?
    ");
    $stmt->execute([$courseId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * Fetch people assigned the Scheduler role for a course.
 */
function getCourseSchedulers(PDO $db, string $courseId): array
{
    $stmt = $db->prepare("
        SELECT DISTINCT p.idir, cp.date,
               p.name, p.preferred_name, p.last_name,
               p.title, p.profile_image
        FROM courses_people cp
        JOIN people p ON p.id = cp.person_id
        WHERE cp.course_id = ? AND cp.role = 'Scheduler'
          AND cp.ended_at IS NULL
        ORDER BY p.last_name, p.name
    ");
    $stmt->execute([$courseId]);
    return $stmt->fetchAll();
}

/**
 * Upsert the scheduling config for a course.
 *
 * @param array $input Keys: frequency_id, webinar_platform,
 *                     tech_support, facilitator_signup
 * Permission-free core; the course page goes through updateCourseSchedulingConfig().
 *
 * @return array{status: 'success'|'validation_failed'|'not_found', message: string}
 */
function saveCourseSchedulingConfig(PDO $db, string $courseId, array $input): array
{
    $courseId = trim((string)$courseId);
    if ($courseId === '') {
        return ['status' => 'validation_failed', 'message' => 'Course ID is required.'];
    }
    $courseStmt = $db->prepare("SELECT 1 FROM courses WHERE course_id = ?");
    $courseStmt->execute([$courseId]);
    if ($courseStmt->fetchColumn() === false) {
        return ['status' => 'not_found', 'message' => 'That course no longer exists.'];
    }

    // frequency_id: empty OK, otherwise must exist
    $freqRaw = (string)($input['frequency_id'] ?? '');
    $frequencyId = null;
    if ($freqRaw !== '') {
        $parsed = validateInt($freqRaw, 1);
        if ($parsed === null) {
            return ['status' => 'validation_failed', 'message' => 'Invalid frequency selection.'];
        }
        $stmt = $db->prepare("SELECT id FROM scheduling_frequencies WHERE id = ?");
        $stmt->execute([$parsed]);
        if (!$stmt->fetchColumn()) {
            return ['status' => 'validation_failed', 'message' => 'Selected frequency not found.'];
        }
        $frequencyId = $parsed;
    }

    $webinar = sanitizeText((string)($input['webinar_platform'] ?? ''));
    $tech    = sanitizeText((string)($input['tech_support'] ?? ''));
    $signup  = sanitizeText((string)($input['facilitator_signup'] ?? ''));

    $stmt = $db->prepare("
        INSERT INTO course_scheduling_config
            (course_id, frequency_id, webinar_platform, tech_support, facilitator_signup, updated_at)
        VALUES (?, ?, ?, ?, ?, datetime('now','localtime'))
        ON CONFLICT(course_id) DO UPDATE SET
            frequency_id       = excluded.frequency_id,
            webinar_platform   = excluded.webinar_platform,
            tech_support       = excluded.tech_support,
            facilitator_signup = excluded.facilitator_signup,
            updated_at         = excluded.updated_at
    ");
    $stmt->execute([
        $courseId,
        $frequencyId,
        $webinar !== '' ? $webinar : null,
        $tech !== '' ? $tech : null,
        $signup !== '' ? $signup : null,
    ]);

    return ['status' => 'success', 'message' => 'Scheduling configuration saved.'];
}

/**
 * Page action: save a course's scheduling configuration. Admin only.
 *
 * @param array<string, mixed> $input
 * @return array{status: 'success'|'validation_failed'|'forbidden'|'not_found', message: string}
 */
function updateCourseSchedulingConfig(PDO $db, Actor $actor, string $courseId, array $input): array
{
    if (!$actor->isAdmin()) {
        return ['status' => 'forbidden', 'message' => 'Only admins can change the scheduling configuration.'];
    }
    return saveCourseSchedulingConfig($db, $courseId, $input);
}

// ── scheduling_frequencies ──────────────────────────────────────────────────

/**
 * List scheduling frequencies ordered by display_order then label.
 */
function listSchedulingFrequencies(PDO $db, bool $activeOnly = true): array
{
    $where = $activeOnly ? 'WHERE is_active = 1' : '';
    return $db->query(
        "SELECT * FROM scheduling_frequencies $where ORDER BY display_order, label"
    )->fetchAll();
}

function getSchedulingFrequency(PDO $db, int $id): ?array
{
    $stmt = $db->prepare("SELECT * FROM scheduling_frequencies WHERE id = ?");
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * @return array{message: string, type: string, id?: int}
 */
function createSchedulingFrequency(PDO $db, array $input): array
{
    $errors = requireFields($input, [
        'slug' => 'Slug',
        'label' => 'Label',
        'recurrence_pattern' => 'Recurrence pattern',
    ]);
    if ($errors) {
        return ['message' => implode(' ', $errors), 'type' => 'danger'];
    }

    $pattern = (string)$input['recurrence_pattern'];
    if (!in_array($pattern, ['daily','weekly','biweekly','monthly'], true)) {
        return ['message' => 'Recurrence pattern must be one of: daily, weekly, biweekly, monthly.', 'type' => 'danger'];
    }

    $slug = strtolower(trim((string)$input['slug']));
    $label = sanitizeText((string)$input['label']);
    $desc = sanitizeText((string)($input['description'] ?? ''));

    $dup = $db->prepare("SELECT id FROM scheduling_frequencies WHERE slug = ?");
    $dup->execute([$slug]);
    if ($dup->fetchColumn()) {
        return ['message' => 'Slug already exists.', 'type' => 'danger'];
    }

    $maxOrder = (int)$db->query("SELECT COALESCE(MAX(display_order), 0) FROM scheduling_frequencies")->fetchColumn();

    $stmt = $db->prepare("
        INSERT INTO scheduling_frequencies (slug, label, recurrence_pattern, display_order, description)
        VALUES (?, ?, ?, ?, ?)
    ");
    $stmt->execute([$slug, $label, $pattern, $maxOrder + 10, $desc !== '' ? $desc : null]);

    return [
        'message' => 'Frequency added.',
        'type' => 'success',
        'id' => (int)$db->lastInsertId(),
    ];
}

/**
 * @return array{message: string, type: string}
 */
function updateSchedulingFrequency(PDO $db, int $id, array $input): array
{
    $errors = requireFields($input, [
        'slug' => 'Slug',
        'label' => 'Label',
        'recurrence_pattern' => 'Recurrence pattern',
    ]);
    if ($errors) {
        return ['message' => implode(' ', $errors), 'type' => 'danger'];
    }

    $pattern = (string)$input['recurrence_pattern'];
    if (!in_array($pattern, ['daily','weekly','biweekly','monthly'], true)) {
        return ['message' => 'Recurrence pattern must be one of: daily, weekly, biweekly, monthly.', 'type' => 'danger'];
    }

    $slug = strtolower(trim((string)$input['slug']));
    $label = sanitizeText((string)$input['label']);
    $desc = sanitizeText((string)($input['description'] ?? ''));

    $dup = $db->prepare("SELECT id FROM scheduling_frequencies WHERE slug = ? AND id <> ?");
    $dup->execute([$slug, $id]);
    if ($dup->fetchColumn()) {
        return ['message' => 'Slug already in use by another frequency.', 'type' => 'danger'];
    }

    $stmt = $db->prepare("
        UPDATE scheduling_frequencies
        SET slug = ?, label = ?, recurrence_pattern = ?, description = ?,
            updated_at = datetime('now','localtime')
        WHERE id = ?
    ");
    $stmt->execute([$slug, $label, $pattern, $desc !== '' ? $desc : null, $id]);

    return ['message' => 'Frequency updated.', 'type' => 'success'];
}

/**
 * Swap display_order with the neighbour above (delta=-1) or below (delta=+1).
 *
 * @return array{message: string, type: string}
 */
function reorderSchedulingFrequency(PDO $db, int $id, int $delta): array
{
    if ($delta !== -1 && $delta !== 1) {
        return ['message' => 'Invalid reorder delta.', 'type' => 'danger'];
    }

    $current = getSchedulingFrequency($db, $id);
    if (!$current) {
        return ['message' => 'Frequency not found.', 'type' => 'danger'];
    }

    $op = $delta === -1 ? '<' : '>';
    $dir = $delta === -1 ? 'DESC' : 'ASC';
    $stmt = $db->prepare(
        "SELECT id, display_order FROM scheduling_frequencies
         WHERE display_order $op ? ORDER BY display_order $dir LIMIT 1"
    );
    $stmt->execute([(int)$current['display_order']]);
    $neighbour = $stmt->fetch();
    if (!$neighbour) {
        return ['message' => 'Already at edge.', 'type' => 'warning'];
    }

    $db->beginTransaction();
    try {
        $upd = $db->prepare("UPDATE scheduling_frequencies SET display_order = ?, updated_at = datetime('now','localtime') WHERE id = ?");
        $upd->execute([(int)$neighbour['display_order'], $id]);
        $upd->execute([(int)$current['display_order'], (int)$neighbour['id']]);
        $db->commit();
    } catch (\Throwable $e) {
        $db->rollBack();
        return ['message' => 'Reorder failed: ' . $e->getMessage(), 'type' => 'danger'];
    }

    return ['message' => 'Order updated.', 'type' => 'success'];
}

/**
 * @return array{message: string, type: string}
 */
function toggleSchedulingFrequencyActive(PDO $db, int $id): array
{
    $stmt = $db->prepare(
        "UPDATE scheduling_frequencies
         SET is_active = CASE WHEN is_active = 1 THEN 0 ELSE 1 END,
             updated_at = datetime('now','localtime')
         WHERE id = ?"
    );
    $stmt->execute([$id]);
    return ['message' => 'Frequency toggled.', 'type' => 'success'];
}

// ── One-click series creation (tier 2/3 auto-scheduling) ──────────────────

/**
 * Pick a series start date on or after $termStartDate.
 *
 * If $preferredWeekday is null (default), returns the first Mon-Fri on or
 * after the term start. If $preferredWeekday is 1..5 (Mon..Fri), returns
 * the first occurrence of that specific weekday on or after the term start.
 */
function pickDefaultSeriesStartDate(string $termStartDate, ?int $preferredWeekday = null): string
{
    $ts = strtotime($termStartDate);
    if ($ts === false) {
        return $termStartDate;
    }

    if ($preferredWeekday !== null && $preferredWeekday >= 1 && $preferredWeekday <= 5) {
        while ((int)date('N', $ts) !== $preferredWeekday) {
            $ts = strtotime('+1 day', $ts);
            if ($ts === false) {
                return $termStartDate;
            }
        }
        return date('Y-m-d', $ts);
    }

    while (in_array((int)date('N', $ts), [6, 7], true)) {
        $ts = strtotime('+1 day', $ts);
    }
    return date('Y-m-d', $ts);
}

/**
 * Is the given Y-m-d date a BC stat holiday in holiday_calendar?
 */
function isHolidayDate(PDO $db, string $date): bool
{
    $stmt = $db->prepare("SELECT 1 FROM holiday_calendar WHERE date = ? AND active = 1 LIMIT 1");
    $stmt->execute([$date]);
    return (bool)$stmt->fetchColumn();
}

/**
 * Given a candidate date, return the nearest Mon-Fri that is not a holiday,
 * within ±$maxOffset calendar days. Returns the input date unchanged if it's
 * already a valid business day. Returns null if no valid day found in range.
 *
 * Search order is forward first: the date itself, then +1..+max, then -1..-max.
 * Forward-first means a class slipping off a Monday holiday reads as a delay
 * to Tuesday rather than backdating to the previous Friday, which matches how
 * users think about bumping off a holiday.
 */
function findNearestBusinessDay(PDO $db, string $date, int $maxOffset = 3): ?string
{
    $base = strtotime($date);
    if ($base === false) {
        return null;
    }

    $isValid = function (int $ts) use ($db): bool {
        $dow = (int)date('N', $ts);
        if ($dow >= 6) {
            return false;
        }
        return !isHolidayDate($db, date('Y-m-d', $ts));
    };

    if ($isValid($base)) {
        return date('Y-m-d', $base);
    }

    for ($offset = 1; $offset <= $maxOffset; $offset++) {
        $fwd = strtotime("+$offset day", $base);
        if ($fwd !== false && $isValid($fwd)) {
            return date('Y-m-d', $fwd);
        }
    }
    for ($offset = 1; $offset <= $maxOffset; $offset++) {
        $back = strtotime("-$offset day", $base);
        if ($back !== false && $isValid($back)) {
            return date('Y-m-d', $back);
        }
    }

    return null;
}

// findAvailableSlot() lives in scheduling_service.php (already required at the
// top of this file) because it's used by both this service and the core
// scheduling class CRUD — it's a property of scheduling_classes, not config.

/**
 * Page action: one-click tentative series for this course in a term. Admin
 * only. Wraps the createCourseSeriesInTerm() engine, translating its result
 * into an outcome status; a partial or empty placement is 'incomplete'.
 *
 * @return array{status: 'success'|'incomplete'|'validation_failed'|'forbidden'|'not_found', message: string}
 */
function scheduleCourseSeries(PDO $db, Actor $actor, string $courseId, string $termId, string $preferredWeekday): array
{
    if (!$actor->isAdmin()) {
        return ['status' => 'forbidden', 'message' => 'Only admins can schedule a class series.'];
    }
    $term = validateInt($termId, 1);
    if ($term === null) {
        return ['status' => 'validation_failed', 'message' => 'Choose a term to schedule into.'];
    }
    // 1..5 = Mon..Fri; anything else means "first weekday of the term".
    $weekday = validateInt($preferredWeekday, 1, 5);

    $result = createCourseSeriesInTerm($db, $courseId, $term, $actor->idir, $weekday);
    $status = match (true) {
        in_array($result['error_code'] ?? '', ['no_term', 'no_course'], true) => 'not_found',
        $result['type'] === 'success' => 'success',
        $result['type'] === 'warning' => 'incomplete',
        default => 'validation_failed',
    };
    return ['status' => $status, 'message' => (string)$result['message']];
}

/**
 * One-click create a tentative class series for a course in an open/draft term.
 *
 * Drives defaults from the course's scheduling config (frequency) and course
 * row (times, enrollment, delivery method, platform). Applies smart placement:
 *   - dates landing on BC stat holidays (holiday_calendar) are bumped to the
 *     nearest business day within ±3 days (ties break forward)
 *   - time-slot conflicts are avoided by picking the first free slot 1..5 on
 *     the target day; the preferred slot (1) is used when available
 *   - dates with no resolvable placement are skipped and reported
 *
 * Auto-assigns facilitators from the course team to every placed class.
 * All inserts run inside one transaction sharing a single series_id.
 *
 * @param int|null $preferredWeekday Optional 1..5 (Mon..Fri). If set, the
 *        series starts on the first occurrence of that weekday on/after the
 *        term start. If null, starts on the first Mon-Fri of the term.
 *
 * @return array{
 *     message: string, type: string, count?: int, ids?: int[],
 *     placed?: int, bumped?: int, skipped?: int, error_code?: string
 * }
 */
function createCourseSeriesInTerm(
    PDO $db,
    string $courseId,
    int $termId,
    string $userId,
    ?int $preferredWeekday = null
): array {
    $term = getSchedulingTerm($db, $termId);
    if (!$term) {
        return ['message' => 'Term not found.', 'type' => 'danger', 'error_code' => 'no_term'];
    }
    if (!in_array($term['status'], ['draft', 'open'], true)) {
        return [
            'message' => 'Term is not open for editing.',
            'type' => 'danger',
            'error_code' => 'term_locked',
        ];
    }

    $config = getCourseSchedulingConfig($db, $courseId);
    if (!$config || empty($config['recurrence_pattern'])) {
        return [
            'message' => 'Course has no frequency set in its scheduling config.',
            'type' => 'danger',
            'error_code' => 'no_frequency',
        ];
    }
    $pattern = (string)$config['recurrence_pattern'];

    $courseStmt = $db->prepare(
        "SELECT c.course_id, c.class_days, c.start_time, c.end_time, c.min_enroll, c.max_enroll,
                dm.name AS delivery_method_name, p.name AS platform_name
         FROM courses c
         LEFT JOIN delivery_methods dm ON c.delivery_method_id = dm.id
         LEFT JOIN platforms p ON c.platform = p.id
         WHERE c.course_id = ?"
    );
    $courseStmt->execute([$courseId]);
    $course = $courseStmt->fetch();
    if (!$course) {
        return ['message' => 'Course not found.', 'type' => 'danger', 'error_code' => 'no_course'];
    }

    $startDate = pickDefaultSeriesStartDate((string)$term['start_date'], $preferredWeekday);
    if ($startDate > $term['end_date']) {
        return [
            'message' => 'Term has no weekdays available for scheduling.',
            'type' => 'danger',
            'error_code' => 'no_weekdays',
        ];
    }

    // Candidate dates from the recurrence pattern (weekdays only; already
    // skips weekends). We then do our own holiday / slot resolution per date.
    $candidates = generateRecurrenceDates($startDate, $pattern, (string)$term['end_date']);
    if (empty($candidates)) {
        return [
            'message' => 'No valid dates in term range.',
            'type' => 'warning',
            'error_code' => 'no_dates',
        ];
    }

    $baseData = [
        'course_id' => $courseId,
        'start_time' => $course['start_time'] ?: '09:00',
        'end_time' => $course['end_time'] ?: '12:00',
        'delivery_method' => $course['delivery_method_name'] ?? '',
        'dedicated' => 'ELM',
        'venue_city' => '',
        'webinar_link' => '',
        'platform' => $course['platform_name'] ?? ($config['webinar_platform'] ?? ''),
        'min_enroll' => $course['min_enroll'] ?? null,
        'max_enroll' => $course['max_enroll'] ?? null,
        'notes' => '',
    ];

    $seriesId = 'SER-' . date('YmdHis') . '-' . bin2hex(random_bytes(4));
    $preferredSlot = 1;
    $durationDays = schedulingDurationDays((string)($course['class_days'] ?? ''));
    $placedIds = [];
    $bumpedNotes = [];
    $skippedNotes = [];

    $db->beginTransaction();
    try {
        foreach ($candidates as $origDate) {
            $targetDate = $origDate;
            $isBumped = false;
            if (isHolidayDate($db, $origDate)) {
                $alt = findNearestBusinessDay($db, $origDate, 3);
                if ($alt === null || $alt < $term['start_date'] || $alt > $term['end_date']) {
                    $skippedNotes[] = "$origDate (holiday, no adjacent weekday)";
                    continue;
                }
                $targetDate = $alt;
                $isBumped = ($alt !== $origDate);
            }

            $slot = findAvailableSlot($db, $termId, $targetDate, $preferredSlot, $durationDays);
            if ($slot === null) {
                // Original day full; try to bump off the full day to a nearby
                // weekday even though it wasn't a holiday.
                $alt = findNearestBusinessDay($db, $targetDate, 3);
                if ($alt !== null && $alt !== $targetDate
                    && $alt >= $term['start_date'] && $alt <= $term['end_date']
                ) {
                    $slot = findAvailableSlot($db, $termId, $alt, $preferredSlot, $durationDays);
                    if ($slot !== null) {
                        $targetDate = $alt;
                        $isBumped = true;
                    }
                }
            }

            if ($slot === null) {
                $skippedNotes[] = "$origDate (no available slot within ±3 days)";
                continue;
            }

            $classData = array_merge($baseData, [
                'start_date' => $targetDate,
                'time_slot' => $slot,
                'series_id' => $seriesId,
            ]);
            $insert = addSchedulingClass($db, $termId, $classData, $userId);
            if ($insert['type'] !== 'success') {
                $db->rollBack();
                return [
                    'message' => "Insert failed on $targetDate: " . $insert['message'],
                    'type' => 'danger',
                ];
            }
            $placedIds[] = (int)$insert['id'];
            if ($isBumped) {
                $bumpedNotes[] = "$origDate → $targetDate";
            }
        }
        $db->commit();
    } catch (\Throwable $e) {
        $db->rollBack();
        return ['message' => 'Error creating series: ' . $e->getMessage(), 'type' => 'danger'];
    }

    // Auto-assign facilitators from the course team to every placed class.
    if ($placedIds) {
        $facStmt = $db->prepare(
            "SELECT DISTINCT p.idir FROM courses_people cp
             JOIN people p ON p.id = cp.person_id
             WHERE cp.course_id = ? AND cp.role = 'Facilitator'
               AND cp.ended_at IS NULL"
        );
        $facStmt->execute([$courseId]);
        $facilitatorIdirs = $facStmt->fetchAll(PDO::FETCH_COLUMN);
        foreach ($facilitatorIdirs as $facIdir) {
            foreach ($placedIds as $classId) {
                assignFacilitator($db, (int)$classId, (string)$facIdir, 'facilitator', $userId);
            }
        }
    }

    $count = count($placedIds);
    if ($count === 0) {
        return [
            'message' => 'No classes could be placed in this term. Skipped: ' . implode('; ', $skippedNotes),
            'type' => 'warning',
            'count' => 0,
            'ids' => [],
            'placed' => 0,
            'bumped' => 0,
            'skipped' => count($skippedNotes),
        ];
    }

    $patternLabel = match ($pattern) {
        'daily' => 'daily (weekdays)',
        'weekly' => 'weekly',
        'biweekly' => 'bi-weekly',
        'monthly' => 'monthly',
        default => $pattern,
    };
    $parts = ["$count $patternLabel " . ($count === 1 ? 'class' : 'classes') . " created"];
    if ($bumpedNotes) {
        $parts[] = count($bumpedNotes) . ' bumped (' . implode('; ', $bumpedNotes) . ')';
    }
    if ($skippedNotes) {
        $parts[] = count($skippedNotes) . ' skipped (' . implode('; ', $skippedNotes) . ')';
    }

    return [
        'message' => implode('. ', $parts) . '.',
        'type' => 'success',
        'count' => $count,
        'ids' => $placedIds,
        'placed' => $count - count($bumpedNotes),
        'bumped' => count($bumpedNotes),
        'skipped' => count($skippedNotes),
    ];
}

// ── course_scheduling_notes ─────────────────────────────────────────────────

function listCourseSchedulingNotes(PDO $db, string $courseId): array
{
    $stmt = $db->prepare("
        SELECT n.*, p.name AS author_name, p.preferred_name AS author_preferred_name,
               p.last_name AS author_last_name, p.profile_image AS author_profile_image
        FROM course_scheduling_notes n
        LEFT JOIN people p ON p.id = n.created_by_id
        WHERE n.course_id = ?
        ORDER BY n.created_at DESC, n.id DESC
    ");
    $stmt->execute([$courseId]);
    return $stmt->fetchAll();
}

/**
 * Scheduling notes mirror course notes (#509): explicit Actor, outcome
 * status, and edit/delete scoped to the course in the URL — a note id from
 * another course is not_found, even for an admin.
 *
 * @return array{status: 'success'|'validation_failed'|'not_found', message: string}
 */
function addCourseSchedulingNote(PDO $db, Actor $actor, string $courseId, string $text): array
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
    $stmt = $db->prepare(
        "INSERT INTO course_scheduling_notes (course_id, note, created_by_id) VALUES (?, ?, ?)"
    );
    $stmt->execute([$courseId, $text, $actor->personId]);
    return ['status' => 'success', 'message' => 'Scheduling note added.'];
}

/**
 * @return array{status: 'success'|'validation_failed'|'forbidden'|'not_found', message: string}
 */
function editCourseSchedulingNote(PDO $db, Actor $actor, string $courseId, int $noteId, string $text): array
{
    $denied = courseSchedulingNoteAccessDenial($db, $actor, $courseId, $noteId);
    if ($denied !== null) {
        return $denied;
    }
    $text = sanitizeText($text);
    if ($text === '') {
        return ['status' => 'validation_failed', 'message' => 'A note cannot be empty. Delete it instead.'];
    }
    $upd = $db->prepare(
        "UPDATE course_scheduling_notes SET note = ?, updated_at = datetime('now','localtime') WHERE id = ?"
    );
    $upd->execute([$text, $noteId]);
    return ['status' => 'success', 'message' => 'Scheduling note updated.'];
}

/**
 * @return array{status: 'success'|'forbidden'|'not_found', message: string}
 */
function deleteCourseSchedulingNote(PDO $db, Actor $actor, string $courseId, int $noteId): array
{
    $denied = courseSchedulingNoteAccessDenial($db, $actor, $courseId, $noteId);
    if ($denied !== null) {
        return $denied;
    }
    $db->prepare("DELETE FROM course_scheduling_notes WHERE id = ?")->execute([$noteId]);
    return ['status' => 'success', 'message' => 'Scheduling note deleted.'];
}

/**
 * Null when $actor may change the note; otherwise the failure to return.
 *
 * @return array{status: 'forbidden'|'not_found', message: string}|null
 */
function courseSchedulingNoteAccessDenial(PDO $db, Actor $actor, string $courseId, int $noteId): ?array
{
    $stmt = $db->prepare("SELECT created_by_id FROM course_scheduling_notes WHERE id = ? AND course_id = ?");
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
