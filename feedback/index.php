<?php

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/flash.php';
require_once __DIR__ . '/../includes/page_feedback_service.php';
require_once __DIR__ . '/../includes/page_feedback_relationship_service.php';

requireAuth();
if (!canViewPageFeedback()) {
    showAccessDenied('Access Denied', 'You do not have permission to view page feedback.');
    exit;
}

$isHtmx = !empty($_SERVER['HTTP_HX_REQUEST']);

// View toggle: kanban (default) or table. URL-driven so the choice is
// bookmarkable and shareable; falls back to kanban for any unrecognised
// value.
$view = (string)($_GET['view'] ?? 'kanban');
if (!in_array($view, ['kanban', 'table'], true)) {
    $view = 'kanban';
}
$hideClosed = !empty($_GET['hide_closed']);

// ---------------------------------------------------------------------
// Kanban column definitions.
// Order here drives the on-screen column order.
// ---------------------------------------------------------------------
$kanbanColumns = [
    'new'         => ['label' => 'New',         'badge' => 'bg-warning-subtle text-warning-emphasis'],
    'backlog'     => ['label' => 'Backlog',     'badge' => 'bg-primary-subtle text-primary-emphasis'],
    'in_progress' => ['label' => 'In Progress', 'badge' => 'bg-info-subtle text-info-emphasis'],
    'closed'      => ['label' => 'Closed',      'badge' => 'bg-success-subtle text-success-emphasis'],
];
$archivedLabel = 'Archived';

// ---------------------------------------------------------------------
// POST: status move.
// ---------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();
    if (!canModeratePageFeedback()) {
        http_response_code(403);
        exit('Feedback moderation is not allowed.');
    }

    $threadId = (int)($_POST['thread_id'] ?? 0);
    $newStatus = trim((string)($_POST['status'] ?? ''));
    try {
        setPageFeedbackStatus($db, $threadId, $newStatus, (string)getAuthenticatedUser());
        if ($isHtmx) {
            // Fall through and re-render the board fragment below.
        } else {
            redirectWithFlash(buildIndexUrl($_GET, null), 'Thread #' . $threadId . ' moved to ' . ($kanbanColumns[$newStatus]['label'] ?? $newStatus) . '.', 'success');
        }
    } catch (InvalidArgumentException $e) {
        if ($isHtmx) {
            http_response_code(422);
            exit(htmlspecialchars($e->getMessage()));
        }
        redirectWithFlash(buildIndexUrl($_GET, null), $e->getMessage(), 'danger');
    }
}

// ---------------------------------------------------------------------
// Filters.
// ---------------------------------------------------------------------
$filters = [
    'page_path' => trim((string)($_GET['page_path'] ?? '')),
    'priority'  => trim((string)($_GET['priority'] ?? '')),
    'search'    => trim((string)($_GET['search'] ?? '')),
];
$mineOnly = !empty($_GET['mine']);
$showArchived = !empty($_GET['archived']);
$currentUserId = (string)getAuthenticatedUser();

$queryFilters = array_filter($filters, static fn ($v) => $v !== '');
if ($mineOnly && $currentUserId !== '') {
    $queryFilters['created_by'] = $currentUserId;
}

$threads = listPageFeedbackThreads($db, $queryFilters);

// One-shot lookup of which threads are currently blocked by an open
// blocker; rendering checks set membership rather than re-querying per
// card. Cast to int keys for O(1) isset() lookups.
$blockedIds = array_flip(listPageFeedbackBlockedThreadIds($db));
$GLOBALS['__pageFeedbackBlockedIds'] = $blockedIds;

// Sub-issue rollup keyed by parent thread id; renderKanbanCard /
// renderTableView pull from this to draw the "N/M done" badge on
// parent cards. One query for the whole board.
$GLOBALS['__pageFeedbackSubIssueRollup'] = listPageFeedbackSubIssueRollup($db);

