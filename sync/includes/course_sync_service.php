<?php

/**
 * Stage-2 course-sync orchestration, extracted from elm-course-sync.php so the
 * matching / backfill / conflict / name-guard / removal-sweep behaviour is
 * testable against a real SQLite DB + audit triggers. The CLI script stays a
 * thin dispatcher: read the intermediate CSV, call runCourseSync(), then write
 * the human log + duplicate-alert email + FTS rebuild from the returned data.
 *
 * Matching is re-keyed on item_code (admin-entered) with an elm_course_id
 * fallback — see sync/includes/course_matcher.php and the "re-key the ELM
 * course sync on item_code" design for the locked decisions.
 */

declare(strict_types=1);

require_once __DIR__ . '/course_matcher.php';
require_once __DIR__ . '/sync_helpers.php';
require_once __DIR__ . '/sync_logging.php';
require_once __DIR__ . '/sync_warnings.php';
require_once __DIR__ . '/partner_resolver.php';

/**
 * Run the full Stage-2 sync against the live courses table.
 *
 * @param list<array<string, string>> $feedRows  intermediate-CSV rows (header => cell)
 * @param array{sync_id?: int|string|null, actor?: string, now?: string} $opts
 * @return array{
 *   stats: array{new:int, updated:int, reactivated:int, unchanged:int, removed_from_hub:int, persisted_inactive:int, skipped_manual:int, skipped_duplicate:int, ambiguous:int},
 *   events: list<array<string, mixed>>,
 *   collisions: list<array<string, mixed>>,
 *   conflicts: list<array<string, mixed>>
 * }
 */
