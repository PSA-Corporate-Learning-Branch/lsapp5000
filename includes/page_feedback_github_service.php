<?php

require_once __DIR__ . '/app_settings.php';
require_once __DIR__ . '/github_client.php';
require_once __DIR__ . '/page_feedback_service.php';

/**
 * Is GitHub sync currently enabled for page feedback?
 */
function isPageFeedbackGitHubEnabled(): bool
{
    return getAppSetting('page_feedback_enabled') === '1';
}

/**
 * Resolve the GitHub repo for a given page path.
 *
 * Phase 2 reads the global default. Phase 4's per-path repo map is not
 * implemented; the function signature stays stable so callers don't change.
 *
 * @return array{owner: string, repo: string}|array{} Empty array when not configured.
 */
function resolvePageFeedbackGitHubRepo(PDO $db, string $pagePath): array
{
    $owner = trim((string)getAppSetting('page_feedback_github_owner'));
    $repo = trim((string)getAppSetting('page_feedback_github_repo'));
    if ($owner === '' || $repo === '') {
        return [];
    }

    return ['owner' => $owner, 'repo' => $repo];
}

/**
 * Build the GitHub issue title for a thread.
 *
 * Pattern: "[Page Feedback] {page_title}: {note_title}"
 * Falls back gracefully when either piece is missing.
 */
function buildPageFeedbackIssueTitle(array $thread): string
{
    $pageTitle = trim((string)($thread['page_title'] ?? ''));
    $noteTitle = trim((string)($thread['note_title'] ?? ''));

    $heading = $pageTitle !== '' ? $pageTitle : trim((string)($thread['page_path'] ?? ''));
    if ($heading === '') {
        $heading = 'Page';
    }

    if ($noteTitle === '') {
        return '[Page Feedback] ' . $heading;
    }

    return '[Page Feedback] ' . $heading . ': ' . $noteTitle;
}

/**
 * Build the GitHub issue body Markdown for a thread.
 */
function buildPageFeedbackIssueBody(array $thread): string
{
    $lines = [];
    $lines[] = '## LSApp Page Feedback';
    $lines[] = '';
    $lines[] = '**Page:** `' . ($thread['page_path'] ?? '') . '`  ';
    $lines[] = '**Full URL:** `' . ($thread['page_url'] ?? '') . '`  ';
    $lines[] = '**Page Title:** `' . ($thread['page_title'] ?? '') . '`  ';
    $lines[] = '**Created By:** `' . ($thread['created_by'] ?? '') . '`  ';
    $lines[] = '**Priority:** `' . ($thread['priority'] ?? '') . '`  ';
    $lines[] = '**Status:** `' . ($thread['status'] ?? '') . '`';
    $lines[] = '';
    $lines[] = '**Anchor Selector:** `' . ($thread['selector'] ?? '') . '`  ';
    $lines[] = '**Anchor Text:** `' . ($thread['selector_text'] ?? '') . '`  ';
    $lines[] = '**Coordinates:** `' . (int)($thread['x'] ?? 0) . ',' . (int)($thread['y'] ?? 0) . '`  ';
    $lines[] = '**Viewport:** `' . (int)($thread['viewport_width'] ?? 0) . 'x' . (int)($thread['viewport_height'] ?? 0) . '`  ';
    $lines[] = '**Scroll Offset:** `' . (int)($thread['scroll_x'] ?? 0) . ',' . (int)($thread['scroll_y'] ?? 0) . '`';
    $lines[] = '';
    $lines[] = '## Feedback';
    $lines[] = '';
    $lines[] = (string)($thread['note_body'] ?? '');
    $lines[] = '';
    $lines[] = '---';
    $lines[] = 'LSApp Thread ID: `' . (int)($thread['id'] ?? 0) . '`  ';
    $lines[] = 'LSApp Site Key: `' . ($thread['site_key'] ?? '') . '`';

    return implode("\n", $lines);
}

/**
 * Build the labels list for a thread issue.
 *
 * Default labels come from `page_feedback_github_labels_default`. We always
 * append `page:{normalized_path}` and `priority:{priority}`.
 */
function buildPageFeedbackIssueLabels(array $thread): array
{
    $defaults = (string)getAppSetting('page_feedback_github_labels_default');
    $labels = [];
    foreach (explode(',', $defaults) as $label) {
        $label = trim($label);
        if ($label !== '') {
            $labels[] = $label;
        }
    }
    if ($labels === []) {
        $labels = ['page-feedback', 'lsapp'];
    }

    $labels[] = 'page:' . normalizePageFeedbackLabelPath((string)($thread['page_path'] ?? ''));
    $labels[] = 'priority:' . (string)($thread['priority'] ?? 'normal');

    return array_values(array_unique($labels));
}

/**
 * Normalize a page path for use in a GitHub label.
 *
 * Strips the leading slash, replaces remaining slashes with dashes, lowercases,
 * and truncates to 40 chars (GitHub allows 50 total — leaves room for the
 * "page:" prefix).
 */
