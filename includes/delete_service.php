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

    $counts = $reg['counts']($db, $id);

    $warnings = [];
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

    // Post-commit, best-effort. A file that will not unlink must not resurrect
    // the committed DB delete — log and carry on.
    $note = '';
    if (($reg['after_commit'] ?? '') !== '') {
        $sfx = $reg['after_commit']($collected);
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
 *
 * @param list<string> $filenames
 * @return array{unlinked:int,failed:int}
 */
function deleteUnlinkFilesCourseChangeRequest(array $filenames): array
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