$buckets = array_fill_keys(array_keys($kanbanColumns), []);
$archivedThreads = [];
foreach ($threads as $thread) {
    $status = (string)$thread['status'];
    if ($status === 'archived') {
        $archivedThreads[] = $thread;
        continue;
    }
    if (isset($buckets[$status])) {
        $buckets[$status][] = $thread;
    }
}

// ---------------------------------------------------------------------
// Helpers (rendering).
// ---------------------------------------------------------------------
function buildIndexUrl(array $params, ?string $extraTab): string
{
    $clean = array_filter($params, static fn ($v) => $v !== '' && $v !== null && $v !== '0');
    return $clean === [] ? 'index.php' : 'index.php?' . http_build_query($clean);
}

function pageFeedbackPriorityBadge(string $priority): string
{
    return match ($priority) {
        'critical' => 'bg-danger-subtle text-danger-emphasis',
        'high'     => 'bg-warning-subtle text-warning-emphasis',
        'low'      => 'bg-secondary-subtle text-secondary-emphasis',
        default    => 'bg-info-subtle text-info-emphasis',
    };
}

function pageFeedbackSyncBadge(string $sync): string
{
    return match ($sync) {
        'synced'   => 'text-bg-success',
        'error'    => 'text-bg-danger',
        'orphaned' => 'text-bg-warning',
        default    => 'text-bg-secondary',
    };
}

// Render a "#123" badge linking to the thread's GitHub issue, or empty
// string when the thread has no linked issue. Built once and reused in
// both the kanban card header and the table view's title cell so a
// quick scan reveals which threads have already crossed over to GitHub.
function pageFeedbackGithubBadge(array $thread): string
{
    $issueNumber = (int)($thread['github_issue_number'] ?? 0);
    if ($issueNumber <= 0) {
        return '';
    }
    $url = (string)($thread['github_issue_url'] ?? '');
    $label = '#' . $issueNumber;
    $title = 'GitHub issue ' . $label;
    $inner = '<i class="bi bi-github me-1" aria-hidden="true"></i>' . htmlspecialchars($label);
    if ($url === '') {
        return '<span class="badge text-bg-dark" title="' . htmlspecialchars($title) . '">' . $inner . '</span>';
    }
    return '<a href="' . htmlspecialchars($url) . '" target="_blank" rel="noopener"'
        . ' class="badge text-bg-dark text-decoration-none"'
        . ' title="' . htmlspecialchars($title) . ' — opens on GitHub">'
        . $inner . '</a>';
}