function normalizePageFeedbackLabelPath(string $pagePath): string
{
    $value = trim($pagePath);
    $value = ltrim($value, '/');
    if ($value === '') {
        $value = 'home';
    }
    $value = strtolower($value);
    $value = str_replace('/', '-', $value);
    if (strlen($value) > 40) {
        $value = substr($value, 0, 40);
    }
    return $value;
}

/**
 * Push a thread to GitHub: create a new issue if not yet linked, otherwise
 * patch the existing issue. Returns the same envelope shape as the GitHub
 * client helpers.
 */
function pushPageFeedbackThreadToGitHub(PDO $db, int $threadId): array
{
    if (!isPageFeedbackGitHubEnabled()) {
        return [
            'ok' => false,
            'error' => 'disabled',
            'http_status' => null,
            'message' => 'Page feedback GitHub sync is disabled.',
            'github_response' => null,
        ];
    }

    $thread = getPageFeedbackThread($db, $threadId);
    if ($thread === null) {
        return [
            'ok' => false,
            'error' => 'not_found',
            'http_status' => null,
            'message' => 'Feedback thread not found.',
            'github_response' => null,
        ];
    }

    $repo = resolvePageFeedbackGitHubRepo($db, (string)($thread['page_path'] ?? ''));
    if ($repo === []) {
        markPageFeedbackThreadSyncStatus($db, $threadId, 'error', 'GitHub repo not configured.');
        return [
            'ok' => false,
            'error' => 'not_configured',
            'http_status' => null,
            'message' => 'Page feedback GitHub repo is not configured.',
            'github_response' => null,
        ];
    }

    $title = buildPageFeedbackIssueTitle($thread);
    $body = buildPageFeedbackIssueBody($thread);
    $labels = buildPageFeedbackIssueLabels($thread);

    $issueNumber = (int)($thread['github_issue_number'] ?? 0);

    if ($issueNumber > 0) {
        $payload = [
            'title' => $title,
            'body' => $body,
            'labels' => $labels,
            'state' => mapPageFeedbackStatusToGitHubState((string)($thread['status'] ?? 'open')),
        ];
        $result = updateGitHubIssue($repo['owner'], $repo['repo'], $issueNumber, $payload);
    } else {
        $payload = ['title' => $title, 'body' => $body, 'labels' => $labels];
        $endpoint = '/repos/' . urlencode($repo['owner']) . '/' . urlencode($repo['repo']) . '/issues';
        $raw = githubApiRequestRaw('POST', $endpoint, $payload);
        if ($raw['status'] === 201 && is_array($raw['body'])) {
            $result = ['ok' => true, 'data' => $raw['body']];
        } else {
            $result = githubFailureEnvelope($raw, 'POST issue failed');
        }
    }

    if (!$result['ok']) {
        markPageFeedbackThreadSyncStatus($db, $threadId, 'error', (string)($result['message'] ?? 'GitHub push failed.'));
        return $result;
    }

    persistPageFeedbackThreadGitHubMetadata($db, $threadId, $repo['owner'], $repo['repo'], $result['data']);

    return $result;
}

/**
 * Push every pending/error comment for a linked thread.
 *
 * Returns ['ok' => bool, 'data' => ['pushed' => int, 'failed' => int]].
 */
