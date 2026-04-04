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
    SELECT CourseID, CourseName, Method, Platform
    FROM courses
    WHERE Status = 'Active' AND Platform = 'PSA Learning System'
    ORDER BY CourseName
");
$courses = $coursesStmt->fetchAll();

$page_title = 'Service Requests';
include 'includes/header.php';
?>
    <div class="container">
        <div class="row justify-content-md-center mb-3">
            <div class="col-md-8">

                <h1>Service Requests</h1>

                <p>In the PSA Learning System there are courses, and courses have classes.
                    If your course doesn't exist in <a href="<?= $base ?>/courses.php">the course list</a>,
                    you probably need to start with a new course request below.</p>

                <div class="my-3 p-3 bg-body-tertiary border border-secondary-subtle rounded shadow-sm">
                    <h2 class="h4">New Courses</h2>
                    <p>Add a new course into the PSA Learning System. Class dates cannot be scheduled until the course has first been requested and processed.</p>
                    <a href="<?= $base ?>/course_request.php" class="btn btn-primary btn-lg">Request a New Course</a>
                </div>

                <div class="my-3 p-3 bg-body-tertiary border border-secondary-subtle rounded shadow-sm">
                    <h2 class="h4">Existing Courses and Classes</h2>
                    <p>Request changes to an existing course or new class offerings.</p>

                    <form method="post" action="<?= $base ?>/requests.php">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCSRFToken()) ?>">

                        <p>First, choose the type of request.</p>

                        <fieldset class="mb-3">
                            <legend class="visually-hidden">Request type</legend>
                            <div class="form-check ms-3 mb-2">
                                <input class="form-check-input" type="radio" name="categoryid" id="changeCourse" value="Course Change" required>
                                <label class="form-check-label" for="changeCourse">Change a Course</label>
                            </div>
                            <div class="form-check ms-3 mb-2">
                                <input class="form-check-input" type="radio" name="categoryid" id="newClass" value="New Class Date" required>
                                <label class="form-check-label" for="newClass">New Class Offering</label>
                            </div>
                        </fieldset>

                        <div id="course-selector-section">
                            <p>Next, choose a course.</p>
                            <label for="courseid" class="form-label visually-hidden">Course</label>
                            <select name="courseid" id="courseid" class="form-select mb-3" required>
                                <option value="" selected>Choose a course&hellip;</option>
                                <?php foreach ($courses as $c) : ?>
                                <option value="<?= htmlspecialchars($c['CourseID']) ?>"
                                        data-method="<?= htmlspecialchars($c['Method'] ?? '') ?>"
                                        data-platform="<?= htmlspecialchars($c['Platform'] ?? '') ?>">
                                    <?= htmlspecialchars($c['CourseName']) ?>
                                </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <button type="submit" class="btn btn-primary">Create Request</button>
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
