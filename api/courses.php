<?php

/**
 * Courses API Endpoint
 *
 * Full CRUD for courses with FTS5 search, taxonomy filters, and pagination.
 *
 * GET            — List courses (with ?search= FTS5, filters, pagination)
 * GET ?id=X      — Single course with related people and development partners
 * POST           — Create course (superadmin)
 * PUT/PATCH ?id= — Update course (superadmin)
 * DELETE ?id=    — Soft-delete: sets Status=Inactive (superadmin)
 */

require_once __DIR__ . '/bootstrap.php';

apiRequireMethod('GET', 'POST', 'PUT', 'PATCH', 'DELETE');
apiRequireAuth();

$method = apiMethod();
$id = apiId();

switch ($method) {
    case 'GET':
        if ($id) {
            getCourse($id);
        } else {
            listCourses();
        }
        break;
    case 'POST':
        apiRequireAuth(1);
        createCourse();
        break;
    case 'PUT':
        apiRequireAuth(1);
        updateCourse($id);
        break;
    case 'PATCH':
        apiRequireAuth(1);
        updateCourse($id);
        break;
    case 'DELETE':
        apiRequireAuth(1);
        deleteCourse($id);
        break;
}

// ── Helpers ─────────────────────────────────────────────────────────────────

/**
 * Coerce an isMoodle value (JSON body) to 0/1. Accepts the legacy strings
 * (Yes/No/on/off/empty) as well as 1/0/true/false so older clients keep
 * working after the TEXT → INTEGER migration.
 */
function coerceCoursesIsMoodle($val): int
{
    if (is_bool($val)) {
        return $val ? 1 : 0;
    }
    if (is_int($val)) {
        return $val === 1 ? 1 : 0;
    }
    if (is_string($val)) {
        $lower = strtolower(trim($val));
        if (in_array($lower, ['1', 'yes', 'on', 'true'], true)) {
            return 1;
        }
    }
    return 0;
}

/**
 * Translate legacy HUB JSON keys (HUBInclude, HubIncludePersist, etc.) to the
 * canonical column names (hub_published, hub_persistent, ...). Lets older
 * API clients keep working after the HUB consolidation rename.
 */
function remapLegacyHubKeys(array $body): array
{
    $rename = [
        'HUBInclude' => 'hub_published',
        'HubIncludePersist' => 'hub_persistent',
        'HubIncludePersistState' => 'hub_persist_state',
        'HubPersistMessage' => 'hub_persist_message',
        'HubExpirationDate' => 'hub_expires_at',
    ];
    foreach ($rename as $old => $new) {
        if (array_key_exists($old, $body) && !array_key_exists($new, $body)) {
            $body[$new] = $body[$old];
            unset($body[$old]);
        }
    }
    return $body;
}

/**
 * Coerce a hub_published value (filter param or JSON body) to 0/1. Accepts
 * the legacy strings ('Yes'/'No') and integers/booleans so older clients
 * keep working after the TEXT → INTEGER rename of HUBInclude → hub_published.
 */
function coerceCoursesHubPublished($val): int
{
    if (is_bool($val)) {
        return $val ? 1 : 0;
    }
    if (is_int($val)) {
        return $val === 1 ? 1 : 0;
    }
    if (is_string($val)) {
        $lower = strtolower(trim($val));
        if (in_array($lower, ['1', 'yes', 'true'], true)) {
            return 1;
        }
    }
    return 0;
}

/**
 * Same shape as coerceCoursesHubPublished — applies to hub_persistent which
 * uses the same INTEGER 0/1 CHECK contract.
 */
function coerceCoursesHubPersistent($val): int
{
    return coerceCoursesHubPublished($val);
}

/**
 * Normalize hub_persist_state to the lowercase enum ('active'|'inactive') or null.
 * Accepts legacy mixed-case values ('Active', 'Inactive') from older clients.
 */
function coerceCoursesHubPersistState($val): ?string
{
    if ($val === null) {
        return null;
    }
    if (!is_string($val)) {
        return null;
    }
    $lower = strtolower(trim($val));
    if ($lower === '') {
        return null;
    }
    if (in_array($lower, ['active', 'inactive'], true)) {
        return $lower;
    }
    return null;
}

// ── Handlers ────────────────────────────────────────────────────────────────

