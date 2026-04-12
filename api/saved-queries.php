<?php

/**
 * Saved Queries API Endpoint
 *
 * Superadmin only. Full CRUD for saved SQL queries.
 * Supports parameterised execution against a read-only database connection.
 *
 * GET              — List saved queries
 * GET ?id=X        — Single query definition
 * GET ?id=X&run=1  — Execute query with params from GET (read-only DB)
 * POST             — Create saved query
 * PUT/PATCH ?id=   — Update saved query
 * DELETE ?id=      — Delete saved query
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../includes/audit_service.php';
require_once __DIR__ . '/../queries/includes/query_helpers.php';

apiRequireMethod('GET', 'POST', 'PUT', 'PATCH', 'DELETE');
apiRequireAuth(true); // superadmin only

$method = apiMethod();
$id = apiId();

switch ($method) {
    case 'GET':
        if ($id) {
            $run = $_GET['run'] ?? '';
            if ($run === '1' || $run === 'true') {
                runQuery($id);
            } else {
                getQuery($id);
            }
        } else {
            listQueries();
        }
        break;
    case 'POST':
        createQuery();
        break;
    case 'PUT':
        updateQuery($id);
        break;
    case 'PATCH':
        updateQuery($id);
        break;
    case 'DELETE':
        deleteQuery($id);
        break;
}

// ── Handlers ────────────────────────────────────────────────────────────────

function listQueries(): void
{
    global $db;

    $pagination = apiPagination();

    $search = trim($_GET['search'] ?? '');
    $conditions = ['1=1'];
    $params = [];

    if ($search !== '') {
        $conditions[] = "(sq.name LIKE :search OR sq.description LIKE :search)";
        $params[':search'] = "%$search%";
    }

    $whereSql = 'WHERE ' . implode(' AND ', $conditions);

    $countStmt = $db->prepare("SELECT COUNT(*) FROM saved_queries sq $whereSql");
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();

    $sql = "
        SELECT sq.id, sq.name, sq.description, sq.created_by, sq.updated_by,
               sq.created_at, sq.updated_at
        FROM saved_queries sq
        $whereSql
        ORDER BY sq.name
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

function getQuery(string $id): void
{
    global $db;

    $stmt = $db->prepare("SELECT * FROM saved_queries WHERE id = :id");
    $stmt->execute([':id' => $id]);
    $query = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$query) {
        apiError('Saved query not found', 404);
    }

    apiSuccess($query);
}

function runQuery(string $id): void
{
    global $db;

    $stmt = $db->prepare("SELECT * FROM saved_queries WHERE id = :id");
    $stmt->execute([':id' => $id]);
    $query = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$query) {
        apiError('Saved query not found', 404);
    }

    $sqlText = $query['sql_text'];

    // Validate SELECT-only
    $normalised = trim(preg_replace('/\s+/', ' ', $sqlText));
    if (!preg_match('/^\s*SELECT\b/i', $normalised)) {
        apiError('Only SELECT queries can be executed', 400);
    }
    if (preg_match('/\b(INSERT|UPDATE|DELETE|DROP|ALTER|CREATE|PRAGMA|ATTACH|DETACH|REINDEX|VACUUM)\b/i', $normalised)) {
        apiError('Query contains forbidden statements', 400);
    }

    // Extract and bind parameters
    $paramDefs = json_decode($query['parameters_json'] ?? '[]', true) ?: [];
    $boundParams = [];

    // Replace {param_name} with :param_name and bind from GET params
    $execSql = preg_replace_callback('/\{(\w+)\}/', function ($m) use (&$boundParams, $paramDefs) {
        $name = $m[1];
        $value = $_GET[$name] ?? null;

        // Use default from param definition if not provided
        if ($value === null) {
            foreach ($paramDefs as $def) {
                if (($def['name'] ?? '') === $name && isset($def['default'])) {
                    $value = $def['default'];
                    break;
                }
            }
        }

        $boundParams[":$name"] = $value;
        return ":$name";
    }, $sqlText);

    // Execute against read-only DB
    try {
        $roDb = getReadOnlyDb();
        $execStmt = $roDb->prepare($execSql);
        $execStmt->execute($boundParams);
        $rows = $execStmt->fetchAll(PDO::FETCH_ASSOC);

        // Cap at 1000 rows
        $capped = count($rows) > 1000;
        if ($capped) {
            $rows = array_slice($rows, 0, 1000);
        }

        appAuditEvent('saved_queries', (string)$query['id'], 'execute', [
            'query_name' => $query['name'],
            'parameters' => array_keys($boundParams),
            'row_count' => count($rows),
            'capped' => $capped,
            'api_auth_mode' => $GLOBALS['apiAuthMode'] ?? null,
        ]);

        apiSuccess([
            'query_id' => (int) $query['id'],
            'query_name' => $query['name'],
            'columns' => $rows ? array_keys($rows[0]) : [],
            'rows' => $rows,
            'row_count' => count($rows),
            'capped' => $capped,
        ]);
    } catch (PDOException $e) {
        app_log('error', 'Saved query execution failed', ['error' => $e->getMessage()]);
        apiError('Query execution failed. Check your query syntax.', 400);
    }
}

function createQuery(): void
{
    global $db, $apiAuthUser;

    $body = apiJsonBody();
    $name = sanitizeText($body['name'] ?? '');
    $sqlText = trim($body['sql_text'] ?? '');

    if ($name === '' || $sqlText === '') {
        apiError('name and sql_text are required', 422);
    }

    // Validate SELECT-only
    if (!preg_match('/^\s*SELECT\b/i', $sqlText)) {
        apiError('Only SELECT queries are allowed', 400);
    }

    $stmt = $db->prepare("
        INSERT INTO saved_queries (name, description, sql_text, parameters_json, created_by, updated_by)
        VALUES (:name, :description, :sql_text, :parameters_json, :created_by, :updated_by)
    ");
    $stmt->execute([
        ':name' => $name,
        ':description' => sanitizeText($body['description'] ?? ''),
        ':sql_text' => $sqlText,
        ':parameters_json' => $body['parameters_json'] ?? null,
        ':created_by' => $apiAuthUser,
        ':updated_by' => $apiAuthUser,
    ]);

    $newId = $db->lastInsertId();
    getQuery($newId);
}

function updateQuery(?string $id): void
{
    global $db, $apiAuthUser;

    if (!$id) {
        apiError('Query id is required (?id=X)', 422);
    }

    $exists = $db->prepare("SELECT 1 FROM saved_queries WHERE id = :id");
    $exists->execute([':id' => $id]);
    if (!$exists->fetch()) {
        apiError('Saved query not found', 404);
    }

    $body = apiJsonBody();
    $textFields = ['name', 'description'];

    $sets = [];
    $values = [':id' => $id];

    $allowedFields = ['name', 'description', 'sql_text', 'parameters_json'];
    foreach ($body as $field => $val) {
        if (!in_array($field, $allowedFields, true)) {
            continue;
        }

        // Validate sql_text if being updated
        if ($field === 'sql_text') {
            $val = trim($val);
            if (!preg_match('/^\s*SELECT\b/i', $val)) {
                apiError('Only SELECT queries are allowed', 400);
            }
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

    $sets[] = "updated_at = datetime('now', 'localtime')";
    $sets[] = "updated_by = :_updated_by";
    $values[':_updated_by'] = $apiAuthUser;

    $sql = "UPDATE saved_queries SET " . implode(', ', $sets) . " WHERE id = :id";
    $db->prepare($sql)->execute($values);

    getQuery($id);
}

function deleteQuery(?string $id): void
{
    global $db;

    if (!$id) {
        apiError('Query id is required (?id=X)', 422);
    }

    $stmt = $db->prepare("DELETE FROM saved_queries WHERE id = :id");
    $stmt->execute([':id' => $id]);

    if ($stmt->rowCount() === 0) {
        apiError('Saved query not found', 404);
    }

    apiSuccess(['message' => 'Saved query deleted', 'id' => (int) $id]);
}
