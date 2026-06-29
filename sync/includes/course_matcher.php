<?php

declare(strict_types=1);

/**
 * Pure matching + identity-reconciliation logic for the ELM course sync.
 *
 * The sync matches feed rows to existing PSA-Learning-System courses on
 * **item_code** (the admin-entered Item Code), falling back to
 * **elm_course_id** (the ELM Course ID). This file holds the side-effect-free
 * core so it is unit-testable without the CSV/file/DB harness — the same split
 * as sync/includes/sync_helpers.php and sync/includes/sync_logging.php.
 *
 * Locked decisions encoded here (see the "re-key the ELM course sync on
 * item_code" design):
 *   - Primary match on normalized UPPER(TRIM(item_code)), non-blank ONLY —
 *     never blank-to-blank (the Sept-17-2025 MBCPS data-loss guard).
 *   - Fallback match on elm_course_id, non-blank only.
 *   - Bidirectional backfill on match: a blank elm_course_id is filled from the
 *     feed's Course ID; a blank item_code is filled from the feed's Course Code.
 *   - Conflict policy when feed and DB disagree on a populated field:
 *       · elm_course_id is FEED-authoritative — overwrite + flag for logging.
 *       · item_code is ADMIN-authoritative — keep the DB value + flag.
 *   - Name-collision guard: an unmatched feed course whose normalized name
 *     equals an existing course's is reported (skip the insert), never duped.
 *   - The removal sweep is keyed by the unique course_id, never by item_code.
 *
 * An "existing course" array, as consumed here, needs at least:
 *   ['course_id' => string, 'item_code' => ?string,
 *    'elm_course_id' => ?string, 'course_name' => ?string]
 * Extra keys are preserved untouched (matchFeedCourse returns the whole row).
 */

/**
 * Normalize an item_code for matching/keying: UPPER(TRIM()). Blank in → '' out.
 */
function normalizeItemCode(?string $code): string
{
    return strtoupper(trim((string) $code));
}

/**
 * Normalize a course name for the duplicate guard: trim, collapse internal
 * whitespace runs to a single space, lowercase. Blank in → '' out.
 */
function normalizeCourseName(?string $name): string
{
    $value = trim((string) $name);
    if ($value === '') {
        return '';
    }
    $value = preg_replace('/\s+/', ' ', $value) ?? $value;
    return strtolower($value);
}

/**
 * Build the in-memory match indexes from the existing PSALS course set in a
 * single pass (the "load once" step the sync performs up front).
 *
 * Blank keys are skipped on every axis. item_code keys that resolve to more
 * than one course_id are recorded in `itemCodeCollisions` and excluded from a
 * confident match (matchFeedCourse returns 'ambiguous' for them).
 *
 * @param iterable<array<string, mixed>> $courses
 * @return array{
 *   byItemCode: array<string, array<string, mixed>>,
 *   byElmId: array<string, array<string, mixed>>,
 *   byName: array<string, array<string, mixed>>,
 *   itemCodeCollisions: array<string, list<string>>
 * }
 */
function buildCourseMatchIndexes(iterable $courses): array
{
    $byItemCode = [];
    $byElmId = [];
    $byName = [];
    $collisions = [];

    foreach ($courses as $course) {
        $courseId = (string) ($course['course_id'] ?? '');

        $ic = normalizeItemCode($course['item_code'] ?? '');
        if ($ic !== '' && $courseId !== '') {
            if (isset($collisions[$ic])) {
                $collisions[$ic][] = $courseId;
            } elseif (isset($byItemCode[$ic])) {
                // Second occurrence — promote this code to a collision.
                $firstId = (string) ($byItemCode[$ic]['course_id'] ?? '');
                $collisions[$ic] = [$firstId, $courseId];
            } else {
                $byItemCode[$ic] = $course;
            }
        }

        $elm = trim((string) ($course['elm_course_id'] ?? ''));
        if ($elm !== '' && !isset($byElmId[$elm])) {
            $byElmId[$elm] = $course;
        }

        $name = normalizeCourseName($course['course_name'] ?? '');
        if ($name !== '') {
            $byName[$name] = $course;
        }
    }

    return [
        'byItemCode'         => $byItemCode,
        'byElmId'            => $byElmId,
        'byName'             => $byName,
        'itemCodeCollisions' => $collisions,
    ];
}

/**
 * Match a single feed row to an existing course.
 *
 * Arm 1 (primary): normalized, non-blank item_code. A colliding code yields
 * 'ambiguous' (caller should warn + skip rather than guess).
 * Arm 2 (fallback): non-blank elm_course_id, only when arm 1 found nothing.
 *
 * @param array{byItemCode: array<string, array<string, mixed>>, byElmId: array<string, array<string, mixed>>, byName: array<string, array<string, mixed>>, itemCodeCollisions: array<string, list<string>>} $indexes
 * @return array{result: 'matched'|'no_match'|'ambiguous', matched_via: 'item_code'|'elm_course_id'|null, course: array<string, mixed>|null}
 */
