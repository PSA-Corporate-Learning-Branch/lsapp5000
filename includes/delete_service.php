<?php

/**
 * Delete service — the one place that executes a super-user hard delete.
 *
 * Driven entirely by the code-owned allowlist in delete_registry.php: a
 * request-supplied `type` string is resolved to a registry entry or rejected,
 * and the table/pk/teardown all come from that trusted entry — never from the
 * request. Two entry points:
 *
 *   deletePlan()    — read-only. Builds what the confirm page shows: a human
 *                     label, the dependent counts, the token to type, warnings.
 *   executeDelete() — the mutation. Server-side typed-token check, then one
 *                     transaction: manual teardown (if any) → parent DELETE
 *                     (SQLite cascades the ON DELETE CASCADE children and fires
 *                     their audit _del triggers) → commit. Non-DB side effects
 *                     (unlinking files) run best-effort AFTER commit and can
 *                     never undo a committed delete.
 *
 * Per the CLAUDE.md service contract, both return a result array and never
 * redirect or exit; delete.php dispatches on the result.
 */

require_once __DIR__ . '/delete_registry.php';
require_once __DIR__ . '/logger.php';
require_once __DIR__ . '/ical_publish_service.php';
require_once __DIR__ . '/course_publish_service.php';
require_once __DIR__ . '/open_access_publish_service.php';

/**
 * @return array{ok:bool,message?:string,type?:string,label?:string,title?:string,
 *   subtitle?:?string,pk?:string,id?:string,counts?:array<string,int>,
 *   confirm_token?:string,warnings?:string[]}
 */
function deletePlan(PDO $db, string $type, string $id): array
{
    $reg = deleteRegistryEntry($type);
    if ($reg === null) {
        return ['ok' => false, 'message' => 'Unknown delete target.', 'type' => 'danger'];
    }

    $desc = $reg['describe']($db, $id);
    if ($desc === null || empty($desc['exists'])) {
        return ['ok' => false, 'message' => ucfirst($reg['label']) . ' not found.', 'type' => 'danger'];
    }

    // Some entities refuse deletion while something still depends on them
    // (e.g. a venue with classes) — surface that instead of a confirm page.
    $blocked = deleteBlockedReason($db, $reg, $id);
    if ($blocked !== null) {
        return ['ok' => false, 'message' => $blocked, 'type' => 'danger'];
    }

    $counts = $reg['counts']($db, $id);

    $warnings = [];
    // Entity-declared warnings first (highest priority — e.g. "the GitHub repo
    // will NOT be deleted"): things the super must know beyond the row counts.
    foreach ($reg['warnings'] ?? [] as $w) {
        $warnings[] = (string)$w;
    }
    // Auto disk-file warning, driven by any count whose label mentions attachments.
    $fileCount = 0;
    foreach ($counts as $k => $n) {
        if (stripos($k, 'attachment') !== false) {
            $fileCount += (int)$n;
        }
    }
    if ($fileCount > 0) {
        $warnings[] = "$fileCount attachment file(s) will be permanently deleted from disk.";
    }
    $warnings[] = 'This cannot be undone.';

    return [
        'ok'            => true,
        'label'         => $reg['label'],
        'title'         => (string)$desc['title'],
        'subtitle'      => $desc['subtitle'] ?? null,
        'pk'            => $reg['pk'],
        'id'            => $id,
        'counts'        => $counts,
        'confirm_token' => deleteExpectedToken($reg, $id),
        'warnings'      => $warnings,
    ];
}

/**
 * @return array{message:string,type:string}
 */
