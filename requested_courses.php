<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';

requireAuth();

// Get filter parameters
$status = $_GET['status'] ?? 'Requested';
$sortBy = $_GET['sort'] ?? 'newest';
$search = $_GET['search'] ?? '';

// Build WHERE clause
$whereConditions = [];
$params = [];

// Status filter
$whereConditions[] = "c.status = :status";
$params[':status'] = $status;

// Search functionality
if (!empty($search)) {
    $whereConditions[] = "(c.course_name LIKE :search OR c.course_short LIKE :search2 OR rb.Name LIKE :search3 OR rb.IDIR LIKE :search4)";
    $params[':search'] = "%{$search}%";
    $params[':search2'] = "%{$search}%";
    $params[':search3'] = "%{$search}%";
    $params[':search4'] = "%{$search}%";
}

$whereClause = implode(' AND ', $whereConditions);

// Build ORDER BY clause
$orderBy = match ($sortBy) {
    'name' => 'c.course_name ASC',
    'requester' => 'rb.Name ASC, c.course_name ASC',
    'oldest' => 'c.requested ASC',
    default => 'c.requested DESC' // newest
};

// Get requested courses
$sql = "
    SELECT c.*,
           t.name as topic_name,
           a.name as audience_name,
           dm.name as delivery_method_name,
           rb.idir as requested_by_idir,
           rb.name as requested_by_name
    FROM courses c
    LEFT JOIN topics t ON c.topic_id = t.id
    LEFT JOIN audiences a ON c.audience_id = a.id
    LEFT JOIN delivery_methods dm ON c.delivery_method_id = dm.id
    LEFT JOIN _people rb ON c.requested_by_person_id = rb.id
    WHERE {$whereClause}
    ORDER BY {$orderBy}
";

$stmt = $db->prepare($sql);
$stmt->execute($params);
$courses = $stmt->fetchAll();