function renderKanbanCard(array $thread, array $kanbanColumns): string
{
    $threadId = (int)$thread['id'];
    $status = (string)$thread['status'];
    $priority = (string)$thread['priority'];
    $title = $thread['note_title'] ?: (!empty($thread['original_text']) ? 'Suggested edit' : 'Untitled feedback');
    $body = mb_strimwidth((string)$thread['note_body'], 0, 100, '…');
    $commentCount = (int)($thread['comment_count'] ?? 0);
    $syncStatus = (string)($thread['sync_status'] ?? 'pending');
    $isBlocked = isset(($GLOBALS['__pageFeedbackBlockedIds'] ?? [])[$threadId]);
    $rollup = ($GLOBALS['__pageFeedbackSubIssueRollup'] ?? [])[$threadId] ?? null;
    $movableTargets = ['new', 'backlog', 'in_progress', 'closed', 'archived'];
    $csrf = csrfField();

    ob_start();
    ?>
    <article class="kanban-card" draggable="true"
             data-thread-id="<?= $threadId ?>"
             data-status="<?= htmlspecialchars($status) ?>"
             aria-label="Feedback thread <?= $threadId ?>">
        <header class="d-flex justify-content-between align-items-start gap-2 mb-1">
            <a href="thread.php?id=<?= $threadId ?>" class="text-decoration-none fw-semibold text-body-emphasis">
                <?= htmlspecialchars($title) ?>
            </a>
            <span class="d-flex align-items-center gap-1 flex-shrink-0">
                <?= pageFeedbackGithubBadge($thread) ?>
                <?php if ($rollup) : ?>
                <span class="badge text-bg-secondary" title="<?= (int)$rollup['done'] ?> of <?= (int)$rollup['total'] ?> sub-issues done">
                    <i class="bi bi-list-check me-1" aria-hidden="true"></i><?= (int)$rollup['done'] ?>/<?= (int)$rollup['total'] ?>
                </span>
                <?php endif; ?>
                <?php if ($isBlocked) : ?>
                <span class="badge text-bg-warning" title="Blocked by another open thread">
                    <i class="bi bi-slash-circle me-1" aria-hidden="true"></i>blocked
                </span>
                <?php endif; ?>
                <span class="badge <?= pageFeedbackPriorityBadge($priority) ?>">
                    <?= htmlspecialchars($priority) ?>
                </span>
            </span>
        </header>
        <?php if ($body !== '') : ?>
        <p class="small text-body-secondary mb-2"><?= htmlspecialchars($body) ?></p>
        <?php endif; ?>
        <div class="small text-body-secondary mb-2 text-truncate">
            <code><?= htmlspecialchars((string)$thread['page_path']) ?></code>
        </div>
        <footer class="d-flex justify-content-between align-items-center gap-2 small text-body-secondary">
            <span>
                <?= htmlspecialchars((string)$thread['created_by']) ?>
                <?php if ($commentCount > 0) : ?>
                · <i class="bi bi-chat-left" aria-hidden="true"></i> <?= $commentCount ?>
                <?php endif; ?>
                <?php if ($syncStatus !== 'synced' && !empty($thread['github_issue_number'])) : ?>
                <span class="badge <?= pageFeedbackSyncBadge($syncStatus) ?> ms-1"><?= htmlspecialchars($syncStatus) ?></span>
                <?php endif; ?>
            </span>
            <?php if (canModeratePageFeedback()) : ?>
            <div class="dropdown">
                <button class="btn btn-sm btn-link text-body-secondary p-0 lh-1"
                        type="button" data-bs-toggle="dropdown" aria-expanded="false"
                        aria-label="Move thread <?= $threadId ?>">
                    <i class="bi bi-three-dots" aria-hidden="true"></i>
                </button>
                <ul class="dropdown-menu dropdown-menu-end">
                    <li><span class="dropdown-header">Move to</span></li>
                    <?php foreach ($movableTargets as $target) :
                        if ($target === $status) {
                            continue;
                        }
                        $label = $kanbanColumns[$target]['label'] ?? ucwords(str_replace('_', ' ', $target));
                        ?>
                    <li>
                        <form method="post" action="index.php<?= $_SERVER['QUERY_STRING'] !== '' ? '?' . htmlspecialchars($_SERVER['QUERY_STRING']) : '' ?>" hx-post="index.php<?= $_SERVER['QUERY_STRING'] !== '' ? '?' . htmlspecialchars($_SERVER['QUERY_STRING']) : '' ?>" hx-target="#kanbanBoard" hx-swap="outerHTML">
                            <?= $csrf ?>
                            <input type="hidden" name="thread_id" value="<?= $threadId ?>">
                            <input type="hidden" name="status" value="<?= htmlspecialchars($target) ?>">
                            <button type="submit" class="dropdown-item">
                                <?= htmlspecialchars($label) ?>
                            </button>
                        </form>
                    </li>
                    <?php endforeach; ?>
                </ul>
            </div>
            <?php endif; ?>
        </footer>
    </article>
    <?php
    return (string)ob_get_clean();
}