function listCourses(): void
{
    global $db;

    $search = trim($_GET['search'] ?? '');
    $pagination = apiPagination();

    $sortColumns = [
        'name' => 'c.CourseName',
        'status' => 'c.Status',
        'course_id' => 'c.CourseID',
        'modified' => 'c.Modified',
    ];
    $orderBy = apiSortClause($sortColumns, 'c.CourseName');

    $conditions = ['1=1'];
    $params = [];

    // FTS5 search
    $ftsJoin = '';
    if ($search !== '') {
        // Try FTS5 first, fall back to LIKE
        $ftsJoin = "INNER JOIN courses_fts ON courses_fts.CourseID = c.CourseID";
        $conditions[] = "courses_fts MATCH :search";
        $params[':search'] = $search;
    }

    // Array filters
    $arrayFilters = [
        'status' => 'c.Status',
        'topics' => 't.name',
        'audiences' => 'a.name',
        'delivery' => 'dm.name',
        'partner' => 'p.name',
        'platform' => 'c.Platform',
    ];
    foreach ($arrayFilters as $paramName => $column) {
        $values = $_GET[$paramName] ?? null;
        if ($values === null || $values === '') {
            continue;
        }
        if (!is_array($values)) {
            $values = [$values];
        }
        $placeholders = [];
        foreach ($values as $i => $v) {
            $key = ":{$paramName}_{$i}";
            $placeholders[] = $key;
            $params[$key] = $v;
        }
        $conditions[] = "$column IN (" . implode(', ', $placeholders) . ")";
    }

    // Boolean filter: hub_include (kept as the public query-param name for
    // backwards compat; column is now hub_published INTEGER 0/1).
    $hubInclude = $_GET['hub_include'] ?? null;
    if ($hubInclude !== null && $hubInclude !== '') {
        $conditions[] = "c.hub_published = :hub_published";
        $params[':hub_published'] = coerceCoursesHubPublished($hubInclude);
    }

    $whereSql = 'WHERE ' . implode(' AND ', $conditions);

    $joins = "
        LEFT JOIN topics t ON t.id = c.topic_id
        LEFT JOIN audiences a ON a.id = c.audience_id
        LEFT JOIN delivery_methods dm ON dm.id = c.delivery_method_id
        LEFT JOIN partners p ON p.id = c.LearningHubPartner
    ";

    // Count
    $countSql = "SELECT COUNT(DISTINCT c.CourseID) FROM courses c $ftsJoin $joins $whereSql";
    $countStmt = $db->prepare($countSql);
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();

    // Data
    $sql = "
        SELECT DISTINCT c.CourseID, c.CourseName, c.CourseShort, c.Status, c.ItemCode,
               c.Platform, c.hub_published, c.Modified, c.ELMCourseID,
               t.name AS topic_name, a.name AS audience_name,
               dm.name AS delivery_method_name, p.name AS partner_name
        FROM courses c
        $ftsJoin
        $joins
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

function getCourse(string $id): void
{
    global $db;

    $stmt = $db->prepare("
        SELECT c.*,
               t.name AS topic_name, a.name AS audience_name,
               dm.name AS delivery_method_name, p.name AS partner_name
        FROM courses c
        LEFT JOIN topics t ON t.id = c.topic_id
        LEFT JOIN audiences a ON a.id = c.audience_id
        LEFT JOIN delivery_methods dm ON dm.id = c.delivery_method_id
        LEFT JOIN partners p ON p.id = c.LearningHubPartner
        WHERE c.CourseID = :id
    ");
    $stmt->execute([':id' => $id]);
    $course = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$course) {
        apiError('Course not found', 404);
    }

    // Related people
    $peopleStmt = $db->prepare("
        SELECT cp.Role, cp.Date, p.IDIR, p.Name, p.Email, p.Title
        FROM courses_people cp
        JOIN people p ON p.id = cp.person_id
        WHERE cp.CourseID = :id AND cp.ended_at IS NULL
        ORDER BY cp.Role, p.Name
    ");
    $peopleStmt->execute([':id' => $id]);
    $course['people'] = $peopleStmt->fetchAll(PDO::FETCH_ASSOC);

    // Development partners
    $dpStmt = $db->prepare("
        SELECT dp.id, dp.name, dp.type, dp.url
        FROM development_partners dp
        JOIN courses_development_partners cdp ON cdp.development_partner_id = dp.id
        WHERE cdp.course_id = :id
        ORDER BY dp.name
    ");
    $dpStmt->execute([':id' => $id]);
    $course['development_partners'] = $dpStmt->fetchAll(PDO::FETCH_ASSOC);

    apiSuccess($course);
}

function createCourse(): void
{
    global $db, $apiAuthUser;

    $body = apiJsonBody();
    $body = remapLegacyHubKeys($body);
    $courseId = trim($body['CourseID'] ?? '');
    $courseName = sanitizeText($body['CourseName'] ?? '');

    if ($courseId === '' || $courseName === '') {
        apiError('CourseID and CourseName are required', 422);
    }

    // Check for duplicate
    $exists = $db->prepare("SELECT 1 FROM courses WHERE CourseID = :id");
    $exists->execute([':id' => $courseId]);
    if ($exists->fetch()) {
        apiError('CourseID already exists', 409);
    }

    $fields = [
        'CourseID', 'Status', 'CourseName', 'CourseShort', 'ItemCode', 'ClassTimes', 'ClassDays',
        'ELM', 'PreWork', 'PostWork', 'MinMax', 'CourseNotes', 'Requested',
        'EffectiveDate', 'CourseDescription', 'CourseAbstract', 'Prerequisites',
        'Keywords', 'ProjectNumber', 'Responsibility',
        'ServiceLine', 'STOB', 'MinEnroll', 'MaxEnroll', 'StartTime', 'EndTime', 'Color',
        'EvaluationsLink', 'LearningHubPartner', 'Alchemer',
        'topic_id', 'audience_id', 'delivery_method_id', 'Levels', 'Reporting',
        'PathLAN', 'PathStaging', 'PathLive', 'PathNIK', 'isMoodle', 'ELMCourseID',
        'Platform', 'hub_published', 'RegistrationLink', 'CourseNameSlug',
        'hub_expires_at', 'OpenAccessOptin',
    ];

    $textFields = [
        'CourseName', 'CourseShort', 'CourseNotes', 'CourseDescription', 'CourseAbstract',
        'Prerequisites', 'Keywords', 'PreWork', 'PostWork',
    ];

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
            if ($field === 'isMoodle') {
                $val = coerceCoursesIsMoodle($val);
            }
            if ($field === 'hub_published') {
                $val = coerceCoursesHubPublished($val);
            }
            if ($field === 'hub_persistent') {
                $val = coerceCoursesHubPersistent($val);
            }
            if ($field === 'hub_persist_state') {
                $val = coerceCoursesHubPersistState($val);
            }
            $values[":$field"] = $val;
        }
    }

    // Ensure required fields
    if (!in_array('CourseID', $insertFields, true)) {
        $insertFields[] = 'CourseID';
        $placeholders[] = ':CourseID';
        $values[':CourseID'] = $courseId;
    }
    if (!in_array('CourseName', $insertFields, true)) {
        $insertFields[] = 'CourseName';
        $placeholders[] = ':CourseName';
        $values[':CourseName'] = $courseName;
    }

    // Set Modified timestamp
    if (!in_array('Modified', $insertFields, true)) {
        $insertFields[] = 'Modified';
        $placeholders[] = ':Modified';
        $values[':Modified'] = date('Y-m-d H:i:s');
    }

    $sql = "INSERT INTO courses (" . implode(', ', $insertFields) . ") VALUES (" . implode(', ', $placeholders) . ")";
    $db->prepare($sql)->execute($values);

    getCourse($courseId);
}

function updateCourse(?string $id): void
{
    global $db;

    if (!$id) {
        apiError('Course id is required (?id=X)', 422);
    }

    $exists = $db->prepare("SELECT 1 FROM courses WHERE CourseID = :id");
    $exists->execute([':id' => $id]);
    if (!$exists->fetch()) {
        apiError('Course not found', 404);
    }

    $body = apiJsonBody();
    $body = remapLegacyHubKeys($body);
    $allowedFields = [
        'Status', 'CourseName', 'CourseShort', 'ItemCode', 'ClassTimes', 'ClassDays',
        'ELM', 'PreWork', 'PostWork', 'MinMax', 'CourseNotes', 'Requested',
        'EffectiveDate', 'CourseDescription', 'CourseAbstract', 'Prerequisites',
        'Keywords', 'ProjectNumber', 'Responsibility',
        'ServiceLine', 'STOB', 'MinEnroll', 'MaxEnroll', 'StartTime', 'EndTime', 'Color',
        'EvaluationsLink', 'LearningHubPartner', 'Alchemer',
        'topic_id', 'audience_id', 'delivery_method_id', 'Levels', 'Reporting',
        'PathLAN', 'PathStaging', 'PathLive', 'PathNIK', 'isMoodle',
        'ELMCourseID', 'Platform', 'hub_published', 'RegistrationLink',
        'CourseNameSlug', 'hub_expires_at', 'OpenAccessOptin', 'HubIncludeSync',
        'hub_persistent', 'hub_persist_message', 'hub_persist_state',
    ];
    $textFields = [
        'CourseName', 'CourseShort', 'CourseNotes', 'CourseDescription', 'CourseAbstract',
        'Prerequisites', 'Keywords', 'PreWork', 'PostWork',
    ];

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
        if ($field === 'isMoodle') {
            $val = coerceCoursesIsMoodle($val);
        }
        if ($field === 'hub_published') {
            $val = coerceCoursesHubPublished($val);
        }
        if ($field === 'hub_persistent') {
            $val = coerceCoursesHubPersistent($val);
        }
        if ($field === 'hub_persist_state') {
            $val = coerceCoursesHubPersistState($val);
        }
        $values[":$field"] = $val;
    }

    if (empty($sets)) {
        apiError('No fields to update', 422);
    }

    // Always update Modified
    $sets[] = "Modified = :_modified";
    $values[':_modified'] = date('Y-m-d H:i:s');

    $sql = "UPDATE courses SET " . implode(', ', $sets) . " WHERE CourseID = :id";
    $db->prepare($sql)->execute($values);

    getCourse($id);
}

function deleteCourse(?string $id): void
{
    global $db;

    if (!$id) {
        apiError('Course id is required (?id=X)', 422);
    }

    $exists = $db->prepare("SELECT 1 FROM courses WHERE CourseID = :id");
    $exists->execute([':id' => $id]);
    if (!$exists->fetchColumn()) {
        apiError('Course not found', 404);
    }

    $stmt = $db->prepare("UPDATE courses SET Status = 'Inactive', Modified = :modified WHERE CourseID = :id");
    $stmt->execute([':id' => $id, ':modified' => date('Y-m-d H:i:s')]);

    apiSuccess(['message' => 'Course set to Inactive', 'CourseID' => $id]);
}