function runCourseSync(PDO $db, array $feedRows, array $opts = []): array
{
    $syncId = $opts['sync_id'] ?? null;
    $now = $opts['now'] ?? date('Y-m-d H:i:s');

    // Always re-read partner maps for the current DB (the resolver caches in a
    // process global; the CLI runs once but tests reuse the process).
    resetPartnerResolverCache();

    $audienceIds = nameIdMap($db, "SELECT id, name FROM audiences");
    $topicIds = nameIdMap($db, "SELECT id, name FROM topics");
    $deliveryMethodIds = nameIdMap($db, "SELECT id, name FROM delivery_methods");

    // Load every PSALS course once: drives the match indexes (any status, so
    // inactive courses can be reactivated and name-matched) and the sweep set.
    $allPsals = $db->query("
        SELECT course_id, elm_course_id, item_code, course_name, course_description,
               course_name_slug, delivery_method_id, keywords, topic_id, audience_id,
               learninghub_partner_id, hub_published, hub_include_sync,
               hub_persistent, hub_persist_state, status
        FROM courses
        WHERE platform = 'PSA Learning System'
    ")->fetchAll(PDO::FETCH_ASSOC);

    $indexes = buildCourseMatchIndexes($allPsals);

    // Removal-sweep eligibility is preserved exactly as the pre-re-key sync:
    // active PSALS courses with a non-blank elm_course_id. (Expanding this to
    // item-code-only courses is the PINNED stale-course cleanup — out of scope.)
    // The only change is the keying: we track "seen" and sweep by course_id.
    $sweepSet = [];
    foreach ($allPsals as $course) {
        if ($course['status'] === 'Active' && trim((string) ($course['elm_course_id'] ?? '')) !== '') {
            $sweepSet[(string) $course['course_id']] = $course;
        }
    }

    $stats = [
        'new' => 0, 'updated' => 0, 'reactivated' => 0, 'unchanged' => 0,
        'removed_from_hub' => 0, 'persisted_inactive' => 0, 'skipped_manual' => 0,
        'skipped_duplicate' => 0, 'ambiguous' => 0,
    ];
    $events = [];
    $collisions = [];
    $conflicts = [];
    $seen = [];
    $insertCounter = 0;

    foreach ($feedRows as $row) {
        $feedItemCode = trim((string) ($row['Course Code'] ?? ''));
        $feedElmId = trim((string) ($row['Course ID'] ?? ''));

        // A row with nothing to key on cannot be matched or safely inserted
        // (blank-keying is the Sept-17-2025 data-loss class).
        if ($feedItemCode === '' && $feedElmId === '') {
            recordSyncWarning('feed_row_no_identity', (string) ($row['Course Name'] ?? ''));
            continue;
        }

        $match = matchFeedCourse($indexes, $feedItemCode, $feedElmId);

        if ($match['result'] === 'ambiguous') {
            $stats['ambiguous']++;
            recordSyncWarning('ambiguous_item_code', $feedItemCode);
            $events[] = ['type' => 'ambiguous', 'item_code' => $feedItemCode, 'course_name' => $row['Course Name'] ?? ''];
            continue;
        }

        if ($match['result'] === 'matched') {
            $existing = $match['course'];
            $seen[(string) $existing['course_id']] = true;

            // Excluded from the sync by a person: matched (so it is never
            // inserted again as a duplicate) but left entirely untouched.
            if (isExcludedFromSync($existing)) {
                recordExcludedSkip($db, $existing, $syncId, $stats, $events, 'Course in PSA Learning System feed but excluded from the sync — left untouched');
                continue;
            }

            applyMatchedCourse(
                $db,
                $existing,
                $row,
                $audienceIds,
                $topicIds,
                $deliveryMethodIds,
                $syncId,
                $now,
                $stats,
                $events,
                $conflicts
            );
            continue;
        }

        // No identity match — guard against a name-duplicate before inserting.
        $dup = findNameCollision($indexes, $row['Course Name'] ?? '');
        if ($dup !== null) {
            $stats['skipped_duplicate']++;
            $collision = [
                'feed_item_code'    => $feedItemCode,
                'feed_elm_id'       => $feedElmId,
                'feed_course_name'  => (string) ($row['Course Name'] ?? ''),
                'lsapp_course_id'   => (string) $dup['course_id'],
                'lsapp_item_code'   => (string) ($dup['item_code'] ?? ''),
                'lsapp_course_name' => (string) ($dup['course_name'] ?? ''),
            ];
            $collisions[] = $collision;
            $events[] = ['type' => 'skipped_duplicate'] + $collision;
            if ($syncId !== null) {
                logCourseChange(
                    $db,
                    $syncId,
                    (string) $dup['course_id'],
                    $feedElmId,
                    (string) ($dup['course_name'] ?? ''),
                    'skipped_duplicate',
                    null,
                    null,
                    null,
                    "ELM course '{$feedItemCode}' matched existing course by name; insert skipped"
                );
            }
            continue;
        }

        insertNewCourse(
            $db,
            $row,
            $feedItemCode,
            $feedElmId,
            $audienceIds,
            $topicIds,
            $deliveryMethodIds,
            $syncId,
            $now,
            ++$insertCounter,
            $syncBotId ??= resolveSyncBotPersonId($db),
            $stats,
            $events
        );
    }

    // Removal / persist sweep — for active PSALS courses (with an elm id) that
    // the feed no longer contains, keyed by the unique course_id.
    foreach (unmatchedCourseIds($sweepSet, $seen) as $courseId) {
        sweepMissingCourse($db, $sweepSet[$courseId], $syncId, $now, $stats, $events);
    }

    // Standard notifications: one email per brand-new catalog course plus the
    // every-run heartbeat. Dormant templates until wired; never fails the sync.
    $notifications = notifyCourseSyncRun($db, $stats, $events, count($feedRows), $now);

    return [
        'stats'         => $stats,
        'events'        => $events,
        'collisions'    => $collisions,
        'conflicts'     => $conflicts,
        'notifications' => $notifications,
    ];
}

/**
 * Queue the standard notifications for a completed sync run: one email per
 * brand-new course (event `course.sync.new_course` → "New Partner ELM Course
 * Monitor" function group) and one run summary on EVERY run
 * (`course.sync.run_completed` → "Telemetry Monitoring" — its absence is the
 * signal that the sync stopped running). Both templates are seeded dormant
 * and wired/activated by tools/migrate_elm_sync_provenance.php.
 *
 * Notification plumbing must never fail the sync: any throwable is logged
 * and swallowed.
 *
 * @param array<string, int> $stats
 * @param list<array<string, mixed>> $events
 * @return array{new_course:int, heartbeat:int}
 */
function notifyCourseSyncRun(PDO $db, array $stats, array $events, int $feedCount, string $now): array
{
    $queued = ['new_course' => 0, 'heartbeat' => 0];
    try {
        if (!function_exists('triggerEmailEvent')) {
            // Isolated scope: email_service pulls in db_connection.php, whose
            // top-level `$db = new PDO(...)` would otherwise CLOBBER this
            // function's $db parameter (includes execute in the caller's scope).
            (static function (): void {
                require_once __DIR__ . '/../../includes/email_service.php';
            })();
        }
        $courseBase = (function_exists('appOrigin') ? appOrigin() : '')
            . (defined('APP_BASE_PATH') ? APP_BASE_PATH : '');

        $sweptCount = 0;
        foreach ($events as $event) {
            $type = (string) ($event['type'] ?? '');
            if (in_array($type, ['removed_from_hub', 'persisted_inactive'], true)) {
                $sweptCount++;
            }
            if ($type !== 'new') {
                continue;
            }
            $results = triggerEmailEvent('course.sync.new_course', [
                'course_name'  => (string) ($event['course_name'] ?? ''),
                'item_code'    => (string) ($event['item_code'] ?? ''),
                'partner_name' => (string) ($event['partner_name'] ?? '') !== '' ? (string) $event['partner_name'] : '(none given)',
                'course_id'    => (string) ($event['course_id'] ?? ''),
                'course_url'   => $courseBase . '/course.php?id=' . urlencode((string) ($event['course_id'] ?? '')),
                'sync_time'    => $now,
            ], [], $db);
            foreach ($results as $result) {
                $queued['new_course'] += (int) ($result['queued'] ?? 0);
            }
        }

        $results = triggerEmailEvent('course.sync.run_completed', [
            'run_date'        => substr($now, 0, 10),
            'sync_time'       => $now,
            'feed_count'      => number_format($feedCount),
            'new_count'       => number_format((int) ($stats['new'] ?? 0)),
            'updated_count'   => number_format((int) ($stats['updated'] ?? 0)),
            'unchanged_count' => number_format((int) ($stats['unchanged'] ?? 0)),
            'swept_count'     => number_format($sweptCount),
            'history_url'     => $courseBase . '/sync/history.php',
        ], [], $db);
        foreach ($results as $result) {
            $queued['heartbeat'] += (int) ($result['queued'] ?? 0);
        }
    } catch (Throwable $e) {
        if (function_exists('app_log')) {
            app_log('warning', 'Course sync notifications failed', ['error' => $e->getMessage()]);
        }
    }
    return $queued;
}

/**
 * Load a name => id map from a fixed taxonomy lookup query. Takes the full SQL
 * as a literal (callers pass constant strings) so there is no identifier
 * interpolation in the query.
 *
 * @return array<string, int>
 */
function nameIdMap(PDO $db, string $sql): array
{
    $map = [];
    $stmt = $db->query($sql);
    if ($stmt === false) {
        return $map;
    }
    while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $map[$r['name']] = (int) $r['id'];
    }
    return $map;
}

