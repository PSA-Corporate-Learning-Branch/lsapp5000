<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';

// Require authentication to submit course requests
requireAuth();

$success = false;
$errors = [];

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Verify CSRF token
    requireCSRFToken();
    // Get form data
    $courseName = sanitizeText($_POST['course_name'] ?? '');
    $courseShort = sanitizeText($_POST['course_short'] ?? '');
    $courseDescription = sanitizeText($_POST['course_description'] ?? '');
    $courseAbstract = sanitizeText($_POST['course_abstract'] ?? '');
    $topicId = $_POST['topic_id'] ?? '';
    $audienceId = $_POST['audience_id'] ?? '';
    $deliveryMethodId = $_POST['delivery_method_id'] ?? '';
    $prerequisites = sanitizeText($_POST['prerequisites'] ?? '');
    $keywords = sanitizeText($_POST['keywords'] ?? '');
    $requestedBy = sanitizeText($_POST['requested_by'] ?? '');
    $courseStewardId = $_POST['course_steward_id'] ?? '';
    $developerId = $_POST['developer_id'] ?? '';
    $minEnroll = (int)($_POST['min_enroll'] ?? 0);
    $maxEnroll = (int)($_POST['max_enroll'] ?? 0);
    $classDays = (int)($_POST['class_days'] ?? 1);
    $startTime = trim($_POST['start_time'] ?? '');
    $endTime = trim($_POST['end_time'] ?? '');
    $notes = sanitizeText($_POST['notes'] ?? '');
    $platformId = $_POST['platform_id'] ?? '';
    $partnerId = $_POST['partner_id'] ?? '';

    // Validation
    if (empty($courseName)) {
        $errors[] = 'Course name is required';
    }
    if (empty($courseShort)) {
        $errors[] = 'Course short name is required';
    }
    if (empty($courseDescription)) {
        $errors[] = 'Course description is required';
    }
    if (empty($topicId)) {
        $errors[] = 'Topic is required';
    }
    if (empty($audienceId)) {
        $errors[] = 'Target audience is required';
    }
    if (empty($deliveryMethodId)) {
        $errors[] = 'Delivery method is required';
    }
    if (empty($requestedBy)) {
        $errors[] = 'Requested by is required';
    }
    if ($minEnroll <= 0) {
        $errors[] = 'Minimum enrollment must be greater than 0';
    }
    if ($maxEnroll <= 0) {
        $errors[] = 'Maximum enrollment must be greater than 0';
    }
    if ($maxEnroll < $minEnroll) {
        $errors[] = 'Maximum enrollment must be greater than or equal to minimum enrollment';
    }

    // If no errors, create the course request
    if (empty($errors)) {
        try {
            $db->beginTransaction();

            // Generate unique CourseID
            $courseId = date('YmdHis') . rand(100, 999);

            // Insert new course with "Requested" status
            $stmt = $db->prepare("
                INSERT INTO courses (
                    CourseID, Status, CourseName, CourseShort, CourseDescription, CourseAbstract,
                    topic_id, audience_id, delivery_method_id, Prerequisites, Keywords,
                    RequestedBy, MinEnroll, MaxEnroll, ClassDays,
                    StartTime, EndTime, Requested, CourseNotes, Platform, LearningHubPartner
                ) VALUES (
                    :course_id, 'Requested', :course_name, :course_short, :course_description, :course_abstract,
                    :topic_id, :audience_id, :delivery_method_id, :prerequisites, :keywords,
                    :requested_by, :min_enroll, :max_enroll, :class_days,
                    :start_time, :end_time, datetime('now'), :course_notes, :platform_id, :partner_id
                )
            ");

            $stmt->execute([
                ':course_id' => $courseId,
                ':course_name' => $courseName,
                ':course_short' => $courseShort,
                ':course_description' => $courseDescription,
                ':course_abstract' => $courseAbstract,
                ':topic_id' => $topicId,
                ':audience_id' => $audienceId,
                ':delivery_method_id' => $deliveryMethodId,
                ':prerequisites' => $prerequisites ?: null,
                ':keywords' => $keywords ?: null,
                ':requested_by' => $requestedBy,
                ':min_enroll' => $minEnroll,
                ':max_enroll' => $maxEnroll,
                ':class_days' => $classDays,
                ':start_time' => $startTime ?: null,
                ':end_time' => $endTime ?: null,
                ':course_notes' => $notes ?: null,
                ':platform_id' => $platformId ?: null,
                ':partner_id' => $partnerId ?: null
            ]);

            // Add course steward if selected
            if (!empty($courseStewardId)) {
                $stewardStmt = $db->prepare("
                    INSERT INTO courses_people (CourseID, Role, IDIR, Date) 
                    VALUES (:course_id, 'Course Steward', :idir, date('now'))
                ");
                $stewardStmt->execute([
                    ':course_id' => $courseId,
                    ':idir' => $courseStewardId
                ]);
            }

            // Add developer if selected
            if (!empty($developerId)) {
                $devStmt = $db->prepare("
                    INSERT INTO courses_people (CourseID, Role, IDIR, Date) 
                    VALUES (:course_id, 'Developer', :idir, date('now'))
                ");
                $devStmt->execute([
                    ':course_id' => $courseId,
                    ':idir' => $developerId
                ]);
            }

            $db->commit();
            $success = true;

            // Clear form data on success
            $_POST = [];
        } catch (PDOException $e) {
            $db->rollBack();
            $errors[] = 'Error creating course request: ' . $e->getMessage();
        }
    }
}

// Get lookup data for dropdowns
$topics = $db->query("SELECT * FROM topics ORDER BY display_order, name")->fetchAll();
$audiences = $db->query("SELECT * FROM audiences ORDER BY display_order, name")->fetchAll();
$deliveryMethods = $db->query("SELECT * FROM delivery_methods ORDER BY display_order, name")->fetchAll();
$people = $db->query("SELECT IDIR, Name FROM people WHERE Status = 'Active' ORDER BY Name")->fetchAll();
$platforms = $db->query("SELECT * FROM platforms ORDER BY name")->fetchAll();
$partners = $db->query("SELECT * FROM partners ORDER BY name")->fetchAll();

$page_title = 'Request a Course';
include 'includes/header.php';
?>
    
    <div class="container-fluid">
        <div class="row justify-content-center">
            <div class="col-lg-8">
                <!-- Header -->
                <div class="bg-body-secondary-subtle p-4 mb-4 rounded">
                    <h1 class="mb-3">Request a Course</h1>
                    <p class="text-body-secondary mb-0">Submit a request for a new course to be developed and added to the catalog.</p>
                </div>
                
                <?php if ($success) : ?>
                <div class="alert alert-success d-flex align-items-center mb-4" role="alert">
                    <div>
                        <strong>Success!</strong> Your course request has been submitted and will be reviewed by the course development team.
                        <br><a href="requested_courses.php" class="alert-link">View all requested courses</a>
                    </div>
                </div>
                <?php endif; ?>
                
                <?php if (!empty($errors)) : ?>
                <div class="alert alert-danger mb-4" role="alert">
                    <strong>Please correct the following errors:</strong>
                    <ul class="mb-0 mt-2">
                        <?php foreach ($errors as $error) : ?>
                            <li><?= htmlspecialchars($error) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
                <?php endif; ?>
                
                <form method="post">
                    <?= csrfField() ?>
                    <div class="row">
                        <!-- Left Column -->
                        <div class="col-md-6">
                            <div class="card bg-body-tertiary-subtle mb-4">
                                <div class="card-header">
                                    <h2 class="h5 mb-0">Basic Information</h2>
                                </div>
                                <div class="card-body">
                                    <div class="mb-3">
                                        <label for="course_name" class="form-label">Course Name <span class="text-danger">*</span></label>
                                        <input type="text" class="form-control" id="course_name" name="course_name" 
                                               value="<?= htmlspecialchars($_POST['course_name'] ?? '') ?>" required>
                                        <div class="form-text">Full course title as it will appear in the catalog</div>
                                    </div>
                                    
                                    <div class="mb-3">
                                        <label for="course_short" class="form-label">Short Name <span class="text-danger">*</span></label>
                                        <input type="text" class="form-control" id="course_short" name="course_short" 
                                               value="<?= htmlspecialchars($_POST['course_short'] ?? '') ?>" required>
                                        <div class="form-text">Abbreviated name or acronym</div>
                                    </div>
                                    
                                    <div class="mb-3">
                                        <label for="topic_id" class="form-label">Topic <span class="text-danger">*</span></label>
                                        <select class="form-select" id="topic_id" name="topic_id" required>
                                            <option value="">Select a topic...</option>
                                            <?php foreach ($topics as $topic) : ?>
                                                <option value="<?= $topic['id'] ?>" 
                                                        <?= ($_POST['topic_id'] ?? '') == $topic['id'] ? 'selected' : '' ?>>
                                                    <?= htmlspecialchars($topic['name']) ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    
                                    <div class="row">
                                        <div class="col-md-6">
                                            <div class="mb-3">
                                                <label for="audience_id" class="form-label">Audience <span class="text-danger">*</span></label>
                                                <select class="form-select" id="audience_id" name="audience_id" required>
                                                    <option value="">Select target audience...</option>
                                                    <?php foreach ($audiences as $audience) : ?>
                                                        <option value="<?= $audience['id'] ?>" 
                                                                <?= ($_POST['audience_id'] ?? '') == $audience['id'] ? 'selected' : '' ?>>
                                                            <?= htmlspecialchars($audience['name']) ?>
                                                        </option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </div>
                                        </div>
                                        <div class="col-md-6">
                                            <div class="mb-3">
                                                <label for="delivery_method_id" class="form-label">Delivery Method <span class="text-danger">*</span></label>
                                                <select class="form-select" id="delivery_method_id" name="delivery_method_id" required>
                                                    <option value="">Select delivery method...</option>
                                                    <?php foreach ($deliveryMethods as $method) : ?>
                                                        <option value="<?= $method['id'] ?>" 
                                                                <?= ($_POST['delivery_method_id'] ?? '') == $method['id'] ? 'selected' : '' ?>>
                                                            <?= htmlspecialchars($method['name']) ?>
                                                        </option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </div>
                                        </div>
                                    </div>
                                    
                                    <div class="row">
                                        <div class="col-md-6">
                                            <div class="mb-3">
                                                <label for="platform_id" class="form-label">Registration Platform</label>
                                                <select class="form-select" id="platform_id" name="platform_id">
                                                    <option value="">Select platform...</option>
                                                    <?php foreach ($platforms as $platform) : ?>
                                                        <option value="<?= htmlspecialchars($platform['id']) ?>" 
                                                                <?= ($_POST['platform_id'] ?? '') == $platform['id'] ? 'selected' : '' ?>>
                                                            <?= htmlspecialchars($platform['name']) ?>
                                                        </option>
                                                    <?php endforeach; ?>
                                                </select>
                                                <div class="form-text">Learning platform where the learner registers for this learning. If there's no registration, use the platform that learning is delivery from.</div>
                                            </div>
                                        </div>
                                        <div class="col-md-6">
                                            <div class="mb-3">
                                                <label for="partner_id" class="form-label">Learning Partner</label>
                                                <select class="form-select" id="partner_id" name="partner_id">
                                                    <option value="">Select learning partner...</option>
                                                    <?php foreach ($partners as $partner) : ?>
                                                        <option value="<?= $partner['id'] ?>" 
                                                                <?= ($_POST['partner_id'] ?? '') == $partner['id'] ? 'selected' : '' ?>>
                                                            <?= htmlspecialchars($partner['name']) ?>
                                                        </option>
                                                    <?php endforeach; ?>
                                                </select>
                                                <div class="form-text">External learning hub partner organization</div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            
                            <div class="card bg-body-tertiary-subtle mb-4">
                                <div class="card-header">
                                    <h2 class="h5 mb-0">Course Details</h2>
                                </div>
                                <div class="card-body">
                                    <div class="row">
                                        <div class="col-md-6">
                                            <div class="mb-3">
                                                <label for="min_enroll" class="form-label">Min Enrollment <span class="text-danger">*</span></label>
                                                <input type="number" class="form-control" id="min_enroll" name="min_enroll" 
                                                       value="<?= htmlspecialchars($_POST['min_enroll'] ?? '5') ?>" min="1" required>
                                            </div>
                                        </div>
                                        <div class="col-md-6">
                                            <div class="mb-3">
                                                <label for="max_enroll" class="form-label">Max Enrollment <span class="text-danger">*</span></label>
                                                <input type="number" class="form-control" id="max_enroll" name="max_enroll" 
                                                       value="<?= htmlspecialchars($_POST['max_enroll'] ?? '20') ?>" min="1" required>
                                            </div>
                                        </div>
                                    </div>
                                    
                                    <div class="mb-3">
                                        <label for="class_days" class="form-label">Duration (Days)</label>
                                        <input type="number" class="form-control" id="class_days" name="class_days" 
                                               value="<?= htmlspecialchars($_POST['class_days'] ?? '1') ?>" min="1">
                                    </div>
                                    
                                    <div class="row">
                                        <div class="col-md-6">
                                            <div class="mb-3">
                                                <label for="start_time" class="form-label">Start Time</label>
                                                <input type="time" class="form-control" id="start_time" name="start_time" 
                                                       value="<?= htmlspecialchars($_POST['start_time'] ?? '') ?>">
                                            </div>
                                        </div>
                                        <div class="col-md-6">
                                            <div class="mb-3">
                                                <label for="end_time" class="form-label">End Time</label>
                                                <input type="time" class="form-control" id="end_time" name="end_time" 
                                                       value="<?= htmlspecialchars($_POST['end_time'] ?? '') ?>">
                                            </div>
                                        </div>
                                    </div>
                                    
                                    <div class="mb-3">
                                        <label for="keywords" class="form-label">Keywords</label>
                                        <input type="text" class="form-control" id="keywords" name="keywords" 
                                               value="<?= htmlspecialchars($_POST['keywords'] ?? '') ?>">
                                        <div class="form-text">Comma-separated keywords for search</div>
                                    </div>
                                </div>
                            </div>
                        </div>
                        
                        <!-- Right Column -->
                        <div class="col-md-6">
                            <div class="card bg-body-tertiary-subtle mb-4">
                                <div class="card-header">
                                    <h2 class="h5 mb-0">Course Content</h2>
                                </div>
                                <div class="card-body">
                                    <div class="mb-3">
                                        <label for="course_description" class="form-label">Course Description <span class="text-danger">*</span></label>
                                        <textarea class="form-control" id="course_description" name="course_description"
                                                  rows="4" required data-easymde><?= htmlspecialchars($_POST['course_description'] ?? '') ?></textarea>
                                        <div class="form-text">Detailed description of the course content and objectives</div>
                                    </div>
                                    
                                    <div class="mb-3">
                                        <label for="course_abstract" class="form-label">Course Abstract</label>
                                        <textarea class="form-control" id="course_abstract" name="course_abstract"
                                                  rows="3" data-easymde><?= htmlspecialchars($_POST['course_abstract'] ?? '') ?></textarea>
                                        <div class="form-text">Brief summary or overview</div>
                                    </div>
                                    
                                    <div class="mb-3">
                                        <label for="prerequisites" class="form-label">Prerequisites</label>
                                        <textarea class="form-control" id="prerequisites" name="prerequisites" 
                                                  rows="2"><?= htmlspecialchars($_POST['prerequisites'] ?? '') ?></textarea>
                                        <div class="form-text">Required knowledge or courses before taking this course</div>
                                    </div>
                                    
                                    <div class="mb-3">
                                        <label for="notes" class="form-label">Notes</label>
                                        <textarea class="form-control" id="notes" name="notes" 
                                                  rows="3"><?= htmlspecialchars($_POST['notes'] ?? '') ?></textarea>
                                        <div class="form-text">Additional information or notes about this course request</div>
                                    </div>
                                </div>
                            </div>
                            
                            <div class="card bg-body-tertiary-subtle mb-4">
                                <div class="card-header">
                                    <h2 class="h5 mb-0">Request Information</h2>
                                </div>
                                <div class="card-body">
                                    <div class="mb-3">
                                        <label for="requested_by" class="form-label">Requested By <span class="text-danger">*</span></label>
                                        <input type="text" class="form-control" id="requested_by" name="requested_by" 
                                               value="<?= htmlspecialchars($_POST['requested_by'] ?? '') ?>" required>
                                        <div class="form-text">Your name and contact information</div>
                                    </div>
                                    
                                    <div class="mb-3">
                                        <label for="course_steward_id" class="form-label">Course Steward</label>
                                        <select class="form-select" id="course_steward_id" name="course_steward_id">
                                            <option value="">Select steward...</option>
                                            <?php foreach ($people as $person) : ?>
                                                <option value="<?= $person['IDIR'] ?>" 
                                                        <?= ($_POST['course_steward_id'] ?? '') == $person['IDIR'] ? 'selected' : '' ?>>
                                                    <?= htmlspecialchars($person['Name']) ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                        <div class="form-text">Who would be responsible for stewarding this course?</div>
                                    </div>
                                    
                                    <div class="mb-3">
                                        <label for="developer_id" class="form-label">Course Developer</label>
                                        <select class="form-select" id="developer_id" name="developer_id">
                                            <option value="">Select developer...</option>
                                            <?php foreach ($people as $person) : ?>
                                                <option value="<?= $person['IDIR'] ?>" 
                                                        <?= ($_POST['developer_id'] ?? '') == $person['IDIR'] ? 'selected' : '' ?>>
                                                    <?= htmlspecialchars($person['Name']) ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                        <div class="form-text">Who would be responsible for developing this course?</div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    
                    <div class="card bg-body-tertiary-subtle">
                        <div class="card-body text-center">
                            <button type="submit" class="btn btn-primary btn-lg me-3">Submit Course Request</button>
                            <a href="courses.php" class="btn btn-outline-secondary">Cancel</a>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>
<?php include 'includes/easymde.php'; ?>
<?php include 'includes/footer.php'; ?>