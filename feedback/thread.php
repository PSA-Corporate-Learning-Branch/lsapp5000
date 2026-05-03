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

$syncStatus = (string)($thread['sync_status'] ?? 'pending');
$syncBadge = match ($syncStatus) {
    'synced' => 'text-bg-success',
    'error' => 'text-bg-danger',
    'orphaned' => 'text-bg-warning',
    default => 'text-bg-secondary',
};
$syncEnabled = isPageFeedbackGitHubEnabled();

$statusKey = (string)$thread['status'];
$statusBadge = match ($statusKey) {
    'open' => 'bg-warning-subtle text-warning-emphasis',
    'in_progress' => 'bg-info-subtle text-info-emphasis',
    'in_review' => 'bg-primary-subtle text-primary-emphasis',
    'closed' => 'bg-success-subtle text-success-emphasis',
    'archived' => 'bg-secondary-subtle text-secondary-emphasis',
    default => 'bg-secondary-subtle text-secondary-emphasis',
};
$statusLabels = [
    'open' => 'To Do',
    'in_progress' => 'In Progress',
    'in_review' => 'In Review',
    'closed' => 'Closed',
    'archived' => 'Archived',
];
$priorityKey = (string)$thread['priority'];
$priorityBadge = match ($priorityKey) {
    'critical' => 'bg-danger-subtle text-danger-emphasis',
    'high' => 'bg-warning-subtle text-warning-emphasis',
    'low' => 'bg-secondary-subtle text-secondary-emphasis',
    default => 'bg-info-subtle text-info-emphasis',
};

include __DIR__ . '/../includes/header.php';
?>

<style>
.collapse-horizontal { transition: none !important; }
#mainContent { transition: none !important; }
@media (max-width: 768px) {
    #filterSidebar { position: fixed; top: 0; left: 0; height: 100vh; z-index: 1050; width: 300px !important; }
    #mainContent { margin-left: 0 !important; width: 100% !important; }
}
</style>