/**
 * Has a person excluded this course from the sync? `hub_include_sync = 0` means
 * exactly that and nothing else (#575): only the course edit form sets it, and
 * the sync only ever reads it. An excluded course is skipped entirely — no
 * field refresh, no (re)publishing, no sweep — whether or not it is published.
 *
 * @param array<string, mixed> $course
 */
function isExcludedFromSync(array $course): bool
{
    return (int) ($course['hub_include_sync'] ?? 1) === 0;
}

/**
 * Count, log and surface one skipped excluded course.
 *
 * @param array<string, mixed> $course
 * @param array<string, int> $stats
 * @param list<array<string, mixed>> $events
 */
function recordExcludedSkip(PDO $db, array $course, int|string|null $syncId, array &$stats, array &$events, string $reason): void
{
    $stats['skipped_manual']++;
    if ($syncId !== null) {
        logCourseChange($db, $syncId, (string) $course['course_id'], (string) ($course['elm_course_id'] ?? ''), (string) $course['course_name'], 'skipped_manual', null, null, null, $reason);
    }
    $events[] = ['type' => 'skipped_manual', 'course_id' => (string) $course['course_id'], 'course_name' => $course['course_name']];
}

/**
 * Update a matched course: field sync (as before) plus identity reconciliation
 * (backfill blank ids; feed wins for elm_course_id, DB wins for item_code).
 * Never called for a course excluded from the sync, and never writes
 * hub_include_sync (#575).
 *
 * @param array<string, mixed> $existing
 * @param array<string, string> $row
 * @param array<string, int> $audienceIds
 * @param array<string, int> $topicIds
 * @param array<string, int> $deliveryMethodIds
 * @param array<string, int> $stats
 * @param list<array<string, mixed>> $events
 * @param list<array<string, mixed>> $conflicts
 */