function executeDelete(PDO $db, string $type, string $id, string $confirmToken): array
{
    $reg = deleteRegistryEntry($type);
    if ($reg === null) {
        return ['message' => 'Unknown delete target.', 'type' => 'danger'];
    }

    $desc = $reg['describe']($db, $id);
    if ($desc === null || empty($desc['exists'])) {
        return ['message' => ucfirst($reg['label']) . ' not found.', 'type' => 'danger'];
    }

    // Refuse if something still depends on it (re-checked here, not just in the
    // plan, so a direct POST can't bypass the block).
    $blocked = deleteBlockedReason($db, $reg, $id);
    if ($blocked !== null) {
        return ['message' => $blocked, 'type' => 'danger'];
    }

    // Typed-token check BEFORE any write. The client is not trusted — this is
    // the whole point of server-side confirmation.
    if (trim($confirmToken) !== deleteExpectedToken($reg, $id)) {
        return ['message' => 'Confirmation text did not match. Nothing was deleted.', 'type' => 'danger'];
    }

    // Capture side-effect data (e.g. on-disk file names) BEFORE the cascade
    // erases the rows it lives in.
    $collected = [];
    if (($reg['pre_collect'] ?? '') !== '') {
        $collected = $reg['pre_collect']($db, $id);
    }

    try {
        $db->beginTransaction();

        // Children that do not cascade, deleted by hand in order, before the parent.
        foreach ($reg['manual_teardown'] as $step) {
            $bind = isset($step['bind']) ? $step['bind']($id) : [$id];
            $db->prepare($step['sql'])->execute($bind);
        }

        // Table and pk come from the trusted registry entry, never the request.
        $db->prepare("DELETE FROM {$reg['table']} WHERE {$reg['pk']} = ?")->execute([$id]);

        $db->commit();
    } catch (\Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        app_log('error', 'Hard delete failed', ['type' => $type, 'id' => $id, 'error' => $e->getMessage()]);
        return ['message' => 'Delete failed; no changes were made.', 'type' => 'danger'];
    }

    // Post-commit, best-effort. A side effect that fails (a file that won't
    // unlink, a feed that won't republish) must not resurrect the committed DB
    // delete — the hook logs and carries on. Receives $db because some hooks
    // (e.g. republishing the calendar feed) need it; $collected carries data
    // captured before the delete.
    $note = '';
    if (($reg['after_commit'] ?? '') !== '') {
        $sfx = $reg['after_commit']($db, $collected);
        if (!empty($sfx['failed'])) {
            $note = " ({$sfx['failed']} file(s) could not be removed — see logs)";
        }
    }

    return ['message' => "{$reg['label']} deleted.{$note}", 'type' => 'success'];
}

/**
 * The exact string the super must type to confirm. Only 'pk' (the record's own
 * primary key) is supported today; the switch is here so a future entity can
 * confirm on a different token without touching the compare sites.
 *
 * @param array<string, mixed> $reg
 */
function deleteExpectedToken(array $reg, string $id): string
{
    return match ($reg['confirm_token']) {
        default => $id, // 'pk'
    };
}

/**
 * A refusal message if the entity may not be deleted while something still
 * depends on it (e.g. a venue referenced by classes), or null if it can go.
 * The registry names an optional `blockers` handler; entities without one
 * (leaves, or those that cascade/teardown their dependents) never block.
 *
 * @param array<string, mixed> $reg
 */
function deleteBlockedReason(PDO $db, array $reg, string $id): ?string
{
    if (($reg['blockers'] ?? '') === '') {
        return null;
    }
    return $reg['blockers']($db, $id);
}

// ── course_change_request handlers ──────────────────────────────────────────

/**
 * @return array{exists:bool,title:string,subtitle:?string}|null
 */
function deleteDescribeCourseChangeRequest(PDO $db, string $id): ?array
{
    $stmt = $db->prepare(
        "SELECT cc.changeid, cc.category, c.course_name
           FROM courses_changes cc
           LEFT JOIN courses c ON c.course_id = cc.courseid
          WHERE cc.changeid = ?"
    );
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        return null;
    }

    $subtitleParts = array_filter([$row['course_name'] ?? null, $row['category'] ?? null]);
    return [
        'exists'   => true,
        'title'    => (string)$row['changeid'],
        'subtitle' => $subtitleParts ? implode(' — ', $subtitleParts) : null,
    ];
}

/**
 * @return array<string,int>
 */
function deleteCountsCourseChangeRequest(PDO $db, string $id): array
{
    $counts = [];
    foreach ([
        'comments'        => 'courses_changes_comments',
        'timeline events' => 'courses_changes_timeline',
        'links'           => 'courses_changes_links',
        'attachments'     => 'courses_changes_files',
    ] as $label => $table) {
        $stmt = $db->prepare("SELECT COUNT(*) FROM $table WHERE changeid = ?");
        $stmt->execute([$id]);
        $counts[$label] = (int)$stmt->fetchColumn();
    }
    return $counts;
}

/**
 * Capture the on-disk basenames of this request's attachments BEFORE the
 * cascade deletes courses_changes_files.
 *
 * @return list<string>
 */
