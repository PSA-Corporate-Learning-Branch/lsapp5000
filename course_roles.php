<?php

/**
 * Course Team Roles Dashboard
 *
 * Lists people associated with courses by their team role (steward, dev, etc.).
 * Filter by role to see who holds that role and which courses they're assigned to.
 */

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';

requireAuth();

$base = APP_BASE_PATH;

// ── Filters ──────────────────────────────────────────────────────────

$search = trim($_GET['search'] ?? '');
$selectedRole = trim($_GET['role'] ?? '');
$selectedPerson = trim($_GET['person'] ?? '');
$sort = $_GET['sort'] ?? 'name';

// All distinct roles
$rolesStmt = $db->query("
    SELECT DISTINCT cp.Role, COUNT(DISTINCT cp.IDIR) AS people_count, COUNT(DISTINCT cp.CourseID) AS course_count
    FROM courses_people cp
    JOIN people p ON p.IDIR = cp.IDIR
    GROUP BY cp.Role
    ORDER BY cp.Role
");
$allRoles = $rolesStmt->fetchAll();

// ── Drill-down: person → their courses in the selected role ──────────

$personCourses = [];
$personName = '';
if ($selectedPerson && $selectedRole) {
    $pnStmt = $db->prepare("SELECT Name, preferred_name, last_name FROM people WHERE IDIR = ?");
    $pnStmt->execute([$selectedPerson]);
    $personRow = $pnStmt->fetch();
    $personName = $personRow ? displayName($personRow) : $selectedPerson;

    $pcStmt = $db->prepare("
        SELECT cp.CourseID, c.CourseName, c.Status AS CourseStatus, cp.Date, cp.Role
        FROM courses_people cp
        JOIN courses c ON c.CourseID = cp.CourseID
        WHERE cp.IDIR = ? AND cp.Role = ?
        ORDER BY cp.Date DESC, c.CourseName
    ");
    $pcStmt->execute([$selectedPerson, $selectedRole]);
    $personCourses = $pcStmt->fetchAll();
}

// ── People list for a selected role ──────────────────────────────────

$rolePeople = [];
if ($selectedRole && !$selectedPerson) {
    $conditions = ["cp.Role = :role"];
    $params = [':role' => $selectedRole];

    if ($search) {
        $conditions[] = "(p.Name LIKE :search OR p.preferred_name LIKE :search OR p.Email LIKE :search OR p.IDIR LIKE :search)";
        $params[':search'] = '%' . $search . '%';
    }

    $whereClause = implode(' AND ', $conditions);

    // Most-recent-per-course logic: for each person, count only courses
    // where they are the current holder of this role (most recent Date)
    $orderBy = match ($sort) {
        'courses' => 'current_course_count DESC, p.Name ASC',
        default => 'p.Name ASC',
    };

    $rpStmt = $db->prepare("
        SELECT p.IDIR, p.Name, p.preferred_name, p.last_name, p.Email, p.Title, p.Status,
               COUNT(DISTINCT cp.CourseID) AS total_assignments,
               SUM(CASE WHEN cp.is_current = 1 THEN 1 ELSE 0 END) AS current_course_count
        FROM courses_people cp
        JOIN people p ON p.IDIR = cp.IDIR
        LEFT JOIN (
            SELECT CourseID, Role, MAX(Date) AS max_date
            FROM courses_people
            GROUP BY CourseID, Role
        ) latest ON latest.CourseID = cp.CourseID AND latest.Role = cp.Role AND latest.max_date = cp.Date
        WHERE $whereClause
        GROUP BY p.IDIR
        ORDER BY $orderBy
    ");
    // The subquery approach is complex; let's simplify with a post-processing approach
    $rpStmt = null;

    // Simpler approach: get all assignments for this role, then compute current in PHP
    $rpStmt = $db->prepare("
        SELECT p.IDIR, p.Name, p.preferred_name, p.last_name, p.Email, p.Title, p.Status,
               cp.CourseID, cp.Date
        FROM courses_people cp
        JOIN people p ON p.IDIR = cp.IDIR
        WHERE $whereClause
        ORDER BY cp.CourseID, cp.Date DESC
    ");
    $rpStmt->execute($params);
    $allAssignments = $rpStmt->fetchAll();

    // Determine current holder per course (most recent Date wins)
    $currentByCourse = [];
    foreach ($allAssignments as $row) {
        $cid = $row['CourseID'];
        if (!isset($currentByCourse[$cid])) {
            $currentByCourse[$cid] = $row['IDIR'];
        }
    }

    // Aggregate per person
    $peopleMap = [];
    foreach ($allAssignments as $row) {
        $idir = $row['IDIR'];
        if (!isset($peopleMap[$idir])) {
            $peopleMap[$idir] = [
                'IDIR' => $idir,
                'Name' => $row['Name'],
                'preferred_name' => $row['preferred_name'],
                'last_name' => $row['last_name'],
                'Email' => $row['Email'],
                'Title' => $row['Title'],
                'Status' => $row['Status'],
                'current_courses' => 0,
                'previous_courses' => 0,
            ];
        }
        if ($currentByCourse[$row['CourseID']] === $idir) {
            $peopleMap[$idir]['current_courses']++;
        } else {
            $peopleMap[$idir]['previous_courses']++;
        }
    }

    // Sort
    $rolePeople = array_values($peopleMap);
    if ($sort === 'courses') {
        usort($rolePeople, fn($a, $b) => $b['current_courses'] <=> $a['current_courses'] ?: strcmp($a['Name'], $b['Name']));
    } else {
        usort($rolePeople, fn($a, $b) => strcmp(displayName($a), displayName($b)));
    }
}

$page_title = 'Course Team Roles';
include 'includes/header.php';
?>

<div class="container-fluid">
    <div class="row">
        <!-- Sidebar -->
        <div class="col-md-3 bg-body-tertiary border-end p-4" style="min-height: 100vh;">
            <h2 class="h5 mb-4">Roles</h2>

            <?php foreach ($allRoles as $r) : ?>
                <a href="?role=<?= urlencode($r['Role']) ?>"
                   class="d-block text-decoration-none mb-2 p-2 rounded <?= $selectedRole === $r['Role'] ? 'bg-primary-subtle fw-semibold' : '' ?>">
                    <span class="badge bg-secondary-subtle text-secondary-emphasis me-1"><?= (int)$r['people_count'] ?></span>
                    <?= htmlspecialchars(ucfirst($r['Role'])) ?>
                    <span class="text-body-secondary small">(<?= (int)$r['course_count'] ?> courses)</span>
                </a>
            <?php endforeach; ?>

            <?php if ($selectedRole) : ?>
                <hr>
                <form method="get">
                    <input type="hidden" name="role" value="<?= htmlspecialchars($selectedRole) ?>">
                    <div class="mb-3">
                        <label for="search" class="form-label">Search</label>
                        <input type="text" class="form-control" id="search" name="search"
                               value="<?= htmlspecialchars($search) ?>"
                               placeholder="Name, email, IDIR...">
                    </div>
                    <div class="mb-3">
                        <label for="sort" class="form-label">Sort By</label>
                        <select class="form-select" id="sort" name="sort">
                            <option value="name" <?= $sort === 'name' ? 'selected' : '' ?>>Name</option>
                            <option value="courses" <?= $sort === 'courses' ? 'selected' : '' ?>>Course Count</option>
                        </select>
                    </div>
                    <button type="submit" class="btn btn-primary btn-sm w-100">Filter</button>
                    <a href="?role=<?= urlencode($selectedRole) ?>" class="btn btn-outline-secondary btn-sm w-100 mt-2">Reset</a>
                </form>
            <?php endif; ?>
        </div>

        <!-- Main Content -->
        <div class="col-md-9 p-4">
            <nav aria-label="breadcrumb" class="mb-3">
                <ol class="breadcrumb">
                    <li class="breadcrumb-item"><a href="course_roles.php">Course Team Roles</a></li>
                    <?php if ($selectedRole) : ?>
                        <?php if ($selectedPerson) : ?>
                            <li class="breadcrumb-item"><a href="?role=<?= urlencode($selectedRole) ?>"><?= htmlspecialchars(ucfirst($selectedRole)) ?></a></li>
                            <li class="breadcrumb-item active" aria-current="page"><?= htmlspecialchars($personName) ?></li>
                        <?php else : ?>
                            <li class="breadcrumb-item active" aria-current="page"><?= htmlspecialchars(ucfirst($selectedRole)) ?></li>
                        <?php endif; ?>
                    <?php endif; ?>
                </ol>
            </nav>

            <?php if ($selectedPerson && $selectedRole) : ?>
            <!-- ═══════════════════════════════════════════════════════ -->
            <!-- DRILL-DOWN: Person's courses for this role             -->
            <!-- ═══════════════════════════════════════════════════════ -->

            <div class="d-flex justify-content-between align-items-center mb-3">
                <h1><?= htmlspecialchars($personName) ?></h1>
                <a href="person_view.php?id=<?= urlencode($selectedPerson) ?>" class="btn btn-outline-primary btn-sm">View Profile</a>
            </div>
            <p class="text-body-secondary mb-4">
                Courses where <strong><?= htmlspecialchars($personName) ?></strong> is assigned as
                <span class="badge bg-secondary-subtle text-secondary-emphasis"><?= htmlspecialchars(ucfirst($selectedRole)) ?></span>
            </p>

                <?php if (empty($personCourses)) : ?>
                <p class="text-body-secondary">No courses found.</p>
                <?php else : ?>
                <div class="table-responsive">
                    <table class="table table-hover align-middle">
                        <thead>
                            <tr>
                                <th>Course</th>
                                <th>Status</th>
                                <th>Since</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($personCourses as $pc) : ?>
                                <tr>
                                    <td>
                                        <a href="course.php?id=<?= urlencode($pc['CourseID']) ?>">
                                            <?= htmlspecialchars($pc['CourseName']) ?>
                                        </a>
                                    </td>
                                    <td>
                                        <?php
                                        $csClass = match ($pc['CourseStatus']) {
                                            'Active' => 'bg-success-subtle text-success-emphasis',
                                            'Inactive' => 'bg-secondary-subtle text-secondary-emphasis',
                                            default => 'bg-secondary-subtle text-secondary-emphasis',
                                        };
    ?>
                                        <span class="badge <?= $csClass ?>"><?= htmlspecialchars($pc['CourseStatus']) ?></span>
                                    </td>
                                    <td class="text-body-secondary"><?= $pc['Date'] ? date('M j, Y', strtotime($pc['Date'])) : '' ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <p class="text-body-secondary small"><?= count($personCourses) ?> course(s)</p>
                <?php endif; ?>

            <?php elseif ($selectedRole) : ?>
            <!-- ═══════════════════════════════════════════════════════ -->
            <!-- ROLE VIEW: People assigned to this role                -->
            <!-- ═══════════════════════════════════════════════════════ -->

            <h1 class="mb-1"><?= htmlspecialchars(ucfirst($selectedRole)) ?>s</h1>
            <p class="text-body-secondary mb-4">People currently assigned to courses in this role.</p>

                <?php if (empty($rolePeople)) : ?>
                <p class="text-body-secondary">No people found for this role.</p>
                <?php else : ?>
                <div class="table-responsive">
                    <table class="table table-hover align-middle">
                        <thead>
                            <tr>
                                <th>Name</th>
                                <th>Title</th>
                                <th>Current Courses</th>
                                <th>Previous</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($rolePeople as $rp) : ?>
                                <tr>
                                    <td>
                                        <a href="?role=<?= urlencode($selectedRole) ?>&person=<?= urlencode($rp['IDIR']) ?>">
                                            <strong><?= htmlspecialchars(displayName($rp)) ?></strong>
                                        </a>
                                        <?php if ($rp['Status'] !== 'Active') : ?>
                                            <span class="badge bg-secondary-subtle text-secondary-emphasis ms-1"><?= htmlspecialchars($rp['Status']) ?></span>
                                        <?php endif; ?>
                                        <br>
                                        <small class="text-body-secondary"><?= htmlspecialchars($rp['Email'] ?? '') ?></small>
                                    </td>
                                    <td class="text-body-secondary"><?= htmlspecialchars($rp['Title'] ?? '') ?></td>
                                    <td>
                                        <span class="fw-semibold"><?= (int)$rp['current_courses'] ?></span>
                                    </td>
                                    <td class="text-body-secondary">
                                        <?= (int)$rp['previous_courses'] ?: '' ?>
                                    </td>
                                    <td>
                                        <a href="person_view.php?id=<?= urlencode($rp['IDIR']) ?>" class="btn btn-sm btn-outline-secondary">Profile</a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <p class="text-body-secondary small"><?= count($rolePeople) ?> people</p>
                <?php endif; ?>

            <?php else : ?>
            <!-- ═══════════════════════════════════════════════════════ -->
            <!-- OVERVIEW: Summary of all roles                         -->
            <!-- ═══════════════════════════════════════════════════════ -->

            <h1 class="mb-1">Course Team Roles</h1>
            <p class="text-body-secondary mb-4">Overview of roles assigned across the course catalog. Select a role to see who holds it.</p>

            <div class="row">
                <?php foreach ($allRoles as $r) : ?>
                    <div class="col-md-4 mb-3">
                        <a href="?role=<?= urlencode($r['Role']) ?>" class="card text-decoration-none h-100">
                            <div class="card-body">
                                <h2 class="h5 mb-2"><?= htmlspecialchars(ucfirst($r['Role'])) ?></h2>
                                <div class="d-flex gap-4">
                                    <div>
                                        <span class="fs-3 fw-bold"><?= (int)$r['people_count'] ?></span>
                                        <span class="text-body-secondary small d-block">people</span>
                                    </div>
                                    <div>
                                        <span class="fs-3 fw-bold"><?= (int)$r['course_count'] ?></span>
                                        <span class="text-body-secondary small d-block">courses</span>
                                    </div>
                                </div>
                            </div>
                        </a>
                    </div>
                <?php endforeach; ?>
            </div>

            <?php endif; ?>
        </div>
    </div>
</div>

<?php include 'includes/footer.php'; ?>
