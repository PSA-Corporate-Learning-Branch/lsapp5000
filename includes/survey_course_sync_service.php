<?php

/**
 * Course → survey sync (#525).
 *
 * Port of the legacy survey/course-form-sync.php: every Active course with a
 * CHEFS form ID gets a `pending` row in surveys.db if none exists for that form.
 * An admin then adds the form secret and activates it on surveys/edit.php, and
 * the response sync takes it from there.
 *
 * Add-only: an existing survey row is never modified. Run by the
 * `survey_course_sync` scheduled task (tools/survey-course-sync.php) and on
 * demand from settings/survey-course-sync.php.
 */

/** CHEFS form IDs are lowercase UUIDs — same pattern the legacy verifyFormID() used. */
const SURVEY_COURSE_SYNC_FORM_ID_PATTERN = '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/';

/**
 * Compare active courses' CHEFS form IDs against surveys.db and add the missing ones.
 *
 * The form ID is used exactly as stored on the course: course.php finds the
 * survey with `WHERE form_id = chefs_form_id`, so a "cleaned" ID would create a
 * row the course page can never see. Malformed IDs are reported instead.
 *
 * When two active courses share a form, the survey is attached to the first by
 * course_id and the rest are reported as duplicates (the legacy warning).
 *
 * @return array{
 *     checked: int,
 *     existing: int,
 *     added: int,
 *     to_add: list<array{form_id: string, course_id: string, course_name: string}>,
 *     duplicates: list<array{form_id: string, course_id: string, course_name: string, other_course_id: string, other_course_name: string}>,
 *     invalid: list<array{form_id: string, course_id: string, course_name: string}>
 * }
 */
function runSurveyCourseSync(PDO $db, PDO $surveysDb, bool $dryRun = false): array
{
    $courses = $db->query("
        SELECT course_id, COALESCE(course_name, '') AS course_name, chefs_form_id
        FROM courses
        WHERE status = 'Active' AND chefs_form_id IS NOT NULL AND chefs_form_id <> ''
        ORDER BY course_id
    ")->fetchAll(PDO::FETCH_ASSOC);

    $known = array_flip($surveysDb->query("SELECT form_id FROM surveys")->fetchAll(PDO::FETCH_COLUMN));

    $result = [
        'checked' => count($courses),
        'existing' => 0,
        'added' => 0,
        'to_add' => [],
        'duplicates' => [],
        'invalid' => [],
    ];

    /** @var array<string, array{course_id: string, course_name: string}> $firstCourseByForm */
    $firstCourseByForm = [];

    foreach ($courses as $course) {
        $formId = (string) $course['chefs_form_id'];
        $entry = [
            'form_id' => $formId,
            'course_id' => (string) $course['course_id'],
            'course_name' => (string) $course['course_name'],
        ];

        if (preg_match(SURVEY_COURSE_SYNC_FORM_ID_PATTERN, $formId) !== 1) {
            $result['invalid'][] = $entry;
            continue;
        }

        if (isset($firstCourseByForm[$formId])) {
            $result['duplicates'][] = $entry + [
                'other_course_id' => $firstCourseByForm[$formId]['course_id'],
                'other_course_name' => $firstCourseByForm[$formId]['course_name'],
            ];
            continue;
        }
        $firstCourseByForm[$formId] = ['course_id' => $entry['course_id'], 'course_name' => $entry['course_name']];

        if (isset($known[$formId])) {
            $result['existing']++;
            continue;
        }

        $result['to_add'][] = $entry;
    }

    if ($dryRun || $result['to_add'] === []) {
        return $result;
    }

    // The course name is a placeholder so the survey list is readable before
    // the first CHEFS sync, which replaces it with the form's own name.
    // OR IGNORE: a manual run racing the scheduled one must not fail on form_id.
    $insert = $surveysDb->prepare("
        INSERT OR IGNORE INTO surveys (form_id, name, status, course_id)
        VALUES (?, ?, 'pending', ?)
    ");

    $surveysDb->beginTransaction();
    try {
        foreach ($result['to_add'] as $entry) {
            $insert->execute([$entry['form_id'], $entry['course_name'], $entry['course_id']]);
            $result['added'] += $insert->rowCount();
        }
        $surveysDb->commit();
    } catch (Throwable $e) {
        $surveysDb->rollBack();
        throw $e;
    }

    return $result;
}

/**
 * Plain-text report of a sync result, for the CLI (and so the scheduler's
 * last_output column shows what happened).
 *
 * @param array<string, mixed> $result From runSurveyCourseSync()
 * @return list<string>
 */
function surveyCourseSyncReportLines(array $result, bool $dryRun): array
{
    $lines = [];
    $verb = $dryRun ? 'Would add' : 'Added';

    foreach ($result['to_add'] as $entry) {
        $lines[] = "$verb: {$entry['form_id']} for {$entry['course_name']} ({$entry['course_id']})";
    }
    foreach ($result['duplicates'] as $dup) {
        $lines[] = "Warning: CHEFS form {$dup['form_id']} on {$dup['course_name']} ({$dup['course_id']}) "
            . "is already used by {$dup['other_course_name']} ({$dup['other_course_id']})";
    }
    foreach ($result['invalid'] as $entry) {
        $lines[] = "Warning: {$entry['course_name']} ({$entry['course_id']}) has a malformed CHEFS form ID: "
            . json_encode($entry['form_id']);
    }

    $count = $dryRun ? count($result['to_add']) : $result['added'];
    $lines[] = sprintf(
        '%d active course(s) with a form ID; %d already had a survey; %s %d; %d duplicate(s); %d malformed.',
        $result['checked'],
        $result['existing'],
        strtolower($verb),
        $count,
        count($result['duplicates']),
        count($result['invalid'])
    );

    return $lines;
}
