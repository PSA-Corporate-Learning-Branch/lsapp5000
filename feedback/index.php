<?php

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/page_feedback_service.php';

requireAuth();
if (!canViewPageFeedback()) {
    showAccessDenied('Access Denied', 'You do not have permission to view page feedback.');
    exit;
}

$tab = (string)($_GET['tab'] ?? 'all');
$allowedTabs = ['all', 'mine', 'needs_sync', 'recent_comments'];
if (!in_array($tab, $allowedTabs, true)) {
    $tab = 'all';
}

$filters = [
    'page_path' => trim((string)($_GET['page_path'] ?? '')),
    'status' => trim((string)($_GET['status'] ?? '')),
    'priority' => trim((string)($_GET['priority'] ?? '')),
    'created_by' => trim((string)($_GET['created_by'] ?? '')),
    'search' => trim((string)($_GET['search'] ?? '')),
];

$queryFilters = array_filter($filters, static fn ($value) => $value !== '');

$currentUserId = (string)getAuthenticatedUser();
if ($tab === 'mine' && $currentUserId !== '') {
    $queryFilters['created_by'] = $currentUserId;
}
if ($tab === 'needs_sync') {
    $queryFilters['sync_status'] = ['pending', 'error', 'orphaned'];
}
if ($tab === 'recent_comments') {
    $queryFilters['order'] = 'recent_comments';
}

$threads = listPageFeedbackThreads($db, $queryFilters);

function pageFeedbackTabUrl(string $tab, array $filters): string
{
    $params = array_filter($filters, static fn ($value) => $value !== '');
    if ($tab !== 'all') {
        $params['tab'] = $tab;
    }
    return $params === [] ? 'index.php' : 'index.php?' . http_build_query($params);
}

function pageFeedbackStatusBadgeClass(string $status): string
{
    return match ($status) {
        'resolved', 'closed' => 'text-bg-success',
        'triaged' => 'text-bg-info',
        'in_progress' => 'text-bg-primary',
        'archived' => 'text-bg-secondary',
        default => 'text-bg-warning',
    };
}

function pageFeedbackPriorityBadgeClass(string $priority): string
{
    return match ($priority) {
        'critical' => 'text-bg-danger',
        'high' => 'text-bg-warning',
        'low' => 'text-bg-secondary',
        default => 'text-bg-light',
    };
}

