<?php

/**
 * Course → survey sync — CLI runner (#525).
 *
 * Adds a `pending` survey to surveys.db for every Active course whose CHEFS
 * form ID has no survey yet; reports courses sharing a form and malformed IDs.
 * Add-only and idempotent. Registered in the unified scheduler as
 * `survey_course_sync`; also runnable from settings/survey-course-sync.php.
 *
 * Usage:
 *   php tools/survey-course-sync.php            # apply
 *   php tools/survey-course-sync.php --dry-run  # report only, write nothing
 */

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/surveys_db.php';
require_once __DIR__ . '/../includes/survey_course_sync_service.php';

$dryRun = in_array('--dry-run', $argv ?? [], true);

$result = runSurveyCourseSync($db, getSurveysDb(), $dryRun);

echo 'Course survey sync' . ($dryRun ? ' (dry run)' : '') . "\n";
foreach (surveyCourseSyncReportLines($result, $dryRun) as $line) {
    echo "  $line\n";
}