function renderKanbanBoard(array $kanbanColumns, array $buckets, array $archivedThreads, bool $showArchived, array $queryParams, bool $hideClosed = false): string
{
    ob_start();
    ?>
    <div id="kanbanBoard" class="page-feedback-kanban<?= $hideClosed ? ' hide-closed' : '' ?>" data-can-move="<?= canModeratePageFeedback() ? '1' : '0' ?>">
        <?php foreach ($kanbanColumns as $statusKey => $col) :
            if ($hideClosed && $statusKey === 'closed') {
                continue;
            }
            $count = count($buckets[$statusKey]);
            ?>
        <section class="kanban-column" data-status="<?= htmlspecialchars($statusKey) ?>">
            <header class="kanban-column-header">
                <span class="badge <?= $col['badge'] ?> me-2"><?= htmlspecialchars($col['label']) ?></span>
                <span class="text-body-secondary small"><?= $count ?></span>
            </header>
            <div class="kanban-column-body" data-status-target="<?= htmlspecialchars($statusKey) ?>">
                <?php if ($count === 0) : ?>
                <div class="kanban-empty text-body-secondary small">No threads.</div>
                <?php else : ?>
                    <?php foreach ($buckets[$statusKey] as $thread) : ?>
                        <?= renderKanbanCard($thread, $kanbanColumns) ?>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </section>
        <?php endforeach; ?>
    </div>
    <?php
    if ($showArchived && !empty($archivedThreads)) :
        ?>
    <div class="mt-4">
        <h2 class="h6 text-uppercase text-body-secondary mb-2">Archived (<?= count($archivedThreads) ?>)</h2>
        <div class="page-feedback-kanban-archived">
            <?php foreach ($archivedThreads as $thread) : ?>
                <?= renderKanbanCard($thread, $kanbanColumns) ?>
            <?php endforeach; ?>
        </div>
    </div>
        <?php
    endif;

    return (string)ob_get_clean();
}