function deleteCollectFilesCourseChangeRequest(PDO $db, string $id): array
{
    $stmt = $db->prepare('SELECT filename FROM courses_changes_files WHERE changeid = ?');
    $stmt->execute([$id]);
    return $stmt->fetchAll(PDO::FETCH_COLUMN);
}

/**
 * Unlink the captured attachment files, best-effort, after the DB commit.
 * Path reconstruction and containment mirror course-changes/download-file.php.
 * Takes $db to match the after_commit hook signature; this hook does not use it.
 *
 * @param list<string> $filenames
 * @return array{unlinked:int,failed:int}
 */
function deleteUnlinkFilesCourseChangeRequest(PDO $db, array $filenames): array
{
    $uploadDir     = UPLOADS_DIR . 'course-changes' . DIRECTORY_SEPARATOR;
    $realUploadDir = realpath($uploadDir);
    $unlinked = 0;
    $failed = 0;

    foreach ($filenames as $name) {
        $realPath = realpath($uploadDir . $name);
        // Anchor containment on a separator boundary: a bare prefix test would
        // let a filename like "../course-changes-x/f" (a value the importer can
        // store verbatim) resolve into a sibling dir whose name merely starts
        // with "course-changes". str_starts_with on realUploadDir + SEP closes that.
        $inBounds = $realPath !== false && $realUploadDir !== false
            && str_starts_with($realPath, $realUploadDir . DIRECTORY_SEPARATOR)
            && is_file($realPath);
        if ($inBounds && @unlink($realPath)) {
            $unlinked++;
        } else {
            $failed++;
            app_log('error', 'Delete: could not unlink change-request attachment', ['filename' => $name]);
        }
    }
    return ['unlinked' => $unlinked, 'failed' => $failed];
}

// ── class handlers ──────────────────────────────────────────────────────────

/**
 * @return array{exists:bool,title:string,subtitle:?string}|null
 */
function deleteDescribeClass(PDO $db, string $id): ?array
{
    // course_name and the dates live denormalized on the class row (a
    // point-in-time delivery snapshot), so no join is needed.
    $stmt = $db->prepare("SELECT class_id, course_name, start_date FROM classes WHERE class_id = ?");
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        return null;
    }

    $subtitleParts = array_filter([$row['course_name'] ?? null, $row['start_date'] ?? null]);
    return [
        'exists'   => true,
        'title'    => (string)$row['class_id'],
        'subtitle' => $subtitleParts ? implode(' — ', $subtitleParts) : null,
    ];
}

/**
 * @return array<string,int>
 */
function deleteCountsClass(PDO $db, string $id): array
{
    $counts = [];
    foreach ([
        'participants'    => 'classes_people',
        'change requests' => 'classes_changes',
        'notes'           => 'classes_notes',
    ] as $label => $table) {
        $stmt = $db->prepare("SELECT COUNT(*) FROM $table WHERE class_id = ?");
        $stmt->execute([$id]);
        $counts[$label] = (int)$stmt->fetchColumn();
    }
    return $counts;
}

/**
 * Rebuild the public iCal artifact after a class is deleted so it drops out of
 * the feed. Best-effort: the class is already gone, so a publish failure is
 * logged, not fatal (the row must not come back because a file write failed).
 *
 * @param array<int|string,mixed> $collected
 * @return array{failed:int}
 */
function deleteAfterCommitClass(PDO $db, array $collected): array
{
    try {
        publishCalendarFeeds($db);
        return ['failed' => 0];
    } catch (\Throwable $e) {
        app_log('error', 'Delete: calendar feed republish failed after class delete', ['error' => $e->getMessage()]);
        return ['failed' => 0]; // don't surface as a file-removal warning
    }
}

// ── course handlers ─────────────────────────────────────────────────────────

/**
 * @return array{exists:bool,title:string,subtitle:?string}|null
 */
function deleteDescribeCourse(PDO $db, string $id): ?array
{
    $stmt = $db->prepare("SELECT course_id, course_name FROM courses WHERE course_id = ?");
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        return null;
    }
    $name = (string)($row['course_name'] ?? '');
    return [
        'exists'   => true,
        'title'    => $name !== '' ? $name : (string)$row['course_id'],
        'subtitle' => 'Course ID: ' . (string)$row['course_id'],
    ];
}

/**
 * @return array<string,int>
 */