$page_title = 'Page Feedback';
include __DIR__ . '/../includes/header.php';
?>
    <div class="container-fluid">
        <div class="row">
            <!-- Sidebar Filters -->
            <div class="col-md-3 bg-body-tertiary border-end p-4" style="min-height: 100vh;">
                <h2 class="h5 mb-4">Filters</h2>

                <form method="get" action="">
                    <input type="hidden" name="tab" value="<?= htmlspecialchars($tab) ?>">

                    <div class="mb-4">
                        <label for="feedbackSearch" class="form-label">Search</label>
                        <input type="text" class="form-control" id="feedbackSearch"
                               name="search" value="<?= htmlspecialchars($filters['search']) ?>"
                               placeholder="Title or body...">
                    </div>

                    <div class="mb-4">
                        <label for="feedbackStatus" class="form-label fw-semibold">Status</label>
                        <select class="form-select" id="feedbackStatus" name="status">
                            <option value="">All</option>
                            <?php foreach (['open', 'triaged', 'in_progress', 'resolved', 'closed', 'archived'] as $status) : ?>
                            <option value="<?= $status ?>" <?= $filters['status'] === $status ? 'selected' : '' ?>>
                                <?= ucwords(str_replace('_', ' ', $status)) ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="mb-4">
                        <label for="feedbackPriority" class="form-label fw-semibold">Priority</label>
                        <select class="form-select" id="feedbackPriority" name="priority">
                            <option value="">All</option>
                            <?php foreach (['low', 'normal', 'high', 'critical'] as $priority) : ?>
                            <option value="<?= $priority ?>" <?= $filters['priority'] === $priority ? 'selected' : '' ?>>
                                <?= ucfirst($priority) ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="mb-4">
                        <label for="feedbackPagePath" class="form-label fw-semibold">Page Path</label>
                        <input type="text" class="form-control" id="feedbackPagePath"
                               name="page_path" value="<?= htmlspecialchars($filters['page_path']) ?>"
                               placeholder="/courses.php">
                    </div>

                    <div class="mb-4">
                        <label for="feedbackCreatedBy" class="form-label fw-semibold">Created By</label>
                        <input type="text" class="form-control" id="feedbackCreatedBy"
                               name="created_by" value="<?= htmlspecialchars($filters['created_by']) ?>">
                    </div>

                    <div class="d-grid gap-2">
                        <button type="submit" class="btn btn-primary">Apply Filters</button>
                        <a href="index.php<?= $tab !== 'all' ? '?tab=' . htmlspecialchars($tab) : '' ?>"
                           class="btn btn-secondary">Clear All</a>
                    </div>
                </form>
            </div>

            <!-- Main Content -->
            <div class="col p-4">
                <!-- Header -->
                <div class="bg-body-secondary-subtle p-4 mb-4 rounded">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <h1 class="mb-2">Page Feedback</h1>
                            <p class="text-body-secondary mb-0">
                                Review and manage pinned feedback notes captured across LSApp.
                            </p>
                        </div>
                        <div class="text-body-emphasis">
                            <strong><?= count($threads) ?></strong>
                            thread<?= count($threads) !== 1 ? 's' : '' ?>
                        </div>
                    </div>
                </div>

                <ul class="nav nav-tabs mb-3">
                    <?php foreach (
                        [
                            ['key' => 'all', 'label' => 'All'],
                            ['key' => 'mine', 'label' => 'Mine'],
                            ['key' => 'needs_sync', 'label' => 'Needs sync'],
                            ['key' => 'recent_comments', 'label' => 'Recently commented'],
                        ] as $tabDef
                    ) : ?>
                    <li class="nav-item">
                        <a class="nav-link <?= $tab === $tabDef['key'] ? 'active' : '' ?>"
                           href="<?= htmlspecialchars(pageFeedbackTabUrl($tabDef['key'], $filters)) ?>">
                            <?= htmlspecialchars($tabDef['label']) ?>
                        </a>
                    </li>
                    <?php endforeach; ?>
                </ul>

                <div class="card shadow-sm">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th>ID</th>
                                    <th>Page</th>
                                    <th>Title</th>
                                    <th>Status</th>
                                    <th>Priority</th>
                                    <th>Created By</th>
                                    <th>Comments</th>
                                    <th>Updated</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($threads)) : ?>
                                <tr>
                                    <td colspan="8" class="text-center text-body-secondary py-4">
                                        No page feedback found for the current filters.
                                    </td>
                                </tr>
                                <?php else : ?>
                                    <?php foreach ($threads as $thread) : ?>
                                    <tr>
                                        <td>
                                            <a href="thread.php?id=<?= (int)$thread['id'] ?>"
                                               class="fw-semibold text-decoration-none">
                                                <?= (int)$thread['id'] ?>
                                            </a>
                                        </td>
                                        <td><code><?= htmlspecialchars($thread['page_path']) ?></code></td>
                                        <td>
                                            <div class="fw-semibold">
                                                <?= htmlspecialchars($thread['note_title'] ?: 'Untitled feedback') ?>
                                            </div>
                                            <div class="small text-body-secondary">
                                                <?= htmlspecialchars(mb_strimwidth((string)$thread['note_body'], 0, 120, '…')) ?>
                                            </div>
                                        </td>
                                        <td>
                                            <span class="badge <?= pageFeedbackStatusBadgeClass((string)$thread['status']) ?>">
                                                <?= htmlspecialchars((string)$thread['status']) ?>
                                            </span>
                                        </td>
                                        <td>
                                            <span class="badge <?= pageFeedbackPriorityBadgeClass((string)$thread['priority']) ?>">
                                                <?= htmlspecialchars((string)$thread['priority']) ?>
                                            </span>
                                        </td>
                                        <td><?= htmlspecialchars((string)$thread['created_by']) ?></td>
                                        <td><?= (int)($thread['comment_count'] ?? 0) ?></td>
                                        <td><?= htmlspecialchars((string)($thread['updated_at'] ?: $thread['created_at'])) ?></td>
                                    </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