function renderTableView(array $threads, array $kanbanColumns, bool $showArchived): string
{
    $rows = array_filter($threads, static function ($t) use ($showArchived) {
        return $showArchived || (string)($t['status'] ?? '') !== 'archived';
    });

    ob_start();
    ?>
    <div id="kanbanBoard" class="card shadow-sm" data-view="table" data-can-move="<?= canModeratePageFeedback() ? '1' : '0' ?>">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th class="text-end" style="width: 4rem;">ID</th>
                        <th>Title</th>
                        <th>Status</th>
                        <th>Priority</th>
                        <th>Page</th>
                        <th>Created by</th>
                        <th class="text-end">Comments</th>
                        <th>Updated</th>
                        <?php if (canModeratePageFeedback()) : ?>
                        <th><span class="visually-hidden">Actions</span></th>
                        <?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($rows)) : ?>
                    <tr>
                        <td colspan="<?= canModeratePageFeedback() ? 9 : 8 ?>" class="text-center text-body-secondary py-4">
                            No feedback threads match the current filters.
                        </td>
                    </tr>
                    <?php else : ?>
                        <?php foreach ($rows as $thread) :
                            $threadId = (int)$thread['id'];
                            $status = (string)$thread['status'];
                            $priority = (string)$thread['priority'];
                            $statusLabel = $kanbanColumns[$status]['label'] ?? ucwords(str_replace('_', ' ', $status));
                            $statusBadge = $kanbanColumns[$status]['badge'] ?? 'bg-secondary-subtle text-secondary-emphasis';
                            $syncStatus = (string)($thread['sync_status'] ?? 'pending');
                            $isBlocked = isset(($GLOBALS['__pageFeedbackBlockedIds'] ?? [])[$threadId]);
                            $rollup = ($GLOBALS['__pageFeedbackSubIssueRollup'] ?? [])[$threadId] ?? null;
                            $movableTargets = ['new', 'backlog', 'in_progress', 'closed', 'archived'];
                            ?>
                        <tr>
                            <td class="text-end text-body-secondary">#<?= $threadId ?></td>
                            <td>
                                <a href="thread.php?id=<?= $threadId ?>" class="text-decoration-none fw-semibold">
                                    <?= htmlspecialchars($thread['note_title'] ?: (!empty($thread['original_text']) ? 'Suggested edit' : 'Untitled feedback')) ?>
                                </a>
                                <?php $ghBadge = pageFeedbackGithubBadge($thread); ?>
                                <?php if ($ghBadge !== '') : ?>
                                <span class="ms-1"><?= $ghBadge ?></span>
                                <?php endif; ?>
                                <div class="small text-body-secondary">
                                    <?= htmlspecialchars(mb_strimwidth((string)$thread['note_body'], 0, 90, '…')) ?>
                                </div>
                            </td>
                            <td>
                                <span class="badge <?= $statusBadge ?>"><?= htmlspecialchars($statusLabel) ?></span>
                                <?php if ($rollup) : ?>
                                <span class="badge text-bg-secondary ms-1" title="<?= (int)$rollup['done'] ?> of <?= (int)$rollup['total'] ?> sub-issues done"><?= (int)$rollup['done'] ?>/<?= (int)$rollup['total'] ?></span>
                                <?php endif; ?>
                                <?php if ($isBlocked) : ?>
                                <span class="badge text-bg-warning ms-1" title="Blocked by another open thread">blocked</span>
                                <?php endif; ?>
                                <?php if ($syncStatus !== 'synced' && !empty($thread['github_issue_number'])) : ?>
                                <span class="badge <?= pageFeedbackSyncBadge($syncStatus) ?> ms-1" title="GitHub sync"><?= htmlspecialchars($syncStatus) ?></span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="badge <?= pageFeedbackPriorityBadge($priority) ?>"><?= htmlspecialchars($priority) ?></span>
                            </td>
                            <td><code class="small"><?= htmlspecialchars((string)$thread['page_path']) ?></code></td>
                            <td class="small"><?= htmlspecialchars((string)$thread['created_by']) ?></td>
                            <td class="text-end"><?= (int)($thread['comment_count'] ?? 0) ?></td>
                            <td class="small text-body-secondary">
                                <?= htmlspecialchars((string)($thread['updated_at'] ?: $thread['created_at'])) ?>
                            </td>
                            <?php if (canModeratePageFeedback()) : ?>
                            <td class="text-end">
                                <div class="dropdown">
                                    <button class="btn btn-sm btn-link text-body-secondary p-0 lh-1"
                                            type="button" data-bs-toggle="dropdown" aria-expanded="false"
                                            aria-label="Move thread <?= $threadId ?>">
                                        <i class="bi bi-three-dots" aria-hidden="true"></i>
                                    </button>
                                    <ul class="dropdown-menu dropdown-menu-end">
                                        <li><span class="dropdown-header">Move to</span></li>
                                        <?php foreach ($movableTargets as $target) :
                                            if ($target === $status) {
                                                continue;
                                            }
                                            $label = $kanbanColumns[$target]['label'] ?? ucwords(str_replace('_', ' ', $target));
                                            ?>
                                        <li>
                                            <form method="post" hx-post="index.php<?= $_SERVER['QUERY_STRING'] !== '' ? '?' . htmlspecialchars($_SERVER['QUERY_STRING']) : '' ?>" hx-target="#kanbanBoard" hx-swap="outerHTML">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="thread_id" value="<?= $threadId ?>">
                                                <input type="hidden" name="status" value="<?= htmlspecialchars($target) ?>">
                                                <button type="submit" class="dropdown-item">
                                                    <?= htmlspecialchars($label) ?>
                                                </button>
                                            </form>
                                        </li>
                                        <?php endforeach; ?>
                                    </ul>
                                </div>
                            </td>
                            <?php endif; ?>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php
    return (string)ob_get_clean();
}

// ---------------------------------------------------------------------
// htmx fragment-only response (after a successful status move).
// ---------------------------------------------------------------------
if ($isHtmx && $_SERVER['REQUEST_METHOD'] === 'POST') {
    // Both render functions return pre-escaped HTML built with
    // htmlspecialchars() on every interpolated value; wrapping the output in
    // htmlentities() would double-encode. The same call is used safely via
    // short-echo tags further down in this file.
    if ($view === 'table') {
        echo renderTableView($threads, $kanbanColumns, $showArchived); // nosemgrep: php.lang.security.injection.echoed-request.echoed-request
    } else {
        echo renderKanbanBoard($kanbanColumns, $buckets, $archivedThreads, $showArchived, $_GET, $hideClosed); // nosemgrep: php.lang.security.injection.echoed-request.echoed-request
    }
    exit;
}

