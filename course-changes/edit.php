<?php
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/auth.php';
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
        creator.name AS created_by_name
    FROM courses_changes cc
    LEFT JOIN courses c ON cc.courseid = c.course_id
    LEFT JOIN people creator ON creator.id = cc.created_by_id
    WHERE cc.changeid = ?
");
$stmt->execute([$id]);
$request = $stmt->fetch();

if (!$request) {
    header('Location: index.php');
    exit;
}

// Get existing links
$linksStmt = $db->prepare("
    SELECT * FROM courses_changes_links
    WHERE changeid = ?
    ORDER BY created_at
");
$linksStmt->execute([$id]);
$existingLinks = $linksStmt->fetchAll();

// Get existing files
$filesStmt = $db->prepare("
    SELECT f.*, u.name AS uploaded_by_name
    FROM courses_changes_files f
    LEFT JOIN people u ON u.id = f.uploaded_by_id
    WHERE f.changeid = ?
    ORDER BY f.uploaded_at
");
$filesStmt->execute([$id]);
$existingFiles = $filesStmt->fetchAll();

// Load change request categories from database
$categoriesStmt = $db->prepare("
    SELECT category, guidance
    FROM courses_changes_categories
    WHERE active = 1
    ORDER BY sort_order, category
");
$categoriesStmt->execute();
$categoriesData = $categoriesStmt->fetchAll();
$categories = array_column($categoriesData, 'category');

$page_title = 'Edit Change Request: ' . htmlspecialchars($request['changeid']);
include __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid mt-4">
    <nav aria-label="breadcrumb" class="mb-3">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="index.php" class="text-decoration-none">Change Requests</a></li>
            <li class="breadcrumb-item"><a href="view.php?id=<?= htmlspecialchars($request['changeid']) ?>" class="text-decoration-none"><?= htmlspecialchars($request['changeid']) ?></a></li>
            <li class="breadcrumb-item active" aria-current="page">Edit</li>
        </ol>
    </nav>

    <?php if (!empty($_SESSION['error'])) : ?>
        <div class="alert alert-warning"><?= htmlspecialchars($_SESSION['error']) ?></div>
        <?php unset($_SESSION['error']); ?>
    <?php endif; ?>

    <div class="row justify-content-center">
        <div class="col-lg-8">
            <div class="card">
                <div class="card-header">
                    <h1 class="mb-0">Edit Change Request</h1>
                    <p class="mb-0 text-body-secondary">ID: <code><?= htmlspecialchars($request['changeid']) ?></code></p>
                </div>
                <div class="card-body">
                    <form action="controller.php" method="post" enctype="multipart/form-data" id="edit-request-form">
                        <input type="hidden" name="action" value="update">
                        <input type="hidden" name="changeid" value="<?= htmlspecialchars($request['changeid']) ?>">
                        <?= csrfField() ?>
                        <?php
                        // Get the authenticated user for the form
                        $authenticatedUser = getAuthenticatedUser();
                        $userData = getUserData($authenticatedUser);
                        $currentUser = $userData ? $userData['name'] : ($authenticatedUser ?: 'System');
                        ?>
                        <input type="hidden" name="changed_by" value="<?= htmlspecialchars($currentUser) ?>">

                        <!-- Course Display (Read-only) -->
                        <div class="mb-3">
                            <label class="form-label">Course</label>
                            <div class="form-control-plaintext border rounded p-2 bg-body-secondary-subtle">
                                <strong><?= htmlspecialchars($request['course_name'] ?: 'Unknown Course') ?></strong>
                                <?php if ($request['course_id']) : ?>
                                    <br><small class="text-body-secondary">ID: <?= htmlspecialchars($request['course_id']) ?></small>
                                <?php endif; ?>
                            </div>
                        </div>

                        <!-- Category Selection -->
                        <div class="mb-3">
                            <label for="category" class="form-label">Category <span class="text-danger">*</span></label>
                            <select class="form-select" id="category" name="category" required>
                                <option value="">Select a category...</option>
                                <?php foreach ($categories as $category) : ?>
                                    <option value="<?= htmlspecialchars($category) ?>"
                                            <?= ($request['category'] ?? '') === $category ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($category) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <!-- Scope and Urgent -->
                        <div class="row mb-3">
                            <div class="col-md-8">
                                <label for="scope" class="form-label">Scope <span class="text-danger">*</span></label>
                                <select class="form-select" id="scope" name="scope" required>
                                    <option value="">Choose a scope</option>
                                    <option value="Minor" <?= ($request['scope'] ?? '') === 'Minor' ? 'selected' : '' ?>>Minor Change (1-2 hours)</option>
                                    <option value="Moderate" <?= ($request['scope'] ?? '') === 'Moderate' ? 'selected' : '' ?>>Moderate Change (2-24 hours)</option>
                                    <option value="Major" <?= ($request['scope'] ?? '') === 'Major' ? 'selected' : '' ?>>Major Change (&gt;24 hours)</option>
                                    <option value="Unknown" <?= ($request['scope'] ?? '') === 'Unknown' ? 'selected' : '' ?>>Unknown (To be decided)</option>
                                </select>
                            </div>
                            <div class="col-md-4 d-flex align-items-end">
                                <div class="form-check">
                                    <input type="checkbox" id="urgent" name="urgent" class="form-check-input" value="1" <?= ($request['urgent'] ?? false) ? 'checked' : '' ?>>
                                    <label for="urgent" class="form-check-label">Urgent?</label>
                                </div>
                            </div>
                        </div>

                        <!-- Description -->
                        <div class="mb-3">
                            <label for="description" class="form-label">Description <span class="text-danger">*</span></label>
                            <textarea class="form-control" id="description" name="description" rows="6" data-easymde><?= htmlspecialchars($request['description'] ?? '') ?></textarea>
                            <div class="form-text">Describe what needs to change and why. Markdown formatting is supported.</div>
                        </div>

                        <!-- Assignment and CRM Ticket -->
                        <div class="row mb-3">
                            <div class="col-md-6">
                                <?= peoplePickerField($db, [
                                    'name' => 'assign_to',
                                    'scope' => 'active',
                                    'label' => 'Assign To',
                                    'placeholder' => 'Type a name or IDIR…',
                                    'selected' => $request['assign_to_id'] ?? '',
                                    'auto_submit' => false,
                                    'show_submit' => false,
                                ]) ?>
                            </div>
                            <div class="col-md-6">
                                <label for="crm_ticket_reference" class="form-label">CRM Ticket / Resource Review Reference</label>
                                <input type="text" class="form-control" id="crm_ticket_reference" name="crm_ticket_reference"
                                       value="<?= htmlspecialchars($request['crm_ticket_reference'] ?? '') ?>"
                                       placeholder="CRM ticket number if applicable">
                            </div>
                        </div>

                        <!-- Status and Approval -->
                        <div class="row mb-3">
                            <div class="col-md-6">
                                <label for="progress" class="form-label">Progress Status</label>
                                <select class="form-select" id="progress" name="progress">
                                    <option value="Not Started" <?= ($request['progress'] ?? '') === 'Not Started' ? 'selected' : '' ?>>Not Started</option>
                                    <option value="In Progress" <?= ($request['progress'] ?? '') === 'In Progress' ? 'selected' : '' ?>>In Progress</option>
                                    <option value="In Review" <?= ($request['progress'] ?? '') === 'In Review' ? 'selected' : '' ?>>In Review</option>
                                    <option value="Ready to Publish" <?= ($request['progress'] ?? '') === 'Ready to Publish' ? 'selected' : '' ?>>Ready to Publish</option>
                                    <option value="Closed" <?= ($request['progress'] ?? '') === 'Closed' ? 'selected' : '' ?>>Closed</option>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label for="approval_status" class="form-label">Approval Status</label>
                                <select class="form-select" id="approval_status" name="approval_status">
                                    <option value="">Select approval status...</option>
                                    <option value="Not Required" <?= ($request['approval_status'] ?? '') === 'Not Required' ? 'selected' : '' ?>>Not Required</option>
                                    <option value="Pending" <?= ($request['approval_status'] ?? '') === 'Pending' ? 'selected' : '' ?>>Pending Approval</option>
                                    <option value="Approved" <?= ($request['approval_status'] ?? '') === 'Approved' ? 'selected' : '' ?>>Approved</option>
                                    <option value="On Hold" <?= ($request['approval_status'] ?? '') === 'On Hold' ? 'selected' : '' ?>>On Hold</option>
                                    <option value="Denied" <?= ($request['approval_status'] ?? '') === 'Denied' ? 'selected' : '' ?>>Denied</option>
                                </select>
                            </div>
                        </div>

                        <!-- Existing Links -->
                        <?php if (!empty($existingLinks)) : ?>
                            <div class="mb-3">
                                <label class="form-label">Current Links</label>
                                <?php foreach ($existingLinks as $index => $link) : ?>
                                    <div class="input-group link-group mb-2">
                                        <input type="url" class="form-control" name="hyperlinks[]" aria-label="Link URL"
                                               value="<?= htmlspecialchars($link['url']) ?>" placeholder="https://example.com">
                                        <input type="text" class="form-control" name="descriptions[]" aria-label="Link description"
                                               value="<?= htmlspecialchars($link['description']) ?>" placeholder="Link description">
                                        <button type="button" class="btn btn-outline-danger" onclick="removeLink(this)">Remove</button>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>

                        <!-- Add New Links -->
                        <div class="mb-3">
                            <label class="form-label">Add New Links</label>
                            <div id="links-container">
                                <div class="link-group mb-2">
                                    <div class="row">
                                        <div class="col-md-6">
                                            <input type="url" class="form-control" name="hyperlinks[]" aria-label="Link URL" placeholder="https://example.com">
                                        </div>
                                        <div class="col-md-6">
                                            <div class="input-group">
                                                <input type="text" class="form-control" name="descriptions[]" aria-label="Link description" placeholder="Link description">
                                                <button type="button" class="btn btn-outline-danger" onclick="removeLink(this)">Remove</button>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <button type="button" class="btn btn-outline-primary btn-sm" onclick="addLink()">Add Another Link</button>
                        </div>

                        <!-- Current Files -->
                        <?php if (!empty($existingFiles)) : ?>
                            <div class="mb-3">
                                <label class="form-label">Current Files</label>
                                <div class="list-group">
                                    <?php foreach ($existingFiles as $file) : ?>
                                        <?php $available = changeFileIsAvailable((string)$file['filename']); ?>
                                        <div class="list-group-item d-flex justify-content-between align-items-center gap-3">
                                            <div>
                                                <?php if ($available) : ?>
                                                    <a href="download-file.php?file=<?= urlencode($file['filename']) ?>">
                                                        <?= htmlspecialchars($file['original_filename']) ?>
                                                    </a>
                                                <?php else : ?>
                                                    <?php /* Legacy import recorded the reference but never copied the
                                                             bytes (#439). Say so rather than offer a link that 404s. */ ?>
                                                    <span class="text-body-secondary text-decoration-line-through">
                                                        <?= htmlspecialchars($file['original_filename']) ?>
                                                    </span>
                                                    <span class="badge text-bg-warning-subtle text-warning-emphasis ms-1">File missing</span>
                                                <?php endif; ?>
                                                <br>
                                                <small class="text-body-secondary">
                                                    Uploaded <?= date('M j, Y', $file['uploaded_at']) ?>
                                                    <?php if ($file['uploaded_by_name']) : ?>
                                                        by <?= htmlspecialchars($file['uploaded_by_name']) ?>
                                                    <?php endif; ?>
                                                    <?php if (!$available) : ?>
                                                        — not available for download; it was not carried over from the previous system.
                                                    <?php endif; ?>
                                                </small>
                                            </div>
                                            <?php /* A checkbox, not a nested <form> with its own submit: HTML forbids
                                                     nesting and the browser adopts the inner inputs into the outer
                                                     form, which is how "Save" became a delete in #271. The removal
                                                     applies when the edit is saved. */ ?>
                                            <div class="form-check text-nowrap">
                                                <input class="form-check-input" type="checkbox"
                                                       name="remove_files[]" value="<?= (int)$file['id'] ?>"
                                                       id="remove-file-<?= (int)$file['id'] ?>">
                                                <label class="form-check-label text-danger" for="remove-file-<?= (int)$file['id'] ?>">
                                                    Remove
                                                </label>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                                <div class="form-text">Tick <strong>Remove</strong> and save to delete an attachment. This cannot be undone.</div>
                            </div>
                        <?php endif; ?>

                        <!-- Upload New Files -->
                        <div class="mb-3">
                            <label for="uploaded_files" class="form-label">Upload Additional Files</label>
                            <input type="file" class="form-control" id="uploaded_files" name="uploaded_files[]" multiple>
                            <div class="form-text"><?= htmlspecialchars(changeFileTypeHint()) ?></div>
                        </div>

                        <!-- Add Comment -->
                        <div class="mb-3">
                            <label for="new_comment" class="form-label">Add Comment</label>
                            <textarea class="form-control" id="new_comment" name="new_comment" rows="3"
                                      placeholder="Add any comments about this update..."></textarea>
                        </div>

                        <!-- Request Info (Read-only) -->
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label">Created By</label>
                                    <div class="form-control-plaintext">
                                        <?= htmlspecialchars($request['created_by_name'] ?: 'Unknown') ?>
                                    </div>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label">Date Created</label>
                                    <div class="form-control-plaintext">
                                        <?= $request['date_created'] ? date('M j, Y g:i A', $request['date_created']) : 'Unknown' ?>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Form Actions -->
                        <div class="d-flex gap-2">
                            <button type="submit" class="btn btn-primary">Update Request</button>
                            <a href="view.php?id=<?= htmlspecialchars($request['changeid']) ?>" class="btn btn-outline-secondary">Cancel</a>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
// Link management functions
function addLink() {
    const container = document.getElementById('links-container');
    const linkGroup = document.createElement('div');
    linkGroup.className = 'link-group mb-2';
    linkGroup.innerHTML = `
        <div class="row">
            <div class="col-md-6">
                <input type="url" class="form-control" name="hyperlinks[]" aria-label="Link URL" placeholder="https://example.com">
            </div>
            <div class="col-md-6">
                <div class="input-group">
                    <input type="text" class="form-control" name="descriptions[]" aria-label="Link description" placeholder="Link description">
                    <button type="button" class="btn btn-outline-danger" onclick="removeLink(this)">Remove</button>
                </div>
            </div>
        </div>
    `;
    container.appendChild(linkGroup);
}

function removeLink(button) {
    // Current-links rows carry .link-group too (so this works on them, not just
    // new rows); fall back to the input-group wrapper defensively. Removing the
    // row means its URL isn't submitted, so the server reconciles it as removed.
    const row = button.closest('.link-group') || button.closest('.input-group');
    if (row) {
        row.remove();
    }
}

// Form validation
document.getElementById('edit-request-form').addEventListener('submit', function(e) {
    const description = document.getElementById('description').value.trim();

    if (description.length < 10) {
        e.preventDefault();
        alert('Please provide a more detailed description (at least 10 characters).');
        return false;
    }
});
</script>

<?php include __DIR__ . '/../includes/easymde.php'; ?>
<?php include __DIR__ . '/../includes/footer.php'; ?>
