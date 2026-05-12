<?php

/**
 * Classes API Endpoint
 *
 * Full CRUD for scheduled course instances (classes).
 *
 * GET            — List classes (filters: course_id, status, venue_id, delivery_method,
 *                  city, date_from, date_to, upcoming)
 * GET ?id=X      — Single class with course and venue names
 * POST           — Create class with auto-generated ClassID (superadmin)
 * PUT/PATCH ?id= — Update class (superadmin)
 * DELETE ?id=    — Sets Status=Cancelled (superadmin)
 */

require_once __DIR__ . '/bootstrap.php';

apiRequireMethod('GET', 'POST', 'PUT', 'PATCH', 'DELETE');
apiRequireAuth();

$method = apiMethod();
$id = apiId();

switch ($method) {
    case 'GET':
        if ($id) {
            getClass($id);
        } else {
            listClasses();
        }
        break;
    case 'POST':
        apiRequireAuth(1);
        createClass();
        break;
    case 'PUT':
        apiRequireAuth(1);
        updateClass($id);
        break;
    case 'PATCH':
        apiRequireAuth(1);
        updateClass($id);
        break;
    case 'DELETE':
        apiRequireAuth(1);
        deleteClass($id);
        break;
}

// ── Handlers ────────────────────────────────────────────────────────────────

function listClasses(): void
{
    global $db;

    $pagination = apiPagination();

    $sortColumns = [
        'start_date' => 'cl.StartDate',
        'course_name' => 'cl.CourseName',
        'status' => 'cl.Status',
        'city' => 'cl.VenueCity',
    ];
    $orderBy = apiSortClause($sortColumns, 'cl.StartDate');

    $conditions = ['1=1'];
    $params = [];

    // Simple filters
    $filters = [
        'course_id' => 'cl.CourseID',
        'status' => 'cl.Status',
        'venue_id' => 'cl.VenueID',
        'delivery_method' => 'cl.DeliveryMethod',
        'city' => 'cl.VenueCity',
    ];
    foreach ($filters as $paramName => $column) {
        $value = $_GET[$paramName] ?? null;
        if ($value !== null && $value !== '') {
            $conditions[] = "$column = :$paramName";
            $params[":$paramName"] = $value;
        }
    }

    // Date range
    $dateFrom = $_GET['date_from'] ?? '';
    if ($dateFrom !== '') {
        $conditions[] = "cl.StartDate >= :date_from";
        $params[':date_from'] = $dateFrom;
    }
    $dateTo = $_GET['date_to'] ?? '';
    if ($dateTo !== '') {
        $conditions[] = "cl.StartDate <= :date_to";
        $params[':date_to'] = $dateTo;
    }

    // Upcoming filter
    $upcoming = $_GET['upcoming'] ?? '';
    if ($upcoming === '1' || $upcoming === 'true') {
        $conditions[] = "cl.StartDate >= date('now')";
        $conditions[] = "cl.Status NOT IN ('Cancelled', 'Completed')";
    }

    $whereSql = 'WHERE ' . implode(' AND ', $conditions);

    $countStmt = $db->prepare("SELECT COUNT(*) FROM classes cl $whereSql");
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();

    $sql = "
        SELECT cl.ClassID, cl.CourseID, cl.CourseName, cl.Status, cl.StartDate, cl.EndDate,
               cl.Times, cl.Enrolled, cl.MaxEnroll, cl.MinEnroll, cl.Waitlisted, cl.Dropped,
               cl.VenueID, cl.VenueName, cl.VenueCity, cl.DeliveryMethod, cl.Region,
               cl.Modified, cl.ModifiedBy, cl.Assigned,
               (SELECT GROUP_CONCAT(p.IDIR, ',')
                  FROM classes_people cp JOIN people p ON p.id = cp.person_id
                  WHERE cp.ClassID = cl.ClassID AND cp.Role = 'Facilitator' AND cp.ended_at IS NULL) AS Facilitating
        FROM classes cl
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

    apiList($stmt->fetchAll(PDO::FETCH_ASSOC), $total, $pagination['page'], $pagination['per_page']);
}

function getClass(string $id): void
{
    global $db;

    $stmt = $db->prepare("
        SELECT cl.*,
               v.VenueName AS venue_name_full, v.City AS venue_city_full,
               (SELECT GROUP_CONCAT(p.IDIR, ',')
                  FROM classes_people cp JOIN people p ON p.id = cp.person_id
                  WHERE cp.ClassID = cl.ClassID AND cp.Role = 'Facilitator' AND cp.ended_at IS NULL) AS Facilitating
        FROM classes cl
        LEFT JOIN courses c ON c.CourseID = cl.CourseID
        LEFT JOIN venues v ON v.VenueID = cl.VenueID
        WHERE cl.ClassID = :id
    ");
    $stmt->execute([':id' => $id]);
    $class = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$class) {
        apiError('Class not found', 404);
    }

    apiSuccess($class);
}

