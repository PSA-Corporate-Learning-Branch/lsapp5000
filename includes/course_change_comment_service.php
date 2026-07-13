<?php

/**
 * Course change-request comments (#106).
 *
 * Comments are a first-class entity stored in their own table,
 * `courses_changes_comments` — the single source of truth. They are NOT
 * written into `courses_changes_timeline`; activity feeds interleave comments
 * with timeline events at read time (course.php's activity UNION, and the
 * change-request detail sidebar). This keeps comment content in exactly one
 * place and fires exactly one audit row per comment.
 *
 * Service functions return data or ids; they never redirect, exit, or send
 * notifications — callers own flash/redirect and email side-effects.
 */

/**
 * Add a comment to a change request and bump the parent request's
 * date_modified. Returns the new comment id.
 *
 * @return array{id:int}
 */
function addChangeComment(PDO $db, string $changeid, string $comment, ?int $actorId): array
{
    $stmt = $db->prepare(
        "INSERT INTO courses_changes_comments (changeid, comment, created_by_id, created_at)
         VALUES (?, ?, ?, ?)"
    );
    $stmt->execute([$changeid, sanitizeText($comment), $actorId, time()]);
    $id = (int) $db->lastInsertId();

    $touch = $db->prepare("UPDATE courses_changes SET date_modified = ? WHERE changeid = ?");
    $touch->execute([time(), $changeid]);

    return ['id' => $id];
}

/**
 * Fetch a change request's comments for display, newest-first, with the
 * author's display name resolved from people(id).
 *
 * @return array<int,array<string,mixed>>
 */
function fetchChangeComments(PDO $db, string $changeid): array
{
    $stmt = $db->prepare(
        "SELECT cmt.id, cmt.changeid, cmt.comment, cmt.created_at, cmt.created_by_id,
                p.name AS created_by_name
         FROM courses_changes_comments cmt
         LEFT JOIN people p ON p.id = cmt.created_by_id
         WHERE cmt.changeid = ?
         ORDER BY cmt.created_at DESC, cmt.id DESC"
    );
    $stmt->execute([$changeid]);
    return $stmt->fetchAll();
}