<div class="container-fluid">
    <div class="row">
        <!-- Sidebar -->
        <div class="col-md-3 bg-body-tertiary border-end p-4 collapse collapse-horizontal show" id="filterSidebar" style="min-height: 100vh;">

            <div class="p-3 rounded border <?= $statusBadge ?> mb-3 small">
                <div class="d-flex justify-content-between align-items-center mb-1">
                    <span class="text-uppercase fw-semibold small">Status</span>
                    <span class="fw-semibold"><?= htmlspecialchars($statusLabels[$statusKey] ?? ucwords(str_replace('_', ' ', $statusKey))) ?></span>
                </div>
                <div class="d-flex justify-content-between align-items-center">
                    <span class="text-uppercase fw-semibold small">Priority</span>
                    <span class="badge <?= $priorityBadge ?>"><?= htmlspecialchars($priorityKey) ?></span>
                </div>
            </div>

            <div class="d-grid gap-2 mb-3">
                <?php if (!empty($thread['page_url'])) : ?>
                <a href="<?= htmlspecialchars((string)$thread['page_url']) ?>" target="_blank" rel="noopener" class="btn btn-outline-primary">
                    <i class="bi bi-box-arrow-up-right me-1" aria-hidden="true"></i>View page
                </a>
                <?php endif; ?>
                <?php if (!empty($thread['github_issue_url'])) : ?>
                <a href="<?= htmlspecialchars((string)$thread['github_issue_url']) ?>" target="_blank" rel="noopener" class="btn btn-outline-secondary">
                    <i class="bi bi-github me-1" aria-hidden="true"></i>Issue #<?= (int)$thread['github_issue_number'] ?>
                </a>
                <?php endif; ?>
            </div>

            <h2 class="h6 text-body-secondary text-uppercase mt-4 mb-2">GitHub</h2>
            <?php $isLinked = (int)($thread['github_issue_number'] ?? 0) > 0; ?>
            <div class="p-2 bg-body-secondary rounded small mb-3">
                <?php if ($isLinked) : ?>
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <span class="text-body-secondary">Sync</span>
                    <span class="badge <?= $syncBadge ?>"><?= htmlspecialchars($syncStatus) ?></span>
                </div>
                <?php if (!empty($thread['sync_error'])) : ?>
                <div class="alert alert-warning-subtle small py-2 mb-2 mt-2">
                    Last error: <?= htmlspecialchars((string)$thread['sync_error']) ?>
                </div>
                <?php endif; ?>
                <?php if (!empty($thread['github_last_synced_at'])) : ?>
                <div class="d-flex justify-content-between">
                    <span class="text-body-secondary">Last synced</span>
                    <span><?= htmlspecialchars((string)$thread['github_last_synced_at']) ?></span>
                </div>
                <?php endif; ?>
                <?php if (canModeratePageFeedback() && $syncEnabled) : ?>
                <div class="d-grid gap-2 mt-2">
                    <form method="post">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="sync">
                        <button type="submit" class="btn btn-sm btn-outline-primary w-100">Push now</button>
                    </form>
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
                </div>
                <?php elseif (canModeratePageFeedback() && !$syncEnabled) : ?>
                <p class="small text-body-secondary mb-0 mt-2">
                    GitHub sync is disabled. Enable it in <code>app_settings</code>
                    (<code>page_feedback_enabled</code>).
                </p>
                <?php endif; ?>

                <?php else : // Not yet pushed to GitHub ?>
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <span class="text-body-secondary">Status</span>
                    <span class="badge text-bg-secondary">Local only</span>
                </div>
                <p class="text-body-secondary mb-2">
                    This feedback hasn't been published to GitHub. Pins stay local
                    until an admin promotes them — only escalate when the issue
                    needs developer attention.
                </p>
                <?php if (!empty($thread['sync_error'])) : ?>
                <div class="alert alert-warning-subtle small py-2 mb-2">
                    Last error: <?= htmlspecialchars((string)$thread['sync_error']) ?>
                </div>
                <?php endif; ?>
                <?php if (canModeratePageFeedback() && $syncEnabled) : ?>
                <form method="post" class="d-grid mt-2">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="sync">
                    <button type="submit" class="btn btn-sm btn-primary">
                        <i class="bi bi-github me-1" aria-hidden="true"></i>Create GitHub issue
                    </button>
                </form>
                <?php elseif (canModeratePageFeedback() && !$syncEnabled) : ?>
                <p class="small text-body-secondary mb-0 mt-2">
                    GitHub sync is disabled. Enable it in <code>app_settings</code>
                    (<code>page_feedback_enabled</code>).
                </p>
                <?php endif; ?>
                <?php endif; ?>
            </div>

            <?php if (canModeratePageFeedback()) : ?>
            <h2 class="h6 text-body-secondary text-uppercase mt-4 mb-2">Moderation</h2>
            <form method="post" class="d-grid gap-2 mb-3">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="status">
                <select class="form-select form-select-sm" id="feedbackStatus" name="status" aria-label="Status">
                    <?php foreach ($statusLabels as $status => $label) : ?>
                    <option value="<?= $status ?>" <?= $thread['status'] === $status ? 'selected' : '' ?>><?= htmlspecialchars($label) ?></option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" class="btn btn-sm btn-outline-primary">Update status</button>
            </form>
            <?php endif; ?>

            <?php if (!empty($syncRuns)) : ?>
            <h2 class="h6 text-body-secondary text-uppercase mt-4 mb-2">Sync history</h2>
            <ul class="list-group list-group-flush small mb-3">
                <?php
                foreach ($syncRuns as $run) :
                    $runBadge = match ((string)$run['status']) {
                        'success' => 'text-bg-success',
                        'partial' => 'text-bg-warning',
                        'error' => 'text-bg-danger',
                        'running' => 'text-bg-info',
                        default => 'text-bg-secondary',
                    };
                    ?>
                    <li class="list-group-item bg-transparent px-0 py-2 d-flex justify-content-between align-items-center gap-2">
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
            <?php endif; ?>

            <h2 class="h6 text-body-secondary text-uppercase mt-4 mb-2">Metadata</h2>
            <div class="p-2 bg-body-secondary rounded small mb-3">
                <div class="d-flex justify-content-between"><span class="text-body-secondary">Thread</span><span>#<?= (int)$thread['id'] ?></span></div>
                <div class="d-flex justify-content-between"><span class="text-body-secondary">Visibility</span><span><?= htmlspecialchars((string)$thread['visibility']) ?></span></div>
                <div class="d-flex justify-content-between"><span class="text-body-secondary">Viewport</span><span><?= htmlspecialchars((string)$thread['viewport_width']) ?>×<?= htmlspecialchars((string)$thread['viewport_height']) ?></span></div>
                <div class="d-flex justify-content-between"><span class="text-body-secondary">Coordinates</span><span><?= htmlspecialchars((string)$thread['x']) ?>, <?= htmlspecialchars((string)$thread['y']) ?></span></div>
                <?php if (!empty($thread['selector'])) : ?>
                <div class="mt-1"><span class="text-body-secondary">Selector</span><br><code class="text-break"><?= htmlspecialchars((string)$thread['selector']) ?></code></div>
                <?php endif; ?>
                <div class="d-flex justify-content-between mt-1"><span class="text-body-secondary">Updated</span><span><?= htmlspecialchars((string)($thread['updated_at'] ?: $thread['created_at'])) ?></span></div>
            </div>

            <?php if (canModeratePageFeedback()) : ?>
            <h2 class="h6 text-danger-emphasis text-uppercase mt-4 mb-2">Danger zone</h2>
            <details class="mb-3">
                <summary class="btn btn-sm btn-outline-danger w-100">Delete this feedback</summary>
                <div class="border border-danger-subtle rounded p-2 mt-2">
                    <p class="small text-body-secondary mb-2">
                        Removes the local thread and its comments. The linked GitHub
                        issue is <strong>not</strong> deleted.
                    </p>
                    <form method="post">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="delete">
                        <p class="small mb-2">Type <code>DELETE</code> to confirm.</p>
                        <input type="text" name="confirm" pattern="DELETE" required
                               class="form-control form-control-sm mb-2" autocomplete="off">
                        <button type="submit" class="btn btn-sm btn-danger w-100">
                            Permanently delete
                        </button>
                    </form>
                </div>
            </details>
            <?php endif; ?>
        </div>

        <!-- Main Content -->
        <div class="col p-4" id="mainContent">
            <div class="d-flex align-items-center mb-3">
                <button class="btn btn-outline-secondary me-3" type="button"
                        data-bs-toggle="collapse" data-bs-target="#filterSidebar"
                        aria-expanded="true" aria-controls="filterSidebar"
                        aria-label="Toggle sidebar">
                    <i class="bi bi-layout-sidebar" aria-hidden="true"></i>
                </button>
                <nav aria-label="breadcrumb">
                    <ol class="breadcrumb mb-0">
                        <li class="breadcrumb-item"><a href="index.php" class="text-decoration-none">Page Feedback</a></li>
                        <li class="breadcrumb-item active" aria-current="page">#<?= (int)$thread['id'] ?></li>
                    </ol>
                </nav>
            </div>

            <h1 class="h4 mb-2"><?= htmlspecialchars($thread['note_title'] ?: (!empty($thread['original_text']) ? 'Suggested edit' : 'Untitled feedback')) ?></h1>
            <p class="text-body-secondary mb-3 small">
                <code><?= htmlspecialchars((string)$thread['page_path']) ?></code>
                <span class="mx-2">•</span>
                Created by <?= htmlspecialchars((string)$thread['created_by']) ?>
                <span class="mx-2">•</span>
                <?= htmlspecialchars((string)$thread['created_at']) ?>
            </p>

            <?php if ($flash) : ?>
            <div class="alert alert-<?= htmlspecialchars($flash['type']) ?>"><?= htmlspecialchars($flash['message']) ?></div>
            <?php endif; ?>

            <?php
            $original = $thread['original_text'] ?? null;
            $proposed = $thread['proposed_text'] ?? null;
            $hasSuggestedEdit = $original !== null && $original !== '';
            ?>
            <?php if ($hasSuggestedEdit) : ?>
            <div class="card shadow-sm mb-4 border-info-subtle">
                <div class="card-header bg-info-subtle d-flex align-items-center gap-2">
                    <i class="bi bi-pencil-square" aria-hidden="true"></i>
                    <strong>Suggested edit</strong>
                </div>
                <div class="card-body">
                    <div class="mb-3">
                        <div class="text-uppercase small text-body-secondary fw-semibold mb-1">Original</div>
                        <blockquote class="border-start border-3 ps-3 py-1 mb-0">
                            <?= nl2br(htmlspecialchars((string)$original)) ?>
                        </blockquote>
                    </div>
                    <div>
                        <div class="text-uppercase small text-body-secondary fw-semibold mb-1">Proposed</div>
                        <?php if ($proposed === null || $proposed === '') : ?>
                        <p class="mb-0 fst-italic text-body-secondary">Remove this text entirely.</p>
                        <?php else : ?>
                        <blockquote class="border-start border-3 border-success ps-3 py-1 mb-0">
                            <?= nl2br(htmlspecialchars((string)$proposed)) ?>
                        </blockquote>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <div class="card shadow-sm mb-4">
                <div class="card-header">
                    <strong><?= $hasSuggestedEdit ? 'Reason for change' : 'Feedback' ?></strong>
                </div>
                <div class="card-body">
                    <p class="mb-0"><?= nl2br(htmlspecialchars((string)$thread['note_body'])) ?></p>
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

            <div class="card shadow-sm mb-4">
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
    </div>
</div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
