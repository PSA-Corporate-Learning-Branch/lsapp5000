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