function applyMatchedCourse(
    PDO $db,
    array $existing,
    array $row,
    array $audienceIds,
    array $topicIds,
    array $deliveryMethodIds,
    int|string|null $syncId,
    string $now,
    array &$stats,
    array &$events,
    array &$conflicts
): void {
    $courseId = (string) $existing['course_id'];

    $partnerName = (string) ($row['Course Owner Org'] ?? '');
    [$partnerId] = resolvePartnerAlias($db, $partnerName);

    $newName = html_entity_decode((string) ($row['Course Name'] ?? ''), ENT_QUOTES | ENT_HTML5);
    $newDescription = html_entity_decode((string) ($row['Course Description'] ?? ''), ENT_QUOTES | ENT_HTML5);
    $newMethodId = $deliveryMethodIds[normalizeDeliveryMethod($row['Delivery Method'] ?? '')] ?? null;
    $newKeywords = (string) ($row['Keywords'] ?? '');
    $newAudienceId = $audienceIds[$row['Audience'] ?? ''] ?? null;
    $newTopicId = $topicIds[$row['Topic'] ?? ''] ?? null;
    $newPartner = $partnerId !== null ? $partnerId : $existing['learninghub_partner_id'];
    $slug = generateSlug((string) ($row['Course Name'] ?? ''));

    $wasInactive = $existing['status'] === 'Inactive';

    // Identity reconciliation.
    $identity = reconcileCourseIdentity($existing, (string) ($row['Course Code'] ?? ''), (string) ($row['Course ID'] ?? ''));

    $fieldChanges = [
        ['course_name', $existing['course_name'], $newName],
        ['course_description', $existing['course_description'], $newDescription],
        ['delivery_method_id', $existing['delivery_method_id'], $newMethodId],
        ['keywords', $existing['keywords'], $newKeywords],
        ['topic_id', $existing['topic_id'], $newTopicId],
        ['audience_id', $existing['audience_id'], $newAudienceId],
        ['learninghub_partner_id', $existing['learninghub_partner_id'], $newPartner],
        ['hub_published', (int) ($existing['hub_published'] ?? 0), 1],
    ];

    $hasFieldChanges = false;
    foreach ($fieldChanges as [$field, $old, $new]) {
        if (hasFieldChanged($old, $new)) {
            $hasFieldChanges = true;
            break;
        }
    }

    $identityChanged = $identity['elm_course_id']['action'] !== 'keep'
        || $identity['item_code']['action'] === 'backfill';

    // Build the SET clause. Identity columns are written only when they change.
    $set = [
        'course_name = :course_name',
        'course_description = :course_description',
        'delivery_method_id = :delivery_method_id',
        'keywords = :keywords',
        'audience_id = :audience_id',
        'topic_id = :topic_id',
        'learninghub_partner_id = :partner',
        'modified_at = :modified',
        'hub_published = 1',
        'course_name_slug = :slug',
        "status = 'Active'",
    ];
    $params = [
        ':course_id'          => $courseId,
        ':course_name'        => $newName,
        ':course_description' => $newDescription,
        ':delivery_method_id' => $newMethodId,
        ':keywords'           => $newKeywords,
        ':audience_id'        => $newAudienceId,
        ':topic_id'           => $newTopicId,
        ':partner'            => $newPartner,
        ':modified'           => $now,
        ':slug'               => $slug,
    ];

    if ($identity['elm_course_id']['action'] !== 'keep') {
        $set[] = 'elm_course_id = :elm_course_id';
        $params[':elm_course_id'] = $identity['elm_course_id']['value'];
    }
    if ($identity['item_code']['action'] === 'backfill') {
        $set[] = 'item_code = :item_code';
        $params[':item_code'] = $identity['item_code']['value'];
    }

    // Only write when something actually differs. The legacy behaviour ran the
    // UPDATE unconditionally, bumping modified_at on every matched course every
    // run and flooding the audit log with modified_at-only entries (#397).
    // Slug drift and a non-Active status are repaired even when no logged field
    // changed; they don't affect the updated/unchanged stats below.
    $needsWrite = $hasFieldChanges
        || $identityChanged
        || (string) $existing['status'] !== 'Active'
        || (string) ($existing['course_name_slug'] ?? '') !== $slug;
    if ($needsWrite) {
        $db->prepare('UPDATE courses SET ' . implode(', ', $set) . ' WHERE course_id = :course_id')->execute($params);
    }

    // Logging — field changes, identity changes, conflicts.
    if ($syncId !== null) {
        if ($wasInactive) {
            logCourseChange($db, $syncId, $courseId, $identity['elm_course_id']['value'], $newName, 'reactivated', 'status', 'Inactive', 'Active', 'Course returned to PSA Learning System feed');
        }
        foreach ($fieldChanges as [$field, $old, $new]) {
            logFieldChange($db, $syncId, $courseId, $identity['elm_course_id']['value'], $newName, $field, $old, $new);
        }
        if ($identity['elm_course_id']['action'] !== 'keep') {
            logFieldChange($db, $syncId, $courseId, $identity['elm_course_id']['value'], $newName, 'elm_course_id', $identity['elm_course_id']['old'], $identity['elm_course_id']['value']);
        }
        if ($identity['item_code']['action'] === 'backfill') {
            logFieldChange($db, $syncId, $courseId, $identity['elm_course_id']['value'], $newName, 'item_code', $identity['item_code']['old'], $identity['item_code']['value']);
        }
    }

    // Conflicts (populated DB value disagreeing with a populated feed value).
    if ($identity['elm_course_id']['conflict']) {
        $conflict = [
            'field'           => 'elm_course_id',
            'resolution'      => 'feed_wins',
            'course_id'       => $courseId,
            'course_name'     => $newName,
            'db_value'        => $identity['elm_course_id']['old'],
            'feed_value'      => $identity['elm_course_id']['feed'],
        ];
        $conflicts[] = $conflict;
        recordSyncWarning('elm_course_id_conflict', "{$courseId}: DB={$identity['elm_course_id']['old']} feed={$identity['elm_course_id']['feed']}");
        if ($syncId !== null) {
            logCourseChange($db, $syncId, $courseId, $identity['elm_course_id']['value'], $newName, 'conflict', 'elm_course_id', $identity['elm_course_id']['old'], $identity['elm_course_id']['feed'], 'Feed elm_course_id overwrote DB value (feed authoritative)');
        }
    }
    if ($identity['item_code']['conflict']) {
        $conflict = [
            'field'       => 'item_code',
            'resolution'  => 'db_wins',
            'course_id'   => $courseId,
            'course_name' => $newName,
            'db_value'    => $identity['item_code']['old'],
            'feed_value'  => $identity['item_code']['feed'],
        ];
        $conflicts[] = $conflict;
        recordSyncWarning('item_code_conflict', "{$courseId}: DB={$identity['item_code']['old']} feed={$identity['item_code']['feed']}");
        if ($syncId !== null) {
            logCourseChange($db, $syncId, $courseId, $identity['elm_course_id']['value'], $newName, 'conflict', 'item_code', $identity['item_code']['old'], $identity['item_code']['feed'], 'Admin item_code kept; feed value differs (admin authoritative)');
        }
    }

    if ($wasInactive) {
        $stats['reactivated']++;
        $type = 'reactivated';
    } elseif ($hasFieldChanges || $identityChanged) {
        $stats['updated']++;
        $type = 'updated';
    } else {
        $stats['unchanged']++;
        $type = 'unchanged';
    }
    $events[] = ['type' => $type, 'course_id' => $courseId, 'course_name' => $newName];
}

