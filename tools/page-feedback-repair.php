<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Page Feedback Repair — retries errored sync rows and verifies linked
 * issues still exist on GitHub. Threads whose remote issue is gone get
 * downgraded to `orphaned`.
 *
 * Usage:
 *   php tools/page-feedback-repair.php
 *   php tools/page-feedback-repair.php --dry-run
 *   php tools/page-feedback-repair.php --batch=20
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/page_feedback_service.php';
require_once __DIR__ . '/../includes/page_feedback_github_service.php';
require_once __DIR__ . '/page-feedback-push.php';

/**
 * Run a repair pass against the database.
 *
 * @return array{processed:int,failed:int,thread_ids:array<int,int>,orphaned:int,errors:array<int,string>}
 */
function runPageFeedbackRepair(PDO $db, bool $dryRun = false, int $batchSize = 50): array
{
    $startedAt = date('Y-m-d H:i:s');
    $runId = null;
    if (!$dryRun) {
        $insert = $db->prepare("
            INSERT INTO page_feedback_sync_runs (direction, status, started_at, items_processed, items_failed)
            VALUES ('repair', 'running', :started_at, 0, 0)
        ");
        $insert->execute([':started_at' => $startedAt]);
        $runId = (int)$db->lastInsertId();
    }

    $processed = 0;
    $failed = 0;
    $orphaned = 0;
    $threadIds = [];
    $errors = [];

    if (!isPageFeedbackGitHubEnabled()) {
        $log = ['skipped' => 'feature_disabled'];
        if ($runId) {
            finalizePageFeedbackSyncRun($db, $runId, 'success', 0, 0, $log);
        }
        return [
            'processed' => 0,
            'failed' => 0,
            'thread_ids' => [],
            'orphaned' => 0,
            'errors' => [],
        ];
    }

    $stmt = $db->prepare("
        SELECT id
        FROM page_feedback_threads
        WHERE github_issue_number IS NOT NULL
          AND github_issue_number > 0
          AND sync_status IN ('error', 'orphaned')
        ORDER BY updated_at ASC, id ASC
        LIMIT :batch
    ");
    $stmt->bindValue(':batch', $batchSize, PDO::PARAM_INT);
    $stmt->execute();
    $threads = $stmt->fetchAll(PDO::FETCH_COLUMN);

    foreach ($threads as $threadId) {
        $threadId = (int)$threadId;
        $threadIds[] = $threadId;
        if ($dryRun) {
            $processed++;
            continue;
        }

        $result = repairPageFeedbackThreadSync($db, $threadId);
        if (!$result['ok']) {
            $failed++;
            $errors[$threadId] = (string)($result['message'] ?? 'unknown error');
            if (($result['error'] ?? '') === 'not_found') {
                $orphaned++;
            }
            continue;
        }
        $processed++;
    }

    if ($runId) {
        $status = $failed === 0 ? 'success' : ($processed > 0 ? 'partial' : 'error');
        finalizePageFeedbackSyncRun($db, $runId, $status, $processed, $failed, [
            'thread_ids' => $threadIds,
            'orphaned' => $orphaned,
            'errors' => $errors,
        ]);
    }

    return [
        'processed' => $processed,
        'failed' => $failed,
        'thread_ids' => $threadIds,
        'orphaned' => $orphaned,
        'errors' => $errors,
    ];
}

if (basename(__FILE__) === basename($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    $options = getopt('', ['dry-run', 'batch::']);
    $dryRun = isset($options['dry-run']);
    $batchSize = isset($options['batch']) && $options['batch'] !== false ? max(1, (int)$options['batch']) : 50;

    $result = runPageFeedbackRepair($db, $dryRun, $batchSize);
    echo "page-feedback-repair: processed={$result['processed']} failed={$result['failed']}";
    echo " orphaned={$result['orphaned']}";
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