function createClass(): void
{
    global $db, $apiAuthUser;

    $body = apiJsonBody();
    $courseId = trim($body['CourseID'] ?? '');
    if ($courseId === '') {
        apiError('CourseID is required', 422);
    }

    // Verify course exists
    $courseStmt = $db->prepare("SELECT CourseName FROM courses WHERE CourseID = :id");
    $courseStmt->execute([':id' => $courseId]);
    $course = $courseStmt->fetch(PDO::FETCH_ASSOC);
    if (!$course) {
        apiError('Course not found', 404);
    }

    // Auto-generate ClassID: CourseID + timestamp
    $classId = $courseId . '-' . date('YmdHis');

    $fields = [
        'ClassID', 'Status', 'CourseID', 'CourseName', 'ItemCode', 'StartDate', 'EndDate',
        'Times', 'MinEnroll', 'MaxEnroll', 'VenueID', 'VenueName', 'VenueCity',
        'VenueAddress', 'VenuePostalCode', 'DeliveryMethod', 'Region', 'Dedicated',
        'Requested', 'RequestedBy', 'RequestNotes', 'WebinarLink', 'WebinarDate',
        'CourseDays', 'StartTime', 'EndTime',
    ];

    $textFields = ['RequestNotes'];

    $insertFields = ['ClassID'];
    $placeholders = [':ClassID'];
    $values = [':ClassID' => $classId];

    // Default CourseName from course
    if (empty($body['CourseName'])) {
        $insertFields[] = 'CourseName';
        $placeholders[] = ':CourseName';
        $values[':CourseName'] = $course['CourseName'];
    }

    foreach ($fields as $field) {
        if ($field === 'ClassID') {
            continue;
        }
        if (array_key_exists($field, $body)) {
            $insertFields[] = $field;
            $placeholders[] = ":$field";
            $val = $body[$field];
            if (is_string($val)) {
                $val = in_array($field, $textFields, true) ? sanitizeText($val) : trim($val);
            }
            $values[":$field"] = $val;
        }
    }

    // Set Modified
    $insertFields[] = 'Modified';
    $placeholders[] = ':Modified';
    $values[':Modified'] = date('Y-m-d H:i:s');
    $insertFields[] = 'ModifiedBy';
    $placeholders[] = ':ModifiedBy';
    $values[':ModifiedBy'] = $apiAuthUser;

    $sql = "INSERT INTO classes (" . implode(', ', $insertFields) . ") VALUES (" . implode(', ', $placeholders) . ")";
    $db->prepare($sql)->execute($values);

    if (array_key_exists('Facilitating', $body)) {
        require_once __DIR__ . '/../includes/class_service.php';
        setClassFacilitators($db, $classId, (string)($body['Facilitating'] ?? ''));
    }

    getClass($classId);
}

function updateClass(?string $id): void
{
    global $db, $apiAuthUser;

    if (!$id) {
        apiError('Class id is required (?id=X)', 422);
    }

    $exists = $db->prepare("SELECT 1 FROM classes WHERE ClassID = :id");
    $exists->execute([':id' => $id]);
    if (!$exists->fetch()) {
        apiError('Class not found', 404);
    }

    $body = apiJsonBody();
    $allowedFields = [
        'Status', 'Requested', 'RequestedBy', 'Dedicated', 'CourseID', 'CourseName', 'ItemCode',
        'StartDate', 'EndDate', 'Times', 'MinEnroll', 'MaxEnroll', 'ShipDate',
        'WebinarLink', 'WebinarDate', 'CourseDays', 'Enrolled', 'ReservedSeats', 'PendingApproval',
        'Waitlisted', 'Dropped', 'VenueID', 'VenueName', 'VenueCity', 'VenueAddress',
        'VenuePostalCode', 'VenueContactName', 'VenuePhone', 'VenueEmail', 'VenueAttention',
        'RequestNotes', 'Shipper', 'Boxes', 'Weight', 'Courier', 'TrackingOut', 'TrackingIn',
        'AttendanceReturned', 'EvaluationsReturned', 'VenueNotified', 'Assigned',
        'DeliveryMethod', 'CourseCategory', 'Region', 'CheckedBy', 'ShippingStatus', 'PickupIn',
        'venueCost', 'venueBEO', 'StartTime', 'EndTime', 'CourseColor',
    ];
    $textFields = ['RequestNotes'];

    $sets = [];
    $values = [':id' => $id];

    foreach ($body as $field => $val) {
        if (!in_array($field, $allowedFields, true)) {
            continue;
        }
        $sets[] = "$field = :$field";
        if (is_string($val)) {
            $val = in_array($field, $textFields, true) ? sanitizeText($val) : trim($val);
        }
        $values[":$field"] = $val;
    }

    $hasFacilitating = array_key_exists('Facilitating', $body);

    if (empty($sets) && !$hasFacilitating) {
        apiError('No fields to update', 422);
    }

    if (!empty($sets)) {
        $sets[] = "Modified = :_modified";
        $values[':_modified'] = date('Y-m-d H:i:s');
        $sets[] = "ModifiedBy = :_modifiedBy";
        $values[':_modifiedBy'] = $apiAuthUser;

        $sql = "UPDATE classes SET " . implode(', ', $sets) . " WHERE ClassID = :id";
        $db->prepare($sql)->execute($values);
    }

    if ($hasFacilitating) {
        require_once __DIR__ . '/../includes/class_service.php';
        setClassFacilitators($db, $id, (string)($body['Facilitating'] ?? ''));
    }

    getClass($id);
}

function deleteClass(?string $id): void
{
    global $db, $apiAuthUser;

    if (!$id) {
        apiError('Class id is required (?id=X)', 422);
    }

    $stmt = $db->prepare("UPDATE classes SET Status = 'Cancelled', Modified = :modified, ModifiedBy = :by WHERE ClassID = :id");
    $stmt->execute([':id' => $id, ':modified' => date('Y-m-d H:i:s'), ':by' => $apiAuthUser]);

    if ($stmt->rowCount() === 0) {
        apiError('Class not found', 404);
    }

    apiSuccess(['message' => 'Class set to Cancelled', 'ClassID' => $id]);
}
