<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';
require_once __DIR__ . '/includes/request_service.php';
require_once __DIR__ . '/includes/requests_class_change.php';

requireAuth();

$base = APP_BASE_PATH;
$courses = getServiceRequestCourses($db);
$classOfferingCourses = array_values(array_filter($courses, 'courseSupportsNewClassOffering'));

// Existing course-change and new-offering destinations keep their own workflows.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();
    $courseId = is_string($_POST['courseid'] ?? null) ? $_POST['courseid'] : '';
    $category = $_POST['categoryid'] ?? '';
    if (in_array($courseId, array_column($courses, 'course_id'), true) && $category === 'Course Change') {
        redirectTo($base . '/course-changes/create.php?courseid=' . urlencode($courseId));
    } elseif (in_array($courseId, array_column($classOfferingCourses, 'course_id'), true) && $category === 'New Class Date') {
        redirectTo($base . '/class-bulk-insert.php?courseid=' . urlencode($courseId));
    }
}

$changeCourseId = is_string($_GET['change_course'] ?? null) ? $_GET['change_course'] : '';
if (!in_array($changeCourseId, array_column($classOfferingCourses, 'course_id'), true)) {
    $changeCourseId = '';
}
$classes = $changeCourseId !== '' ? getServiceRequestClasses($db, $changeCourseId) : [];
$selectedClass = null;
foreach ($classes as $offering) {
    if ($offering['class_id'] === ($_GET['classid'] ?? '')) {
        $selectedClass = $offering;
        break;
    }
}

header('Vary: HX-Request, HX-History-Restore-Request');
if ($_SERVER['REQUEST_METHOD'] === 'GET'
    && !empty($_SERVER['HTTP_HX_REQUEST'])
    && empty($_SERVER['HTTP_HX_HISTORY_RESTORE_REQUEST'])) {
    renderClassChangePicker($classOfferingCourses, $changeCourseId, $classes, $selectedClass);
    exit;
}

$page_title = 'Service Requests';
include __DIR__ . '/includes/header.php';
?>
<link rel="stylesheet" href="<?= $base ?>/assets/css/requests.css">
<div class="container py-4">
    <div class="row justify-content-center">
        <div class="col-xl-10">
            <h1>Service Requests</h1>
            <p class="text-body-secondary">A course describes the learning. A class is a specific offering of that course, with its own dates and location.</p>

            <div class="request-sections my-4">
                <section id="course-requests" class="p-3 p-md-4 bg-body-tertiary border border-secondary-subtle rounded" aria-labelledby="course-requests-heading">
                    <h2 id="course-requests-heading" class="h4">Courses</h2>
                    <p class="text-body-secondary">Create a course or change its content and course details.</p>
                    <div class="d-flex flex-column gap-4">
                        <div class="request-option">
                            <h3 class="h5">Request a New Course<?= docInfoIcon('docs/guides/request-new-course.md', 'About requesting a new course') ?></h3>
                            <p>Add a course that does not yet exist in the <a href="<?= $base ?>/courses.php">course list</a>.</p>
                            <p class="small text-body-secondary">For ELM courses, class dates can be requested once the course has been processed into ELM.</p>
                            <a href="<?= $base ?>/course_request.php" class="btn btn-primary">Request a New Course</a>
                        </div>
                        <div class="request-option">
                            <h3 class="h5">Change a Course<?= docInfoIcon('docs/guides/change-requests.md', 'About changing a course') ?></h3>
                            <p>Open a new change request to update an existing course. </p>
                            <form method="post" action="<?= $base ?>/requests.php">
                                <?= csrfField() ?>
                                <input type="hidden" name="categoryid" value="Course Change">
                                <label for="change-course" class="form-label fw-semibold">Which course?</label>
                                <select name="courseid" id="change-course" class="form-select mb-3" required>
                                    <option value="">Choose a course&hellip;</option>
                                    <?php foreach ($courses as $course) : ?>
                                        <option value="<?= htmlspecialchars($course['course_id']) ?>"><?= htmlspecialchars($course['course_name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <button type="submit" class="btn btn-primary">Create Course Request</button>
                            </form>
                        </div>
                    </div>
                </section>

                <section id="class-requests" class="p-3 p-md-4 bg-body-tertiary border border-secondary-subtle rounded" aria-labelledby="class-requests-heading">
                    <h2 id="class-requests-heading" class="h4">Classes</h2>
                    <p class="text-body-secondary">Request new class dates or change a specific class offering.</p>
                    <div class="d-flex flex-column gap-4">
                        <div class="request-option">
                            <h3 class="h5">New Class Offering<?= docInfoIcon('docs/guides/request-class-offerings.md', 'About requesting a new class offering') ?></h3>
                            <form method="post" action="<?= $base ?>/requests.php">
                                <?= csrfField() ?>
                                <input type="hidden" name="categoryid" value="New Class Date">
                                <label for="new-class-course" class="form-label fw-semibold">Which course?</label>
                                <select name="courseid" id="new-class-course" class="form-select mb-3" required>
                                    <option value="">Choose a course&hellip;</option>
                                    <?php foreach ($classOfferingCourses as $course) : ?>
                                        <option value="<?= htmlspecialchars($course['course_id']) ?>"><?= htmlspecialchars($course['course_name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <button type="submit" class="btn btn-primary">Create Class Request</button>
                            </form>
                        </div>
                        <div class="request-option">
                            <h3 class="h5">Change a Class<?= docInfoIcon('docs/guides/class-service-requests.md', 'About changing a class') ?></h3>
                            <p>Choose an offering to request a cancellation, date change, venue change, or other update.</p>
                            <?php renderClassChangePicker($classOfferingCourses, $changeCourseId, $classes, $selectedClass); ?>
                        </div>
                    </div>
                </section>
            </div>
        </div>
    </div>
</div>
<script src="<?= $base ?>/assets/js/requests.js" defer></script>
<?php include __DIR__ . '/includes/footer.php'; ?>
