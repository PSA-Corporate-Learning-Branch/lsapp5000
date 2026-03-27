<?php

/**
 * Course Changes API Endpoint
 *
 * Manage course change requests with comments, timeline, files, and links.
 *
 * GET                        — List change requests (filters: category, progress,
 *                              approval_status, assign_to, course_id, urgent)
 * GET ?id=X                  — Single change request with all sub-resources
 * GET ?id=X&sub=comments     — Sub-resource: comments only
 * GET ?id=X&sub=timeline     — Sub-resource: timeline only
 * GET ?id=X&sub=files        — Sub-resource: files only
 * GET ?id=X&sub=links        — Sub-resource: links only
 * POST                       — Create change request (auto ID: CHG-...)
 * POST ?id=X&sub=comments    — Add comment to change request
 * PUT/PATCH ?id=             — Update change request fields
 */

require_once __DIR__ . '/bootstrap.php';

apiRequireMethod('GET', 'POST', 'PUT', 'PATCH');
apiRequireAuth();

$method = apiMethod();
$id = apiId();
$sub = $_GET['sub'] ?? null;

switch ($method) {
    case 'GET':
        if ($id) {
            if ($sub) {
                getSubResource($id, $sub);
            } else {
                getChange($id);
            }
        } else {
            listChanges();
        }
        break;
    case 'POST':
        if ($id && $sub === 'comments') {
            addComment($id);
        } else {
            createChange();
        }
        break;
    case 'PUT':
        updateChange($id);
        break;
    case 'PATCH':
        updateChange($id);
        break;
}

// ── Handlers ────────────────────────────────────────────────────────────────

