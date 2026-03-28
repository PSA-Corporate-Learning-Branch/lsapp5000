<?php
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/auth.php';

requireAuth();

$base = APP_BASE_PATH;

// Load categories with summaries and guidance
$categoriesStmt = $db->prepare("
    SELECT id, category, summary, guidance
    FROM courses_changes_categories
    WHERE active = 1
    ORDER BY sort_order, category
");
$categoriesStmt->execute();
$categoriesData = $categoriesStmt->fetchAll();

// Pre-fill from URL params
$preselectedCourse = $_GET['courseid'] ?? '';
$preselectedCategory = $_GET['category'] ?? '';

// Determine which step we're on
$step = ($preselectedCategory !== '') ? 2 : 1;

// For step 2, load the selected category's guidance
$selectedCategory = null;
if ($step === 2) {
    foreach ($categoriesData as $cat) {
        if ($cat['category'] === $preselectedCategory) {
            $selectedCategory = $cat;
            break;
        }
    }
    if (!$selectedCategory) {
        $step = 1; // Invalid category, fall back to step 1
    }
}

// For step 2, load courses for dropdown
$courses = [];
if ($step === 2) {
    $coursesStmt = $db->prepare("SELECT CourseID, CourseName FROM courses WHERE Status = 'Active' ORDER BY CourseName");
    $coursesStmt->execute();
    $courses = $coursesStmt->fetchAll();
}

// Look up course name for breadcrumb if courseid provided
$courseName = '';
if ($preselectedCourse) {
    $cnStmt = $db->prepare("SELECT CourseName FROM courses WHERE CourseID = ?");
    $cnStmt->execute([$preselectedCourse]);
    $courseName = $cnStmt->fetchColumn() ?: '';
}

$page_title = $step === 1 ? 'Select Change Category' : 'Create Change Request';
include __DIR__ . '/../includes/header.php';

// Parsedown for rendering guidance
require_once __DIR__ . '/../includes/Parsedown.php';
$parsedown = new Parsedown();
$parsedown->setSafeMode(true);
?>

<div class="container-fluid mt-4">
    <nav aria-label="breadcrumb" class="mb-3">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="index.php">Change Requests</a></li>
            <?php if ($courseName) : ?>
                <li class="breadcrumb-item"><a href="<?= $base ?>/course.php?id=<?= urlencode($preselectedCourse) ?>"><?= htmlspecialchars($courseName) ?></a></li>
            <?php endif; ?>
            <?php if ($step === 1) : ?>
                <li class="breadcrumb-item active" aria-current="page">Select Category</li>
            <?php else : ?>
                <li class="breadcrumb-item"><a href="create.php?courseid=<?= urlencode($preselectedCourse) ?>">Select Category</a></li>
                <li class="breadcrumb-item active" aria-current="page">Create Request</li>
            <?php endif; ?>
        </ol>
    </nav>

    <?php if ($step === 1) : ?>
    <!-- ═══════════════════════════════════════════════════════════════════ -->
    <!-- STEP 1: CATEGORY SELECTION                                         -->
    <!-- ═══════════════════════════════════════════════════════════════════ -->

    <div class="row justify-content-center">
        <div class="col-lg-8">
            <h1 class="mb-2">What type of change do you need?</h1>
            <p class="text-body-secondary mb-4">Choose the category that best describes your request. Expand any category to read the full guidance before deciding.</p>

            <?php if (!$preselectedCourse) : ?>
                <div class="card mb-4">
                    <div class="card-body">
                        <label for="courseid" class="form-label">First, select the course <span class="text-danger">*</span></label>
                        <select class="form-select" id="courseid">
                            <option value="">Select a course...</option>
                            <?php
                            $allCourses = $db->query("SELECT CourseID, CourseName FROM courses WHERE Status = 'Active' ORDER BY CourseName")->fetchAll();
                            foreach ($allCourses as $c) : ?>
                                <option value="<?= htmlspecialchars($c['CourseID']) ?>"><?= htmlspecialchars($c['CourseName']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
            <?php endif; ?>

            <?php foreach ($categoriesData as $cat) : ?>
                <div class="card mb-3">
                    <div class="card-body">
                        <div class="d-flex justify-content-between align-items-start">
                            <div class="flex-grow-1">
                                <h2 class="h5 mb-1"><?= htmlspecialchars($cat['category']) ?></h2>
                                <?php if ($cat['summary']) : ?>
                                    <p class="text-body-secondary mb-2"><?= htmlspecialchars($cat['summary']) ?></p>
                                <?php endif; ?>
                            </div>
                            <a href="create.php?courseid=<?= urlencode($preselectedCourse) ?>&category=<?= urlencode($cat['category']) ?>"
                               class="btn btn-primary ms-3 flex-shrink-0 category-select-btn"
                               <?= !$preselectedCourse ? 'style="pointer-events: none; opacity: 0.5;"' : '' ?>>
                                Select
                            </a>
                        </div>
                        <?php if ($cat['guidance']) : ?>
                            <details class="mt-2">
                                <summary class="text-primary small">View full guidance</summary>
                                <div class="mt-2 p-3 bg-body-tertiary rounded small">
                                    <?= $parsedown->text($cat['guidance']) ?>
                                </div>
                            </details>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

        <?php if (!$preselectedCourse) : ?>
    <!--
        JavaScript is required here to update the category Select links with the chosen
        course ID, since the course dropdown is on the same page as the category cards
        and we need to build the URL dynamically.
    -->
    <script>
    document.getElementById('courseid').addEventListener('change', function() {
        var courseId = this.value;
        document.querySelectorAll('.category-select-btn').forEach(function(btn) {
            if (courseId) {
                var href = btn.getAttribute('href');
                btn.setAttribute('href', href.replace(/courseid=[^&]*/, 'courseid=' + encodeURIComponent(courseId)));
                btn.style.pointerEvents = '';
                btn.style.opacity = '';
            } else {
                btn.style.pointerEvents = 'none';
                btn.style.opacity = '0.5';
            }
        });
    });
    </script>
        <?php endif; ?>

    <?php else : ?>
    <!-- ═══════════════════════════════════════════════════════════════════ -->
    <!-- STEP 2: REQUEST FORM                                               -->
    <!-- ═══════════════════════════════════════════════════════════════════ -->

    <div class="row justify-content-center">
        <div class="col-lg-8">
            <!-- Category guidance banner -->
            <div class="card mb-4 border-primary-subtle">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-start">
                        <div>
                            <span class="badge text-bg-primary mb-1"><?= htmlspecialchars($selectedCategory['category']) ?></span>
                            <?php if ($selectedCategory['summary']) : ?>
                                <p class="text-body-secondary mb-0"><?= htmlspecialchars($selectedCategory['summary']) ?></p>
                            <?php endif; ?>
                        </div>
                        <a href="create.php?courseid=<?= urlencode($preselectedCourse) ?>" class="btn btn-sm btn-outline-secondary">Change</a>
                    </div>
                    <?php if ($selectedCategory['guidance']) : ?>
                        <details class="mt-2">
                            <summary class="text-primary small">View full guidance for this category</summary>
                            <div class="mt-2 p-3 bg-body-tertiary rounded small">
                                <?= $parsedown->text($selectedCategory['guidance']) ?>
                            </div>
                        </details>
                    <?php endif; ?>
                </div>
            </div>

            <div class="card">
                <div class="card-header">
                    <h1 class="mb-0">Create Change Request</h1>
                </div>
                <div class="card-body">
                    <form action="review.php" method="post" enctype="multipart/form-data" id="change-request-form">
                        <input type="hidden" name="action" value="create">
                        <input type="hidden" name="category" value="<?= htmlspecialchars($selectedCategory['category']) ?>">
                        <?= csrfField() ?>
                        <?php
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

                        <!-- Scope and Urgent -->
                        <div class="row mb-3">
                            <div class="col-md-8">
                                <label for="scope" class="form-label">Scope <span class="text-danger">*</span></label>
                                <select class="form-select" id="scope" name="scope" required>
                                    <option value="">Choose a scope</option>
                                    <option value="Minor">Minor — less than half a day of developer work</option>
                                    <option value="Moderate">Moderate — half a day to one full day</option>
                                    <option value="Major">Major — more than one day of work</option>
                                    <option value="Unknown">Unknown — to be determined</option>
                                </select>
                                <div class="form-text">Minor: typos, small fixes, link updates. Moderate: content reorganization, survey updates. Major: overhauls, video creation, extensive consultation.</div>
                            </div>
                            <div class="col-md-4 d-flex align-items-end">
                                <div class="form-check mb-3">
                                    <input type="checkbox" id="urgent" name="urgent" class="form-check-input" value="1">
                                    <label for="urgent" class="form-check-label">Urgent</label>
                                    <div class="form-text">Only for time-sensitive deadlines. Urgent requests are reviewed immediately.</div>
                                </div>
                            </div>
                        </div>

                        <!-- Description -->
                        <div class="mb-3">
                            <label for="description" class="form-label">Description <span class="text-danger">*</span></label>
                            <textarea class="form-control" id="description" name="description" rows="6" data-easymde
                                      placeholder="Detailed description of the change request."></textarea>
                            <div class="form-text">Describe what needs to change and why. Include specific page or section references if applicable. Markdown formatting is supported.</div>
                        </div>

                        <!-- Assignment and CRM Ticket -->
                        <div class="row mb-3">
                            <div class="col-md-6">
                                <label for="assign_to" class="form-label">Assign To</label>
                                <input type="text" class="form-control" id="assign_to" name="assign_to"
                                       placeholder="IDIR of person responsible">
                                <div class="form-text">Leave blank if unsure. Unassigned requests are reviewed weekly by leadership.</div>
                            </div>
                            <div class="col-md-6">
                                <label for="crm_ticket_reference" class="form-label">CRM Ticket / Resource Review Reference</label>
                                <input type="text" class="form-control" id="crm_ticket_reference" name="crm_ticket_reference"
                                       placeholder="CRM ticket number">
                                <div class="form-text">Reference number if this request originated from a support ticket.</div>
                            </div>
                        </div>

                        <!-- Approval Status -->
                        <div class="mb-3">
                            <label for="approval_status" class="form-label">Approval Status</label>
                            <select class="form-select" id="approval_status" name="approval_status">
                                <option value="Not Required">Not Required</option>
                                <option value="Pending Approval">Pending Approval</option>
                                <option value="Approved">Approved</option>
                                <option value="On Hold">On Hold</option>
                                <option value="Denied">Denied</option>
                            </select>
                            <div class="form-text">Set to "Pending Approval" if leadership approval is needed before work begins. Use "Not Required" for minor changes within your scope. "On Hold" pauses work until further notice.</div>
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
                            <div class="form-text">Attach files related to this request (screenshots, documents, etc.). Max 10 MB per file.</div>
                        </div>

                        <!-- Initial Comment -->
                        <div class="mb-3">
                            <label for="initial_comment" class="form-label">Initial Comment</label>
                            <textarea class="form-control" id="initial_comment" name="initial_comment" rows="3"
                                      placeholder="Additional notes or context..."></textarea>
                        </div>

                        <!-- Form Actions -->
                        <div class="d-flex gap-2">
                            <button type="submit" class="btn btn-primary">Create Request</button>
                            <a href="create.php?courseid=<?= urlencode($preselectedCourse) ?>" class="btn btn-outline-secondary">Back to Categories</a>
                            <a href="index.php" class="btn btn-outline-secondary">Cancel</a>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <!-- JavaScript required for dynamic link add/remove in the form -->
    <script>
    function addLink() {
        var container = document.getElementById('links-container');
        var linkGroup = document.createElement('div');
        linkGroup.className = 'link-group mb-2';
        linkGroup.innerHTML = '<div class="row"><div class="col-md-6"><input type="url" class="form-control" name="hyperlinks[]" placeholder="https://example.com"></div><div class="col-md-6"><div class="input-group"><input type="text" class="form-control" name="descriptions[]" placeholder="Link description"><button type="button" class="btn btn-outline-danger" onclick="removeLink(this)">Remove</button></div></div></div>';
        container.appendChild(linkGroup);
    }
    function removeLink(button) {
        button.closest('.link-group').remove();
    }
    </script>

    <?php endif; ?>
</div>

<?php include __DIR__ . '/../includes/easymde.php'; ?>
<?php include __DIR__ . '/../includes/footer.php'; ?>