function deleteCountsCourse(PDO $db, string $id): array
{
    // Each entry is a scoped COUNT(*) with a single ? = course_id. The
    // "change request attachments" label is deliberate: deletePlan keys the
    // on-disk file warning off any label containing "attachment".
    $queries = [
        'classes'                    => 'SELECT COUNT(*) FROM classes WHERE course_id = ?',
        'class participants'         => 'SELECT COUNT(*) FROM classes_people WHERE class_id IN (SELECT class_id FROM classes WHERE course_id = ?)',
        'cohorts'                    => 'SELECT COUNT(*) FROM cohorts WHERE course_id = ?',
        'enrollments'                => 'SELECT COUNT(*) FROM enrollments WHERE course_id = ?',
        'change requests'            => 'SELECT COUNT(*) FROM courses_changes WHERE courseid = ?',
        'scheduled sessions'         => 'SELECT COUNT(*) FROM scheduling_classes WHERE course_id = ?',
        'team members'               => 'SELECT COUNT(*) FROM courses_people WHERE course_id = ?',
        'notes'                      => 'SELECT COUNT(*) FROM courses_notes WHERE course_id = ?',
        'links'                      => 'SELECT COUNT(*) FROM courses_links WHERE course_id = ?',
        'resource reviews'           => 'SELECT COUNT(*) FROM resource_reviews WHERE course_id = ?',
        'change request attachments' => 'SELECT COUNT(*) FROM courses_changes_files WHERE changeid IN (SELECT changeid FROM courses_changes WHERE courseid = ?)',
    ];
    // Keep deletion available while the additive partner-history migration is deploying.
    if ($db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'course_partner_history'")->fetchColumn()) {
        $queries['partner assignment history'] = 'SELECT COUNT(*) FROM course_partner_history WHERE course_id = ?';
    }
    $counts = [];
    foreach ($queries as $label => $sql) {
        $stmt = $db->prepare($sql);
        $stmt->execute([$id]);
        $counts[$label] = (int)$stmt->fetchColumn();
    }
    return $counts;
}

/**
 * Capture, before the delete, everything the after_commit side effects need:
 * the repository URL (the courses row is gone by then) and the on-disk names of
 * every change-request attachment (their rows cascade away with the delete).
 *
 * @return array{repository_url:string,attachment_files:list<string>}
 */
function deleteCollectCourse(PDO $db, string $id): array
{
    $stmt = $db->prepare("SELECT repository_url FROM courses WHERE course_id = ?");
    $stmt->execute([$id]);
    $repoUrl = (string)($stmt->fetchColumn() ?: '');

    $stmt = $db->prepare(
        "SELECT filename FROM courses_changes_files
          WHERE changeid IN (SELECT changeid FROM courses_changes WHERE courseid = ?)"
    );
    $stmt->execute([$id]);
    $files = $stmt->fetchAll(PDO::FETCH_COLUMN);

    return ['repository_url' => $repoUrl, 'attachment_files' => $files];
}

/**
 * Post-commit side effects for a deleted course, all best-effort (a failure is
 * logged, never rolled back — the course is already gone):
 *  - remove the published course-site folders (private + public);
 *  - republish the open-access pages so the course's page is pruned;
 *  - republish the calendar feed so the course's now-deleted classes drop out;
 *  - unlink the change-request attachment files whose rows just cascaded away.
 * The GitHub repository is deliberately never touched.
 *
 * @param array{repository_url?:string,attachment_files?:list<string>} $collected
 * @return array{failed:int}
 */
function deleteAfterCommitCourse(PDO $db, array $collected): array
{
    // unpublishCourseRepo() re-SELECTs the (now-deleted) course row and bails, so
    // remove the dirs directly using the pre-collected repository URL.
    $repoUrl = (string)($collected['repository_url'] ?? '');
    if ($repoUrl !== '') {
        $slug = coursePublishSlug($repoUrl);
        if ($slug !== null) {
            $base = coursePublishBaseDir(null);
            foreach (COURSE_PUBLISH_TARGETS as $target) {
                try {
                    removeCoursePublishDir($base, $target, $slug);
                } catch (\Throwable $e) {
                    app_log('error', 'Delete: course publish dir removal failed', ['target' => $target, 'slug' => $slug, 'error' => $e->getMessage()]);
                }
            }
        }
    }

    try {
        publishOpenAccessPages($db);
    } catch (\Throwable $e) {
        app_log('error', 'Delete: open-access republish failed after course delete', ['error' => $e->getMessage()]);
    }

    try {
        publishCalendarFeeds($db);
    } catch (\Throwable $e) {
        app_log('error', 'Delete: ical republish failed after course delete', ['error' => $e->getMessage()]);
    }

    $files = $collected['attachment_files'] ?? [];
    $sfx = $files !== []
        ? deleteUnlinkFilesCourseChangeRequest($db, $files)
        : ['unlinked' => 0, 'failed' => 0];

    return ['failed' => $sfx['failed']];
}