function listChanges(): void
{
    global $db;

    $pagination = apiPagination();

    $sortColumns = [
        'date_created' => 'cc.date_created',
        'date_modified' => 'cc.date_modified',
        'progress' => 'cc.progress',
        'category' => 'cc.category',
    ];
    $orderBy = apiSortClause($sortColumns, 'cc.date_created DESC');

    $conditions = ['1=1'];
    $params = [];

    $filters = [
        'category' => 'cc.category',
        'progress' => 'cc.progress',
        'approval_status' => 'cc.approval_status',
        'assign_to' => 'cc.assign_to',
        'course_id' => 'cc.courseid',
    ];
    foreach ($filters as $paramName => $column) {
        $value = $_GET[$paramName] ?? '';
        if ($value !== '') {
            $conditions[] = "$column = :$paramName";
            $params[":$paramName"] = $value;
        }
    }

    $urgent = $_GET['urgent'] ?? '';
    if ($urgent !== '') {
        $conditions[] = "cc.urgent = :urgent";
        $params[':urgent'] = (int) $urgent;
    }

    $whereSql = 'WHERE ' . implode(' AND ', $conditions);

    $countStmt = $db->prepare("SELECT COUNT(*) FROM courses_changes cc $whereSql");
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();

    $sql = "
        SELECT cc.*, c.CourseName
        FROM courses_changes cc
        LEFT JOIN courses c ON c.CourseID = cc.courseid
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

function getChange(string $id): void
{
    global $db;

    $stmt = $db->prepare("
        SELECT cc.*, c.CourseName
        FROM courses_changes cc
        LEFT JOIN courses c ON c.CourseID = cc.courseid
        WHERE cc.changeid = :id
    ");
    $stmt->execute([':id' => $id]);
    $change = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$change) {
        apiError('Change request not found', 404);
    }

    // Comments
    $commentsStmt = $db->prepare("SELECT * FROM courses_changes_comments WHERE changeid = :id ORDER BY created_at");
    $commentsStmt->execute([':id' => $id]);
    $change['comments'] = $commentsStmt->fetchAll(PDO::FETCH_ASSOC);

    // Timeline
    $timelineStmt = $db->prepare("SELECT * FROM courses_changes_timeline WHERE changeid = :id ORDER BY changed_at");
    $timelineStmt->execute([':id' => $id]);
    $change['timeline'] = $timelineStmt->fetchAll(PDO::FETCH_ASSOC);

    // Files
    $filesStmt = $db->prepare("SELECT * FROM courses_changes_files WHERE changeid = :id ORDER BY uploaded_at");
    $filesStmt->execute([':id' => $id]);
    $change['files'] = $filesStmt->fetchAll(PDO::FETCH_ASSOC);

    // Links
    $linksStmt = $db->prepare("SELECT * FROM courses_changes_links WHERE changeid = :id ORDER BY created_at");
    $linksStmt->execute([':id' => $id]);
    $change['links'] = $linksStmt->fetchAll(PDO::FETCH_ASSOC);

    apiSuccess($change);
}

function getSubResource(string $id, string $sub): void
{
    global $db;

    $tables = [
        'comments' => 'courses_changes_comments',
        'timeline' => 'courses_changes_timeline',
        'files' => 'courses_changes_files',
        'links' => 'courses_changes_links',
    ];

    if (!isset($tables[$sub])) {
        apiError('Invalid sub-resource. Use: comments, timeline, files, links', 400);
    }

    // Verify parent exists
    $exists = $db->prepare("SELECT 1 FROM courses_changes WHERE changeid = :id");
    $exists->execute([':id' => $id]);
    if (!$exists->fetch()) {
        apiError('Change request not found', 404);
    }

    $table = $tables[$sub];
    $orderCol = match ($sub) {
        'comments' => 'created_at',
        'timeline' => 'changed_at',
        'files' => 'uploaded_at',
        'links' => 'created_at',
    };

    $stmt = $db->prepare("SELECT * FROM $table WHERE changeid = :id ORDER BY $orderCol");
    $stmt->execute([':id' => $id]);

    apiSuccess($stmt->fetchAll(PDO::FETCH_ASSOC));
}

function createChange(): void
{
    global $db, $apiAuthUser;

    $body = apiJsonBody();
    $courseId = trim($body['courseid'] ?? '');
    $category = trim($body['category'] ?? '');

    if ($courseId === '' || $category === '') {
        apiError('courseid and category are required', 422);
    }

    // Auto-generate changeid
    $changeId = 'CHG-' . strtoupper(bin2hex(random_bytes(4))) . '-' . date('Ymd');

    $stmt = $db->prepare("
        INSERT INTO courses_changes (changeid, courseid, category, description, scope, urgent,
                                     progress, approval_status, assign_to, crm_ticket_reference,
                                     created_by, modified_by)
        VALUES (:changeid, :courseid, :category, :description, :scope, :urgent,
                :progress, :approval_status, :assign_to, :crm_ticket_reference,
                :created_by, :modified_by)
    ");
    $stmt->execute([
        ':changeid' => $changeId,
        ':courseid' => $courseId,
        ':category' => $category,
        ':description' => sanitizeText($body['description'] ?? ''),
        ':scope' => trim($body['scope'] ?? '') ?: null,
        ':urgent' => isset($body['urgent']) ? (int) $body['urgent'] : 0,
        ':progress' => trim($body['progress'] ?? 'Not Started'),
        ':approval_status' => trim($body['approval_status'] ?? '') ?: null,
        ':assign_to' => trim($body['assign_to'] ?? '') ?: null,
        ':crm_ticket_reference' => trim($body['crm_ticket_reference'] ?? '') ?: null,
        ':created_by' => $apiAuthUser,
        ':modified_by' => $apiAuthUser,
    ]);

    getChange($changeId);
}

function addComment(string $id): void
{
    global $db, $apiAuthUser;

    // Verify parent exists
    $exists = $db->prepare("SELECT 1 FROM courses_changes WHERE changeid = :id");
    $exists->execute([':id' => $id]);
    if (!$exists->fetch()) {
        apiError('Change request not found', 404);
    }

    $body = apiJsonBody();
    $comment = sanitizeText($body['comment'] ?? '');
    if ($comment === '') {
        apiError('comment is required', 422);
    }

    $stmt = $db->prepare("
        INSERT INTO courses_changes_comments (changeid, comment, created_by)
        VALUES (:changeid, :comment, :created_by)
    ");
    $stmt->execute([
        ':changeid' => $id,
        ':comment' => $comment,
        ':created_by' => $apiAuthUser,
    ]);

    apiSuccess([
        'id' => (int) $db->lastInsertId(),
        'changeid' => $id,
        'comment' => $comment,
        'created_by' => $apiAuthUser,
    ], 201);
}

function updateChange(?string $id): void
{
    global $db, $apiAuthUser;

    if (!$id) {
        apiError('Change request id is required (?id=X)', 422);
    }

    $exists = $db->prepare("SELECT 1 FROM courses_changes WHERE changeid = :id");
    $exists->execute([':id' => $id]);
    if (!$exists->fetch()) {
        apiError('Change request not found', 404);
    }

    $body = apiJsonBody();
    $textFields = ['description'];

    $allowedFields = [
        'category', 'description', 'scope', 'urgent', 'progress',
        'approval_status', 'assign_to', 'crm_ticket_reference',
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
        $values[":$field"] = $val;
    }

    if (empty($sets)) {
        apiError('No valid fields to update', 422);
    }

    $sets[] = "date_modified = strftime('%s', 'now')";
    $sets[] = "modified_by = :_modified_by";
    $values[':_modified_by'] = $apiAuthUser;

    $sql = "UPDATE courses_changes SET " . implode(', ', $sets) . " WHERE changeid = :id";
    $db->prepare($sql)->execute($values);

    getChange($id);
}
