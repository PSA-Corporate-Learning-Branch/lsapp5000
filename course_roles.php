<?php

/**
 * Course Team Roles Dashboard
 *
 * Lists people associated with courses by their team role (steward, dev, etc.).
 * Filter by role to see who holds that role and which courses they're assigned to.
 */

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';
require_once __DIR__ . '/includes/course_role_service.php';

requireAuth();

$base = APP_BASE_PATH;

// ── Filters ──────────────────────────────────────────────────────────

$search = trim($_GET['search'] ?? '');
$selectedRole = trim($_GET['role'] ?? '');
$selectedPerson = trim($_GET['person'] ?? '');
$showUnassigned = !empty($_GET['unassigned']);
$sort = $_GET['sort'] ?? 'name';
$isCorporateRole = courseRoleRequiresCorporatePartner($selectedRole);
$selectedRoleScope = $isCorporateRole
    ? COURSE_STEWARD_PARTNER_NAME . ' '
    : '';
$statusFilter = ($_GET['status'] ?? 'Active') ?: 'Active';
if ($isCorporateRole) {
    $statusFilter = 'Active';
}

// All distinct roles
$rolesStmt = $db->query("
    SELECT cp.role,
           COUNT(DISTINCT cp.person_id) AS people_count,
           COUNT(DISTINCT cp.course_id) AS course_count,
           COUNT(DISTINCT CASE WHEN c.status = 'Active' THEN cp.course_id END) AS active_count,
           COUNT(DISTINCT CASE WHEN c.status != 'Active' THEN cp.course_id END) AS inactive_count
    FROM courses_people cp
    JOIN people p ON p.id = cp.person_id
    JOIN courses c ON c.course_id = cp.course_id
    WHERE cp.ended_at IS NULL
    GROUP BY cp.role
    ORDER BY cp.role
");
$allRoles = $rolesStmt->fetchAll();

// Count courses with no assignment for each role
$unassignedByRole = [];
foreach ($allRoles as $r) {
    $unassignedByRole[$r['role']] = courseRoleUnassignedCounts($db, $r['role']);
}

// ── Unassigned courses for a role ─────────────────────────────────────

$unassignedCourses = [];
if ($showUnassigned && $selectedRole) {
    $unassignedCourses = courseRoleUnassignedCourses($db, $selectedRole, $statusFilter);
}

// ── Drill-down: person → their courses in the selected role ──────────

$personCourses = [];
$personName = '';
if ($selectedPerson && $selectedRole) {
    $pnStmt = $db->prepare("SELECT name, preferred_name, last_name FROM people WHERE idir = ?");
    $pnStmt->execute([$selectedPerson]);
    $personRow = $pnStmt->fetch();
    $personName = $personRow ? displayName($personRow) : $selectedPerson;

    $pcStmt = $db->prepare("
        SELECT cp.course_id, c.course_name, c.status AS course_status, cp.date, cp.role
        FROM courses_people cp
        JOIN courses c ON c.course_id = cp.course_id
        JOIN people pp ON pp.id = cp.person_id
        WHERE pp.idir = ? COLLATE NOCASE AND cp.role = ?
          AND cp.ended_at IS NULL
        ORDER BY cp.date DESC, c.course_name
    ");
    $pcStmt->execute([$selectedPerson, $selectedRole]);
    $personCourses = $pcStmt->fetchAll();
}

// ── People list for a selected role ──────────────────────────────────

$rolePeople = [];
if ($selectedRole && !$selectedPerson) {
    $conditions = ["cp.role = :role"];
    $params = [':role' => $selectedRole];

    if ($search) {
        $conditions[] = "(p.name LIKE :search OR p.preferred_name LIKE :search OR p.email LIKE :search OR p.idir LIKE :search)";
        $params[':search'] = '%' . $search . '%';
    }

    $whereClause = implode(' AND ', $conditions);

    $orderBy = match ($sort) {
        'courses' => 'course_count DESC, p.name ASC',
        default => 'p.name ASC',
    };

    $rpStmt = $db->prepare("
        SELECT p.idir, p.name, p.preferred_name, p.last_name, p.email, p.title, p.status,
               COUNT(DISTINCT cp.course_id) AS course_count,
               SUM(CASE WHEN c.status = 'Active' THEN 1 ELSE 0 END) AS active_courses,
               SUM(CASE WHEN c.status != 'Active' OR c.status IS NULL THEN 1 ELSE 0 END) AS inactive_courses
        FROM courses_people cp
        JOIN people p ON p.id = cp.person_id
        JOIN courses c ON c.course_id = cp.course_id
        WHERE $whereClause
          AND cp.ended_at IS NULL
        GROUP BY p.id
        ORDER BY $orderBy
    ");
    $rpStmt->execute($params);
    $rolePeople = $rpStmt->fetchAll();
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
                <a href="?role=<?= urlencode($r['role']) ?>"
                   class="d-block text-decoration-none mb-2 p-2 rounded <?= $selectedRole === $r['role'] ? 'bg-primary-subtle fw-semibold' : '' ?>">
                    <span class="badge bg-secondary-subtle text-secondary-emphasis me-1"><?= (int)$r['people_count'] ?></span>
                    <?= htmlspecialchars(ucfirst($r['role'])) ?>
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
                        <?php if ($showUnassigned) : ?>
                            <li class="breadcrumb-item"><a href="?role=<?= urlencode($selectedRole) ?>"><?= htmlspecialchars(ucfirst($selectedRole)) ?></a></li>
                            <li class="breadcrumb-item active" aria-current="page">Unassigned</li>
                        <?php elseif ($selectedPerson) : ?>
                            <li class="breadcrumb-item"><a href="?role=<?= urlencode($selectedRole) ?>"><?= htmlspecialchars(ucfirst($selectedRole)) ?></a></li>
                            <li class="breadcrumb-item active" aria-current="page"><?= htmlspecialchars($personName) ?></li>
                        <?php else : ?>
                            <li class="breadcrumb-item active" aria-current="page"><?= htmlspecialchars(ucfirst($selectedRole)) ?></li>
                        <?php endif; ?>
                    <?php endif; ?>
                </ol>
            </nav>

            <?php if ($showUnassigned && $selectedRole) : ?>
            <!-- ═══════════════════════════════════════════════════════ -->
            <!-- UNASSIGNED: Courses without this role                  -->
            <!-- ═══════════════════════════════════════════════════════ -->

            <h1 class="mb-1">Courses Without a <?= htmlspecialchars(ucfirst($selectedRole)) ?><?= docInfoIcon('docs/guides/course-team-roles.md', 'About Course Team Roles') ?></h1>
            <p class="text-body-secondary mb-3"><?= count($unassignedCourses) ?> <?= htmlspecialchars(strtolower($statusFilter)) ?> <?= htmlspecialchars($selectedRoleScope) ?>course<?= count($unassignedCourses) !== 1 ? 's' : '' ?> with no <?= htmlspecialchars($selectedRole) ?> assigned.</p>

                <?php if (!$isCorporateRole) : ?>
            <div class="btn-group btn-group-sm mb-4">
                <a href="?role=<?= urlencode($selectedRole) ?>&unassigned=1&status=Active"
                   class="btn <?= $statusFilter === 'Active' ? 'btn-primary' : 'btn-outline-primary' ?>">Active</a>
                <a href="?role=<?= urlencode($selectedRole) ?>&unassigned=1&status=Inactive"
                   class="btn <?= $statusFilter === 'Inactive' ? 'btn-primary' : 'btn-outline-primary' ?>">Inactive</a>
            </div>
                <?php endif; ?>

                <?php if (empty($unassignedCourses)) : ?>
                <p class="text-body-secondary">All <?= htmlspecialchars(strtolower($statusFilter)) ?> <?= htmlspecialchars($selectedRoleScope) ?>courses have a <?= htmlspecialchars($selectedRole) ?> assigned.</p>
                <?php else : ?>
                <div class="table-responsive">
                    <table class="table table-hover align-middle">
                        <thead>
                            <tr>
                                <th>Course</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($unassignedCourses as $uc) : ?>
                                <tr>
                                    <td><a href="course.php?id=<?= urlencode($uc['course_id']) ?>"><?= htmlspecialchars($uc['course_name']) ?></a></td>
                                    <td>
                                        <?php
                                        $csClass = match ($uc['status']) {
                                            'Active' => 'bg-success-subtle text-success-emphasis',
                                            default => 'bg-secondary-subtle text-secondary-emphasis',
                                        };
    ?>
                                        <span class="badge <?= $csClass ?>"><?= htmlspecialchars($uc['status']) ?></span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>

            <?php elseif ($selectedPerson && $selectedRole) : ?>
            <!-- ═══════════════════════════════════════════════════════ -->
            <!-- DRILL-DOWN: Person's courses for this role             -->
            <!-- ═══════════════════════════════════════════════════════ -->

            <div class="d-flex justify-content-between align-items-center mb-3">
                <h1><?= htmlspecialchars($personName) ?><?= docInfoIcon('docs/guides/course-team-roles.md', 'About Course Team Roles') ?></h1>
                <a href="person.php?id=<?= urlencode($selectedPerson) ?>" class="btn btn-outline-primary btn-sm">View Profile</a>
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
                                        <a href="course.php?id=<?= urlencode($pc['course_id']) ?>">
                                            <?= htmlspecialchars($pc['course_name']) ?>
                                        </a>
                                    </td>
                                    <td>
                                        <?php
                                        $csClass = match ($pc['course_status']) {
                                            'Active' => 'bg-success-subtle text-success-emphasis',
                                            'Inactive' => 'bg-secondary-subtle text-secondary-emphasis',
                                            default => 'bg-secondary-subtle text-secondary-emphasis',
                                        };
    ?>
                                        <span class="badge <?= $csClass ?>"><?= htmlspecialchars($pc['course_status']) ?></span>
                                    </td>
                                    <td class="text-body-secondary"><?= $pc['date'] ? date('M j, Y', strtotime($pc['date'])) : '' ?></td>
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

            <h1 class="mb-1"><?= htmlspecialchars(ucfirst($selectedRole)) ?>s<?= docInfoIcon('docs/guides/course-team-roles.md', 'About Course Team Roles') ?></h1>
            <p class="text-body-secondary mb-4">People currently assigned to courses in this role.</p>

                <?php
                $unassigned = $unassignedByRole[$selectedRole] ?? null;
                $unassignedActive = (int)($unassigned['active'] ?? 0);
                $unassignedInactive = (int)($unassigned['inactive'] ?? 0);
                if ($unassignedActive > 0) : ?>
            <div class="alert bg-warning-subtle border-warning-subtle mb-4">
                <a href="?role=<?= urlencode($selectedRole) ?>&unassigned=1" class="alert-link">
                    <strong><?= $unassignedActive ?></strong> active <?= htmlspecialchars($selectedRoleScope) ?>course<?= $unassignedActive !== 1 ? 's' : '' ?> do not have a <?= htmlspecialchars($selectedRole) ?> assigned</a><?= $unassignedInactive > 0 ? " ($unassignedInactive inactive also unassigned)" : '' ?>.
            </div>
                <?php endif; ?>

                <?php if (empty($rolePeople)) : ?>
                <p class="text-body-secondary">No people found for this role.</p>
                <?php else : ?>
                <div class="table-responsive">
                    <table class="table table-hover align-middle">
                        <thead>
                            <tr>
                                <th>Name</th>
                                <th>Title</th>
                                <th>Active</th>
                                <th>Inactive</th>
                                <th scope="col">Details</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($rolePeople as $rp) : ?>
                                <tr>
                                    <td>
                                        <a href="?role=<?= urlencode($selectedRole) ?>&person=<?= urlencode($rp['idir']) ?>">
                                            <strong><?= htmlspecialchars(displayName($rp)) ?></strong>
                                        </a>
                                        <?php if ($rp['status'] !== 'Active') : ?>
                                            <span class="badge bg-secondary-subtle text-secondary-emphasis ms-1"><?= htmlspecialchars($rp['status']) ?></span>
                                        <?php endif; ?>
                                        <br>
                                        <small class="text-body-secondary"><?= htmlspecialchars($rp['email'] ?? '') ?></small>
                                    </td>
                                    <td class="text-body-secondary"><?= htmlspecialchars($rp['title'] ?? '') ?></td>
                                    <td>
                                        <span class="fw-semibold"><?= (int)$rp['active_courses'] ?></span>
                                    </td>
                                    <td class="text-body-secondary">
                                        <?= (int)$rp['inactive_courses'] ?: '' ?>
                                    </td>
                                    <td>
                                        <a href="person.php?id=<?= urlencode($rp['idir']) ?>" class="btn btn-sm btn-outline-secondary">Profile</a>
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

            <h1 class="mb-1">Course Team Roles<?= docInfoIcon('docs/guides/course-team-roles.md', 'About Course Team Roles') ?></h1>
            <p class="text-body-secondary mb-4">Overview of roles assigned across the course catalog. Select a role to see who holds it.</p>

            <div class="row">
                <?php foreach ($allRoles as $r) : ?>
                    <div class="col-md-4 mb-3">
                        <div class="card h-100">
                            <div class="card-body">
                                <h2 class="h5 mb-2"><a href="?role=<?= urlencode($r['role']) ?>" class="text-decoration-none"><?= htmlspecialchars(ucfirst($r['role'])) ?></a></h2>
                                <div class="d-flex gap-4">
                                    <div>
                                        <span class="fs-3 fw-bold"><?= (int)$r['people_count'] ?></span>
                                        <span class="text-body-secondary small d-block">people</span>
                                    </div>
                                    <div>
                                        <span class="fs-3 fw-bold"><?= (int)$r['active_count'] ?></span>
                                        <span class="text-body-secondary small d-block">active courses</span>
                                    </div>
                                    <?php if ((int)$r['inactive_count'] > 0) : ?>
                                    <div>
                                        <span class="fs-3 fw-bold text-body-secondary"><?= (int)$r['inactive_count'] ?></span>
                                        <span class="text-body-secondary small d-block">inactive</span>
                                    </div>
                                    <?php endif; ?>
                                </div>
                                <?php
                                $unassigned = $unassignedByRole[$r['role']] ?? null;
                                $unassignedActive = (int)($unassigned['active'] ?? 0);
                                $roleScope = courseRoleRequiresCorporatePartner($r['role'])
                                    ? COURSE_STEWARD_PARTNER_NAME . ' '
                                    : '';
                                if ($unassignedActive > 0) : ?>
                                <p class="mt-2 mb-0 small">
                                    <a href="?role=<?= urlencode($r['role']) ?>&unassigned=1" class="text-warning-emphasis text-decoration-none">
                                        <i class="bi bi-exclamation-triangle"></i>
                                        <?= $unassignedActive ?> active <?= htmlspecialchars($roleScope) ?>course<?= $unassignedActive !== 1 ? 's' : '' ?> without a <?= htmlspecialchars($r['role']) ?>
                                    </a>
                                </p>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

            <?php endif; ?>
        </div>
    </div>
</div>

<?php include 'includes/footer.php'; ?>
