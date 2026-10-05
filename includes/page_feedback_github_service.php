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
 *
 * @param array<string, mixed> $thread
 */
function buildPageFeedbackIssueTitle(array $thread): string
{
    $pageTitle = trim((string)($thread['page_title'] ?? ''));
    $noteTitle = trim((string)($thread['note_title'] ?? ''));

    $heading = $pageTitle !== '' ? $pageTitle : trim((string)($thread['page_path'] ?? ''));
    if ($heading === '') {
        $heading = 'Page';
    }

    // When the user didn't supply a title, fall back to "Suggested edit"
    // for edit-suggestion pins so the issue subject isn't a bare page name.
    if ($noteTitle === '' && trim((string)($thread['original_text'] ?? '')) !== '') {
        $noteTitle = 'Suggested edit';
    }

    if ($noteTitle === '') {
        return '[Page Feedback] ' . $heading;
    }

    return '[Page Feedback] ' . $heading . ': ' . $noteTitle;
}

/**
 * Build the GitHub issue body Markdown for a thread.
 *
 * The PDO handle is optional so existing call sites that only have a
 * thread row still work; when supplied, we resolve the author's GitHub
 * handle and display name from the `people` table so the issue header
 * carries the right attribution rather than a bare IDIR.
 *
 * @param array<string, mixed> $thread
 */
function buildPageFeedbackIssueBody(array $thread, ?PDO $db = null): string
{
    $createdBy = (string)($thread['created_by'] ?? '');
    $author = $db !== null ? attributePageFeedbackAuthor($db, $createdBy) : $createdBy;

    $lines = [];
    $lines[] = '## LSApp Page Feedback';
    $lines[] = '';
    $lines[] = '**Page:** `' . ($thread['page_path'] ?? '') . '`  ';
    $lines[] = '**Full URL:** `' . ($thread['page_url'] ?? '') . '`  ';
    $lines[] = '**Page Title:** `' . ($thread['page_title'] ?? '') . '`  ';
    $lines[] = '**Created By:** ' . $author . '  ';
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

    // Render the suggested-edit block when the pin carries one.
    // Presence of original_text is the marker — proposed_text may be
    // empty (a "delete this text" suggestion).
    $original = $thread['original_text'] ?? null;
    $proposed = $thread['proposed_text'] ?? null;
    if ($original !== null && $original !== '') {
        $lines[] = '';
        $lines[] = '## Suggested edit';
        $lines[] = '';
        $lines[] = '**Original:**';
        $lines[] = '';
        $lines[] = '> ' . str_replace("\n", "\n> ", (string)$original);
        $lines[] = '';
        if ($proposed === null || $proposed === '') {
            $lines[] = '**Proposed:** _(remove this text)_';
        } else {
            $lines[] = '**Proposed:**';
            $lines[] = '';
            $lines[] = '> ' . str_replace("\n", "\n> ", (string)$proposed);
        }
    }

    $lines[] = '';
    $lines[] = '---';
    $lines[] = 'LSApp Thread ID: `' . (int)($thread['id'] ?? 0) . '`  ';
    $lines[] = 'LSApp Site Key: `' . ($thread['site_key'] ?? '') . '`';

    return implode("\n", $lines);
}

/**
 * Build the labels list for a thread issue.
 *
 * Default labels come from `page_feedback_github_labels_default`. We
 * always append `page:{normalized_path}`, `priority:{priority}`, and
 * `status:{status}`. The status label lets GitHub reflect the kanban
 * column the thread sits in — pushes resend the full label list, so
 * stale `status:*` labels are replaced rather than accumulated.
 *
 * @param array<string, mixed> $thread
 * @return list<string>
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
    $labels[] = 'status:' . (string)($thread['status'] ?? 'new');

    return array_values(array_unique($labels));
}

/**
 * Build a markdown attribution string for a given LSApp user IDIR.
 *
 * Looks up the person's name and GitHub handle from `people`. Returns
 * `@handle — Name (IDIR)` when a handle is configured, `Name (IDIR)`
 * when only the name is known, or just the IDIR (in backticks) when
 * the user can't be resolved.
 */
