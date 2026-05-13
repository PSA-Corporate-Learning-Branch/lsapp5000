<?php

/**
 * Venues API Endpoint
 *
 * GET, POST, PUT — no DELETE (venues are deactivated, not removed).
 *
 * GET            — List venues (filters: city, active, search)
 * GET ?id=X      — Single venue with upcoming classes
 * POST           — Create venue (superadmin)
 * PUT/PATCH ?id= — Update venue (superadmin)
 */

require_once __DIR__ . '/bootstrap.php';

apiRequireMethod('GET', 'POST', 'PUT', 'PATCH');
apiRequireAuth();

$method = apiMethod();
$id = apiId();

switch ($method) {
    case 'GET':
        if ($id) {
            getVenue($id);
        } else {
            listVenues();
        }
        break;
    case 'POST':
        apiRequireAuth(1);
        createVenue();
        break;
    case 'PUT':
        apiRequireAuth(1);
        updateVenue($id);
        break;
    case 'PATCH':
        apiRequireAuth(1);
        updateVenue($id);
        break;
}

// ── Helpers ─────────────────────────────────────────────────────────────────

/**
 * Coerce a venues.Active value (filter param or JSON body) to 0/1.
 * Accepts: ints/booleans, plus legacy strings (TRUE/FALSE/yes/no/active/inactive)
 * to keep older API clients working. Anything unrecognized passes through and
 * lets the CHECK constraint reject it at write time.
 */
function coerceVenuesActive($val)
{
    if (is_bool($val)) {
        return $val ? 1 : 0;
    }
    if (is_int($val)) {
        return $val;
    }
    if (is_string($val)) {
        $lower = strtolower(trim($val));
        if (in_array($lower, ['1', 'true', 'yes', 'active'], true)) {
            return 1;
        }
        if (in_array($lower, ['0', 'false', 'no', 'inactive'], true)) {
            return 0;
        }
    }
    return $val;
}

// ── Handlers ────────────────────────────────────────────────────────────────

function listVenues(): void
{
    global $db;

    $pagination = apiPagination();

    $sortColumns = [
        'name' => 'v.VenueName',
        'city' => 'v.City',
        'active' => 'v.Active',
    ];
    $orderBy = apiSortClause($sortColumns, 'v.VenueName');

    $conditions = ['1=1'];
    $params = [];

    $city = $_GET['city'] ?? '';
    if ($city !== '') {
        $conditions[] = "v.City = :city";
        $params[':city'] = $city;
    }

    $active = $_GET['active'] ?? '';
    if ($active !== '') {
        $conditions[] = "v.Active = :active";
        $params[':active'] = coerceVenuesActive($active);
    }

    $search = trim($_GET['search'] ?? '');
    if ($search !== '') {
        $conditions[] = "(v.VenueName LIKE :search OR v.City LIKE :search OR v.Address LIKE :search)";
        $params[':search'] = "%$search%";
    }

    $whereSql = 'WHERE ' . implode(' AND ', $conditions);

    $countStmt = $db->prepare("SELECT COUNT(*) FROM venues v $whereSql");
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();

    $sql = "
        SELECT v.*
        FROM venues v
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

function getVenue(string $id): void
{
    global $db;

    $stmt = $db->prepare("SELECT * FROM venues WHERE VenueID = :id");
    $stmt->execute([':id' => $id]);
    $venue = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$venue) {
        apiError('Venue not found', 404);
    }

    // Upcoming classes at this venue
    $classStmt = $db->prepare("
        SELECT ClassID, CourseID, CourseName, StartDate, EndDate, Status, Enrolled, MaxEnroll
        FROM classes
        WHERE VenueID = :id AND StartDate >= date('now') AND Status NOT IN ('Cancelled')
        ORDER BY StartDate
        LIMIT 25
    ");
    $classStmt->execute([':id' => $id]);
    $venue['upcoming_classes'] = $classStmt->fetchAll(PDO::FETCH_ASSOC);

    apiSuccess($venue);
}

function createVenue(): void
{
    global $db;

    $body = apiJsonBody();
    $name = sanitizeText($body['VenueName'] ?? '');
    if ($name === '') {
        apiError('VenueName is required', 422);
    }

    $fields = [
        'VenueName', 'ContactName', 'BusinessPhone', 'Address', 'City',
        'StateProvince', 'ZIPPostal', 'email', 'CancellationPolicy',
        'Active', 'UnionStatus', 'Region',
    ];

    $textFields = ['VenueName', 'ContactName', 'CancellationPolicy'];

    $insertFields = [];
    $placeholders = [];
    $values = [];

    foreach ($fields as $field) {
        if (array_key_exists($field, $body)) {
            $insertFields[] = $field;
            $placeholders[] = ":$field";
            $val = $body[$field];
            if (is_string($val)) {
                $val = in_array($field, $textFields, true) ? sanitizeText($val) : trim($val);
            }
            if ($field === 'Active') {
                $val = coerceVenuesActive($val);
            }
            $values[":$field"] = $val;
        }
    }

    if (empty($insertFields)) {
        apiError('No fields provided', 422);
    }

    $sql = "INSERT INTO venues (" . implode(', ', $insertFields) . ") VALUES (" . implode(', ', $placeholders) . ")";
    $db->prepare($sql)->execute($values);

    $venueId = $db->lastInsertId();
    getVenue($venueId);
}

function updateVenue(?string $id): void
{
    global $db;

    if (!$id) {
        apiError('Venue id is required (?id=X)', 422);
    }

    $exists = $db->prepare("SELECT 1 FROM venues WHERE VenueID = :id");
    $exists->execute([':id' => $id]);
    if (!$exists->fetch()) {
        apiError('Venue not found', 404);
    }

    $body = apiJsonBody();
    $allowedFields = [
        'VenueName', 'ContactName', 'BusinessPhone', 'Address', 'City',
        'StateProvince', 'ZIPPostal', 'email', 'CancellationPolicy',
        'Active', 'UnionStatus', 'Region', 'Votes',
    ];
    $textFields = ['VenueName', 'ContactName', 'CancellationPolicy'];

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
        if ($field === 'Active') {
            $val = coerceVenuesActive($val);
        }
        $values[":$field"] = $val;
    }

    if (empty($sets)) {
        apiError('No fields to update', 422);
    }

    $sql = "UPDATE venues SET " . implode(', ', $sets) . " WHERE VenueID = :id";
    $db->prepare($sql)->execute($values);

    getVenue($id);
}