function matchFeedCourse(array $indexes, ?string $feedItemCode, ?string $feedElmId): array
{
    $ic = normalizeItemCode($feedItemCode);
    if ($ic !== '') {
        if (isset($indexes['itemCodeCollisions'][$ic])) {
            return ['result' => 'ambiguous', 'matched_via' => 'item_code', 'course' => null];
        }
        if (isset($indexes['byItemCode'][$ic])) {
            return ['result' => 'matched', 'matched_via' => 'item_code', 'course' => $indexes['byItemCode'][$ic]];
        }
    }

    $elm = trim((string) $feedElmId);
    if ($elm !== '' && isset($indexes['byElmId'][$elm])) {
        return ['result' => 'matched', 'matched_via' => 'elm_course_id', 'course' => $indexes['byElmId'][$elm]];
    }

    return ['result' => 'no_match', 'matched_via' => null, 'course' => null];
}

/**
 * Decide what to write for the two identity columns of a matched course.
 *
 * elm_course_id is feed-authoritative; item_code is admin-authoritative. Blank
 * feed values never clear or overwrite a populated DB value. A populated DB
 * value differing from a populated feed value is a conflict: elm_course_id is
 * overwritten (feed wins), item_code is kept (DB wins); both are flagged so the
 * caller can log them.
 *
 * @param array<string, mixed> $existing
 * @return array{
 *   elm_course_id: array{action: 'keep'|'backfill'|'overwrite', value: string, old: string, feed: string, conflict: bool},
 *   item_code: array{action: 'keep'|'backfill', value: string, old: string, feed: string, conflict: bool}
 * }
 */
function reconcileCourseIdentity(array $existing, ?string $feedItemCode, ?string $feedElmId): array
{
    $existItem = (string) ($existing['item_code'] ?? '');
    $existElm = trim((string) ($existing['elm_course_id'] ?? ''));
    $feedItem = trim((string) $feedItemCode);
    $feedElm = trim((string) $feedElmId);

    // elm_course_id — feed authoritative.
    if ($feedElm === '') {
        $elm = ['action' => 'keep', 'value' => $existElm, 'old' => $existElm, 'feed' => $feedElm, 'conflict' => false];
    } elseif ($existElm === '') {
        $elm = ['action' => 'backfill', 'value' => $feedElm, 'old' => $existElm, 'feed' => $feedElm, 'conflict' => false];
    } elseif ($existElm === $feedElm) {
        $elm = ['action' => 'keep', 'value' => $existElm, 'old' => $existElm, 'feed' => $feedElm, 'conflict' => false];
    } else {
        $elm = ['action' => 'overwrite', 'value' => $feedElm, 'old' => $existElm, 'feed' => $feedElm, 'conflict' => true];
    }

    // item_code — admin authoritative.
    if ($feedItem === '') {
        $item = ['action' => 'keep', 'value' => $existItem, 'old' => $existItem, 'feed' => $feedItem, 'conflict' => false];
    } elseif (normalizeItemCode($existItem) === '') {
        $item = ['action' => 'backfill', 'value' => $feedItem, 'old' => $existItem, 'feed' => $feedItem, 'conflict' => false];
    } elseif (normalizeItemCode($existItem) === normalizeItemCode($feedItem)) {
        // Same code modulo case/whitespace — keep the admin's display form.
        $item = ['action' => 'keep', 'value' => $existItem, 'old' => $existItem, 'feed' => $feedItem, 'conflict' => false];
    } else {
        $item = ['action' => 'keep', 'value' => $existItem, 'old' => $existItem, 'feed' => $feedItem, 'conflict' => true];
    }

    return ['elm_course_id' => $elm, 'item_code' => $item];
}

/**
 * Find an existing course whose normalized name equals the feed course's, for
 * the no-identity-match duplicate guard. Returns the existing row or null.
 *
 * @param array{byItemCode: array<string, array<string, mixed>>, byElmId: array<string, array<string, mixed>>, byName: array<string, array<string, mixed>>, itemCodeCollisions: array<string, list<string>>} $indexes
 * @return array<string, mixed>|null
 */
function findNameCollision(array $indexes, ?string $feedCourseName): ?array
{
    $name = normalizeCourseName($feedCourseName);
    if ($name === '') {
        return null;
    }
    return $indexes['byName'][$name] ?? null;
}

/**
 * Course_ids present in the existing set but NOT seen in the feed this run —
 * the input to the removal/persist sweep. Keyed by the unique course_id so
 * blank-item_code courses can never collide (the Sept-17-2025 data-loss class).
 *
 * @param iterable<array<string, mixed>> $existingCourses
 * @param array<string, bool> $seenCourseIds
 * @return list<string>
 */
function unmatchedCourseIds(iterable $existingCourses, array $seenCourseIds): array
{
    $out = [];
    $emitted = [];
    foreach ($existingCourses as $course) {
        $courseId = (string) ($course['course_id'] ?? '');
        if ($courseId === '' || isset($seenCourseIds[$courseId]) || isset($emitted[$courseId])) {
            continue;
        }
        $emitted[$courseId] = true;
        $out[] = $courseId;
    }
    return $out;
}
