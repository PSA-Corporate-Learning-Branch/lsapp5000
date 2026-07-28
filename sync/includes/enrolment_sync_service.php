<?php

declare(strict_types=1);

/**
 * ELM Enrolment Sync — service helpers (#318).
 *
 * The enrolment sync itself is a thin procedural CLI
 * (sync/elm-enrolment-sync.php); side-effectful helpers it needs live here
 * so they are unit-testable, mirroring course_sync_service.php.
 */

/**
 * Queue the enrolment-sync heartbeat: a run summary sent on EVERY run to the
 * Telemetry Monitoring function group via the `enrolment.sync.run_completed`
 * template — its absence is the signal that the enrolment sync stopped
 * running. The export file's own timestamp is included because a stale ELM
 * export is a warning sign even when the sync itself runs fine.
 *
 * Dormant until wired by tools/migrate_enrolment_sync_heartbeat.php.
 * Notification plumbing must never fail the sync: throwables are logged and
 * swallowed.
 *
 * @return array{heartbeat:int} queued email count
 */
function notifyEnrolmentSyncRun(PDO $db, int $classesParsed, int $classesUpdated, ?string $exportModifiedAt, string $now): array
{
    $queued = ['heartbeat' => 0];
    try {
        if (!function_exists('triggerEmailEvent')) {
            // Isolated scope: email_service pulls in db_connection.php, whose
            // top-level `$db = new PDO(...)` would otherwise CLOBBER this
            // function's $db parameter (includes execute in the caller's scope).
            (static function (): void {
                require_once __DIR__ . '/../../includes/email_service.php';
            })();
        }
        $base = (function_exists('appOrigin') ? appOrigin() : '')
            . (defined('APP_BASE_PATH') ? APP_BASE_PATH : '');

        $results = triggerEmailEvent('enrolment.sync.run_completed', [
            'run_date'           => substr($now, 0, 10),
            'sync_time'          => $now,
            'classes_parsed'     => number_format($classesParsed),
            'classes_updated'    => number_format($classesUpdated),
            'export_modified_at' => $exportModifiedAt ?? 'unknown',
            'history_url'        => $base . '/sync/?tab=enrolment',
        ], [], $db);
        foreach ($results as $result) {
            $queued['heartbeat'] += (int) ($result['queued'] ?? 0);
        }
    } catch (Throwable $e) {
        if (function_exists('app_log')) {
            app_log('warning', 'Enrolment sync heartbeat failed', ['error' => $e->getMessage()]);
        }
    }
    return $queued;
}

/**
 * Collapse raw GBC_CURRENT_COURSE_INFO rows (one per enrollment status) into
 * one record per offering (item code), capturing every descriptive field and
 * ALL enrollment-status buckets (#375). Unlike the old parse — which kept only
 * five buckets and threw the rest away — nothing is discarded here; filtering
 * is a downstream (read-side) concern.
 *
 * Column layout of the ELM export (0-indexed):
 *   0 Course Name  1 Class  2 Start Date  3 End Date  4 Type  5 Facility
 *   6 Class Status 7 Min Enroll 8 Max Enroll 9 Enrollment Status
 *   10 Reserved Seats 11 No. Learners 12 Enroll Date 13 Drop Date
 *   14 Reminder Date 15 Last Wtlst Date 16 City
 *
 * @param array<int, array<int, string>> $rows  raw CSV data rows (no header)
 * @return array<string, array<string, mixed>>  offerings keyed by item code, in feed order
 */
function elmCollapseEnrolmentRows(array $rows): array
{
    static $statusColumn = [
        'Enrolled'         => 'enrolled',
        'Pending Approval' => 'pending_approval',
        'Waitlisted'       => 'waitlisted',
        'Dropped'          => 'dropped',
        'Denied'           => 'denied',
        'Completed'        => 'completed',
        'Not Completed'    => 'not_completed',
        'In-Progress'      => 'in_progress',
        'Planned'          => 'planned',
        'Waived'           => 'waived',
    ];

    $offerings = [];
    foreach ($rows as $row) {
        $code = trim((string) ($row[1] ?? ''));
        if ($code === '') {
            continue;
        }

        if (!isset($offerings[$code])) {
            $offerings[$code] = [
                'item_code'         => $code,
                'course_item_code'  => elmDeriveCourseItemCode($code),
                'course_name'       => (string) ($row[0] ?? ''),
                'start_date'        => (string) ($row[2] ?? ''),
                'end_date'          => (string) ($row[3] ?? ''),
                'type'              => (string) ($row[4] ?? ''),
                'facility'          => (string) ($row[5] ?? ''),
                'city'              => (string) ($row[16] ?? ''),
                'class_status'      => (string) ($row[6] ?? ''),
                'min_enroll'        => (int) ($row[7] ?? 0),
                'max_enroll'        => (int) ($row[8] ?? 0),
                'reserved_seats'    => (int) ($row[10] ?? 0),
                'enrolled'          => 0,
                'pending_approval'  => 0,
                'waitlisted'        => 0,
                'dropped'           => 0,
                'denied'            => 0,
                'completed'         => 0,
                'not_completed'     => 0,
                'in_progress'       => 0,
                'planned'           => 0,
                'waived'            => 0,
                'enroll_date'       => (string) ($row[12] ?? ''),
                'drop_date'         => (string) ($row[13] ?? ''),
                'reminder_date'     => (string) ($row[14] ?? ''),
                'last_waitlist_date' => (string) ($row[15] ?? ''),
                'raw_rows'          => [],
            ];
        }

        $status = (string) ($row[9] ?? '');
        if (isset($statusColumn[$status])) {
            $offerings[$code][$statusColumn[$status]] = (int) ($row[11] ?? 0);
        }
        $offerings[$code]['raw_rows'][] = $row;
    }

    return $offerings;
}

