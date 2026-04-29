<?php

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/flash.php';
require_once __DIR__ . '/../includes/page_feedback_service.php';
require_once __DIR__ . '/../includes/page_feedback_github_service.php';

requireAuth();
if (!canViewPageFeedback()) {
    showAccessDenied('Access Denied', 'You do not have permission to view page feedback.');
    exit;
}

$threadId = (int)($_GET['id'] ?? 0);
if ($threadId <= 0) {
    http_response_code(404);
    exit('Feedback thread not found.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();

    try {
        if (($_POST['action'] ?? '') === 'comment' && canCreatePageFeedback()) {
            addPageFeedbackComment($db, $threadId, (string)($_POST['body'] ?? ''), (string)getAuthenticatedUser());
            redirectWithFlash('thread.php?id=' . $threadId, 'Comment added.', 'success');
        }

        if (($_POST['action'] ?? '') === 'status' && canModeratePageFeedback()) {
            setPageFeedbackStatus($db, $threadId, (string)($_POST['status'] ?? ''), (string)getAuthenticatedUser());
            redirectWithFlash('thread.php?id=' . $threadId, 'Status updated.', 'success');
        }

        if (($_POST['action'] ?? '') === 'sync' && canModeratePageFeedback()) {
            $pushResult = pushPageFeedbackThreadToGitHub($db, $threadId);
            if (!$pushResult['ok']) {
                redirectWithFlash(
                    'thread.php?id=' . $threadId,
                    'GitHub push failed: ' . ($pushResult['message'] ?? 'unknown error'),
                    'danger'
                );
            }
            $commentsResult = pushPendingPageFeedbackComments($db, $threadId);
            $commentMsg = '';
            if (($commentsResult['data']['pushed'] ?? 0) > 0) {
                $commentMsg = ' ' . (int)$commentsResult['data']['pushed'] . ' comment(s) synced.';
            }
            redirectWithFlash(
                'thread.php?id=' . $threadId,
                'Pushed to GitHub.' . $commentMsg,
                'success'
            );
        }
    } catch (InvalidArgumentException $e) {
        setFlash($e->getMessage(), 'danger');
        header('Location: thread.php?id=' . $threadId);
        exit;
    }
}

$thread = getPageFeedbackThread($db, $threadId);
if ($thread === null) {
    http_response_code(404);
    exit('Feedback thread not found.');
}

$flash = getFlash();
$page_title = 'Feedback Thread #' . $threadId;
include __DIR__ . '/../includes/header.php';
?>
<div class="container py-4">
    <div class="d-flex justify-content-between align-items-start gap-3 mb-4">
        <div>
            <a href="index.php" class="text-decoration-none small">&larr; Back to Page Feedback</a>
            <h1 class="h3 mt-2 mb-1"><?= htmlspecialchars($thread['note_title'] ?: 'Untitled feedback') ?></h1>
            <p class="text-body-secondary mb-0">
                <code><?= htmlspecialchars((string)$thread['page_path']) ?></code>
                <span class="mx-2">•</span>
                Created by <?= htmlspecialchars((string)$thread['created_by']) ?>
                <span class="mx-2">•</span>
                <?= htmlspecialchars((string)$thread['created_at']) ?>
            </p>
        </div>
        <div class="text-end">
            <div class="mb-2"><span class="badge text-bg-warning"><?= htmlspecialchars((string)$thread['priority']) ?></span></div>
            <div><span class="badge text-bg-secondary"><?= htmlspecialchars((string)$thread['status']) ?></span></div>
        </div>
    </div>

    <?php if ($flash) : ?>
    <div class="alert alert-<?= htmlspecialchars($flash['type']) ?>"><?= htmlspecialchars($flash['message']) ?></div>
    <?php endif; ?>

    <div class="row g-4">
        <div class="col-lg-8">
            <div class="card shadow-sm mb-4">
                <div class="card-header">
                    <strong>Feedback</strong>
                </div>
                <div class="card-body">
                    <p class="mb-3"><?= nl2br(htmlspecialchars((string)$thread['note_body'])) ?></p>
                    <dl class="row small mb-0">
                        <dt class="col-sm-3">Page URL</dt>
                        <dd class="col-sm-9"><a href="<?= htmlspecialchars((string)$thread['page_url']) ?>"><?= htmlspecialchars((string)$thread['page_url']) ?></a></dd>
                        <dt class="col-sm-3">Selector</dt>
                        <dd class="col-sm-9"><code><?= htmlspecialchars((string)$thread['selector']) ?></code></dd>
                        <dt class="col-sm-3">Coordinates</dt>
                        <dd class="col-sm-9"><?= htmlspecialchars((string)$thread['x']) ?>, <?= htmlspecialchars((string)$thread['y']) ?></dd>
                    </dl>
                </div>
            </div>

            <div class="card shadow-sm">
                <div class="card-header">
                    <strong>Comments</strong>
                </div>
                <div class="card-body">
                    <?php if (empty($thread['comments'])) : ?>
                    <p class="text-body-secondary mb-4">No comments yet.</p>
                    <?php else : ?>
                        <div class="d-flex flex-column gap-3 mb-4">
                            <?php foreach ($thread['comments'] as $comment) : ?>
                            <div class="border rounded p-3">
                                <div class="d-flex justify-content-between small text-body-secondary mb-2">
                                    <span><?= htmlspecialchars((string)$comment['created_by']) ?></span>
                                    <span><?= htmlspecialchars((string)$comment['created_at']) ?></span>
                                </div>
                                <div><?= nl2br(htmlspecialchars((string)$comment['body'])) ?></div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>

                    <?php if (canCreatePageFeedback()) : ?>
                    <form method="post">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="comment">
                        <div class="mb-3">
                            <label class="form-label" for="feedbackCommentBody">Add Comment</label>
                            <textarea class="form-control" id="feedbackCommentBody" name="body" rows="4" required></textarea>
                        </div>
                        <button type="submit" class="btn btn-primary">Post Comment</button>
                    </form>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="col-lg-4">
            <?php
            $syncStatus = (string)($thread['sync_status'] ?? 'pending');
            $syncBadge = match ($syncStatus) {
                'synced' => 'text-bg-success',
                'error' => 'text-bg-danger',
                'orphaned' => 'text-bg-warning',
                default => 'text-bg-secondary',
            };
            $syncEnabled = isPageFeedbackGitHubEnabled();
            ?>
            <div class="card shadow-sm mb-4">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <strong>GitHub</strong>
                    <span class="badge <?= $syncBadge ?>"><?= htmlspecialchars($syncStatus) ?></span>
                </div>
                <div class="card-body">
                    <?php if (!empty($thread['github_issue_url'])) : ?>
                    <p class="mb-2">
                        <a href="<?= htmlspecialchars((string)$thread['github_issue_url']) ?>" target="_blank" rel="noopener">
                            Issue #<?= (int)$thread['github_issue_number'] ?>
                        </a>
                    </p>
                    <?php else : ?>
                    <p class="text-body-secondary small mb-2">Not yet pushed to GitHub.</p>
                    <?php endif; ?>

                    <?php if (!empty($thread['sync_error'])) : ?>
                    <div class="alert alert-warning-subtle small py-2 mb-2">
                        Last error: <?= htmlspecialchars((string)$thread['sync_error']) ?>
                    </div>
                    <?php endif; ?>

                    <?php if (!empty($thread['github_last_synced_at'])) : ?>
                    <p class="small text-body-secondary mb-2">
                        Last synced: <?= htmlspecialchars((string)$thread['github_last_synced_at']) ?>
                    </p>
                    <?php endif; ?>

                    <?php if (canModeratePageFeedback() && $syncEnabled) : ?>
                    <form method="post" class="d-grid">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="sync">
                        <button type="submit" class="btn btn-sm btn-outline-primary">Push now</button>
                    </form>
                    <?php elseif (canModeratePageFeedback() && !$syncEnabled) : ?>
                    <p class="small text-body-secondary mb-0">
                        GitHub sync is disabled. Enable it in <code>app_settings</code>
                        (<code>page_feedback_enabled</code>).
                    </p>
                    <?php endif; ?>
                </div>
            </div>

            <?php if (canModeratePageFeedback()) : ?>
            <div class="card shadow-sm mb-4">
                <div class="card-header">
                    <strong>Moderation</strong>
                </div>
                <div class="card-body">
                    <form method="post" class="d-grid gap-3">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="status">
                        <div>
                            <label class="form-label" for="feedbackStatus">Status</label>
                            <select class="form-select" id="feedbackStatus" name="status">
                                <?php foreach (['open', 'triaged', 'in_progress', 'resolved', 'closed', 'archived'] as $status) : ?>
                                <option value="<?= $status ?>" <?= $thread['status'] === $status ? 'selected' : '' ?>><?= ucwords(str_replace('_', ' ', $status)) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <button type="submit" class="btn btn-outline-primary">Update Status</button>
                    </form>
                </div>
            </div>
            <?php endif; ?>

            <div class="card shadow-sm">
                <div class="card-header">
                    <strong>Metadata</strong>
                </div>
                <div class="card-body">
                    <dl class="row small mb-0">
                        <dt class="col-sm-5">Thread ID</dt>
                        <dd class="col-sm-7"><?= (int)$thread['id'] ?></dd>
                        <dt class="col-sm-5">Priority</dt>
                        <dd class="col-sm-7"><?= htmlspecialchars((string)$thread['priority']) ?></dd>
                        <dt class="col-sm-5">Visibility</dt>
                        <dd class="col-sm-7"><?= htmlspecialchars((string)$thread['visibility']) ?></dd>
                        <dt class="col-sm-5">Viewport</dt>
                        <dd class="col-sm-7"><?= htmlspecialchars((string)$thread['viewport_width']) ?> x <?= htmlspecialchars((string)$thread['viewport_height']) ?></dd>
                        <dt class="col-sm-5">Updated</dt>
                        <dd class="col-sm-7"><?= htmlspecialchars((string)($thread['updated_at'] ?: $thread['created_at'])) ?></dd>
                    </dl>
                </div>
            </div>
        </div>
    </div>
</div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
