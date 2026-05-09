<?php

/**
 * People API Endpoint
 *
 * GET and PUT only. No creation or deletion via API.
 *
 * GET            — List people (filters: role, status, search)
 * GET ?id=X      — Single person with courses and functions
 * PUT/PATCH ?id= — Self-edit or superadmin update
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../includes/people_api_helpers.php';

apiRequireMethod('GET', 'PUT', 'PATCH');
apiRequireAuth();

$method = apiMethod();
$id = apiId();

switch ($method) {
    case 'GET':
        if ($id) {
            getPerson($id);
        } else {
            listPeople();
        }
        break;
    case 'PUT':
        updatePerson($id);
        break;
    case 'PATCH':
        updatePerson($id);
        break;
}

// ── Handlers ────────────────────────────────────────────────────────────────

function listPeople(): void
{
    global $db;

    $pagination = apiPagination();

    $sortColumns = [
        'name' => 'p.Name',
        'idir' => 'p.IDIR',
        'role' => 'p.Role',
        'status' => 'p.Status',
        'title' => 'p.Title',
    ];
    $orderBy = apiSortClause($sortColumns, 'p.Name');

    $conditions = ['1=1'];
    $params = [];

    // Filters
    $role = $_GET['role'] ?? '';
    if ($role !== '') {
        $conditions[] = "p.Role = :role";
        $params[':role'] = $role;
    }

    $status = $_GET['status'] ?? '';
    if ($status !== '') {
        $conditions[] = "p.Status = :status";
        $params[':status'] = $status;
    }

    $search = trim($_GET['search'] ?? '');
    if ($search !== '') {
        $conditions[] = "(p.Name LIKE :search OR p.IDIR LIKE :search OR p.Email LIKE :search OR p.Title LIKE :search)";
        $params[':search'] = "%$search%";
    }

    $whereSql = 'WHERE ' . implode(' AND ', $conditions);

    $countStmt = $db->prepare("SELECT COUNT(*) FROM people p $whereSql");
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();

    $sql = "
        SELECT p.IDIR, p.Name, p.preferred_name, p.first_name, p.last_name, p.Email,
               p.Status, p.Title, p.Role, p.Director, p.role_level,
               t.name AS team_name
        FROM people p
        LEFT JOIN teams t ON t.id = p.Role
        $whereSql
        $orderBy
        LIMIT :limit OFFSET :offset
    ";
    $stmt = $db->prepare($sql);
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v);
    }
    $stmt->bindValue(':limit', $pagination['limit'], PDO::PARAM_INT);
    $stmt->bindValue(':offset', $pagination['offset'], PDO::PARAM_INT);
    $stmt->execute();

    $rows = array_map(
        static fn (array $row): array => filterPersonForResponse($row, false),
        $stmt->fetchAll(PDO::FETCH_ASSOC)
    );

    apiList($rows, $total, $pagination['page'], $pagination['per_page']);
}

function getPerson(string $id): void
{
    global $db;

    $stmt = $db->prepare("
        SELECT p.*, t.name AS team_name
        FROM people p
        LEFT JOIN teams t ON t.id = p.Role
        WHERE p.IDIR = :id
    ");
    $stmt->execute([':id' => $id]);
    $person = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$person) {
        apiError('Person not found', 404);
    }

    $person = filterPersonForResponse($person, true);

    // Courses
    $coursesStmt = $db->prepare("
        SELECT cp.Role AS course_role, cp.Date, c.CourseID, c.CourseName, c.Status
        FROM courses_people cp
        JOIN courses c ON c.CourseID = cp.CourseID
        JOIN people pp ON pp.id = cp.person_id
        WHERE pp.IDIR = :id COLLATE NOCASE AND cp.ended_at IS NULL
        ORDER BY c.CourseName
    ");
    $coursesStmt->execute([':id' => $id]);
    $person['courses'] = $coursesStmt->fetchAll(PDO::FETCH_ASSOC);

    // Functions
    $funcStmt = $db->prepare("
        SELECT f.id, f.category, f.name, f.description
        FROM functions f
        JOIN functions_people fp ON fp.function_id = f.id
        JOIN people p ON p.id = fp.person_id
        WHERE p.IDIR = :id COLLATE NOCASE
        ORDER BY f.category, f.name
    ");
    $funcStmt->execute([':id' => $id]);
    $person['functions'] = $funcStmt->fetchAll(PDO::FETCH_ASSOC);

    apiSuccess($person);
}

function updatePerson(?string $id): void
{
    global $db, $apiAuthUser;

    if (!$id) {
        apiError('Person IDIR is required (?id=X)', 422);
    }

    $isAdmin = isAdmin();
    $isSuper = isSuperUser();
    $isSelf = (strtolower($apiAuthUser) === strtolower($id));

    if (!$isAdmin && !$isSelf) {
        apiError('You can only edit your own profile', 403);
    }

    $exists = $db->prepare("SELECT 1 FROM people WHERE IDIR = :id");
    $exists->execute([':id' => $id]);
    if (!$exists->fetch()) {
        apiError('Person not found', 404);
    }

    $body = apiJsonBody();

    // Fields anyone can edit on their own record
    $selfFields = ['Pronouns', 'Colors', 'Phone', 'preferred_name'];
    // Fields admins can edit
    $adminFields = ['Status', 'Role', 'Director', 'Name', 'Email', 'Title',
                    'iStore', 'kepler', 'first_name', 'last_name'];
    // Fields only superadmin can edit
    $superOnlyFields = ['Super'];

    $textFields = ['Name', 'preferred_name', 'first_name', 'last_name', 'Title', 'Pronouns'];

    $sets = [];
    $values = [':id' => $id];

    foreach ($body as $field => $val) {
        if ($field === 'IDIR') {
            continue;
        }

        $allowed = $selfFields;
        if ($isAdmin) {
            $allowed = array_merge($allowed, $adminFields);
        }
        if ($isSuper) {
            $allowed = array_merge($allowed, $superOnlyFields);
        }

        if (!in_array($field, $allowed, true)) {
            continue;
        }

        $sets[] = "$field = :$field";
        if (is_string($val)) {
            $val = in_array($field, $textFields, true) ? sanitizeText($val) : trim($val);
        }
        $values[":$field"] = $val;
    }

    if (empty($sets)) {
        apiError('No valid fields to update', 422);
    }

    $sql = "UPDATE people SET " . implode(', ', $sets) . " WHERE IDIR = :id";
    $db->prepare($sql)->execute($values);

    getPerson($id);
}
