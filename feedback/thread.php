<?php

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/flash.php';
require_once __DIR__ . '/../includes/page_feedback_service.php';
require_once __DIR__ . '/../includes/page_feedback_github_service.php';
require_once __DIR__ . '/../includes/page_feedback_attachment_service.php';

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

        if (($_POST['action'] ?? '') === 'pull' && canModeratePageFeedback()) {
            $pullResult = pullPageFeedbackThreadFromGitHub($db, $threadId);
            if (!$pullResult['ok']) {
                redirectWithFlash(
                    'thread.php?id=' . $threadId,
                    'GitHub pull failed: ' . ($pullResult['message'] ?? 'unknown error'),
                    'danger'
                );
            }
            $imported = (int)($pullResult['data']['comments_imported'] ?? 0);
            $importedMsg = $imported > 0 ? ' Imported ' . $imported . ' GitHub comment(s).' : '';
            redirectWithFlash(
                'thread.php?id=' . $threadId,
                'Pulled latest from GitHub.' . $importedMsg,
                'success'
            );
        }

        if (($_POST['action'] ?? '') === 'repair' && canModeratePageFeedback()) {
            $repairResult = repairPageFeedbackThreadSync($db, $threadId);
            if (!$repairResult['ok']) {
                redirectWithFlash(
                    'thread.php?id=' . $threadId,
                    'Repair failed: ' . ($repairResult['message'] ?? 'unknown error'),
                    'danger'
                );
            }
            redirectWithFlash(
                'thread.php?id=' . $threadId,
                'Sync link verified.',
                'success'
            );
        }

        if (($_POST['action'] ?? '') === 'attach' && canCreatePageFeedback()) {
            $upload = $_FILES['attachment'] ?? null;
            if (!is_array($upload) || ($upload['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                redirectWithFlash('thread.php?id=' . $threadId, 'No file selected.', 'danger');
            }
            try {
                attachPageFeedbackFile($db, $threadId, $upload, (string)getAuthenticatedUser());
                redirectWithFlash('thread.php?id=' . $threadId, 'Attachment uploaded.', 'success');
            } catch (RuntimeException $e) {
                redirectWithFlash('thread.php?id=' . $threadId, 'Upload failed: ' . $e->getMessage(), 'danger');
            }
        }

        if (($_POST['action'] ?? '') === 'attachment_delete' && canModeratePageFeedback()) {
            $attachmentId = (int)($_POST['attachment_id'] ?? 0);
            if ($attachmentId > 0) {
                $existing = getPageFeedbackAttachment($db, $attachmentId);
                if ($existing && (int)$existing['thread_id'] === $threadId) {
                    deletePageFeedbackAttachment($db, $attachmentId);
                    redirectWithFlash('thread.php?id=' . $threadId, 'Attachment deleted.', 'success');
                }
            }
            redirectWithFlash('thread.php?id=' . $threadId, 'Attachment not found.', 'danger');
        }

        if (($_POST['action'] ?? '') === 'delete' && canModeratePageFeedback()) {
            if (trim((string)($_POST['confirm'] ?? '')) !== 'DELETE') {
                redirectWithFlash(
                    'thread.php?id=' . $threadId,
                    'Type DELETE to confirm thread deletion.',
                    'danger'
                );
            }
            foreach (listPageFeedbackAttachments($db, $threadId) as $att) {
                deletePageFeedbackAttachment($db, (int)$att['id']);
            }
            deletePageFeedbackThread($db, $threadId);
            redirectWithFlash('index.php', 'Feedback thread #' . $threadId . ' deleted.', 'success');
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

$attachments = listPageFeedbackAttachments($db, $threadId);
$syncRuns = getPageFeedbackSyncRunsForThread($db, $threadId, 5);
$base = APP_BASE_PATH;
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

            <div class="card shadow-sm mb-4">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <strong>Attachments</strong>
                    <span class="badge text-bg-secondary"><?= count($attachments) ?></span>
                </div>
                <div class="card-body">
                    <?php if (empty($attachments)) : ?>
                    <p class="text-body-secondary mb-3 small">No attachments yet.</p>
                    <?php else : ?>
                    <ul class="list-unstyled mb-3">
                        <?php foreach ($attachments as $att) : ?>
                        <li class="d-flex justify-content-between align-items-center border-bottom py-2">
                            <span>
                                <a href="<?= $base ?>/feedback/attachments.php?id=<?= (int)$att['id'] ?>"
                                   target="_blank" rel="noopener">
                                    <?= htmlspecialchars((string)$att['filename']) ?>
                                </a>
                                <small class="text-body-secondary ms-2">
                                    <?= htmlspecialchars((string)$att['mime_type']) ?>
                                    · <?= number_format((int)$att['size_bytes'] / 1024, 1) ?> KB
                                    · <?= htmlspecialchars((string)$att['created_by']) ?>
                                </small>
                            </span>
                            <span class="d-flex gap-2">
                                <a class="btn btn-sm btn-outline-secondary"
                                   href="<?= $base ?>/feedback/attachments.php?id=<?= (int)$att['id'] ?>&download=1">
                                    Download
                                </a>
                                <?php if (canModeratePageFeedback()) : ?>
                                <form method="post" onsubmit="return confirm('Delete this attachment?');">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="attachment_delete">
                                    <input type="hidden" name="attachment_id" value="<?= (int)$att['id'] ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-danger">Delete</button>
                                </form>
                                <?php endif; ?>
                            </span>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php endif; ?>

                    <?php if (canCreatePageFeedback()) : ?>
                    <form method="post" enctype="multipart/form-data" class="d-flex gap-2 align-items-end">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="attach">
                        <div class="flex-grow-1">
                            <label class="form-label small mb-1" for="feedbackAttachment">Add a screenshot or PDF</label>
                            <input class="form-control form-control-sm" type="file" id="feedbackAttachment"
                                   name="attachment"
                                   accept="image/png,image/jpeg,image/gif,image/webp,application/pdf" required>
                            <div class="form-text">
                                PNG, JPEG, GIF, WebP, or PDF. Max
                                <?= number_format(pageFeedbackAttachmentMaxBytes() / (1024 * 1024), 0) ?> MB.
                            </div>
                        </div>
                        <button type="submit" class="btn btn-sm btn-outline-primary">Upload</button>
                    </form>
                    <?php endif; ?>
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
                                <?php $isGithub = ($comment['source'] ?? 'local') === 'github'; ?>
                            <div class="border rounded p-3 <?= $isGithub ? 'bg-info-subtle' : '' ?>">
                                <div class="d-flex justify-content-between small text-body-secondary mb-2">
                                    <span>
                                        <?= htmlspecialchars((string)$comment['created_by']) ?>
                                        <?php if ($isGithub) : ?>
                                        <span class="badge text-bg-info ms-2">from GitHub</span>
                                        <?php endif; ?>
                                    </span>
                                    <span>
                                        <?= htmlspecialchars((string)$comment['created_at']) ?>
                                        <?php if ($isGithub && !empty($comment['github_comment_url'])) : ?>
                                        <a class="ms-2" href="<?= htmlspecialchars((string)$comment['github_comment_url']) ?>"
                                           target="_blank" rel="noopener">view</a>
                                        <?php endif; ?>
                                    </span>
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
                    <div class="d-grid gap-2">
                        <form method="post">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="sync">
                            <button type="submit" class="btn btn-sm btn-outline-primary w-100">Push now</button>
                        </form>
                        <?php if ((int)($thread['github_issue_number'] ?? 0) > 0) : ?>
                        <form method="post">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="pull">
                            <button type="submit" class="btn btn-sm btn-outline-secondary w-100">Pull now</button>
                        </form>
                        <form method="post">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="repair">
                            <button type="submit" class="btn btn-sm btn-outline-secondary w-100">Repair link</button>
                        </form>
                        <?php endif; ?>
                    </div>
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

            <?php if (!empty($syncRuns)) : ?>
            <div class="card shadow-sm mb-4">
                <div class="card-header">
                    <strong>Sync history</strong>
                </div>
                <ul class="list-group list-group-flush small">
                    <?php foreach ($syncRuns as $run) : ?>
                        <?php
                        $runBadge = match ((string)$run['status']) {
                            'success' => 'text-bg-success',
                            'partial' => 'text-bg-warning',
                            'error' => 'text-bg-danger',
                            'running' => 'text-bg-info',
                            default => 'text-bg-secondary',
                        };
                        ?>
                    <li class="list-group-item d-flex justify-content-between align-items-center gap-2">
                        <span>
                            <span class="badge text-bg-secondary me-1"><?= htmlspecialchars((string)$run['direction']) ?></span>
                            <span class="badge <?= $runBadge ?>"><?= htmlspecialchars((string)$run['status']) ?></span>
                        </span>
                        <span class="text-body-secondary">
                            <?= htmlspecialchars((string)($run['finished_at'] ?: $run['started_at'])) ?>
                        </span>
                    </li>
                    <?php endforeach; ?>
                </ul>
            </div>
            <?php endif; ?>

            <?php if (canModeratePageFeedback()) : ?>
            <div class="card shadow-sm border-danger-subtle mb-4">
                <div class="card-header bg-danger-subtle">
                    <strong>Danger zone</strong>
                </div>
                <div class="card-body">
                    <p class="small text-body-secondary mb-3">
                        Deleting this thread removes the local record and all of its comments.
                        It does <strong>not</strong> close or delete the GitHub issue. Use this
                        when the remote issue has been deleted and the LSApp thread is now
                        orphaned, or when the feedback was filed in error.
                    </p>
                    <details>
                        <summary class="btn btn-sm btn-outline-danger">Delete this feedback</summary>
                        <form method="post" class="mt-3">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="delete">
                            <p class="small mb-2">Type <code>DELETE</code> to confirm.</p>
                            <input type="text" name="confirm" pattern="DELETE" required
                                   class="form-control form-control-sm mb-2" autocomplete="off">
                            <button type="submit" class="btn btn-sm btn-danger w-100">
                                Permanently delete
                            </button>
                        </form>
                    </details>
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
