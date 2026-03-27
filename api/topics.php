<?php

/**
 * Topics Taxonomy API Endpoint
 *
 * Full CRUD for learning topics.
 *
 * GET            — List topics with course_count
 * GET ?id=X      — Single topic
 * POST           — Create topic (superadmin)
 * PUT/PATCH ?id= — Update topic (superadmin)
 * DELETE ?id=    — Delete topic (superadmin, blocked if linked to courses)
 */

require_once __DIR__ . '/bootstrap.php';

apiRequireMethod('GET', 'POST', 'PUT', 'PATCH', 'DELETE');
apiRequireAuth();

$method = apiMethod();
$id = apiId();

switch ($method) {
    case 'GET':
        if ($id) {
            getTopic($id);
        } else {
            listTopics();
        }
        break;
    case 'POST':
        apiRequireAuth(true);
        createTopic();
        break;
    case 'PUT':
        apiRequireAuth(true);
        updateTopic($id);
        break;
    case 'PATCH':
        apiRequireAuth(true);
        updateTopic($id);
        break;
    case 'DELETE':
        apiRequireAuth(true);
        deleteTopic($id);
        break;
}

// ── Handlers ────────────────────────────────────────────────────────────────

function listTopics(): void
{
    global $db;

    $sql = "
        SELECT t.id, t.name, t.description, t.slug, t.display_order, t.created_at,
               (SELECT COUNT(*) FROM courses c WHERE c.topic_id = t.id) AS course_count
        FROM topics t
        ORDER BY t.display_order, t.name
    ";
    $topics = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    apiSuccess($topics);
}

function getTopic(string $id): void
{
    global $db;

    $stmt = $db->prepare("
        SELECT t.*, (SELECT COUNT(*) FROM courses c WHERE c.topic_id = t.id) AS course_count
        FROM topics t WHERE t.id = :id
    ");
    $stmt->execute([':id' => $id]);
    $topic = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$topic) {
        apiError('Topic not found', 404);
    }

    apiSuccess($topic);
}

function createTopic(): void
{
    global $db;

    $body = apiJsonBody();
    $name = sanitizeText($body['name'] ?? '');
    if ($name === '') {
        apiError('name is required', 422);
    }

    $slug = trim($body['slug'] ?? '');
    if ($slug === '') {
        $slug = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '-', $name));
        $slug = trim($slug, '-');
    }

    $stmt = $db->prepare("
        INSERT INTO topics (name, description, slug, display_order)
        VALUES (:name, :description, :slug, :display_order)
    ");
    $stmt->execute([
        ':name' => $name,
        ':description' => sanitizeText($body['description'] ?? ''),
        ':slug' => $slug,
        ':display_order' => isset($body['display_order']) ? (int) $body['display_order'] : 0,
    ]);

    $newId = $db->lastInsertId();
    getTopic($newId);
}

function updateTopic(?string $id): void
{
    global $db;

    if (!$id) {
        apiError('Topic id is required (?id=X)', 422);
    }

    $exists = $db->prepare("SELECT 1 FROM topics WHERE id = :id");
    $exists->execute([':id' => $id]);
    if (!$exists->fetch()) {
        apiError('Topic not found', 404);
    }

    $body = apiJsonBody();
    $allowedFields = ['name', 'description', 'slug', 'display_order'];
    $textFields = ['name', 'description'];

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
        apiError('No fields to update', 422);
    }

    $sql = "UPDATE topics SET " . implode(', ', $sets) . " WHERE id = :id";
    $db->prepare($sql)->execute($values);

    getTopic($id);
}

function deleteTopic(?string $id): void
{
    global $db;

    if (!$id) {
        apiError('Topic id is required (?id=X)', 422);
    }

    // Check for linked courses
    $courseStmt = $db->prepare("SELECT COUNT(*) FROM courses WHERE topic_id = :id");
    $courseStmt->execute([':id' => $id]);
    $count = (int) $courseStmt->fetchColumn();

    if ($count > 0) {
        apiError("Cannot delete topic: $count course(s) still linked", 409);
    }

    $stmt = $db->prepare("DELETE FROM topics WHERE id = :id");
    $stmt->execute([':id' => $id]);

    if ($stmt->rowCount() === 0) {
        apiError('Topic not found', 404);
    }

    apiSuccess(['message' => 'Topic deleted', 'id' => (int) $id]);
}
