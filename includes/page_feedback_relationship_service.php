<?php

/**
 * Page-feedback thread relationships.
 *
 * Mirrors GitHub Issues' Relationships panel:
 *  - parent: a thread points up at one parent (UI also exposes the
 *    "sub-issues" inverse).
 *  - blocks: a thread declares it blocks one or more others ("blocked
 *    by" is the inverse).
 *
 * Only the "forward" half of each pair is stored; the inverse view is
 * computed on read so we don't have to keep two rows in lockstep.
 *
 * Phase 7 ships local-only — github_synced stays at 0. The GraphQL
 * mirror lands in a follow-up.
 */

const PAGE_FEEDBACK_RELATIONSHIP_TYPES = ['parent', 'blocks'];

function validatePageFeedbackRelationshipType(string $type): string
{
    $type = strtolower(trim($type));
    if (!in_array($type, PAGE_FEEDBACK_RELATIONSHIP_TYPES, true)) {
        throw new InvalidArgumentException('Invalid relationship type.');
    }
    return $type;
}

/**
 * Add a relationship row.
 *
 * Validation:
 *  - source_id != target_id
 *  - both threads exist
 *  - type is allowed
 *  - no duplicate (UNIQUE constraint also covers this)
 *  - source can have at most one 'parent'
 *  - 'parent' chain must remain acyclic
 *
 * Returns the inserted row.
 */