function pushPendingPageFeedbackComments(PDO $db, int $threadId): array
{
    if (!isPageFeedbackGitHubEnabled()) {
        return [
            'ok' => false,
            'error' => 'disabled',
            'http_status' => null,
            'message' => 'Page feedback GitHub sync is disabled.',
            'github_response' => null,
        ];
    }

    $thread = getPageFeedbackThread($db, $threadId);
    if ($thread === null) {
        return [
            'ok' => false,
            'error' => 'not_found',
            'http_status' => null,
            'message' => 'Feedback thread not found.',
            'github_response' => null,
        ];
    }

    $owner = (string)($thread['github_owner'] ?? '');
    $repo = (string)($thread['github_repo'] ?? '');
    $issueNumber = (int)($thread['github_issue_number'] ?? 0);

    if ($owner === '' || $repo === '' || $issueNumber <= 0) {
        return [
            'ok' => false,
            'error' => 'not_linked',
            'http_status' => null,
            'message' => 'Thread is not linked to a GitHub issue yet.',
            'github_response' => null,
        ];
    }

    $stmt = $db->prepare("
        SELECT *
        FROM page_feedback_comments
        WHERE thread_id = :thread_id
          AND (github_comment_id IS NULL OR github_comment_id = 0)
          AND sync_status IN ('pending', 'error')
        ORDER BY created_at ASC, id ASC
    ");
    $stmt->execute([':thread_id' => $threadId]);
    $comments = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $pushed = 0;
    $failed = 0;
    foreach ($comments as $comment) {
        $result = createGitHubIssueComment($owner, $repo, $issueNumber, (string)$comment['body']);
        if ($result['ok']) {
            persistPageFeedbackCommentGitHubMetadata($db, (int)$comment['id'], $result['data']);
            $pushed++;
        } else {
            markPageFeedbackCommentSyncStatus($db, (int)$comment['id'], 'error', (string)($result['message'] ?? 'GitHub comment push failed.'));
            $failed++;
        }
    }

    return [
        'ok' => $failed === 0,
        'data' => ['pushed' => $pushed, 'failed' => $failed],
    ];
}

/**
 * Map a local feedback status to the GitHub issue state.
 */
function mapPageFeedbackStatusToGitHubState(string $status): string
{
    return in_array($status, ['resolved', 'closed', 'archived'], true) ? 'closed' : 'open';
}

/**
 * Persist GitHub metadata after a successful create/update issue call.
 */
function persistPageFeedbackThreadGitHubMetadata(PDO $db, int $threadId, string $owner, string $repo, array $issue): void
{
    $now = date('Y-m-d H:i:s');
    $labels = [];
    foreach ((array)($issue['labels'] ?? []) as $label) {
        if (is_array($label) && isset($label['name'])) {
            $labels[] = (string)$label['name'];
        } elseif (is_string($label)) {
            $labels[] = $label;
        }
    }

    $assignees = [];
    foreach ((array)($issue['assignees'] ?? []) as $assignee) {
        if (is_array($assignee) && isset($assignee['login'])) {
            $assignees[] = (string)$assignee['login'];
        }
    }

    $stmt = $db->prepare("
        UPDATE page_feedback_threads
        SET github_owner = :owner,
            github_repo = :repo,
            github_issue_number = :issue_number,
            github_issue_url = :issue_url,
            github_issue_node_id = :node_id,
            github_state = :state,
            github_labels_json = :labels_json,
            github_assignees_json = :assignees_json,
            github_milestone_number = :milestone_number,
            github_last_synced_at = :synced_at,
            sync_status = 'synced',
            sync_error = NULL,
            updated_at = :updated_at
        WHERE id = :id
    ");
    $stmt->execute([
        ':owner' => $owner,
        ':repo' => $repo,
        ':issue_number' => (int)($issue['number'] ?? 0),
        ':issue_url' => (string)($issue['html_url'] ?? ''),
        ':node_id' => (string)($issue['node_id'] ?? ''),
        ':state' => (string)($issue['state'] ?? ''),
        ':labels_json' => $labels ? json_encode($labels) : null,
        ':assignees_json' => $assignees ? json_encode($assignees) : null,
        ':milestone_number' => isset($issue['milestone']['number']) ? (int)$issue['milestone']['number'] : null,
        ':synced_at' => $now,
        ':updated_at' => $now,
        ':id' => $threadId,
    ]);
}

/**
 * Persist GitHub metadata for a comment after a successful comment create.
 */
function persistPageFeedbackCommentGitHubMetadata(PDO $db, int $commentId, array $comment): void
{
    $now = date('Y-m-d H:i:s');
    $stmt = $db->prepare("
        UPDATE page_feedback_comments
        SET github_comment_id = :comment_id,
            github_comment_url = :comment_url,
            github_last_synced_at = :synced_at,
            sync_status = 'synced',
            sync_error = NULL,
            updated_at = :updated_at
        WHERE id = :id
    ");
    $stmt->execute([
        ':comment_id' => (int)($comment['id'] ?? 0),
        ':comment_url' => (string)($comment['html_url'] ?? ''),
        ':synced_at' => $now,
        ':updated_at' => $now,
        ':id' => $commentId,
    ]);
}

/**
 * Mark a thread's sync status (called on push failure).
 */
function markPageFeedbackThreadSyncStatus(PDO $db, int $threadId, string $status, string $error = ''): void
{
    $stmt = $db->prepare("
        UPDATE page_feedback_threads
        SET sync_status = :status,
            sync_error = :error,
            updated_at = :updated_at
        WHERE id = :id
    ");
    $stmt->execute([
        ':status' => $status,
        ':error' => $error !== '' ? $error : null,
        ':updated_at' => date('Y-m-d H:i:s'),
        ':id' => $threadId,
    ]);
}

/**
 * Mark a comment's sync status (called on push failure).
 */
function markPageFeedbackCommentSyncStatus(PDO $db, int $commentId, string $status, string $error = ''): void
{
    $stmt = $db->prepare("
        UPDATE page_feedback_comments
        SET sync_status = :status,
            sync_error = :error,
            updated_at = :updated_at
        WHERE id = :id
    ");
    $stmt->execute([
        ':status' => $status,
        ':error' => $error !== '' ? $error : null,
        ':updated_at' => date('Y-m-d H:i:s'),
        ':id' => $commentId,
    ]);
}
