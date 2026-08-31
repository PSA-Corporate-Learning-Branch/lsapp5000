<?php
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/Parsedown.php';
require_once __DIR__ . '/../includes/course_change_comment_service.php';
require_once __DIR__ . '/../includes/person_profile_service.php';
require_once __DIR__ . '/../includes/course_change_file_service.php';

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
        c.course_name,
        c.course_id,
        creator.name AS created_by_name,
        creator.last_name AS created_by_last_name,
        creator.preferred_name AS created_by_preferred_name,
        creator.idir AS created_by_idir,
        creator.title AS created_by_title,
        creator.profile_image AS created_by_profile_image,
        creator.email AS created_by_email,
        modifier.name AS modified_by_name,
        modifier.last_name AS modified_by_last_name,
        modifier.preferred_name AS modified_by_preferred_name,
        modifier.idir AS modified_by_idir,
        assignee.name AS assigned_to_name,
        assignee.last_name AS assigned_to_last_name,
        assignee.preferred_name AS assigned_to_preferred_name,
        assignee.idir AS assigned_to_idir,
        assignee.title AS assigned_to_title,
        assignee.profile_image AS assigned_to_profile_image,
        assignee.email AS assigned_to_email
    FROM courses_changes cc
    LEFT JOIN courses c ON cc.courseid = c.course_id
    LEFT JOIN people creator ON creator.id = cc.created_by_id
    LEFT JOIN people modifier ON modifier.id = cc.modified_by_id
    LEFT JOIN people assignee ON assignee.id = cc.assign_to_id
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
    SELECT f.*, u.name, u.last_name, u.preferred_name, u.idir
    FROM courses_changes_files f
    LEFT JOIN people u ON u.id = f.uploaded_by_id
    WHERE f.changeid = ?
    ORDER BY f.uploaded_at
");
$filesStmt->execute([$id]);
$files = $filesStmt->fetchAll();