/**
 * Resolve the sync's bot identity — the person row that owns request
 * provenance for courses the sync creates (nobody "requested" them in-app;
 * they arrived from the PSA Learning System feed). Resolved by IDIR, never a
 * hardcoded id; self-creates the row where an environment lacks it and
 * backfills a display name onto a legacy blank row so the course page shows
 * "Sync Bot" rather than nothing.
 */
function resolveSyncBotPersonId(PDO $db): int
{
    $stmt = $db->prepare("SELECT id, first_name, last_name FROM people WHERE idir = 'syncbot' COLLATE NOCASE LIMIT 1");
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row !== false) {
        if (trim((string) $row['first_name']) === '' && trim((string) $row['last_name']) === '') {
            $db->prepare("UPDATE people SET first_name = 'Sync', last_name = 'Bot' WHERE id = ?")
               ->execute([(int) $row['id']]);
        }
        return (int) $row['id'];
    }
    $db->prepare("INSERT INTO people (idir, first_name, last_name, role_level) VALUES ('syncbot', 'Sync', 'Bot', 0)")
       ->execute();
    return (int) $db->lastInsertId();
}

/**
 * Insert a brand-new course from the feed, writing BOTH identity columns and
 * request provenance (requested = sync run time, requested_by = the sync bot)
 * so the course page never shows a provenance-less catalog entry (#317).
 *
 * @param array<string, string> $row
 * @param array<string, int> $audienceIds
 * @param array<string, int> $topicIds
 * @param array<string, int> $deliveryMethodIds
 * @param array<string, int> $stats
 * @param list<array<string, mixed>> $events
 */