function addPageFeedbackRelationship(PDO $db, int $sourceId, int $targetId, string $type, string $userId): array
{
    $type = validatePageFeedbackRelationshipType($type);

    if ($sourceId === $targetId) {
        throw new InvalidArgumentException('A thread cannot relate to itself.');
    }

    $stmt = $db->prepare("SELECT id FROM page_feedback_threads WHERE id IN (:a, :b)");
    $stmt->execute([':a' => $sourceId, ':b' => $targetId]);
    $found = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    if (count(array_unique($found)) !== 2) {
        throw new InvalidArgumentException('Both threads must exist.');
    }

    if ($type === 'parent') {
        // One parent per source. The UNIQUE(source, target, type) index
        // can't enforce this on its own — different (source, parent)
        // pairs would collide if the user tried to attach a second.
        $existing = $db->prepare("SELECT id FROM page_feedback_relationships WHERE source_id = :s AND type = 'parent' LIMIT 1");
        $existing->execute([':s' => $sourceId]);
        if ($existing->fetchColumn() !== false) {
            throw new InvalidArgumentException('Thread already has a parent.');
        }

        if (pageFeedbackRelationshipWouldCycle($db, $sourceId, $targetId, 'parent')) {
            throw new InvalidArgumentException('Adding this parent would create a cycle.');
        }
    }

    if ($type === 'blocks') {
        // Block chains form a DAG by intent — A blocks B, B blocks A is
        // a deadlock and should be rejected. Same walking algorithm as
        // parent: from the proposed target, follow outgoing 'blocks'
        // edges. If we land on the source, we'd close a cycle.
        if (pageFeedbackRelationshipWouldCycle($db, $sourceId, $targetId, 'blocks')) {
            throw new InvalidArgumentException('Adding this block would create a cycle.');
        }
    }

    $insert = $db->prepare("
        INSERT INTO page_feedback_relationships (source_id, target_id, type, created_by)
        VALUES (:source_id, :target_id, :type, :created_by)
    ");
    try {
        $insert->execute([
            ':source_id' => $sourceId,
            ':target_id' => $targetId,
            ':type' => $type,
            ':created_by' => $userId,
        ]);
    } catch (PDOException $e) {
        if (str_contains(strtolower($e->getMessage()), 'unique')) {
            throw new InvalidArgumentException('That relationship already exists.');
        }
        throw $e;
    }

    $row = $db->prepare("SELECT * FROM page_feedback_relationships WHERE id = :id");
    $row->execute([':id' => (int)$db->lastInsertId()]);
    $inserted = $row->fetch(PDO::FETCH_ASSOC) ?: [];

    // Best-effort GraphQL mirror. The local row is already committed —
    // failures get logged onto the row's sync_error and retried by the
    // cron, never bubbled up. github_service is required just-in-time
    // to avoid a circular include during test bootstrap.
    if ($inserted) {
        require_once __DIR__ . '/page_feedback_github_service.php';
        if (isPageFeedbackGitHubEnabled()) {
            try {
                pushPageFeedbackRelationshipToGitHub($db, (int)$inserted['id']);
            } catch (Throwable $e) {
                error_log('page_feedback relationship push failed: ' . $e->getMessage());
            }
            // Re-read so the caller sees the updated sync state.
            $row->execute([':id' => (int)$inserted['id']]);
            $inserted = $row->fetch(PDO::FETCH_ASSOC) ?: $inserted;
        }
    }

    return $inserted;
}

/**
 * Would adding $sourceId -> $targetId of $type close a cycle?
 *
 * Walks outgoing edges of $type starting at $targetId. Parent has at
 * most one outgoing edge per node (single-parent rule), but blocks
 * fans out — BFS handles both. Visited-set guards against malformed
 * pre-existing cycles in the data.
 */
function pageFeedbackRelationshipWouldCycle(PDO $db, int $sourceId, int $targetId, string $type): bool
{
    if ($targetId === $sourceId) {
        return true;
    }
    $stmt = $db->prepare("SELECT target_id FROM page_feedback_relationships WHERE source_id = :s AND type = :type");
    $queue = [$targetId];
    $visited = [];
    while ($queue !== []) {
        $node = (int)array_shift($queue);
        if (isset($visited[$node])) {
            continue;
        }
        $visited[$node] = true;
        if ($node === $sourceId) {
            return true;
        }
        $stmt->execute([':s' => $node, ':type' => $type]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $next) {
            $queue[] = (int)$next;
        }
    }
    return false;
}

/**
 * Delete a relationship row.
 *
 * `$pushToGitHub = false` is for pull-driven deletes: when the reconciler
 * detects that GitHub has already removed the relationship, it deletes
 * the local row to match but must NOT fire the inverse mutation back to
 * GitHub — that would round-trip a redundant remove for a relationship
 * GitHub already doesn't have, surfacing as a false sync error.
 */
function removePageFeedbackRelationship(PDO $db, int $relationshipId, bool $pushToGitHub = true): bool
{
    // Capture node_ids before the DELETE — the inverse GraphQL mutation
    // needs both, and once the row is gone the JOIN-based lookup in
    // pushPageFeedbackRelationshipToGitHub() can't recover them.
    $captured = null;
    if ($pushToGitHub) {
        $captureStmt = $db->prepare("
            SELECT r.type,
                   s.github_issue_node_id AS source_node,
                   t.github_issue_node_id AS target_node
            FROM page_feedback_relationships r
            JOIN page_feedback_threads s ON s.id = r.source_id
            JOIN page_feedback_threads t ON t.id = r.target_id
            WHERE r.id = :id
        ");
        $captureStmt->execute([':id' => $relationshipId]);
        $row = $captureStmt->fetch(PDO::FETCH_ASSOC);
        if ($row && !empty($row['source_node']) && !empty($row['target_node'])) {
            $captured = [
                'source_node' => (string)$row['source_node'],
                'target_node' => (string)$row['target_node'],
                'type' => (string)$row['type'],
            ];
        }
    }

    $stmt = $db->prepare("DELETE FROM page_feedback_relationships WHERE id = :id");
    $stmt->execute([':id' => $relationshipId]);
    $deleted = $stmt->rowCount() > 0;

    if ($deleted && $captured !== null) {
        require_once __DIR__ . '/page_feedback_github_service.php';
        if (isPageFeedbackGitHubEnabled()) {
            try {
                removePageFeedbackRelationshipFromGitHub($captured);
            } catch (Throwable $e) {
                error_log('page_feedback relationship remove push failed: ' . $e->getMessage());
            }
        }
    }

    return $deleted;
}

/**
 * Resolve all four relationship views for a thread.
 *
 * Returns:
 *   parent       => row|null     (this thread's parent)
 *   sub_issues   => row[]        (threads whose parent is this one)
 *   blocks       => row[]        (this thread blocks these)
 *   blocked_by   => row[]        (these threads block this one)
 *
 * Each row is augmented with the related thread's note_title /
 * note_body / status / priority / github_issue_number so the caller
 * doesn't need a second query per row.
 */
function listPageFeedbackRelationships(PDO $db, int $threadId): array
{
    $select = "
        SELECT r.*,
               t.id AS related_thread_id,
               t.note_title AS related_note_title,
               t.note_body AS related_note_body,
               t.status AS related_status,
               t.priority AS related_priority,
               t.original_text AS related_original_text,
               t.github_issue_number AS related_github_issue_number,
               t.github_issue_url AS related_github_issue_url
    ";

    $parentStmt = $db->prepare("$select
        FROM page_feedback_relationships r
        JOIN page_feedback_threads t ON t.id = r.target_id
        WHERE r.source_id = :id AND r.type = 'parent'
        LIMIT 1
    ");
    $parentStmt->execute([':id' => $threadId]);
    $parent = $parentStmt->fetch(PDO::FETCH_ASSOC) ?: null;

    $subStmt = $db->prepare("$select
        FROM page_feedback_relationships r
        JOIN page_feedback_threads t ON t.id = r.source_id
        WHERE r.target_id = :id AND r.type = 'parent'
        ORDER BY t.created_at DESC, t.id DESC
    ");
    $subStmt->execute([':id' => $threadId]);
    $subIssues = $subStmt->fetchAll(PDO::FETCH_ASSOC);

    $blocksStmt = $db->prepare("$select
        FROM page_feedback_relationships r
        JOIN page_feedback_threads t ON t.id = r.target_id
        WHERE r.source_id = :id AND r.type = 'blocks'
        ORDER BY t.created_at DESC, t.id DESC
    ");
    $blocksStmt->execute([':id' => $threadId]);
    $blocks = $blocksStmt->fetchAll(PDO::FETCH_ASSOC);

    $blockedByStmt = $db->prepare("$select
        FROM page_feedback_relationships r
        JOIN page_feedback_threads t ON t.id = r.source_id
        WHERE r.target_id = :id AND r.type = 'blocks'
        ORDER BY t.created_at DESC, t.id DESC
    ");
    $blockedByStmt->execute([':id' => $threadId]);
    $blockedBy = $blockedByStmt->fetchAll(PDO::FETCH_ASSOC);

    return [
        'parent' => $parent,
        'sub_issues' => $subIssues,
        'blocks' => $blocks,
        'blocked_by' => $blockedBy,
    ];
}

/**
 * Sub-issue rollup keyed by parent_id. Each entry is
 * ['total' => N, 'done' => M] where done = closed + archived. Threads
 * with no sub-issues are omitted, so callers can do a cheap isset()
 * check before rendering the badge.
 *
 * @return array<int, array{total:int, done:int}>
 */
function listPageFeedbackSubIssueRollup(PDO $db): array
{
    $rows = $db->query("
        SELECT r.target_id AS parent_id,
               COUNT(*) AS total,
               SUM(CASE WHEN child.status IN ('closed', 'archived') THEN 1 ELSE 0 END) AS done
        FROM page_feedback_relationships r
        JOIN page_feedback_threads child ON child.id = r.source_id
        WHERE r.type = 'parent'
        GROUP BY r.target_id
    ")->fetchAll(PDO::FETCH_ASSOC);

    $out = [];
    foreach ($rows as $row) {
        $out[(int)$row['parent_id']] = [
            'total' => (int)$row['total'],
            'done' => (int)$row['done'],
        ];
    }
    return $out;
}

/**
 * IDs of threads that have at least one open (non-closed/archived)
 * blocking thread pointing at them. Used to render the "Blocked"
 * badge on the kanban without per-card queries.
 *
 * @return int[]
 */
function listPageFeedbackBlockedThreadIds(PDO $db): array
{
    $rows = $db->query("
        SELECT DISTINCT r.target_id
        FROM page_feedback_relationships r
        JOIN page_feedback_threads blocker ON blocker.id = r.source_id
        WHERE r.type = 'blocks'
          AND blocker.status NOT IN ('closed', 'archived')
    ")->fetchAll(PDO::FETCH_COLUMN);

    return array_map('intval', $rows);
}
