<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Page Feedback Push — refreshes already-linked threads and pushes
 * pending/error comments to GitHub Issues.
 *
 * Initial issue creation is gated behind an admin clicking
 * "Create GitHub Issue" on the thread view: the cron only operates on
 * threads that already carry a github_issue_number. Otherwise every
 * trivial pin would be auto-published as a GitHub issue.
 *
 * Usage:
 *   php tools/page-feedback-push.php
 *   php tools/page-feedback-push.php --dry-run
 *   php tools/page-feedback-push.php --batch=20
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/page_feedback_service.php';
require_once __DIR__ . '/../includes/page_feedback_github_service.php';

/**
 * Run a push pass against the database.
 *
 * @return array{processed:int,failed:int,thread_ids:array<int,int>,errors:array<int,string>}
 */
function runPageFeedbackPush(PDO $db, bool $dryRun = false, int $batchSize = 50): array
{
    $startedAt = date('Y-m-d H:i:s');
    $runId = null;
    if (!$dryRun) {
        $insert = $db->prepare("
            INSERT INTO page_feedback_sync_runs (direction, status, started_at, items_processed, items_failed)
            VALUES ('push', 'running', :started_at, 0, 0)
        ");
        $insert->execute([':started_at' => $startedAt]);
        $runId = (int)$db->lastInsertId();
    }

    $processed = 0;
    $failed = 0;
    $threadIds = [];
    $errors = [];

    if (!isPageFeedbackGitHubEnabled()) {
        $log = ['skipped' => 'feature_disabled'];
        if ($runId) {
            finalizePageFeedbackSyncRun($db, $runId, 'success', 0, 0, $log);
        }
        return ['processed' => 0, 'failed' => 0, 'thread_ids' => [], 'errors' => []];
    }

    // Only refresh threads that have already been pushed to GitHub.
    // Unlinked threads (no github_issue_number) are deliberately
    // ignored — admins create the GitHub issue from the thread view.
    $stmt = $db->prepare("
        SELECT id
        FROM page_feedback_threads
        WHERE sync_status IN ('pending', 'error')
          AND status NOT IN ('archived')
          AND github_issue_number IS NOT NULL
          AND github_issue_number > 0
        ORDER BY updated_at ASC, id ASC
        LIMIT :batch
    ");
    $stmt->bindValue(':batch', $batchSize, PDO::PARAM_INT);
    $stmt->execute();
    $pending = $stmt->fetchAll(PDO::FETCH_COLUMN);

    foreach ($pending as $threadId) {
        $threadId = (int)$threadId;
        $threadIds[] = $threadId;
        if ($dryRun) {
            $processed++;
            continue;
        }

        $pushResult = pushPageFeedbackThreadToGitHub($db, $threadId);
        if (!$pushResult['ok']) {
            $failed++;
            $errors[$threadId] = (string)($pushResult['message'] ?? 'unknown error');
            continue;
        }
        pushPendingPageFeedbackComments($db, $threadId);
        $processed++;
    }

    // Push pending comments on already-linked threads, even if the thread
    // itself didn't need a refresh. Skip orphaned threads so a deleted
    // remote issue doesn't make every run fail.
    $linkedStmt = $db->prepare("
        SELECT DISTINCT t.id
        FROM page_feedback_threads t
        JOIN page_feedback_comments c ON c.thread_id = t.id
        WHERE t.github_issue_number IS NOT NULL
          AND t.github_issue_number > 0
          AND (c.github_comment_id IS NULL OR c.github_comment_id = 0)
          AND c.sync_status IN ('pending', 'error')
          AND t.status NOT IN ('archived')
          AND t.sync_status NOT IN ('orphaned')
        LIMIT :batch
    ");
    $linkedStmt->bindValue(':batch', $batchSize, PDO::PARAM_INT);
    $linkedStmt->execute();
    foreach ($linkedStmt->fetchAll(PDO::FETCH_COLUMN) as $threadId) {
        $threadId = (int)$threadId;
        if (in_array($threadId, $threadIds, true)) {
            continue;
        }
        $threadIds[] = $threadId;
        if ($dryRun) {
            $processed++;
            continue;
        }
        $commentsResult = pushPendingPageFeedbackComments($db, $threadId);
        if (!($commentsResult['ok'] ?? false)) {
            $failed++;
            $errors[$threadId] = 'comment push failed';
            continue;
        }
        $processed++;
    }

    // Push pending relationship rows. A relationship is eligible when
    // both threads are linked (have github_issue_node_id), neither
    // archived, and github_synced is still 0. The synchronous push
    // hook on add already handles the immediate case — this catches
    // rows where the thread wasn't linked yet at add time, or where
    // the synchronous push failed transiently.
    $relStmt = $db->prepare("
        SELECT r.id
        FROM page_feedback_relationships r
        JOIN page_feedback_threads s ON s.id = r.source_id
        JOIN page_feedback_threads t ON t.id = r.target_id
        WHERE r.github_synced = 0
          AND s.github_issue_node_id IS NOT NULL AND s.github_issue_node_id <> ''
          AND t.github_issue_node_id IS NOT NULL AND t.github_issue_node_id <> ''
          AND s.status NOT IN ('archived')
          AND t.status NOT IN ('archived')
        ORDER BY r.id ASC
        LIMIT :batch
    ");
    $relStmt->bindValue(':batch', $batchSize, PDO::PARAM_INT);
    $relStmt->execute();
    foreach ($relStmt->fetchAll(PDO::FETCH_COLUMN) as $relId) {
        $relId = (int)$relId;
        if ($dryRun) {
            $processed++;
            continue;
        }
        $pushResult = pushPageFeedbackRelationshipToGitHub($db, $relId);
        if ($pushResult['ok']) {
            $processed++;
        } else {
            $failed++;
            $errors['rel_' . $relId] = (string)($pushResult['message'] ?? 'relationship push failed');
        }
    }

    if ($runId) {
        $status = $failed === 0 ? 'success' : ($processed > 0 ? 'partial' : 'error');
        finalizePageFeedbackSyncRun($db, $runId, $status, $processed, $failed, [
            'thread_ids' => $threadIds,
            'errors' => $errors,
        ]);
    }

    return [
        'processed' => $processed,
        'failed' => $failed,
        'thread_ids' => $threadIds,
        'errors' => $errors,
    ];
}

function finalizePageFeedbackSyncRun(PDO $db, int $runId, string $status, int $processed, int $failed, array $log): void
{
    $stmt = $db->prepare("
        UPDATE page_feedback_sync_runs
        SET status = :status,
            finished_at = :finished_at,
            items_processed = :processed,
            items_failed = :failed,
            log_json = :log_json
        WHERE id = :id
    ");
    $stmt->execute([
        ':status' => $status,
        ':finished_at' => date('Y-m-d H:i:s'),
        ':processed' => $processed,
        ':failed' => $failed,
        ':log_json' => json_encode($log),
        ':id' => $runId,
    ]);
}

if (basename(__FILE__) === basename($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    $options = getopt('', ['dry-run', 'batch::']);
    $dryRun = isset($options['dry-run']);
    $batchSize = isset($options['batch']) && $options['batch'] !== false ? max(1, (int)$options['batch']) : 50;

    $result = runPageFeedbackPush($db, $dryRun, $batchSize);
    echo "page-feedback-push: processed={$result['processed']} failed={$result['failed']}";
    if ($dryRun) {
        echo ' (dry-run)';
    }
    echo "\n";
    if ($result['errors'] !== []) {
        foreach ($result['errors'] as $threadId => $error) {
            echo "  thread #{$threadId}: {$error}\n";
        }
    }
    exit($result['failed'] > 0 ? 1 : 0);
}