$flash = getFlash();
$page_title = 'Page Feedback';
include __DIR__ . '/../includes/header.php';
?>
<style>
.page-feedback-kanban {
    display: grid;
    grid-template-columns: repeat(4, minmax(220px, 1fr));
    gap: 1rem;
    align-items: start;
}
.page-feedback-kanban.hide-closed {
    grid-template-columns: repeat(3, minmax(220px, 1fr));
}
@media (max-width: 991.98px) {
    .page-feedback-kanban,
    .page-feedback-kanban.hide-closed { grid-template-columns: repeat(2, minmax(220px, 1fr)); }
}
@media (max-width: 575.98px) {
    .page-feedback-kanban,
    .page-feedback-kanban.hide-closed { grid-template-columns: 1fr; }
}
.kanban-column {
    background: var(--bs-body-tertiary-bg);
    border: 1px solid var(--bs-border-color);
    border-radius: 0.5rem;
    padding: 0.75rem;
    min-height: 6rem;
    display: flex;
    flex-direction: column;
    gap: 0.5rem;
}
.kanban-column-header { display: flex; align-items: center; }
.kanban-column-body {
    display: flex;
    flex-direction: column;
    gap: 0.5rem;
    min-height: 4rem;
}
.kanban-column-body.is-drop-target {
    outline: 2px dashed var(--bs-primary);
    outline-offset: -4px;
    border-radius: 0.375rem;
}
.kanban-card {
    background: var(--bs-body-bg);
    border: 1px solid var(--bs-border-color);
    border-radius: 0.375rem;
    padding: 0.625rem 0.75rem;
    cursor: grab;
    transition: box-shadow 0.15s ease;
}
.kanban-card:hover { box-shadow: 0 0.125rem 0.5rem rgba(0,0,0,0.08); }
.kanban-card.is-dragging { opacity: 0.5; cursor: grabbing; }
.kanban-empty {
    padding: 0.5rem 0.25rem;
    font-style: italic;
}
.page-feedback-kanban-archived {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(220px, 1fr));
    gap: 0.5rem;
    opacity: 0.85;
}
</style>
<div class="container-fluid">
    <div class="row">
        <!-- Sidebar Filters -->
        <div class="col-md-3 bg-body-tertiary border-end p-4 collapse collapse-horizontal show" id="filterSidebar" style="min-height: 100vh;">
            <h2 class="h5 mb-4">Filters</h2>
            <form method="get" action="">
                <input type="hidden" name="view" value="<?= htmlspecialchars($view) ?>">
                <div class="mb-3">
                    <label for="feedbackSearch" class="form-label">Search</label>
                    <input type="text" class="form-control" id="feedbackSearch"
                           name="search" value="<?= htmlspecialchars($filters['search']) ?>"
                           placeholder="Title or body...">
                </div>
                <div class="mb-3">
                    <label for="feedbackPriority" class="form-label">Priority</label>
                    <select class="form-select" id="feedbackPriority" name="priority">
                        <option value="">All</option>
                        <?php foreach (['low', 'normal', 'high', 'critical'] as $p) : ?>
                        <option value="<?= $p ?>" <?= $filters['priority'] === $p ? 'selected' : '' ?>>
                            <?= ucfirst($p) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3">
                    <label for="feedbackPagePath" class="form-label">Page path</label>
                    <input type="text" class="form-control" id="feedbackPagePath"
                           name="page_path" value="<?= htmlspecialchars($filters['page_path']) ?>"
                           placeholder="/courses.php">
                </div>
                <div class="form-check form-switch mb-2">
                    <input class="form-check-input" type="checkbox" id="feedbackMine"
                           name="mine" value="1" <?= $mineOnly ? 'checked' : '' ?>>
                    <label class="form-check-label" for="feedbackMine">Show only my feedback</label>
                </div>
                <div class="form-check form-switch mb-3">
                    <input class="form-check-input" type="checkbox" id="feedbackArchived"
                           name="archived" value="1" <?= $showArchived ? 'checked' : '' ?>>
                    <label class="form-check-label" for="feedbackArchived">Show archived</label>
                </div>
                <div class="d-grid gap-2">
                    <button type="submit" class="btn btn-primary">Apply</button>
                    <a href="index.php<?= $view !== 'kanban' ? '?view=' . htmlspecialchars($view) : '' ?>" class="btn btn-outline-secondary">Clear all</a>
                </div>
            </form>
        </div>

        <!-- Main Content -->
        <div class="col p-4">
            <div class="d-flex justify-content-between align-items-start gap-3 mb-3">
                <div class="d-flex align-items-start gap-2">
                    <button class="btn btn-outline-secondary" type="button"
                            data-bs-toggle="collapse" data-bs-target="#filterSidebar"
                            aria-expanded="true" aria-controls="filterSidebar"
                            aria-label="Toggle sidebar">
                        <i class="bi bi-layout-sidebar" aria-hidden="true"></i>
                    </button>
                    <div>
                    <h1 class="h3 mb-1">Page Feedback<?= docInfoIcon('docs/guides/page-feedback.md', 'About page feedback') ?></h1>
                    <p class="text-body-secondary mb-0">
                        <?php if ($view === 'kanban') : ?>
                        Drag a card to move it, or use the card's menu. Archived threads
                        are hidden by default — toggle "Show archived" in the filters.
                        <?php else : ?>
                        Sortable list of every thread. Use a row's menu to move it
                        between statuses. Archived threads are hidden by default.
                        <?php endif; ?>
                    </p>
                    </div>
                </div>
                <div class="d-flex align-items-center gap-3">
                    <div class="btn-group" role="group" aria-label="View mode">
                        <?php
                        $kanbanQuery = array_merge($_GET, ['view' => 'kanban']);
                        $tableQuery  = array_merge($_GET, ['view' => 'table']);
                        $kanbanUrl = 'index.php?' . http_build_query($kanbanQuery);
                        $tableUrl  = 'index.php?' . http_build_query($tableQuery);
                        ?>
                        <a href="<?= htmlspecialchars($kanbanUrl) ?>"
                           class="btn btn-sm <?= $view === 'kanban' ? 'btn-primary' : 'btn-outline-secondary' ?>"
                           <?= $view === 'kanban' ? 'aria-current="page"' : '' ?>>
                            <i class="bi bi-kanban me-1" aria-hidden="true"></i>Kanban
                        </a>
                        <a href="<?= htmlspecialchars($tableUrl) ?>"
                           class="btn btn-sm <?= $view === 'table' ? 'btn-primary' : 'btn-outline-secondary' ?>"
                           <?= $view === 'table' ? 'aria-current="page"' : '' ?>>
                            <i class="bi bi-table me-1" aria-hidden="true"></i>Table
                        </a>
                    </div>
                    <?php if ($view === 'kanban') :
                        $closedToggleQuery = $_GET;
                        if ($hideClosed) {
                            unset($closedToggleQuery['hide_closed']);
                        } else {
                            $closedToggleQuery['hide_closed'] = '1';
                        }
                        $closedToggleUrl = 'index.php?' . http_build_query($closedToggleQuery);
                        ?>
                    <a href="<?= htmlspecialchars($closedToggleUrl) ?>"
                       class="btn btn-sm btn-outline-secondary"
                       title="<?= $hideClosed ? 'Show the Closed column' : 'Hide the Closed column' ?>">
                        <i class="bi <?= $hideClosed ? 'bi-eye' : 'bi-eye-slash' ?> me-1" aria-hidden="true"></i><?= $hideClosed ? 'Show Closed' : 'Hide Closed' ?>
                    </a>
                    <?php endif; ?>
                    <div class="text-body-secondary small">
                        <strong><?= count($threads) ?></strong> total
                    </div>
                </div>
            </div>

            <?php if ($flash) : ?>
            <div class="alert alert-<?= htmlspecialchars($flash['type']) ?>"><?= htmlspecialchars($flash['message']) ?></div>
            <?php endif; ?>

            <?php if ($view === 'table') : ?>
                <?= renderTableView($threads, $kanbanColumns, $showArchived) ?>
            <?php else : ?>
                <?= renderKanbanBoard($kanbanColumns, $buckets, $archivedThreads, $showArchived, $_GET, $hideClosed) ?>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php if ($view === 'kanban' && canModeratePageFeedback()) : ?>