// Get timeline entries
$timelineStmt = $db->prepare("
    SELECT t.*,
    ch.name,
    ch.last_name,
    ch.preferred_name,
    ch.idir
    FROM courses_changes_timeline t
    LEFT JOIN people ch ON ch.id = t.changed_by_id
    WHERE t.changeid = ?
    ORDER BY t.changed_at ASC
");
$timelineStmt->execute([$id]);
$timeline = $timelineStmt->fetchAll();

// Comments with additional name values
$commentStmt = $db->prepare("
    SELECT cmt.*,
    p.name,
    p.last_name,
    p.preferred_name,
    p.idir
    FROM courses_changes_comments cmt
    LEFT JOIN people p ON p.id = cmt.created_by_id
    WHERE cmt.changeid = ?
    ORDER BY cmt.created_at DESC, cmt.id DESC
    ");
$commentStmt->execute([$id]);
$comments = $commentStmt->fetchAll();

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

// Load course team, collapsed to one entry per person with their roles collected.
$courseTeamById = [];
$hasSteward = false;
$hasDeveloper = false;
if (!empty($request['courseid'])) {
    $teamStmt = $db->prepare("
        SELECT cp.person_id, cp.role, p.idir, cp.date, p.name, p.email, p.preferred_name, p.last_name, p.profile_image, p.title
        FROM courses_people cp
        JOIN people p ON p.id = cp.person_id
        WHERE cp.course_id = ? AND cp.ended_at IS NULL
        ORDER BY cp.role, cp.date DESC
    ");
    $teamStmt->execute([$request['courseid']]);

    foreach ($teamStmt->fetchAll() as $person) {
        if ($person['role'] === 'Course Steward') {
            $hasSteward = true;
        } elseif ($person['role'] === 'Developer') {
            $hasDeveloper = true;
        }

        $personId = $person['person_id'];
        if (!isset($courseTeamById[$personId])) {
            $person['role'] = [$person['role']];
            $courseTeamById[$personId] = $person;
        } else {
            $courseTeamById[$personId]['role'][] = $person['role'];
        }
    }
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

<div class="container-fluid">
    <div class="row">
        <!-- Left Sidebar: Guidance -->
        <div class="col-md-3 bg-body-tertiary border-end p-4" style="min-height: 100vh;">
            <!-- Actions (top-of-sidebar, matching course.php — #60) -->
            <div class="d-grid gap-2 mb-3" data-pf-anchor="change-request-actions">
                <a href="edit.php?id=<?= htmlspecialchars($request['changeid']) ?>" class="btn btn-outline-primary">
                    Edit Request
                </a>
            </div>
            <h2 class="h6 text-body-secondary text-uppercase mb-2">Course Team</h2>
            <?php if (!$hasSteward) : ?>
                <div class="alert alert-danger py-1 px-2 small mb-2" role="alert">
                    <i class="bi bi-exclamation-triangle-fill me-1" aria-hidden="true"></i>No Steward
                </div>
            <?php endif; ?>
            <?php if (!$hasDeveloper) : ?>
                <div class="alert alert-warning py-1 px-2 small mb-2" role="alert">
                    <i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>No Developer
                </div>
            <?php endif; ?>
            
            <?php if (!empty($courseTeamById)) : ?>
                <div class="list-group list-group-flush d-flex mt-2">
                    <?php foreach ($courseTeamById as $person) :
                        $contactName = displayName($person);
                        $contactTitle = $person['title'] ?? '';
                        $contactEmail = $person['email'] ?? '';
                        $contactIdir = $person['idir'] ?? '';
                        $contactProfileImage = $person['profile_image'] ?? '';
                        $contactRoles = $person['role'];
                        $additionalProfile = '';
                        $additionalPopover = '';
                        if (count($contactRoles) <= 2) {
                            foreach ($contactRoles as $i => $role) {
                                $roleLabel = htmlspecialchars($role);
                                $additionalProfile .= <<<HTML
                                    <div class="d-flex flex-wrap gap-1">
                                        <span class="d-block badge bg-secondary-subtle text-secondary-emphasis ms-auto mt-$i">$roleLabel</span>
                                    </div>
                                HTML;
                            }
                        } else {
                            $additionalProfile = <<<HTML
                                <span class="badge bg-secondary-subtle text-secondary-emphasis">Multiple</span>
                            HTML;
                        }
                        foreach ($contactRoles as $role) {
                            $roleLabel = htmlspecialchars($role);
                            $additionalPopover .= <<<HTML
                                <span class="badge bg-secondary-subtle text-secondary-emphasis me-1 mb-1">$roleLabel</span>
                            HTML;
                        }
                        ?>
                        
                        <?= createPersonProfile(
                            $contactName,
                            $contactTitle,
                            $contactEmail,
                            $contactIdir,
                            $contactProfileImage,
                            $additionalProfile,
                            $additionalPopover
                        ); ?>

                    <?php endforeach; ?>
                </div>
            <?php else : ?>
                <p class="text-body-secondary small">No team members assigned.</p>
            <?php endif; ?>

            <hr>

            <div class="d-flex justify-content-between align-items-center mb-3">
                <h2 class="h5 mb-0">Guidance</h2>
                <a href="guidance.php" class="btn btn-sm btn-outline-secondary">Manage</a>
            </div>
            <?php if (!empty($guidance)) : ?>
                <details>
                    <summary class="fw-semibold small mb-2"><?= htmlspecialchars($request['category']) ?> guidance</summary>
                    <?= $parsedown->text($guidance) ?>
                </details>
            <?php else : ?>
                <p class="text-body-secondary">No guidance available for this category.</p>
                <a href="guidance.php" class="btn btn-sm btn-primary">Add Guidance</a>
            <?php endif; ?>
        </div>

        <!-- Main Content -->
        <div class="col-md-6 p-4">
            <nav aria-label="breadcrumb" class="mb-3">
                <ol class="breadcrumb">
                    <li class="breadcrumb-item"><a href="index.php" class="text-decoration-none">Change Requests</a></li>
                    <li class="breadcrumb-item active" aria-current="page"><?= htmlspecialchars($request['changeid']) ?></li>
                </ol>
            </nav>

            <?php /* The sub-app signals results through $_SESSION['error'] /
                     ['success'], and every controller redirect lands here — but
                     nothing on this page rendered them, so "Change request
                     updated" and the notice naming an attachment that could not
                     be accepted were both set and then silently dropped, to
                     resurface later on an unrelated visit to the wizard. */ ?>
            <?php if (!empty($_SESSION['success'])) : ?>
                <div class="alert alert-success"><?= htmlspecialchars($_SESSION['success']) ?></div>
                <?php unset($_SESSION['success']); ?>
            <?php endif; ?>

            <?php if (!empty($_SESSION['error'])) : ?>
                <div class="alert alert-warning"><?= htmlspecialchars($_SESSION['error']) ?></div>
                <?php unset($_SESSION['error']); ?>
            <?php endif; ?>

            <!-- Progress Timeline -->
            <div class="card mb-4">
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

            <!-- Request Header -->
            <div class="card mb-4">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-start mb-3">
                        <div>
                            <h1 class="h4 mb-1">
                                <?php if ($request['course_name']) : ?>
                                    <a href="../course.php?id=<?= htmlspecialchars($request['course_id']) ?>" class="text-decoration-none">
                                        <?= htmlspecialchars($request['course_name']) ?>
                                    </a>
                                <?php else : ?>
                                    Change Request
                                <?php endif; ?>
                            </h1>
                            <h2 class="h5 text-body-secondary mb-2"><?= htmlspecialchars($request['category']) ?> Request</h2>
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

                    <div class="row mb-1">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <strong class="text-body-secondary">Requested By:</strong><br>
                                <div class="list-group list-group-flush d-flex">
                                    <?php
                                        $requestedName = displayName(personFromPrefix($request, 'created_by_'));
                                        $requestedTitle = $request['created_by_title'] ?? '';
                                        $requestedEmail = $request['created_by_email'] ?? '';
                                        $requestedIdir = $request['created_by_idir'] ?? '';
                                        $requestedProfileImage = $request['created_by_profile_image'] ?? '';
                                    ?>
                                    <?php if ($requestedName) : ?>
                                        <?= createPersonProfile(
                                            $requestedName,
                                            $requestedTitle,
                                            $requestedEmail,
                                            $requestedIdir,
                                            $requestedProfileImage
                                        ); ?>
                                    <?php else : ?>
                                        <span class="text-body-secondary">&mdash;</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>

                        <div class="col-md-6">
                            <div class="mb-3">
                                <strong class="text-body-secondary">Assigned To:</strong><br>
                                <?php
                                $assignedName = displayName(personFromPrefix($request, 'assigned_to_'));
                                $assignedTitle = $request['assigned_to_title'] ?? '';
                                $assignedEmail = $request['assigned_to_email'] ?? '';
                                $assignedIdir = $request['assigned_to_idir'] ?? '';
                                $assignedProfileImage = $request['assigned_to_profile_image'] ?? '';
                                $currentUser = getAuthenticatedUser();
                                if (strtolower($assignedIdir) == strtolower($currentUser)) {
                                    $assignedAdditional = '';
                                } else {
                                    $claimId = htmlspecialchars($request['changeid']);
                                    $assignedAdditional = <<<HTML
                                        <button class="btn btn-success btn-sm ms-2" id="claim-button" data-changeid="$claimId">
                                            Claim
                                        </button>
                                    HTML;
                                }
                                ?>
                                <?php if ($assignedName) : ?>
                                    <?= createPersonProfile(
                                        $assignedName,
                                        $assignedTitle,
                                        $assignedEmail,
                                        $assignedIdir,
                                        $assignedProfileImage,
                                        $assignedAdditional
                                    ); ?>
                                <?php else : ?>
                                    <div class="d-flex px-2 py-2 my-2 align-items-center">
                                        <span class="text-body-secondary">Unassigned</span>
                                        <button class="btn btn-success btn-sm ms-5" id="claim-button" data-changeid="<?= htmlspecialchars($request['changeid']) ?>">
                                            Claim
                                        </button>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>

                    </div> <!-- /row -->

                    <div class="row mb-3">

                        <div class="col-md-6">
                            <div class="mb-3">
                                <strong class="text-body-secondary">Scope:</strong><br>
                                <?php
                                $scopeClass = match ($request['scope']) {
                                    'Minor' => 'bg-success-subtle text-success-emphasis',
                                    'Moderate' => 'bg-warning-subtle text-warning-emphasis',
                                    'Major' => 'bg-danger-subtle text-danger-emphasis',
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
                                <strong class="text-body-secondary">Progress:</strong><br>
                                <?php
                                $progressClass = match ($request['progress']) {
                                    'Not Started' => 'bg-secondary-subtle text-body-emphasis',
                                    'In Progress' => 'bg-success-subtle text-success-emphasis',
                                    'In Review' => 'bg-success-subtle text-success-emphasis',
                                    'Ready to Publish' => 'bg-success-subtle text-success-emphasis',
                                    'Closed' => 'bg-dark',
                                    default => 'bg-secondary-subtle text-body-emphasis'
                                };
                                ?>
                                <span class="badge <?= $progressClass ?>">
                                    <?= htmlspecialchars($request['progress'] ?: 'Unknown') ?>
                                </span>
                            </div>
                        </div>

                        
                    </div> <!-- /row -->
                    
                    <strong class="text-body-secondary">Description:</strong><br>
                    <div class="mb-3 p-3 border border-secondary-subtle rounded">
                        <?= $parsedown->text((string)$request['description']) ?>
                    </div>

                    <?php if ($request['crm_ticket_reference']) : ?>
                        <div class="mb-3">
                            <strong class="text-body-secondary">CRM Ticket / Resource Review Reference:</strong><br>
                            <a href="https://rightnow.gov.bc.ca" target="_blank" rel="noopener">
                                <?= htmlspecialchars($request['crm_ticket_reference']) ?>
                            </a>
                        </div>
                    <?php endif; ?>

                </div> <!-- /card body -->

                <div class="card-footer">
                    <div class="row">
                        <div class="col-md-6">
                            <?php if ($request['date_created']) : ?>
                                <div class="text-body-secondary my-1">
                                    Created 
                                    <?= date('F j, Y g:i A', $request['date_created']) ?>
                                    <?php $requestedNameShort = displayName(personFromPrefix($request, 'created_by_'), 'short'); ?>
                                    <?php if ($requestedNameShort) : ?>
                                        by <?= htmlspecialchars($requestedNameShort) ?>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                        </div>

                        <div class="col-md-6">
                            <?php if ($request['date_modified']) : ?>
                                <div class="text-body-secondary my-1">
                                    Last Modified 
                                    <?= date('F j, Y g:i A', $request['date_modified']) ?>
                                    <?php $ModifiedNameShort = displayName(personFromPrefix($request, 'modified_by_'), 'short'); ?>
                                    <?php if ($ModifiedNameShort) : ?>
                                        by <?= htmlspecialchars($ModifiedNameShort) ?>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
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
                                    <?php if (isSafeExternalUrl($link['url'] ?? '')) : ?>
                                        <a href="<?= htmlspecialchars($link['url']) ?>" target="_blank" rel="noopener noreferrer">
                                            <?= htmlspecialchars($link['description'] ?: $link['url']) ?>
                                        </a>
                                        <div class="text-body-secondary"><small><?= htmlspecialchars($link['url']) ?></small></div>
                                    <?php else : ?>
                                        <span class="text-body-secondary"><?= htmlspecialchars($link['description'] ?: 'Invalid link removed') ?></span>
                                    <?php endif; ?>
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
                                <?php $available = changeFileIsAvailable((string)$file['filename']); ?>
                                <li class="list-group-item d-flex justify-content-between align-items-center">
                                    <div>
                                        <?php if ($available) : ?>
                                            <a href="download-file.php?file=<?= urlencode($file['filename']) ?>">
                                                <?= htmlspecialchars($file['original_filename']) ?>
                                            </a>
                                        <?php else : ?>
                                            <?php /* The legacy import recorded attachment references without
                                                     copying the files, so these rows point at bytes that were
                                                     never on this server. Showing a dead link and letting it
                                                     404 is what generated #439. */ ?>
                                            <span class="text-body-secondary text-decoration-line-through">
                                                <?= htmlspecialchars($file['original_filename']) ?>
                                            </span>
                                            <span class="badge text-bg-warning-subtle text-warning-emphasis ms-1">File missing</span>
                                        <?php endif; ?>
                                        <br>
                                        <small class="text-body-secondary">
                                            Uploaded <?= date('M j, Y g:i A', $file['uploaded_at']) ?>
                                            <?php $uploadedBy = displayName($file, 'short'); ?>
                                            <?php if ($uploadedBy) : ?>
                                                by <?= htmlspecialchars($uploadedBy) ?>
                                            <?php endif; ?>
                                            <?php if (!$available) : ?>
                                                — this attachment was not carried over from the previous system and cannot be downloaded.
                                            <?php endif; ?>
                                        </small>
                                    </div>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                </div>
            <?php endif; ?>

            <!-- Timeline -->
            <?php if (!empty($timeline)) : ?>
                <div class="card mb-4">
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
                                        <?php $changedByNameShort = displayName($entry, 'short'); ?>
                                        <?php if ($changedByNameShort) : ?>
                                            by <?= htmlspecialchars($changedByNameShort) ?>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>

            <?php if (isSuperUser()) : ?>
                <div class="mt-4 pt-3 border-top">
                    <h2 class="h6 text-danger-emphasis text-uppercase mb-2">Danger zone</h2>
                    <a class="btn btn-sm btn-outline-danger"
                       href="<?= $base ?>/delete.php?type=course_change_request&amp;id=<?= urlencode($request['changeid']) ?>">
                        <i class="bi bi-trash me-1" aria-hidden="true"></i>Delete this change request&hellip;
                    </a>
                    <p class="text-body-secondary small mb-0 mt-1">
                        Permanently removes this request and its comments, timeline, links, and attachments. Supers only.
                    </p>
                </div>
            <?php endif; ?>
        </div>

        <!-- Right Sidebar: Comments -->
        <div class="col-md-3 p-4">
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
                                <textarea name="comment" class="form-control" rows="3" data-easymde aria-label="Comment" placeholder="Enter your comment..."></textarea>
                            </div>
                            <button type="submit" class="btn btn-primary">Add Comment</button>
                        </form>
                    </details>
                </div>
            </div>

            <!-- Display comments (newest first) from the dedicated comments table -->
            <?php foreach ($comments as $comment) : ?>
                <div class="card mb-2">
                    <div class="card-body py-2 px-3">
                        <div class="d-flex justify-content-between align-items-center mb-1">
                            <strong class="small"><?= htmlspecialchars(displayName($comment, 'short') ?: 'Unknown') ?></strong>
                            <small class="text-body-secondary"><?= date('M j, Y g:i A', $comment['created_at']) ?></small>
                        </div>
                        <div class="small"><?= $parsedown->text((string)$comment['comment']) ?></div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>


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

<?php if ($isNewRequest) : ?>
<div class="modal fade" id="newRequestModal" tabindex="-1" aria-labelledby="newRequestModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header bg-success-subtle">
                <h2 class="h5 modal-title" id="newRequestModalLabel"><i class="bi bi-check-circle" aria-hidden="true"></i> Request Submitted</h2>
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
<script>
(function() {
    var modal = document.getElementById('newRequestModal');
    document.body.appendChild(modal);
    new bootstrap.Modal(modal).show();
})();
</script>
<?php endif; ?>
<?php include __DIR__ . '/../includes/easymde.php'; ?>
<?php include __DIR__ . '/../includes/footer.php'; ?>