function insertNewCourse(
    PDO $db,
    array $row,
    string $feedItemCode,
    string $feedElmId,
    array $audienceIds,
    array $topicIds,
    array $deliveryMethodIds,
    int|string|null $syncId,
    string $now,
    int $counter,
    ?int $syncBotId,
    array &$stats,
    array &$events
): void {
    $partnerName = (string) ($row['Course Owner Org'] ?? '');
    [$partnerId] = resolvePartnerAlias($db, $partnerName);

    $courseId = 'ELM_' . str_replace(['-', ':', ' '], '', $now) . '_' . str_pad((string) $counter, 4, '0', STR_PAD_LEFT);
    $name = html_entity_decode((string) ($row['Course Name'] ?? ''), ENT_QUOTES | ENT_HTML5);

    // hub_include_sync = 1 restates the column default (#575) so a course the
    // sync creates is sync-managed even on a database that hasn't had the
    // default migrated yet. The sync never changes the flag afterwards.
    $stmt = $db->prepare("
        INSERT INTO courses (
            course_id, item_code, elm_course_id, status, course_name, course_description,
            delivery_method_id, keywords, audience_id, topic_id, learninghub_partner_id,
            modified_at, hub_published, course_name_slug, hub_include_sync,
            registration_link, platform, requested, requested_by_person_id
        ) VALUES (
            :course_id, :item_code, :elm_course_id, 'Active', :course_name, :course_description,
            :delivery_method_id, :keywords, :audience_id, :topic_id, :partner,
            :modified, 1, :slug, 1,
            :registration_link, 'PSA Learning System', :requested, :requested_by
        )
    ");
    $stmt->execute([
        ':course_id'          => $courseId,
        ':item_code'          => $feedItemCode,
        ':elm_course_id'      => $feedElmId,
        ':course_name'        => $name,
        ':course_description' => html_entity_decode((string) ($row['Course Description'] ?? ''), ENT_QUOTES | ENT_HTML5),
        ':delivery_method_id' => $deliveryMethodIds[normalizeDeliveryMethod($row['Delivery Method'] ?? '')] ?? null,
        ':keywords'           => (string) ($row['Keywords'] ?? ''),
        ':audience_id'        => $audienceIds[$row['Audience'] ?? ''] ?? null,
        ':topic_id'           => $topicIds[$row['Topic'] ?? ''] ?? null,
        ':partner'            => $partnerId,
        ':modified'           => $now,
        ':slug'               => generateSlug((string) ($row['Course Name'] ?? '')),
        ':registration_link'  => (string) ($row['Link to ELM Search'] ?? ''),
        ':requested'          => $now,
        ':requested_by'       => $syncBotId,
    ]);

    $stats['new']++;
    if ($syncId !== null) {
        logCourseChange($db, $syncId, $courseId, $feedElmId, $name, 'new', null, null, null, 'New course from PSA Learning System feed');
    }
    $events[] = ['type' => 'new', 'course_id' => $courseId, 'item_code' => $feedItemCode, 'elm_course_id' => $feedElmId, 'course_name' => $name, 'partner_name' => $partnerName];
}

/**
 * Handle a PSALS course no longer present in the feed: persistent courses get
 * their persist state flipped to inactive; others are taken off the hub
 * (hub_published = 0 only — the sync never writes hub_include_sync, #575).
 * Invoked per course_id.
 *
 * @param array<string, mixed> $existing
 * @param array<string, int> $stats
 * @param list<array<string, mixed>> $events
 */
function sweepMissingCourse(PDO $db, array $existing, int|string|null $syncId, string $now, array &$stats, array &$events): void
{
    $courseId = (string) $existing['course_id'];
    $elmId = (string) ($existing['elm_course_id'] ?? '');

    // Excluded from the sync by a person: the admin owns its presence, so the
    // sweep never touches it — published or not. This is the legacy exemption
    // (elm-course-sync skipped HubIncludeSync='no' courses), checked before
    // persistence as legacy did: its persist state is left alone too. Needed
    // for courses the processed feed can never carry (e.g. Annual Review, no
    // partner keyword) that must stay on the hub anyway.
    if (isExcludedFromSync($existing)) {
        recordExcludedSkip($db, $existing, $syncId, $stats, $events, 'Course not in PSA Learning System feed but excluded from the sync — left untouched');
        return;
    }

    if ((int) ($existing['hub_persistent'] ?? 0) === 1) {
        $oldState = (string) ($existing['hub_persist_state'] ?? '');
        if ($oldState === 'inactive') {
            return;
        }
        $db->prepare("UPDATE courses SET hub_persist_state = 'inactive', modified_at = :modified WHERE course_id = :course_id")
            ->execute([':course_id' => $courseId, ':modified' => $now]);
        $stats['persisted_inactive']++;
        if ($syncId !== null) {
            logCourseChange($db, $syncId, $courseId, $elmId, (string) $existing['course_name'], 'persisted_inactive', 'hub_persist_state', $oldState, 'inactive', 'Course no longer in feed but marked for persistence');
        }
        $events[] = ['type' => 'persisted_inactive', 'course_id' => $courseId, 'course_name' => $existing['course_name']];
        return;
    }

    if ((int) ($existing['hub_published'] ?? 0) === 0) {
        return; // already off the hub — nothing to remove
    }

    $db->prepare("UPDATE courses SET hub_published = 0, modified_at = :modified WHERE course_id = :course_id")
        ->execute([':course_id' => $courseId, ':modified' => $now]);
    $stats['removed_from_hub']++;
    if ($syncId !== null) {
        logCourseChange($db, $syncId, $courseId, $elmId, (string) $existing['course_name'], 'removed_from_hub', 'hub_published', '1', '0', 'Course no longer in PSA Learning System feed but kept active');
    }
    $events[] = ['type' => 'removed_from_hub', 'course_id' => $courseId, 'course_name' => $existing['course_name']];
}