<script>
(function () {
    // Drag-and-drop kanban moves. Optimistically reorders DOM, then
    // POSTs the change as an htmx request so the server returns a fresh
    // board fragment that we swap in. The dropdown menu inside each card
    // handles the no-JS fallback (form submit -> server redirect).
    const board = document.getElementById('kanbanBoard');
    if (!board || board.dataset.canMove !== '1') {
        return;
    }
    const csrfInput = document.querySelector('input[name="csrf_token"], input[name="csrf"]');
    const csrfName = csrfInput ? csrfInput.name : 'csrf_token';
    const csrfValue = csrfInput ? csrfInput.value : '';

    let draggingCard = null;

    board.addEventListener('dragstart', function (event) {
        const card = event.target.closest('.kanban-card');
        if (!card) {
            return;
        }
        draggingCard = card;
        card.classList.add('is-dragging');
        event.dataTransfer.effectAllowed = 'move';
        event.dataTransfer.setData('text/plain', card.dataset.threadId);
    });

    board.addEventListener('dragend', function () {
        if (draggingCard) {
            draggingCard.classList.remove('is-dragging');
            draggingCard = null;
        }
        document.querySelectorAll('.kanban-column-body.is-drop-target').forEach(function (el) {
            el.classList.remove('is-drop-target');
        });
    });

    board.addEventListener('dragover', function (event) {
        const target = event.target.closest('.kanban-column-body');
        if (!target) {
            return;
        }
        event.preventDefault();
        event.dataTransfer.dropEffect = 'move';
        target.classList.add('is-drop-target');
    });

    board.addEventListener('dragleave', function (event) {
        const target = event.target.closest('.kanban-column-body');
        if (target && !target.contains(event.relatedTarget)) {
            target.classList.remove('is-drop-target');
        }
    });

    board.addEventListener('drop', function (event) {
        const target = event.target.closest('.kanban-column-body');
        if (!target || !draggingCard) {
            return;
        }
        event.preventDefault();
        const newStatus = target.dataset.statusTarget;
        const oldStatus = draggingCard.dataset.status;
        if (newStatus === oldStatus) {
            return;
        }
        const threadId = draggingCard.dataset.threadId;

        // Optimistic move so the UI feels instant.
        target.appendChild(draggingCard);
        draggingCard.dataset.status = newStatus;

        const form = new FormData();
        form.set(csrfName, csrfValue);
        form.set('thread_id', threadId);
        form.set('status', newStatus);

        fetch('index.php' + window.location.search, {
            method: 'POST',
            body: form,
            credentials: 'same-origin',
            headers: { 'HX-Request': 'true' }
        })
            .then(function (response) {
                if (!response.ok) {
                    throw new Error('Move failed: ' + response.status);
                }
                return response.text();
            })
            .then(function (html) {
                // Replace the board with the server's authoritative
                // version — re-renders counts, empty placeholders, etc.
                const wrapper = document.createElement('div');
                wrapper.innerHTML = html.trim();
                const newBoard = wrapper.querySelector('#kanbanBoard');
                if (newBoard) {
                    board.replaceWith(newBoard);
                }
            })
            .catch(function (err) {
                window.alert(err.message || 'Could not move the thread.');
                // Roll back: server is still source of truth, easiest
                // path is a full reload.
                window.location.reload();
            });
    });
})();
</script>
<?php endif; ?>
<?php include __DIR__ . '/../includes/footer.php'; ?>
