<?php
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/auth.php';

requireAuth();

// Get courses for dropdown
$coursesStmt = $db->prepare("
    SELECT CourseID, CourseName
    FROM courses
    WHERE Status = 'Active'
    ORDER BY CourseName
");
$coursesStmt->execute();
$courses = $coursesStmt->fetchAll();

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

// Pre-fill course if provided
$preselectedCourse = $_GET['courseid'] ?? '';
$preselectedCategory = $_GET['category'] ?? '';

$page_title = 'Create Change Request';
include __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid mt-4">
    <nav aria-label="breadcrumb" class="mb-3">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="index.php" class="text-decoration-none">Change Requests</a></li>
            <li class="breadcrumb-item active" aria-current="page">Create New</li>
        </ol>
    </nav>

    <div class="row justify-content-center">
        <div class="col-lg-8">
            <div class="card">
                <div class="card-header">
                    <h1 class="mb-0">Create Change Request</h1>
                </div>
                <div class="card-body">
                    <form action="controller.php" method="post" enctype="multipart/form-data" id="change-request-form">
                        <input type="hidden" name="action" value="create">
                        <?= csrfField() ?>
                        <?php
                        // Get the authenticated user for the form
                        $authenticatedUser = getAuthenticatedUser();
                        $userData = getUserData($authenticatedUser);
                        $currentUser = $userData ? $userData['Name'] : ($authenticatedUser ?: 'System');
                        ?>
                        <input type="hidden" name="changed_by" value="<?= htmlspecialchars($currentUser) ?>">

                        <!-- Course Selection -->
                        <div class="mb-3">
                            <label for="courseid" class="form-label">Course <span class="text-danger">*</span></label>
                            <select class="form-select" id="courseid" name="courseid" required>
                                <option value="">Select a course...</option>
                                <?php foreach ($courses as $course) : ?>
                                    <option value="<?= htmlspecialchars($course['CourseID']) ?>"
                                            <?= $preselectedCourse === $course['CourseID'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($course['CourseName']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <!-- Category Selection -->
                        <div class="mb-3">
                            <label for="category" class="form-label">Category <span class="text-danger">*</span></label>
                            <select class="form-select" id="category" name="category" required>
                                <option value="">Select a category...</option>
                                <?php foreach ($categories as $category) : ?>
                                    <option value="<?= htmlspecialchars($category) ?>"
                                            <?= $preselectedCategory === $category ? 'selected' : '' ?>>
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
                                    <option value="Minor">Minor Change (1-2 hours)</option>
                                    <option value="Moderate">Moderate Change (2-24 hours)</option>
                                    <option value="Major">Major Change (&gt;24 hours)</option>
                                    <option value="Unknown">Unknown (To be decided)</option>
                                </select>
                            </div>
                            <div class="col-md-4 d-flex align-items-end">
                                <div class="form-check">
                                    <input type="checkbox" id="urgent" name="urgent" class="form-check-input" value="1">
                                    <label for="urgent" class="form-check-label">Urgent?</label>
                                </div>
                            </div>
                        </div>

                        <!-- Description -->
                        <div class="mb-3">
                            <label for="description" class="form-label">Description <span class="text-danger">*</span></label>
                            <div class="btn-toolbar mb-2" role="toolbar">
                                <div class="btn-group btn-group-sm" role="group">
                                    <button type="button" class="btn btn-outline-secondary" onclick="applyMarkdown('**', '**')">Bold</button>
                                    <button type="button" class="btn btn-outline-secondary" onclick="applyMarkdown('*', '*')">Italic</button>
                                    <button type="button" class="btn btn-outline-secondary" onclick="applyList()">List</button>
                                    <button type="button" class="btn btn-outline-secondary" onclick="applyLink()">Link</button>
                                </div>
                            </div>
                            <textarea class="form-control" id="description" name="description" rows="6" required data-easymde
                                      placeholder="Detailed description of the change request."></textarea>
                            <div class="form-text">Provide as much detail as possible. You can use Markdown formatting.</div>
                        </div>

                        <!-- Assignment and CRM Ticket -->
                        <div class="row mb-3">
                            <div class="col-md-6">
                                <label for="assign_to" class="form-label">Assign To</label>
                                <input type="text" class="form-control" id="assign_to" name="assign_to"
                                       placeholder="Person responsible for this request">
                            </div>
                            <div class="col-md-6">
                                <label for="crm_ticket_reference" class="form-label">CRM Ticket Reference</label>
                                <input type="text" class="form-control" id="crm_ticket_reference" name="crm_ticket_reference"
                                       placeholder="CRM ticket number if applicable">
                            </div>
                        </div>

                        <!-- Approval Status -->
                        <div class="mb-3">
                            <label for="approval_status" class="form-label">Approval Status</label>
                            <select class="form-select" id="approval_status" name="approval_status">
                                <option value="">Select approval status...</option>
                                <option value="Pending Approval">Pending Approval</option>
                                <option value="Approved">Approved</option>
                                <option value="Rejected">Rejected</option>
                                <option value="Not Required">Not Required</option>
                            </select>
                        </div>

                        <!-- Links Section -->
                        <div class="mb-3">
                            <label class="form-label">Hyperlinks</label>
                            <div id="links-container">
                                <div class="link-group mb-2">
                                    <div class="row">
                                        <div class="col-md-6">
                                            <input type="url" class="form-control" name="hyperlinks[]" placeholder="https://example.com">
                                        </div>
                                        <div class="col-md-6">
                                            <div class="input-group">
                                                <input type="text" class="form-control" name="descriptions[]" placeholder="Link description">
                                                <button type="button" class="btn btn-outline-danger" onclick="removeLink(this)">Remove</button>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <button type="button" class="btn btn-outline-primary btn-sm" onclick="addLink()">Add Another Link</button>
                        </div>

                        <!-- File Upload Section -->
                        <div class="mb-3">
                            <label for="uploaded_files" class="form-label">Upload Files</label>
                            <input type="file" class="form-control" id="uploaded_files" name="uploaded_files[]" multiple>
                            <div class="form-text">You can upload multiple files related to this change request.</div>
                        </div>

                        <!-- Initial Comment -->
                        <div class="mb-3">
                            <label for="initial_comment" class="form-label">Initial Comment</label>
                            <textarea class="form-control" id="initial_comment" name="initial_comment" rows="3"
                                      placeholder="Add any additional comments or notes..."></textarea>
                        </div>

                        <!-- Form Actions -->
                        <div class="d-flex gap-2">
                            <button type="submit" class="btn btn-primary">Create Request</button>
                            <a href="index.php" class="btn btn-outline-secondary">Cancel</a>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
// Markdown formatting functions
function applyMarkdown(before, after) {
    const textarea = document.getElementById('description');
    const start = textarea.selectionStart;
    const end = textarea.selectionEnd;
    const selectedText = textarea.value.slice(start, end);
    const newText = before + selectedText + after;
    textarea.setRangeText(newText);
    textarea.setSelectionRange(start + before.length, end + before.length);
    textarea.focus();
}

function applyList() {
    const textarea = document.getElementById('description');
    const start = textarea.selectionStart;
    const end = textarea.selectionEnd;
    const selectedText = textarea.value.slice(start, end);
    const lines = selectedText.split('\n');
    const listText = lines.map(line => line.trim() ? '- ' + line.trim() : line).join('\n');
    textarea.setRangeText(listText);
    textarea.focus();
}

function applyLink() {
    const textarea = document.getElementById('description');
    const start = textarea.selectionStart;
    const end = textarea.selectionEnd;
    const selectedText = textarea.value.slice(start, end) || 'Link text';
    const linkText = `[${selectedText}](https://example.com)`;
    textarea.setRangeText(linkText);
    textarea.focus();
}

// Link management functions
function addLink() {
    const container = document.getElementById('links-container');
    const linkGroup = document.createElement('div');
    linkGroup.className = 'link-group mb-2';
    linkGroup.innerHTML = `
        <div class="row">
            <div class="col-md-6">
                <input type="url" class="form-control" name="hyperlinks[]" placeholder="https://example.com">
            </div>
            <div class="col-md-6">
                <div class="input-group">
                    <input type="text" class="form-control" name="descriptions[]" placeholder="Link description">
                    <button type="button" class="btn btn-outline-danger" onclick="removeLink(this)">Remove</button>
                </div>
            </div>
        </div>
    `;
    container.appendChild(linkGroup);
}

function removeLink(button) {
    button.closest('.link-group').remove();
}

// Form validation
document.getElementById('change-request-form').addEventListener('submit', function(e) {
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