$page_title = 'Requested Courses';
include 'includes/header.php';
?>
    
    <div class="container-fluid">
        <div class="row">
            <!-- Sidebar Filters -->
            <div class="col-md-3 bg-body-tertiary border-end p-4" style="min-height: 100vh;">
                <h2 class="h5 mb-4">Filters</h2>

                <form method="get" action="">
                    <!-- Search -->
                    <div class="mb-4">
                        <label for="search" class="form-label">Search</label>
                        <input type="text" class="form-control" id="search" name="search"
                               value="<?= htmlspecialchars($search) ?>"
                               placeholder="Course name, requester...">
                    </div>

                    <!-- Status -->
                    <div class="mb-4">
                        <label for="status" class="form-label">Status</label>
                        <select class="form-select" id="status" name="status">
                            <option value="Requested" <?= $status === 'Requested' ? 'selected' : '' ?>>Requested</option>
                            <option value="In Development" <?= $status === 'In Development' ? 'selected' : '' ?>>In Development</option>
                            <option value="Active" <?= $status === 'Active' ? 'selected' : '' ?>>Approved/Active</option>
                            <option value="Rejected" <?= $status === 'Rejected' ? 'selected' : '' ?>>Rejected</option>
                        </select>
                    </div>

                    <!-- Sort Order -->
                    <div class="mb-4">
                        <label for="sort" class="form-label">Sort By</label>
                        <select class="form-select" id="sort" name="sort">
                            <option value="newest" <?= $sortBy === 'newest' ? 'selected' : '' ?>>Newest First</option>
                            <option value="oldest" <?= $sortBy === 'oldest' ? 'selected' : '' ?>>Oldest First</option>
                            <option value="name" <?= $sortBy === 'name' ? 'selected' : '' ?>>Course Name</option>
                            <option value="requester" <?= $sortBy === 'requester' ? 'selected' : '' ?>>Requester</option>
                        </select>
                    </div>

                    <div class="d-grid gap-2">
                        <button type="submit" class="btn btn-primary">Apply Filters</button>
                        <a href="requested_courses.php" class="btn btn-secondary">Clear All</a>
                    </div>
                </form>
            </div>

            <!-- Main Content -->
            <div class="col p-4">
                <!-- Header -->
                <div class="bg-body-secondary-subtle p-4 mb-4 rounded">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <h1 class="mb-2">Requested Courses<?= docInfoIcon('docs/guides/courses-and-classes.md', 'About Courses and Classes') ?></h1>
                            <p class="text-body-secondary mb-0">Review and manage course requests from users</p>
                        </div>
                        <div class="d-flex align-items-center gap-3">
                            <span class="text-body-emphasis"><strong><?= count($courses) ?></strong> course<?= count($courses) !== 1 ? 's' : '' ?></span>
                            <a href="course_request.php" class="btn btn-primary">Request New Course</a>
                        </div>
                    </div>
                </div>

                <!-- Course Requests -->
                <?php if (count($courses) > 0) : ?>
                <div class="row">
                    <?php foreach ($courses as $course) : ?>
                    <div class="col-md-6 col-lg-4 mb-4">
                    <div class="card bg-body-tertiary-subtle h-100">
                        <div class="card-header d-flex justify-content-between align-items-start">
                            <div>
                                <h2 class="h6 mb-1"><?= htmlspecialchars($course['course_name']) ?></h2>
                                <small class="text-body-secondary"><?= htmlspecialchars($course['course_short']) ?></small>
                            </div>
                            <span class="badge <?= $course['status'] === 'Requested' ? 'bg-warning-subtle text-warning-emphasis' : ($course['status'] === 'Active' ? 'bg-success-subtle text-success-emphasis' : 'bg-secondary-subtle text-secondary-emphasis') ?>">
                                <?= htmlspecialchars($course['status']) ?>
                            </span>
                        </div>
                        <div class="card-body">
                            <div class="mb-3">
                                <?php if ($course['course_description']) : ?>
                                    <p class="text-body-emphasis small mb-2"><?= nl2br(htmlspecialchars(substr($course['course_description'], 0, 150))) ?><?= strlen($course['course_description']) > 150 ? '...' : '' ?></p>
                                <?php endif; ?>
                                
                                <div class="d-flex flex-wrap gap-1 mb-2">
                                    <?php if ($course['topic_name']) : ?>
                                        <span class="badge bg-info-subtle text-info-emphasis"><?= htmlspecialchars($course['topic_name']) ?></span>
                                    <?php endif; ?>
                                    <?php if ($course['audience_name']) : ?>
                                        <span class="badge bg-success-subtle text-success-emphasis"><?= htmlspecialchars($course['audience_name']) ?></span>
                                    <?php endif; ?>
                                    <?php if ($course['delivery_method_name']) : ?>
                                        <span class="badge bg-primary-subtle text-primary-emphasis"><?= htmlspecialchars($course['delivery_method_name']) ?></span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            
                            <div class="row text-center border-top pt-2">
                                <div class="col-4">
                                    <div class="text-body-emphasis fw-semibold"><?= $course['min_enroll'] ?? 'N/A' ?></div>
                                    <small class="text-body-secondary">Min</small>
                                </div>
                                <div class="col-4">
                                    <div class="text-body-emphasis fw-semibold"><?= $course['max_enroll'] ?? 'N/A' ?></div>
                                    <small class="text-body-secondary">Max</small>
                                </div>
                                <div class="col-4">
                                    <div class="text-body-emphasis fw-semibold"><?= $course['class_days'] ?? '1' ?></div>
                                    <small class="text-body-secondary">Days</small>
                                </div>
                            </div>
                        </div>
                        <div class="card-footer bg-body-secondary-subtle">
                            <div class="d-flex justify-content-between align-items-center">
                                <div>
                                    <?php if (!empty($course['requested_by_name']) || !empty($course['requested_by_idir'])) : ?>
                                    <small class="text-body-secondary">
                                        Requested by: <span class="text-body-emphasis"><?= htmlspecialchars($course['requested_by_name'] ?: $course['requested_by_idir']) ?></span>
                                    </small>
                                    <?php endif; ?>
                                    <?php if ($course['requested']) : ?>
                                        <br><small class="text-body-secondary">
                                            <?= date('M j, Y', strtotime($course['requested'])) ?>
                                        </small>
                                    <?php endif; ?>
                                </div>
                                <div class="d-flex gap-1">
                                    <a href="course.php?id=<?= $course['course_id'] ?>" class="btn btn-outline-info btn-sm">View</a>
                                    <a href="course_edit.php?id=<?= $course['course_id'] ?>" class="btn btn-outline-warning btn-sm">Edit</a>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                    <?php endforeach; ?>
                </div>
                <?php else : ?>
                <div class="card bg-body-tertiary-subtle">
                    <div class="card-body text-center py-5">
                        <p class="h5 text-body-secondary mb-3">No course requests found</p>
                        <p class="text-body-secondary mb-4">
                            <?php if (!empty($search) || $status !== 'Requested') : ?>
                                Try adjusting your filters or <a href="requested_courses.php">view all requested courses</a>.
                            <?php else : ?>
                                No courses have been requested yet.
                            <?php endif; ?>
                        </p>
                        <a href="course_request.php" class="btn btn-primary">Request New Course</a>
                    </div>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
<?php include 'includes/footer.php'; ?>