// ── leaf-entity handlers (access request / resource review / venue) ──────────

/**
 * Counts handler for entities with no dependents to display.
 *
 * @return array<string,int>
 */
function deleteNoDependentCounts(PDO $db, string $id): array
{
    return [];
}

/**
 * @return array{exists:bool,title:string,subtitle:?string}|null
 */
function deleteDescribeAccessRequest(PDO $db, string $id): ?array
{
    // Deliberately not filtered by kind: both staff and partner requests are
    // deletable, and the subtitle below names which is which.
    $stmt = $db->prepare("SELECT id, idir, name, status, kind FROM access_requests WHERE id = ?");
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        return null;
    }
    $name = (string)($row['name'] ?? '');
    return [
        'exists'   => true,
        'title'    => $name !== '' ? $name : (string)$row['idir'],
        'subtitle' => 'IDIR ' . (string)$row['idir'] . ' — ' . (string)$row['status']
            . (($row['kind'] ?? 'staff') === 'partner_contact' ? ' — partner contact request' : ' — staff access request'),
    ];
}

/**
 * @return array{exists:bool,title:string,subtitle:?string}|null
 */
function deleteDescribeResourceReview(PDO $db, string $id): ?array
{
    $stmt = $db->prepare("SELECT review_id, resource_name, status FROM resource_reviews WHERE review_id = ?");
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        return null;
    }
    $name = (string)($row['resource_name'] ?? '');
    return [
        'exists'   => true,
        'title'    => $name !== '' ? $name : (string)$row['review_id'],
        'subtitle' => (string)$row['status'],
    ];
}

/**
 * @return array{exists:bool,title:string,subtitle:?string}|null
 */
function deleteDescribeVenue(PDO $db, string $id): ?array
{
    $stmt = $db->prepare("SELECT venue_id, venue_name FROM venues WHERE venue_id = ?");
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        return null;
    }
    $name = (string)($row['venue_name'] ?? '');
    return [
        'exists'   => true,
        'title'    => $name !== '' ? $name : ('Venue ' . (string)$row['venue_id']),
        'subtitle' => 'Venue ID: ' . (string)$row['venue_id'],
    ];
}

/**
 * @return array{exists:bool,title:string,subtitle:?string}|null
 */
function deleteDescribeDevelopmentPartner(PDO $db, string $id): ?array
{
    $stmt = $db->prepare("SELECT id, name, type FROM development_partners WHERE id = ?");
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        return null;
    }
    $name = (string)($row['name'] ?? '');
    return [
        'exists'   => true,
        'title'    => $name !== '' ? $name : ('Partner ' . (string)$row['id']),
        'subtitle' => 'Type: ' . (string)$row['type'],
    ];
}

/**
 * @return array<string,int>
 */
function deleteCountsDevelopmentPartner(PDO $db, string $id): array
{
    $stmt = $db->prepare("SELECT COUNT(*) FROM courses_development_partners WHERE development_partner_id = ?");
    $stmt->execute([$id]);
    return ['course links' => (int)$stmt->fetchColumn()];
}

/**
 * A venue may not be deleted while any class references it. Classes keep a
 * denormalized venue_name snapshot, so the venue row itself is safe to remove —
 * but only once nothing points at it, to avoid orphaning venue_id links.
 */
function deleteBlockersVenue(PDO $db, string $id): ?string
{
    $stmt = $db->prepare("SELECT COUNT(*) FROM classes WHERE venue_id = ?");
    $stmt->execute([$id]);
    $n = (int)$stmt->fetchColumn();
    if ($n > 0) {
        return "Cannot delete this venue: {$n} class" . ($n === 1 ? '' : 'es')
            . ' still reference' . ($n === 1 ? 's' : '') . ' it. Reassign or clear those classes first.';
    }
    return null;
}
