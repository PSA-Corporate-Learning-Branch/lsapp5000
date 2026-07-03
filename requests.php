<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';

requireAuth();

$base = APP_BASE_PATH;

// Handle form submission — route to the appropriate page
if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCSRFToken($_POST['csrf_token'] ?? '')) {
    $courseId = $_POST['courseid'] ?? '';
    $category = $_POST['categoryid'] ?? '';

    if ($courseId && $category === 'Course Change') {
        header('Location: ' . $base . '/course-changes/create.php?courseid=' . urlencode($courseId));
        exit;
    } elseif ($courseId && $category === 'New Class Date') {
        header('Location: ' . $base . '/class-bulk-insert.php?courseid=' . urlencode($courseId));
        exit;
    }
}

// Get active PSA Learning System courses for the selector
$coursesStmt = $db->query("
    SELECT c.course_id, c.course_name, dm.name AS method, c.platform
    FROM courses c
    LEFT JOIN delivery_methods dm ON dm.id = c.delivery_method_id
    WHERE c.status = 'Active' AND c.platform = 'PSA Learning System'
    ORDER BY c.course_name
");
$courses = $coursesStmt->fetchAll();

$page_title = 'Service Requests';
include 'includes/header.php';
?>
<style>
/* Request-type choice cards: soft lift + tint on hover/focus, while
 * the full primary fill is reserved for the :checked state so the
 * "this is selected" affordance stays distinct from "this is hoverable". */
.request-choice {
    transition: transform 0.15s ease, box-shadow 0.15s ease, background-color 0.15s ease;
}
.btn-check:not(:checked) + .request-choice:hover,
.btn-check:not(:checked) + .request-choice:focus-visible {
    background-color: var(--bs-primary-bg-subtle);
    border-color: var(--bs-primary);
    color: var(--bs-primary-text-emphasis);
    transform: translateY(-2px);
    box-shadow: 0 0.5rem 1rem rgba(0, 0, 0, 0.12);
}
.btn-check:checked + .request-choice {
    box-shadow: 0 0.25rem 0.75rem rgba(0, 0, 0, 0.18);
}
</style>
    <div class="container mt-5">
        <div class="row justify-content-md-center mb-3">
            <div class="col-md-8">

                <h1>Service Requests<?= docInfoIcon('docs/guides/change-requests.md', 'About change requests') ?></h1>

                <p>In the PSA Learning System there are courses, and courses have classes.
                    If your course doesn't exist in <a href="<?= $base ?>/courses.php">the course list</a>,
                    you probably need to start with a new course request below.</p>

                <div class="my-3 p-3 bg-body-tertiary border border-secondary-subtle rounded shadow-sm">
                    <h2 class="h4">New Courses</h2>
                    <p>Add a new course into the system.</p>
                    <p>For ELM courses:</p>
                    <ul>
                        <!-- <li>Once a course has been entered into the system, please submit a course change request to have it added to the ELM catalog when it's ready.</li> -->
                        <li>Class dates cannot be scheduled until the course has first been processed into ELM. Once that's done, you can schedule new class dates.</li>
                    </ul>
                    <a href="<?= $base ?>/course_request.php" class="btn btn-primary btn-lg">Request a New Course</a>
                </div>

                <div class="my-3 p-3 bg-body-tertiary border border-secondary-subtle rounded shadow-sm">
                    <h2 class="h4">Existing Courses and Classes</h2>
                    <p>Request changes to an existing course or new class offerings.</p>

                    <form method="post" action="<?= $base ?>/requests.php">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCSRFToken()) ?>">

                        <fieldset class="mb-4">
                            <legend class="form-label fw-semibold">What kind of request?</legend>
                            <div class="row g-3">
                                <div class="col-md-6">
                                    <input type="radio" class="btn-check" name="categoryid" id="changeCourse"
                                           value="Course Change" required autocomplete="off">
                                    <label class="btn btn-outline-primary request-choice w-100 h-100 text-start p-3 d-flex align-items-center gap-3"
                                           for="changeCourse">
                                        <i class="bi bi-pencil-square fs-2" aria-hidden="true"></i>
                                        <span>
                                            <span class="d-block fw-semibold">Change a Course</span>
                                            <span class="d-block small opacity-75">Update title, description, audience, or other course details.</span>
                                        </span>
                                    </label>
                                </div>
                                <div class="col-md-6">
                                    <input type="radio" class="btn-check" name="categoryid" id="newClass"
                                           value="New Class Date" required autocomplete="off">
                                    <label class="btn btn-outline-primary request-choice w-100 h-100 text-start p-3 d-flex align-items-center gap-3"
                                           for="newClass">
                                        <i class="bi bi-calendar-plus fs-2" aria-hidden="true"></i>
                                        <span>
                                            <span class="d-block fw-semibold">New Class Offering</span>
                                            <span class="d-block small opacity-75">Add class dates for an existing classroom, webinar, or blended course.</span>
                                        </span>
                                    </label>
                                </div>
                            </div>
                        </fieldset>

                        <div id="course-selector-section" class="p-3 bg-body-secondary rounded mb-3">
                            <label for="courseid" class="form-label fw-semibold mb-2">Which course?</label>
                            <select name="courseid" id="courseid" class="form-select form-select-lg" required>
                                <option value="" selected>Choose a course&hellip;</option>
                                <?php foreach ($courses as $c) : ?>
                                <option value="<?= htmlspecialchars($c['course_id']) ?>"
                                        data-method="<?= htmlspecialchars($c['method'] ?? '') ?>"
                                        data-platform="<?= htmlspecialchars($c['platform'] ?? '') ?>">
                                    <?= htmlspecialchars($c['course_name']) ?>
                                </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-arrow-right-circle me-1" aria-hidden="true"></i>Create Request
                        </button>
                    </form>
                </div>
                <!--
                    Progressive enhancement: hide course selector until a request type
                    is chosen, then filter courses for "New Class Offering" to only
                    Classroom and Webinar delivery methods on the PSA Learning System platform.
                -->
                <script>
                (function () {
                    var section = document.getElementById('course-selector-section');
                    var select = document.getElementById('courseid');
                    var changeCourse = document.getElementById('changeCourse');
                    var newClass = document.getElementById('newClass');
                    if (!section || !select || !changeCourse || !newClass) return;

                    // Stash all options (skip the placeholder at index 0)
                    var allOptions = [];
                    for (var i = 1; i < select.options.length; i++) {
                        allOptions.push(select.options[i].cloneNode(true));
                    }

                    var classOfferingMethods = ['Classroom', 'Webinar', 'Blended'];

                    function isPSAPlatform(opt) {
                        return (opt.getAttribute('data-platform') || '') === 'PSA Learning System';
                    }

                    function isClassOffering(opt) {
                        if (!isPSAPlatform(opt)) return false;
                        var method = opt.getAttribute('data-method') || '';
                        for (var j = 0; j < classOfferingMethods.length; j++) {
                            if (method && method.indexOf(classOfferingMethods[j]) === 0) return true;
                        }
                        return false;
                    }

                    function rebuildOptions(filter) {
                        // Remove all except placeholder
                        while (select.options.length > 1) {
                            select.remove(1);
                        }
                        select.selectedIndex = 0;

                        for (var k = 0; k < allOptions.length; k++) {
                            if (!filter || filter(allOptions[k])) {
                                select.appendChild(allOptions[k].cloneNode(true));
                            }
                        }
                    }

                    // Hide the course selector initially
                    section.style.display = 'none';

                    function onTypeChange() {
                        section.style.display = '';
                        if (newClass.checked) {
                            rebuildOptions(isClassOffering);
                        } else {
                            rebuildOptions(isPSAPlatform);
                        }
                    }

                    changeCourse.addEventListener('change', onTypeChange);
                    newClass.addEventListener('change', onTypeChange);
                })();
                </script>

            </div>
        </div>
    </div>
<?php include 'includes/footer.php'; ?>