/**
 * Derive the course-grain item code from an offering-grain one by stripping the
 * trailing offering "-<n>" segment: ITEM-2804-4 -> ITEM-2804. This is the join
 * key to courses.item_code (the catalog sync's grain).
 *
 * Offering codes are `<course-code>-<seq>` where the course code itself ends in
 * `-<digits>` (e.g. ITEM-2804). So the suffix is only stripped when a course
 * code precedes it; a code that is already course-grain (ITEM-2804) has no
 * offering suffix and is returned unchanged.
 */
function elmDeriveCourseItemCode(string $itemCode): string
{
    $code = trim($itemCode);
    return preg_replace('/^(.*-\d+)-\d+$/', '$1', $code) ?? $code;
}

/**
 * Land collapsed offerings into elm_course_stats for one sync run. Every
 * offering is written verbatim — matched or external. Returns the row count.
 *
 * @param array<string, array<string, mixed>> $offerings
 */
function elmPersistSnapshot(PDO $db, int $syncRunId, string $capturedAt, array $offerings): int
{
    $stmt = $db->prepare("
        INSERT INTO elm_course_stats (
            sync_run_id, captured_at, item_code, course_item_code, course_name,
            start_date, end_date, type, facility, city, class_status,
            min_enroll, max_enroll, enrolled, reserved_seats, pending_approval,
            waitlisted, dropped, denied, completed, not_completed, in_progress,
            planned, waived, enroll_date, drop_date, reminder_date,
            last_waitlist_date, raw_json
        ) VALUES (
            :sync_run_id, :captured_at, :item_code, :course_item_code, :course_name,
            :start_date, :end_date, :type, :facility, :city, :class_status,
            :min_enroll, :max_enroll, :enrolled, :reserved_seats, :pending_approval,
            :waitlisted, :dropped, :denied, :completed, :not_completed, :in_progress,
            :planned, :waived, :enroll_date, :drop_date, :reminder_date,
            :last_waitlist_date, :raw_json
        )
    ");

    $count = 0;
    foreach ($offerings as $o) {
        $stmt->execute([
            ':sync_run_id'        => $syncRunId,
            ':captured_at'        => $capturedAt,
            ':item_code'          => $o['item_code'],
            ':course_item_code'   => $o['course_item_code'],
            ':course_name'        => $o['course_name'],
            ':start_date'         => $o['start_date'],
            ':end_date'           => $o['end_date'],
            ':type'               => $o['type'],
            ':facility'           => $o['facility'],
            ':city'               => $o['city'],
            ':class_status'       => $o['class_status'],
            ':min_enroll'         => $o['min_enroll'],
            ':max_enroll'         => $o['max_enroll'],
            ':enrolled'           => $o['enrolled'],
            ':reserved_seats'     => $o['reserved_seats'],
            ':pending_approval'   => $o['pending_approval'],
            ':waitlisted'         => $o['waitlisted'],
            ':dropped'            => $o['dropped'],
            ':denied'             => $o['denied'],
            ':completed'          => $o['completed'],
            ':not_completed'      => $o['not_completed'],
            ':in_progress'        => $o['in_progress'],
            ':planned'            => $o['planned'],
            ':waived'             => $o['waived'],
            ':enroll_date'        => $o['enroll_date'],
            ':drop_date'          => $o['drop_date'],
            ':reminder_date'      => $o['reminder_date'],
            ':last_waitlist_date' => $o['last_waitlist_date'],
            ':raw_json'           => json_encode($o['raw_rows'] ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ]);
        $count++;
    }

    return $count;
}