function attributePageFeedbackAuthor(PDO $db, string $idir): string
{
    $idir = trim($idir);
    if ($idir === '') {
        return '`unknown`';
    }
    if (str_starts_with($idir, 'github:')) {
        // Already a github-sourced author from a pull. Surface the @handle.
        $handle = substr($idir, strlen('github:'));
        $handle = preg_replace('/[^A-Za-z0-9_-]/', '', $handle) ?? '';
        return $handle !== '' ? '@' . $handle : '`' . $idir . '`';
    }

    try {
        $stmt = $db->prepare("SELECT name, github_handle FROM people WHERE idir = :idir LIMIT 1");
        $stmt->execute([':idir' => $idir]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        $row = false;
    }

    $name = is_array($row) ? trim((string)($row['name'] ?? '')) : '';
    $handle = is_array($row) ? trim((string)($row['github_handle'] ?? '')) : '';
    // Strip any leading '@' the user may have stored.
    $handle = ltrim($handle, '@');
    if ($handle !== '' && !preg_match('/^[A-Za-z0-9_-]+$/', $handle)) {
        $handle = '';
    }

    if ($handle !== '' && $name !== '') {
        return '@' . $handle . ' — ' . $name . ' (`' . $idir . '`)';
    }
    if ($handle !== '') {
        return '@' . $handle . ' (`' . $idir . '`)';
    }
    if ($name !== '') {
        return $name . ' (`' . $idir . '`)';
    }
    return '`' . $idir . '`';
}

/**
 * Build a markdown comment payload for GitHub. Prepends an attribution
 * header so readers on GitHub see who wrote it inside the LSApp UI even
 * though the actual GitHub author will be the bot/PAT owner.
 *
 * @param array<string, mixed> $comment
 * @param array<string, mixed> $thread
 */
function buildPageFeedbackGitHubCommentBody(PDO $db, array $comment, array $thread): string
{
    $author = attributePageFeedbackAuthor($db, (string)($comment['created_by'] ?? ''));
    $createdAt = (string)($comment['created_at'] ?? '');
    $heading = '> Comment from ' . $author;
    if ($createdAt !== '') {
        $heading .= ' · ' . $createdAt;
    }
    $heading .= ' on LSApp thread #' . (int)($thread['id'] ?? 0);

    return $heading . "\n\n" . (string)($comment['body'] ?? '');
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
 *
 * @return array<string, mixed> GitHub-client-style envelope (ok/error/message/data...).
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
    $body = buildPageFeedbackIssueBody($thread, $db);
    $labels = buildPageFeedbackIssueLabels($thread);

    $issueNumber = (int)($thread['github_issue_number'] ?? 0);
    $wasCreate = $issueNumber === 0;

    if ($issueNumber > 0) {
        $payload = [
            'title' => $title,
            'body' => $body,
            'labels' => $labels,
            'state' => mapPageFeedbackStatusToGitHubState((string)($thread['status'] ?? 'new')),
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
        $newStatus = ($result['error'] ?? '') === 'not_found' && $issueNumber > 0 ? 'orphaned' : 'error';
        markPageFeedbackThreadSyncStatus(
            $db,
            $threadId,
            $newStatus,
            (string)($result['message'] ?? 'GitHub push failed.')
        );
        return $result;
    }

    persistPageFeedbackThreadGitHubMetadata($db, $threadId, $repo['owner'], $repo['repo'], $result['data']);

    // Drop the new issue into the configured Projects v2 board. Only on
    // create — updates don't need to re-add. Failure is non-fatal: the
    // issue already exists, so we keep sync_status='synced' and surface
    // the project error as a soft warning on the row.
    if ($wasCreate) {
        $projectResult = addPageFeedbackIssueToConfiguredProject($result['data']);
        if (!$projectResult['ok'] && ($projectResult['error'] ?? '') !== 'not_configured') {
            markPageFeedbackThreadSyncStatus(
                $db,
                $threadId,
                'synced',
                'Issue created but project add failed: ' . ($projectResult['message'] ?? 'unknown')
            );
        }
    }

    return $result;
}

/**
 * Push every pending/error comment for a linked thread.
 *
 * Returns ['ok' => bool, 'data' => ['pushed' => int, 'failed' => int]].
 *
 * @return array<string, mixed>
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
        $body = buildPageFeedbackGitHubCommentBody($db, $comment, $thread);
        $result = createGitHubIssueComment($owner, $repo, $issueNumber, $body);
        if ($result['ok']) {
            persistPageFeedbackCommentGitHubMetadata($db, (int)$comment['id'], $result['data']);
            $pushed++;
            continue;
        }

        // Issue is gone — orphan the thread and stop hammering the API for
        // every remaining comment under it.
        if (($result['error'] ?? '') === 'not_found') {
            markPageFeedbackThreadSyncStatus(
                $db,
                $threadId,
                'orphaned',
                (string)($result['message'] ?? 'GitHub issue not found.')
            );
            markPageFeedbackCommentSyncStatus(
                $db,
                (int)$comment['id'],
                'error',
                (string)($result['message'] ?? 'GitHub issue not found.')
            );
            $failed++;
            return [
                'ok' => false,
                'error' => 'orphaned',
                'http_status' => $result['http_status'] ?? 404,
                'message' => (string)($result['message'] ?? 'GitHub issue not found.'),
                'github_response' => $result['github_response'] ?? null,
                'data' => ['pushed' => $pushed, 'failed' => $failed],
            ];
        }

        markPageFeedbackCommentSyncStatus(
            $db,
            (int)$comment['id'],
            'error',
            (string)($result['message'] ?? 'GitHub comment push failed.')
        );
        $failed++;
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
    return in_array($status, ['closed', 'archived'], true) ? 'closed' : 'open';
}

/**
 * Persist GitHub metadata after a successful create/update issue call.
 *
 * @param array<string, mixed> $issue Decoded GitHub REST issue JSON.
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

    // A poll is not a thread edit. Keep the activity timestamp stable unless
    // metadata or sync health changed; last_synced_at still advances every time.
    $stmt = $db->prepare("
        UPDATE page_feedback_threads
        SET updated_at = CASE WHEN
                github_owner IS NOT :owner
                OR github_repo IS NOT :repo
                OR github_issue_number IS NOT :issue_number
                OR github_issue_url IS NOT :issue_url
                OR github_issue_node_id IS NOT :node_id
                OR github_state IS NOT :state
                OR github_labels_json IS NOT :labels_json
                OR github_assignees_json IS NOT :assignees_json
                OR github_milestone_number IS NOT :milestone_number
                OR sync_status IS NOT 'synced'
                OR sync_error IS NOT NULL
            THEN :updated_at ELSE updated_at END,
            github_owner = :owner,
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
            sync_error = NULL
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
 *
 * @param array<string, mixed> $comment Decoded GitHub REST comment JSON.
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

// =====================================================================
// Relationship sync (GraphQL)
//
// GitHub's relationships (parent/sub-issue + blocks/blocked-by) are
// only exposed via GraphQL. We push from LSApp → GitHub on add and
// remove; pull is intentionally out of scope. Both threads must carry
// `github_issue_node_id` for any push to fire — local-only relationships
// stay local until both sides get pushed individually.
// =====================================================================

const PAGE_FEEDBACK_GRAPHQL_ADD_SUB_ISSUE = <<<'GQL'
mutation AddSubIssue($issueId: ID!, $subIssueId: ID!) {
  addSubIssue(input: {issueId: $issueId, subIssueId: $subIssueId}) {
    issue { id }
  }
}
GQL;

const PAGE_FEEDBACK_GRAPHQL_REMOVE_SUB_ISSUE = <<<'GQL'
mutation RemoveSubIssue($issueId: ID!, $subIssueId: ID!) {
  removeSubIssue(input: {issueId: $issueId, subIssueId: $subIssueId}) {
    issue { id }
  }
}
GQL;

// GitHub's add and remove mutations are asymmetric on input field names:
//   addBlockedBy(input: { issueId, blockingIssueId })
//   removeBlockedBy(input: { blockedIssueId, blockingIssueId })
// The previous code used a non-existent `addIssueDependency` mutation,
// which silently 200'd in tests but errored in production.
const PAGE_FEEDBACK_GRAPHQL_ADD_DEPENDENCY = <<<'GQL'
mutation AddBlockedBy($issueId: ID!, $blockingIssueId: ID!) {
  addBlockedBy(input: {issueId: $issueId, blockingIssueId: $blockingIssueId}) {
    issue { id }
  }
}
GQL;

const PAGE_FEEDBACK_GRAPHQL_REMOVE_DEPENDENCY = <<<'GQL'
mutation RemoveBlockedBy($blockedIssueId: ID!, $blockingIssueId: ID!) {
  removeBlockedBy(input: {blockedIssueId: $blockedIssueId, blockingIssueId: $blockingIssueId}) {
    issue { id }
  }
}
GQL;

const PAGE_FEEDBACK_GRAPHQL_RESOLVE_RELATIONSHIPS = <<<'GQL'
query ResolveRelationships($owner: String!, $repo: String!, $number: Int!) {
  repository(owner: $owner, name: $repo) {
    issue(number: $number) {
      parent { id }
      subIssues(first: 50) { nodes { id } pageInfo { hasNextPage } }
      blockedByIssues(first: 50) { nodes { id } pageInfo { hasNextPage } }
      blockingIssues(first: 50) { nodes { id } pageInfo { hasNextPage } }
    }
  }
}
GQL;

const PAGE_FEEDBACK_GRAPHQL_RESOLVE_PROJECT = <<<'GQL'
query ResolveProject($owner: String!, $number: Int!) {
  organization(login: $owner) { projectV2(number: $number) { id } }
  user(login: $owner) { projectV2(number: $number) { id } }
}
GQL;

const PAGE_FEEDBACK_GRAPHQL_ADD_PROJECT_ITEM = <<<'GQL'
mutation AddProjectItem($projectId: ID!, $contentId: ID!) {
  addProjectV2ItemById(input: {projectId: $projectId, contentId: $contentId}) {
    item { id }
  }
}
GQL;

/**
 * Drop a freshly-created issue into the configured Projects v2 board.
 *
 * Resolves the project's node id on first use (org or user namespace) and
 * caches it in app_settings. Returns ['ok' => bool, 'error' => ?string,
 * 'message' => ?string].
 *
 * Failure here must NOT fail the parent push — the issue was already
 * created. Callers surface a soft warning on the thread row instead.
 *
 * @param array<string, mixed> $issue Decoded GitHub REST issue JSON.
 * @return array<string, mixed>
 */
function addPageFeedbackIssueToConfiguredProject(array $issue): array
{
    $owner = trim((string)getAppSetting('page_feedback_github_project_owner'));
    $number = (int)getAppSetting('page_feedback_github_project_number');
    $contentId = (string)($issue['node_id'] ?? '');

    if ($owner === '' || $number <= 0) {
        return ['ok' => false, 'error' => 'not_configured', 'message' => 'No project configured.'];
    }
    if ($contentId === '') {
        return ['ok' => false, 'error' => 'invalid_issue', 'message' => 'Issue node_id missing from create response.'];
    }

    $projectId = trim((string)getAppSetting('page_feedback_github_project_node_id'));
    if ($projectId === '') {
        $resolved = githubGraphQLRequest(PAGE_FEEDBACK_GRAPHQL_RESOLVE_PROJECT, [
            'owner' => $owner,
            'number' => $number,
        ]);
        if (($resolved['transport_error'] ?? false) || (int)($resolved['status'] ?? 0) >= 400) {
            return ['ok' => false, 'error' => 'transport_error', 'message' => 'GraphQL resolve project failed.'];
        }

        // The query asks for both `organization` and `user` namespaces. Whichever
        // one the owner *isn't* always errors with "Could not resolve to a
        // User/Organization..." — that's expected noise, not a real failure.
        // So: read the data first; only surface errors if neither branch
        // returned a project id.
        $projectId = (string)(
            $resolved['body']['data']['organization']['projectV2']['id']
            ?? $resolved['body']['data']['user']['projectV2']['id']
            ?? ''
        );

        if ($projectId === '') {
            $relevantErrors = [];
            foreach ((array)($resolved['graphql_errors'] ?? []) as $err) {
                $msg = is_array($err) ? (string)($err['message'] ?? '') : '';
                if ($msg === '' || preg_match('/^Could not resolve to a (User|Organization) with the login/i', $msg)) {
                    continue;
                }
                $relevantErrors[] = $msg;
            }
            if ($relevantErrors !== []) {
                return [
                    'ok' => false,
                    'error' => 'graphql_error',
                    'message' => 'Project resolve failed: ' . implode('; ', $relevantErrors),
                ];
            }
            return [
                'ok' => false,
                'error' => 'project_not_found',
                'message' => 'Project ' . $number . ' not found for ' . $owner . '.',
            ];
        }

        setAppSetting('page_feedback_github_project_node_id', $projectId);
    }

    $raw = githubGraphQLRequest(PAGE_FEEDBACK_GRAPHQL_ADD_PROJECT_ITEM, [
        'projectId' => $projectId,
        'contentId' => $contentId,
    ]);
    if (($raw['transport_error'] ?? false) || (int)($raw['status'] ?? 0) >= 400) {
        return ['ok' => false, 'error' => 'transport_error', 'message' => 'GraphQL add-to-project failed.'];
    }
    $errors = $raw['graphql_errors'] ?? [];
    if ($errors !== []) {
        $messages = [];
        foreach ($errors as $err) {
            if (is_array($err) && isset($err['message'])) {
                $messages[] = (string)$err['message'];
            }
        }
        return [
            'ok' => false,
            'error' => 'graphql_error',
            'message' => 'Add to project failed: ' . ($messages !== [] ? implode('; ', $messages) : 'unknown'),
        ];
    }

    return ['ok' => true];
}

/**
 * Push a single relationship row to GitHub.
 *
 * Returns ['ok' => bool, 'error' => string|null, 'message' => string|null].
 * On success: marks github_synced=1 + github_last_synced_at.
 * On failure: marks sync_error.
 *
 * @return array<string, mixed>
 */
function pushPageFeedbackRelationshipToGitHub(PDO $db, int $relationshipId): array
{
    if (!isPageFeedbackGitHubEnabled()) {
        return ['ok' => false, 'error' => 'disabled', 'message' => 'GitHub sync is disabled.'];
    }

    $stmt = $db->prepare("
        SELECT r.*,
               s.github_issue_node_id AS source_node,
               t.github_issue_node_id AS target_node
        FROM page_feedback_relationships r
        JOIN page_feedback_threads s ON s.id = r.source_id
        JOIN page_feedback_threads t ON t.id = r.target_id
        WHERE r.id = :id
    ");
    $stmt->execute([':id' => $relationshipId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return ['ok' => false, 'error' => 'not_found', 'message' => 'Relationship not found.'];
    }

    $sourceNode = (string)($row['source_node'] ?? '');
    $targetNode = (string)($row['target_node'] ?? '');
    if ($sourceNode === '' || $targetNode === '') {
        // Cron will retry once both threads get pushed individually.
        // Don't mark sync_error — there's nothing to retry yet.
        return ['ok' => false, 'error' => 'not_linked', 'message' => 'Both threads must be linked to GitHub issues first.'];
    }

    $captured = [
        'source_node' => $sourceNode,
        'target_node' => $targetNode,
        'type' => (string)$row['type'],
    ];

    $result = pageFeedbackInvokeRelationshipMutation('add', $captured);

    if ($result['ok']) {
        $upd = $db->prepare("
            UPDATE page_feedback_relationships
            SET github_synced = 1,
                github_last_synced_at = :ts,
                sync_error = NULL
            WHERE id = :id
        ");
        $upd->execute([':id' => $relationshipId, ':ts' => date('Y-m-d H:i:s')]);
    } else {
        $upd = $db->prepare("UPDATE page_feedback_relationships SET sync_error = :err WHERE id = :id");
        $upd->execute([':id' => $relationshipId, ':err' => (string)($result['message'] ?? 'GitHub push failed.')]);
    }

    return $result;
}

/**
 * Mirror a relationship deletion to GitHub. Caller is responsible for
 * passing the captured node_ids + type because the local row is
 * usually gone by the time we want to fire the inverse mutation.
 *
 * @param array<string, mixed> $captured
 * @return array<string, mixed>
 */
function removePageFeedbackRelationshipFromGitHub(array $captured): array
{
    if (!isPageFeedbackGitHubEnabled()) {
        return ['ok' => false, 'error' => 'disabled', 'message' => 'GitHub sync is disabled.'];
    }
    $sourceNode = (string)($captured['source_node'] ?? '');
    $targetNode = (string)($captured['target_node'] ?? '');
    if ($sourceNode === '' || $targetNode === '') {
        return ['ok' => false, 'error' => 'not_linked', 'message' => 'Relationship was not linked to GitHub.'];
    }
    return pageFeedbackInvokeRelationshipMutation('remove', $captured);
}

/**
 * Dispatch to the right GraphQL mutation based on (direction, type).
 * direction = 'add' | 'remove'.
 *
 * Returns ['ok' => bool, 'error' => ?string, 'message' => ?string,
 *          'graphql_response' => ?array].
 *
 * @param array<string, mixed> $captured
 * @return array<string, mixed>
 */
function pageFeedbackInvokeRelationshipMutation(string $direction, array $captured): array
{
    $sourceNode = (string)$captured['source_node'];
    $targetNode = (string)$captured['target_node'];
    $type = (string)$captured['type'];

    if ($type === 'parent') {
        // For parent type: source is the child, target is the parent.
        // GitHub's mutation expects the parent issue's id + the sub-issue's id.
        $query = $direction === 'add'
            ? PAGE_FEEDBACK_GRAPHQL_ADD_SUB_ISSUE
            : PAGE_FEEDBACK_GRAPHQL_REMOVE_SUB_ISSUE;
        $variables = [
            'issueId' => $targetNode,    // parent
            'subIssueId' => $sourceNode, // child
        ];
    } elseif ($type === 'blocks') {
        // For blocks type: source blocks target. The mutation is modeled
        // from the *blocked* issue's perspective (addBlockedBy), so the
        // target is the issueId and the source is the blockingIssueId.
        // Add and remove use different input field names — see the
        // constants for the asymmetry.
        if ($direction === 'add') {
            $query = PAGE_FEEDBACK_GRAPHQL_ADD_DEPENDENCY;
            $variables = [
                'issueId' => $targetNode,         // blocked
                'blockingIssueId' => $sourceNode, // blocking
            ];
        } else {
            $query = PAGE_FEEDBACK_GRAPHQL_REMOVE_DEPENDENCY;
            $variables = [
                'blockedIssueId' => $targetNode,
                'blockingIssueId' => $sourceNode,
            ];
        }
    } else {
        return ['ok' => false, 'error' => 'invalid_type', 'message' => "Unknown relationship type: {$type}"];
    }

    $raw = githubGraphQLRequest($query, $variables);

    if (($raw['transport_error'] ?? false) || (int)($raw['status'] ?? 0) >= 400) {
        return [
            'ok' => false,
            'error' => 'transport_error',
            'message' => 'GitHub GraphQL request failed.',
            'graphql_response' => $raw['body'] ?? null,
        ];
    }

    $errors = $raw['graphql_errors'] ?? [];
    if ($errors !== []) {
        $messages = [];
        foreach ($errors as $err) {
            if (is_array($err) && isset($err['message'])) {
                $messages[] = (string)$err['message'];
            }
        }
        return [
            'ok' => false,
            'error' => 'graphql_error',
            'message' => $messages !== [] ? implode('; ', $messages) : 'GraphQL mutation returned errors.',
            'graphql_response' => $raw['body'] ?? null,
        ];
    }

    return ['ok' => true, 'graphql_response' => $raw['body'] ?? null];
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
          AND (sync_status IS NOT :status OR sync_error IS NOT :error)
    ");
    $stmt->execute([
        ':status' => $status,
        ':error' => $error !== '' ? $error : null,
        ':updated_at' => date('Y-m-d H:i:s'),
        ':id' => $threadId,
    ]);
}

/**
 * Recent sync run rows that touched a specific thread.
 *
 * Filters `page_feedback_sync_runs.log_json` for the thread id. SQLite
 * JSON extraction is available but the LIKE form is portable across the
 * deployed JSON1-or-not builds, and the table volume is small.
 *
 * @return array<int, array<string, mixed>>
 */
function getPageFeedbackSyncRunsForThread(PDO $db, int $threadId, int $limit = 10): array
{
    $needle = '%[' . $threadId . ',%';
    $needleEnd = '%[' . $threadId . ']%';
    $needleSolo = '%,' . $threadId . ',%';
    $needleTail = '%,' . $threadId . ']%';

    $stmt = $db->prepare("
        SELECT id, direction, status, started_at, finished_at, items_processed, items_failed
        FROM page_feedback_sync_runs
        WHERE log_json LIKE :needle1
           OR log_json LIKE :needle2
           OR log_json LIKE :needle3
           OR log_json LIKE :needle4
        ORDER BY started_at DESC, id DESC
        LIMIT :limit
    ");
    $stmt->bindValue(':needle1', $needle);
    $stmt->bindValue(':needle2', $needleEnd);
    $stmt->bindValue(':needle3', $needleSolo);
    $stmt->bindValue(':needle4', $needleTail);
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->execute();

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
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

/**
 * Map a remote GitHub issue state to a local feedback status.
 *
 * - GitHub closed an active thread → closed.
 * - GitHub reopened a closed thread → backlog (the kanban's "ready to work
 *   on" lane; safer than putting it back into the untriaged "new" lane).
 * - Otherwise local wins (preserves new, in_progress, archived).
 */
function mapGitHubIssueStateToPageFeedbackStatus(string $githubState, string $currentStatus): string
{
    $openLocal = ['new', 'backlog', 'in_progress'];

    if ($githubState === 'closed' && in_array($currentStatus, $openLocal, true)) {
        return 'closed';
    }
    if ($githubState === 'open' && $currentStatus === 'closed') {
        return 'backlog';
    }
    return $currentStatus;
}

/**
 * Pull a thread from GitHub: refresh metadata, import any new GitHub-side
 * comments, and sync the local status if the issue state changed.
 *
 * Returns ['ok' => bool, 'data' => ['comments_imported' => int]] or an
 * error envelope.
 *
 * @return array<string, mixed>
 */
function pullPageFeedbackThreadFromGitHub(PDO $db, int $threadId): array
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

    $issueResult = getGitHubIssue($owner, $repo, $issueNumber);
    if (!$issueResult['ok']) {
        if (($issueResult['error'] ?? '') === 'not_found') {
            markPageFeedbackThreadSyncStatus($db, $threadId, 'orphaned', 'GitHub issue not found.');
        } else {
            markPageFeedbackThreadSyncStatus($db, $threadId, 'error', (string)($issueResult['message'] ?? 'GitHub pull failed.'));
        }
        return $issueResult;
    }

    persistPageFeedbackThreadGitHubMetadata($db, $threadId, $owner, $repo, $issueResult['data']);

    $current = getPageFeedbackThread($db, $threadId);
    $mappedStatus = mapGitHubIssueStateToPageFeedbackStatus(
        (string)($issueResult['data']['state'] ?? ''),
        (string)($current['status'] ?? 'new')
    );
    if ($mappedStatus !== (string)$current['status']) {
        // pushToGitHub=false: a pull-driven status flip mustn't echo the
        // change back to GitHub — that would be redundant and (in tests
        // with mocked HTTP) consume an unmocked response.
        setPageFeedbackStatus($db, $threadId, $mappedStatus, 'github-sync', false);
    }

    $commentsResult = listGitHubIssueComments($owner, $repo, $issueNumber);
    if (!$commentsResult['ok']) {
        return [
            'ok' => false,
            'error' => $commentsResult['error'] ?? 'unknown',
            'http_status' => $commentsResult['http_status'] ?? null,
            'message' => $commentsResult['message'] ?? 'Failed to list GitHub comments.',
            'github_response' => $commentsResult['github_response'] ?? null,
            'data' => ['comments_imported' => 0],
        ];
    }

    $imported = importPageFeedbackGitHubComments($db, $threadId, $commentsResult['data']);

    $relReconcile = reconcilePageFeedbackThreadRelationshipsFromGitHub($db, $threadId);

    return [
        'ok' => true,
        'data' => [
            'comments_imported' => $imported,
            'relationships' => $relReconcile,
        ],
    ];
}

/**
 * Pull GitHub-side relationship changes (parent/sub-issue + blocked-by/blocking)
 * back into the local `page_feedback_relationships` table.
 *
 * Disambiguation rule, anchored on `github_synced`:
 *  - GitHub has a relationship, no local row → INSERT (created_by='github-sync').
 *  - Local row, github_synced=1, not on GitHub → DELETE locally (GitHub-side
 *    deletion). Uses removePageFeedbackRelationship($db, $id, false) so the
 *    remove does NOT echo back to GitHub.
 *  - Local row, github_synced=0, not on GitHub → KEEP (unpushed local addition).
 *  - GitHub references an issue node id with no matching local thread →
 *    silently skip (foreign issue).
 *
 * Connections are capped at first 50 — pageInfo.hasNextPage surfaces a
 * warning rather than silently truncating.
 *
 * @return array{
 *   added: int,
 *   removed: int,
 *   skipped_unsynced_local: int,
 *   skipped_foreign_issue: int,
 *   warnings: array<int,string>
 * }
 */
function reconcilePageFeedbackThreadRelationshipsFromGitHub(PDO $db, int $threadId): array
{
    $result = [
        'added' => 0,
        'removed' => 0,
        'skipped_unsynced_local' => 0,
        'skipped_foreign_issue' => 0,
        'warnings' => [],
    ];

    if (!isPageFeedbackGitHubEnabled()) {
        return $result;
    }

    $thread = getPageFeedbackThread($db, $threadId);
    if ($thread === null) {
        return $result;
    }

    $owner = (string)($thread['github_owner'] ?? '');
    $repo = (string)($thread['github_repo'] ?? '');
    $issueNumber = (int)($thread['github_issue_number'] ?? 0);
    $myNode = (string)($thread['github_issue_node_id'] ?? '');
    if ($owner === '' || $repo === '' || $issueNumber <= 0 || $myNode === '') {
        return $result;
    }

    $raw = githubGraphQLRequest(PAGE_FEEDBACK_GRAPHQL_RESOLVE_RELATIONSHIPS, [
        'owner' => $owner,
        'repo' => $repo,
        'number' => $issueNumber,
    ]);
    if (($raw['transport_error'] ?? false) || (int)($raw['status'] ?? 0) >= 400) {
        $result['warnings'][] = 'Relationship resolve transport error.';
        return $result;
    }
    foreach ((array)($raw['graphql_errors'] ?? []) as $err) {
        $msg = is_array($err) ? (string)($err['message'] ?? '') : '';
        if ($msg !== '') {
            $result['warnings'][] = $msg;
        }
    }

    $issue = $raw['body']['data']['repository']['issue'] ?? null;
    if (!is_array($issue)) {
        return $result;
    }

    // Build the expected relationship list from GitHub's perspective on this issue.
    // For each, the LSApp-side encoding is consistent with how local rows
    // are stored:
    //   parent: source = child, target = parent
    //   blocks: source = blocking, target = blocked
    $expected = [];

    $parentNode = (string)($issue['parent']['id'] ?? '');
    if ($parentNode !== '') {
        $expected[] = ['source_node' => $myNode, 'target_node' => $parentNode, 'type' => 'parent'];
    }
    foreach ((array)($issue['subIssues']['nodes'] ?? []) as $node) {
        $childNode = (string)($node['id'] ?? '');
        if ($childNode !== '') {
            $expected[] = ['source_node' => $childNode, 'target_node' => $myNode, 'type' => 'parent'];
        }
    }
    if (!empty($issue['subIssues']['pageInfo']['hasNextPage'])) {
        $result['warnings'][] = 'subIssues truncated at 50 (hasNextPage=true).';
    }
    foreach ((array)($issue['blockedByIssues']['nodes'] ?? []) as $node) {
        $blockerNode = (string)($node['id'] ?? '');
        if ($blockerNode !== '') {
            $expected[] = ['source_node' => $blockerNode, 'target_node' => $myNode, 'type' => 'blocks'];
        }
    }
    if (!empty($issue['blockedByIssues']['pageInfo']['hasNextPage'])) {
        $result['warnings'][] = 'blockedByIssues truncated at 50 (hasNextPage=true).';
    }
    foreach ((array)($issue['blockingIssues']['nodes'] ?? []) as $node) {
        $blockedNode = (string)($node['id'] ?? '');
        if ($blockedNode !== '') {
            $expected[] = ['source_node' => $myNode, 'target_node' => $blockedNode, 'type' => 'blocks'];
        }
    }
    if (!empty($issue['blockingIssues']['pageInfo']['hasNextPage'])) {
        $result['warnings'][] = 'blockingIssues truncated at 50 (hasNextPage=true).';
    }

    // Translate node ids → local thread ids (single batched query).
    $allNodes = [];
    foreach ($expected as $e) {
        $allNodes[$e['source_node']] = true;
        $allNodes[$e['target_node']] = true;
    }
    $nodeToThread = [];
    if ($allNodes !== []) {
        $placeholders = implode(',', array_fill(0, count($allNodes), '?'));
        $stmt = $db->prepare("SELECT id, github_issue_node_id FROM page_feedback_threads WHERE github_issue_node_id IN ($placeholders)");
        $stmt->execute(array_keys($allNodes));
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $nodeToThread[(string)$r['github_issue_node_id']] = (int)$r['id'];
        }
    }

    // Convert expected node-pairs to local thread-id pairs; track foreign skips.
    $expectedKeys = [];
    foreach ($expected as $e) {
        $sourceId = $nodeToThread[$e['source_node']] ?? null;
        $targetId = $nodeToThread[$e['target_node']] ?? null;
        if ($sourceId === null || $targetId === null) {
            $result['skipped_foreign_issue']++;
            continue;
        }
        $expectedKeys[$sourceId . '|' . $targetId . '|' . $e['type']] = [
            'source_id' => $sourceId,
            'target_id' => $targetId,
            'type' => $e['type'],
        ];
    }

    // Local relationships involving this thread.
    $stmt = $db->prepare("
        SELECT id, source_id, target_id, type, github_synced
        FROM page_feedback_relationships
        WHERE source_id = :id OR target_id = :id
    ");
    $stmt->execute([':id' => $threadId]);
    $localRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $localKeys = [];
    foreach ($localRows as $row) {
        $localKeys[$row['source_id'] . '|' . $row['target_id'] . '|' . $row['type']] = $row;
    }

    // Insert: in expected, not in local.
    $now = date('Y-m-d H:i:s');
    $insert = $db->prepare("
        INSERT OR IGNORE INTO page_feedback_relationships
            (source_id, target_id, type, created_by, created_at, github_synced, github_last_synced_at)
        VALUES (:source_id, :target_id, :type, 'github-sync', :created_at, 1, :synced_at)
    ");
    foreach ($expectedKeys as $key => $rel) {
        if (isset($localKeys[$key])) {
            continue;
        }
        $insert->execute([
            ':source_id' => $rel['source_id'],
            ':target_id' => $rel['target_id'],
            ':type' => $rel['type'],
            ':created_at' => $now,
            ':synced_at' => $now,
        ]);
        if ($insert->rowCount() > 0) {
            $result['added']++;
        }
    }

    // Delete (or skip) local rows missing from GitHub.
    if ($localRows !== []) {
        require_once __DIR__ . '/page_feedback_relationship_service.php';
    }
    foreach ($localRows as $row) {
        $key = $row['source_id'] . '|' . $row['target_id'] . '|' . $row['type'];
        if (isset($expectedKeys[$key])) {
            continue;
        }
        if ((int)$row['github_synced'] === 1) {
            removePageFeedbackRelationship($db, (int)$row['id'], false);
            $result['removed']++;
        } else {
            $result['skipped_unsynced_local']++;
        }
    }

    return $result;
}

/**
 * Insert any GitHub-side comments that aren't already mirrored locally.
 * Returns the count newly inserted.
 *
 * @param array<int, mixed> $remoteComments Decoded GitHub REST comments JSON (list of objects).
 */
function importPageFeedbackGitHubComments(PDO $db, int $threadId, array $remoteComments): int
{
    $existingStmt = $db->prepare("
        SELECT github_comment_id
        FROM page_feedback_comments
        WHERE thread_id = :thread_id AND github_comment_id IS NOT NULL
    ");
    $existingStmt->execute([':thread_id' => $threadId]);
    $existing = array_map('intval', $existingStmt->fetchAll(PDO::FETCH_COLUMN));

    $insert = $db->prepare("
        INSERT INTO page_feedback_comments (
            thread_id, body, created_by, created_at, updated_at,
            source, github_comment_id, github_comment_url, github_last_synced_at,
            sync_status, sync_error
        ) VALUES (
            :thread_id, :body, :created_by, :created_at, :updated_at,
            'github', :github_comment_id, :github_comment_url, :github_last_synced_at,
            'synced', NULL
        )
    ");

    $now = date('Y-m-d H:i:s');
    $imported = 0;

    foreach ($remoteComments as $comment) {
        if (!is_array($comment)) {
            continue;
        }
        $commentId = (int)($comment['id'] ?? 0);
        if ($commentId <= 0 || in_array($commentId, $existing, true)) {
            continue;
        }
        $createdAt = (string)($comment['created_at'] ?? '');
        if ($createdAt !== '') {
            $ts = strtotime($createdAt);
            $createdAt = $ts !== false ? date('Y-m-d H:i:s', $ts) : $now;
        } else {
            $createdAt = $now;
        }

        $insert->execute([
            ':thread_id' => $threadId,
            ':body' => (string)($comment['body'] ?? ''),
            ':created_by' => 'github:' . (string)($comment['user']['login'] ?? 'unknown'),
            ':created_at' => $createdAt,
            ':updated_at' => $now,
            ':github_comment_id' => $commentId,
            ':github_comment_url' => (string)($comment['html_url'] ?? ''),
            ':github_last_synced_at' => $now,
        ]);
        $existing[] = $commentId;
        $imported++;
    }

    if ($imported > 0) {
        $db->prepare("UPDATE page_feedback_threads SET updated_at = :updated_at WHERE id = :id")
            ->execute([':updated_at' => $now, ':id' => $threadId]);
    }

    return $imported;
}

/**
 * Repair a thread's sync state. Re-checks the linked issue exists and
 * refreshes metadata. Marks orphaned if the issue is gone.
 *
 * @return array<string, mixed>
 */
function repairPageFeedbackThreadSync(PDO $db, int $threadId): array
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

    $issueResult = getGitHubIssue($owner, $repo, $issueNumber);
    if (!$issueResult['ok']) {
        if (($issueResult['error'] ?? '') === 'not_found') {
            markPageFeedbackThreadSyncStatus($db, $threadId, 'orphaned', 'GitHub issue not found.');
        } else {
            markPageFeedbackThreadSyncStatus($db, $threadId, 'error', (string)($issueResult['message'] ?? 'GitHub repair failed.'));
        }
        return $issueResult;
    }

    persistPageFeedbackThreadGitHubMetadata($db, $threadId, $owner, $repo, $issueResult['data']);
    return ['ok' => true, 'data' => $issueResult['data']];
}
