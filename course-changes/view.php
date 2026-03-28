<?php
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/Parsedown.php';

requireAuth();

$id = $_GET['id'] ?? null;

if (!$id) {
    header('Location: index.php');
    exit;
}

// Get change request details
$stmt = $db->prepare("
    SELECT
        cc.*,
        c.CourseName,
        c.CourseID
    FROM courses_changes cc
    LEFT JOIN courses c ON cc.courseid = c.CourseID
    WHERE cc.changeid = ?
");
$stmt->execute([$id]);
$request = $stmt->fetch();

if (!$request) {
    header('Location: index.php');
    exit;
}

// Get associated links
$linksStmt = $db->prepare("
    SELECT * FROM courses_changes_links
    WHERE changeid = ?
    ORDER BY created_at
");
$linksStmt->execute([$id]);
$links = $linksStmt->fetchAll();

// Get associated files
$filesStmt = $db->prepare("
    SELECT * FROM courses_changes_files
    WHERE changeid = ?
    ORDER BY uploaded_at
");
$filesStmt->execute([$id]);
$files = $filesStmt->fetchAll();

// Get timeline entries
$timelineStmt = $db->prepare("
    SELECT * FROM courses_changes_timeline
    WHERE changeid = ?
    ORDER BY changed_at ASC
");
$timelineStmt->execute([$id]);
$timeline = $timelineStmt->fetchAll();

// Load guidance for the category from database
$guidance = '';
if (!empty($request['category'])) {
    $guidanceStmt = $db->prepare("
        SELECT guidance
        FROM courses_changes_categories
        WHERE category = ? AND active = 1
    ");
    $guidanceStmt->execute([$request['category']]);
    $guidanceRow = $guidanceStmt->fetch();
    $guidance = $guidanceRow['guidance'] ?? '';
}

$parsedown = new Parsedown();
$parsedown->setSafeMode(true);

$base = APP_BASE_PATH;
$isNewRequest = ($_GET['new'] ?? '') === '1';

// Progress statuses for the timeline
$progressStatuses = ['Not Started', 'In Progress', 'In Review', 'Ready to Publish', 'Closed'];
$currentProgress = $request['progress'] ?: 'Not Started';
$currentProgressIndex = array_search($currentProgress, $progressStatuses);
if ($currentProgressIndex === false) {
    $currentProgressIndex = 0;
}

$page_title = 'Change Request: ' . htmlspecialchars($request['changeid']);
include __DIR__ . '/../includes/header.php';
?>
<link href="<?= $base ?>/assets/css/stepper.css" rel="stylesheet">

<div class="container-fluid mt-4">
    <nav aria-label="breadcrumb" class="mb-3">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="index.php" class="text-decoration-none">Change Requests</a></li>
            <li class="breadcrumb-item active" aria-current="page"><?= htmlspecialchars($request['changeid']) ?></li>
        </ol>
    </nav>

    <div class="row">
        <div class="col-lg-8">
            <!-- Request Header -->
            <div class="card mb-4">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-start mb-3">
                        <div>
                            <h1 class="mb-1">
                                <?php if ($request['CourseName']) : ?>
                                    <a href="../course.php?id=<?= htmlspecialchars($request['CourseID']) ?>" class="text-decoration-none">
                                        <?= htmlspecialchars($request['CourseName']) ?>
                                    </a>
                                <?php else : ?>
                                    Change Request
                                <?php endif; ?>
                            </h1>
                            <h2 class="mb-2"><?= htmlspecialchars($request['category']) ?> Request</h2>
                            <p class="text-body-secondary mb-0">
                                ID: <code><?= htmlspecialchars($request['changeid']) ?></code>
                                <?php if (!empty($request['github_issue_url'])) : ?>
                                    <a href="<?= htmlspecialchars($request['github_issue_url']) ?>" target="_blank" rel="noopener" class="ms-2">
                                        <i class="bi bi-github"></i> #<?= (int)$request['github_issue_number'] ?>
                                    </a>
                                <?php endif; ?>
                            </p>
                        </div>
                        <div class="d-flex gap-2">
                            <?php if ($request['urgent']) : ?>
                                <span class="badge bg-danger">Urgent</span>
                            <?php endif; ?>
                            <?php if ($request['approval_status']) : ?>
                                <span class="badge bg-primary"><?= htmlspecialchars($request['approval_status']) ?></span>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="row mb-3">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <strong class="text-body-secondary">Scope:</strong><br>
                                <?php
                                $scopeClass = match ($request['scope']) {
                                    'Minor' => 'bg-success',
                                    'Moderate' => 'bg-warning',
                                    'Major' => 'bg-danger',
                                    default => 'bg-secondary-subtle text-body-emphasis'
                                };
                                ?>
                                <span class="badge <?= $scopeClass ?>">
                                    <?= htmlspecialchars($request['scope'] ?: 'Unknown') ?>
                                </span>
                            </div>
                        </div>

                        <div class="col-md-6">
                            <div class="mb-3">
                                <strong class="text-body-secondary">Assigned To:</strong><br>
                                <?php if ($request['assign_to']) : ?>
                                    <span class="badge bg-primary"><?= htmlspecialchars($request['assign_to']) ?></span>
                                    <button class="btn btn-sm btn-success ms-2" id="claim-button" data-changeid="<?= htmlspecialchars($request['changeid']) ?>">
                                        Claim
                                    </button>
                                <?php else : ?>
                                    <span class="text-body-secondary">Unassigned</span>
                                    <button class="btn btn-sm btn-success ms-2" id="claim-button" data-changeid="<?= htmlspecialchars($request['changeid']) ?>">
                                        Claim
                                    </button>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <div class="mb-3 p-3 bg-body-tertiary-subtle rounded">
                        <?= $parsedown->text(htmlspecialchars($request['description'])) ?>
                    </div>

                    <?php if ($request['crm_ticket_reference']) : ?>
                        <div class="mb-3">
                            <strong class="text-body-secondary">CRM Ticket / Resource Review Reference:</strong><br>
                            <a href="https://rightnow.gov.bc.ca" target="_blank" rel="noopener">
                                <?= htmlspecialchars($request['crm_ticket_reference']) ?>
                            </a>
                        </div>
                    <?php endif; ?>

                    <div class="row mt-4">
                        <div class="col-md-6">
                            <?php if ($request['date_created']) : ?>
                                <div class="mb-2">
                                    <strong class="text-body-secondary">Created:</strong><br>
                                    <?= date('F j, Y g:i A', $request['date_created']) ?>
                                    <?php if ($request['created_by']) : ?>
                                        by <?= htmlspecialchars($request['created_by']) ?>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                        </div>

                        <div class="col-md-6">
                            <?php if ($request['date_modified']) : ?>
                                <div class="mb-2">
                                    <strong class="text-body-secondary">Last Modified:</strong><br>
                                    <?= date('F j, Y g:i A', $request['date_modified']) ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="mt-3">
                        <a href="edit.php?id=<?= htmlspecialchars($request['changeid']) ?>" class="btn btn-primary">
                            Edit Request
                        </a>
                    </div>
                </div>
            </div>

            <!-- Progress Timeline -->
            <div class="card mb-4">
                <div class="card-header">
                    <h2 class="h5 mb-0">Progress</h2>
                </div>
                <div class="card-body">
                    <nav aria-label="Request progress" class="stepper stepper--readonly">
                        <ol class="stepper-list" id="progress-stepper">
                            <?php foreach ($progressStatuses as $i => $status) :
                                $isCompleted = $i < $currentProgressIndex;
                                $isActive = $i === $currentProgressIndex;
                                ?>
                            <li class="stepper-step <?= $isCompleted ? 'completed' : '' ?> <?= $isActive ? 'active' : '' ?>"
                                data-status="<?= htmlspecialchars($status) ?>">
                                <span class="stepper-circle" aria-hidden="true"><?= $isCompleted ? '&#10003;' : ($i + 1) ?></span>
                                <span class="stepper-label"><?= htmlspecialchars($status) ?></span>
                            </li>
                            <?php endforeach; ?>
                        </ol>
                    </nav>
                    <?php if ($currentProgress !== 'Closed') :
                        $nextStatus = $progressStatuses[$currentProgressIndex + 1] ?? null;
                        ?>
                        <?php if ($nextStatus) : ?>
                            <div class="text-center mt-3">
                                <button class="btn btn-success" id="progress-button"
                                        data-changeid="<?= htmlspecialchars($request['changeid']) ?>"
                                        data-progress="<?= htmlspecialchars($currentProgress) ?>">
                                    Mark as <?= htmlspecialchars($nextStatus) ?>
                                </button>
                            </div>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Links Section -->
            <?php if (!empty($links)) : ?>
                <div class="card mb-4">
                    <div class="card-header">
                        <h2 class="h5 mb-0">Links</h2>
                    </div>
                    <div class="card-body">
                        <ul class="list-group list-group-flush">
                            <?php foreach ($links as $link) : ?>
                                <li class="list-group-item">
                                    <a href="<?= htmlspecialchars($link['url']) ?>" target="_blank" rel="noopener noreferrer">
                                        <?= htmlspecialchars($link['description'] ?: $link['url']) ?>
                                    </a>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                </div>
            <?php endif; ?>

            <!-- Files Section -->
            <?php if (!empty($files)) : ?>
                <div class="card mb-4">
                    <div class="card-header">
                        <h2 class="h5 mb-0">Uploaded Files</h2>
                    </div>
                    <div class="card-body">
                        <ul class="list-group list-group-flush">
                            <?php foreach ($files as $file) : ?>
                                <li class="list-group-item d-flex justify-content-between align-items-center">
                                    <div>
                                        <a href="download-file.php?file=<?= urlencode($file['filename']) ?>">
                                            <?= htmlspecialchars($file['original_filename']) ?>
                                        </a>
                                        <br>
                                        <small class="text-body-secondary">
                                            Uploaded <?= date('M j, Y g:i A', $file['uploaded_at']) ?>
                                            <?php if ($file['uploaded_by']) : ?>
                                                by <?= htmlspecialchars($file['uploaded_by']) ?>
                                            <?php endif; ?>
                                        </small>
                                    </div>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                </div>
            <?php endif; ?>
        </div>

        <!-- Sidebar -->
        <div class="col-lg-4">
            <!-- Guidance -->
            <?php if (!empty($guidance)) : ?>
                <div class="card mb-3">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <h2 class="h5 mb-0">Guidance</h2>
                        <a href="guidance.php" class="btn btn-sm btn-outline-secondary">Manage</a>
                    </div>
                    <div class="card-body">
                        <?= $parsedown->text($guidance) ?>
                    </div>
                </div>
            <?php else : ?>
                <div class="card mb-3">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <h2 class="h5 mb-0">Guidance</h2>
                        <a href="guidance.php" class="btn btn-sm btn-outline-secondary">Manage</a>
                    </div>
                    <div class="card-body">
                        <p class="text-body-secondary">No guidance available for this category.</p>
                        <a href="guidance.php" class="btn btn-sm btn-primary">Add Guidance</a>
                    </div>
                </div>
            <?php endif; ?>

            <!-- Comments Section -->
            <div class="card mb-3">
                <div class="card-header">
                    <h2 class="h5 mb-0">Comments</h2>
                </div>
                <div class="card-body">
                    <details>
                        <summary class="mb-3">Add a comment</summary>
                        <form action="add-comment.php" method="post" class="mb-3">
                            <input type="hidden" name="changeid" value="<?= htmlspecialchars($request['changeid']) ?>">
                            <?= csrfField() ?>
                            <div class="mb-2">
                                <textarea name="comment" class="form-control" rows="3" placeholder="Enter your comment..." required></textarea>
                            </div>
                            <button type="submit" class="btn btn-primary btn-sm">Add Comment</button>
                        </form>
                    </details>

                    <!-- Display comments from timeline -->
                    <?php
                    $comments = array_filter($timeline, function ($entry) {
                        return $entry['field'] === 'comment';
                    });
                    ?>
                    <?php if (!empty($comments)) : ?>
                        <div class="mt-3">
                            <?php foreach ($comments as $comment) : ?>
                                <div class="border-bottom pb-2 mb-2">
                                    <strong><?= htmlspecialchars($comment['changed_by']) ?>:</strong>
                                    <div class="mt-1"><?= nl2br(htmlspecialchars($comment['new_value'])) ?></div>
                                    <small class="text-body-secondary">
                                        <?= date('M j, Y g:i A', $comment['changed_at']) ?>
                                    </small>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Timeline -->
            <?php if (!empty($timeline)) : ?>
                <div class="card">
                    <div class="card-header">
                        <h2 class="h5 mb-0">Timeline</h2>
                    </div>
                    <div class="card-body">
                        <?php foreach ($timeline as $entry) : ?>
                            <?php if ($entry['field'] !== 'comment') : ?>
                                <div class="border-bottom pb-2 mb-2">
                                    <div class="fw-bold"><?= htmlspecialchars(ucwords(str_replace('_', ' ', $entry['field']))) ?></div>
                                    <?php if ($entry['previous_value'] && $entry['new_value']) : ?>
                                        <div class="small">
                                            <span class="text-body-secondary">From:</span> <?= htmlspecialchars($entry['previous_value']) ?><br>
                                            <span class="text-body-secondary">To:</span> <?= htmlspecialchars($entry['new_value']) ?>
                                        </div>
                                    <?php else : ?>
                                        <div class="small"><?= htmlspecialchars($entry['new_value']) ?></div>
                                    <?php endif; ?>
                                    <div class="text-body-secondary small">
                                        <?= date('M j, Y g:i A', $entry['changed_at']) ?>
                                        <?php if ($entry['changed_by']) : ?>
                                            by <?= htmlspecialchars($entry['changed_by']) ?>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php if ($isNewRequest) : ?>
<!-- First-load modal: Bootstrap modals require JS to show — no CSS-only alternative exists -->
<div class="modal fade" id="newRequestModal" tabindex="-1" aria-labelledby="newRequestModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header bg-success-subtle">
                <h2 class="h5 modal-title" id="newRequestModalLabel"><i class="bi bi-check-circle"></i> Request Submitted</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p>Thank you for submitting your change request. Here's what happens next:</p>
                <ul class="mb-3">
                    <li><strong>Check your email</strong> for confirmation notifications about this request.</li>
                    <li><strong>Do not reply to notification emails</strong> — they are not monitored for responses.</li>
                    <li>If you have follow-up questions or updates, use the <strong>comment system</strong> on this page.</li>
                </ul>
                <p class="mb-0 text-body-secondary small">The team will review your request and update its progress. You'll be notified of status changes.</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-primary" data-bs-dismiss="modal">Got it</button>
            </div>
        </div>
    </div>
</div>
<script>new bootstrap.Modal(document.getElementById('newRequestModal')).show();</script>
<?php endif; ?>

<script>
document.addEventListener('DOMContentLoaded', function() {
    // Progress button functionality
    var progressButton = document.getElementById('progress-button');

    var progressMap = {
        'Not Started': 'In Progress',
        'In Progress': 'In Review',
        'In Review': 'Ready to Publish',
        'Ready to Publish': 'Closed'
    };

    var statusOrder = ['Not Started', 'In Progress', 'In Review', 'Ready to Publish', 'Closed'];

    function updateProgressStepper(newProgress) {
        var newIndex = statusOrder.indexOf(newProgress);
        var steps = document.querySelectorAll('#progress-stepper .stepper-step');

        steps.forEach(function(step, i) {
            step.classList.remove('completed', 'active');
            var circle = step.querySelector('.stepper-circle');

            if (i < newIndex) {
                step.classList.add('completed');
                circle.innerHTML = '&#10003;';
            } else if (i === newIndex) {
                step.classList.add('active');
                circle.textContent = i + 1;
            } else {
                circle.textContent = i + 1;
            }
        });

        if (progressButton) {
            if (newProgress === 'Closed' || !progressMap[newProgress]) {
                progressButton.remove();
            } else {
                progressButton.textContent = 'Mark as ' + progressMap[newProgress];
            }
        }
    }

    if (progressButton) {
        var currentProgress = progressButton.getAttribute('data-progress');

        progressButton.addEventListener('click', function() {
            var changeid = this.getAttribute('data-changeid');
            var nextProgress = progressMap[currentProgress];

            if (!nextProgress) return;

            fetchWithCSRF('update-progress.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: 'changeid=' + encodeURIComponent(changeid) + '&progress=' + encodeURIComponent(nextProgress)
            })
            .then(function(response) { return response.json(); })
            .then(function(data) {
                if (data.success) {
                    currentProgress = nextProgress;
                    updateProgressStepper(currentProgress);
                } else {
                    alert('Error: ' + (data.message || 'Unknown error'));
                }
            })
            .catch(function(error) {
                console.error('Error:', error);
                alert('Error updating progress. Please try again.');
            });
        });
    }

    // Claim button functionality
    var claimButton = document.getElementById('claim-button');
    if (claimButton) {
        claimButton.addEventListener('click', function() {
            var changeid = this.getAttribute('data-changeid');

            fetchWithCSRF('update-claim.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: 'changeid=' + encodeURIComponent(changeid)
            })
            .then(function(response) { return response.json(); })
            .then(function(data) {
                if (data.success) {
                    location.reload();
                } else {
                    alert('Error: ' + (data.message || 'Unknown error'));
                }
            })
            .catch(function(error) {
                console.error('Error:', error);
                alert('Error claiming request. Please try again.');
            });
        });
    }
});
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
