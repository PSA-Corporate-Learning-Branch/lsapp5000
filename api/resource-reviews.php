<?php

/**
 * Resource Reviews API Endpoint
 *
 * Full CRUD for learning resource alignment reviews.
 * Owner-scoped: non-superadmins only see their own reviews.
 *
 * GET            — List reviews (filters: status, resource_type, course_id)
 * GET ?id=X      — Single review
 * POST           — Create review
 * PUT/PATCH ?id= — Update review (owner or superadmin)
 * DELETE ?id=    — Delete review (owner or superadmin)
 */

require_once __DIR__ . '/bootstrap.php';

apiRequireMethod('GET', 'POST', 'PUT', 'PATCH', 'DELETE');
apiRequireAuth();

$method = apiMethod();
$id = apiId();

switch ($method) {
    case 'GET':
        if ($id) {
            getReview($id);
        } else {
            listReviews();
        }
        break;
    case 'POST':
        createReview();
        break;
    case 'PUT':
        updateReview($id);
        break;
    case 'PATCH':
        updateReview($id);
        break;
    case 'DELETE':
        deleteReview($id);
        break;
}

// ── Handlers ────────────────────────────────────────────────────────────────

function listReviews(): void
{
    global $db, $apiAuthUser;

    $pagination = apiPagination();
    $isSuper = isSuperUser();

    $conditions = ['1=1'];
    $params = [];

    // Owner scoping for non-superadmins
    if (!$isSuper) {
        $conditions[] = "r.created_by = :owner";
        $params[':owner'] = $apiAuthUser;
    }

    $status = $_GET['status'] ?? '';
    if ($status !== '') {
        $conditions[] = "r.status = :status";
        $params[':status'] = $status;
    }

    $resourceType = $_GET['resource_type'] ?? '';
    if ($resourceType !== '') {
        $conditions[] = "r.resource_type = :resource_type";
        $params[':resource_type'] = $resourceType;
    }

    $courseId = $_GET['course_id'] ?? '';
    if ($courseId !== '') {
        $conditions[] = "r.course_id = :course_id";
        $params[':course_id'] = $courseId;
    }

    $whereSql = 'WHERE ' . implode(' AND ', $conditions);

    $countStmt = $db->prepare("SELECT COUNT(*) FROM resource_reviews r $whereSql");
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();

    $sql = "
        SELECT r.review_id, r.status, r.resource_type, r.resource_name, r.course_id,
               r.created_by, r.created_at, r.updated_at,
               r.principle_overall_percent,
               c.CourseName
        FROM resource_reviews r
        LEFT JOIN courses c ON c.CourseID = r.course_id
        $whereSql
        ORDER BY r.created_at DESC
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

function getReview(string $id): void
{
    global $db, $apiAuthUser;

    $stmt = $db->prepare("
        SELECT r.*, c.CourseName
        FROM resource_reviews r
        LEFT JOIN courses c ON c.CourseID = r.course_id
        WHERE r.review_id = :id
    ");
    $stmt->execute([':id' => $id]);
    $review = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$review) {
        apiError('Review not found', 404);
    }

    // Owner check
    if (!isSuperUser() && $review['created_by'] !== $apiAuthUser) {
        apiError('Access denied', 403);
    }

    apiSuccess($review);
}

function createReview(): void
{
    global $db, $apiAuthUser;

    $body = apiJsonBody();
    $resourceName = sanitizeText($body['resource_name'] ?? '');
    $resourceType = trim($body['resource_type'] ?? '');

    if ($resourceName === '' || $resourceType === '') {
        apiError('resource_name and resource_type are required', 422);
    }

    $reviewId = 'REV-' . strtoupper(bin2hex(random_bytes(4))) . '-' . date('Ymd');

    $fields = [
        'resource_type', 'course_id', 'resource_name', 'resource_owner',
        'delivery_method', 'duration', 'audience', 'topic', 'learning_outcomes', 'notes',
        'measurable_outcomes', 'organizational_baseline', 'learning_metric', 'support_changing_skills',
        'principle_learner_centre', 'principle_learner_centre_support',
        'principle_business_priority', 'principle_business_priority_support',
        'principle_available_jit', 'principle_available_jit_support',
        'principle_empower_growth', 'principle_empower_growth_support',
        'principle_promote_connectedness', 'principle_promote_connectedness_support',
        'principle_anchor_content', 'principle_anchor_content_support',
        'principle_encourage_reflection', 'principle_encourage_reflection_support',
        'principle_overall_percent',
        'meets_accessibility', 'meets_accessibility_detail',
        'missing_content', 'missing_content_detail',
        'reduces_risk', 'reduces_risk_detail',
        'significant_reach', 'significant_reach_detail',
        'recommended_updates', 'recommended_updates_detail',
        'uncompleted_update_risk',
        'resource_redirect', 'resource_redirect_detail',
    ];

    $textFields = [
        'resource_name', 'resource_owner', 'learning_outcomes', 'notes',
        'measurable_outcomes', 'organizational_baseline', 'learning_metric', 'support_changing_skills',
        'principle_learner_centre_support', 'principle_business_priority_support',
        'principle_available_jit_support', 'principle_empower_growth_support',
        'principle_promote_connectedness_support', 'principle_anchor_content_support',
        'principle_encourage_reflection_support',
        'meets_accessibility_detail', 'missing_content_detail',
        'reduces_risk_detail', 'significant_reach_detail',
        'recommended_updates_detail', 'uncompleted_update_risk', 'resource_redirect_detail',
    ];

    $insertFields = ['review_id', 'created_by', 'status'];
    $placeholders = [':review_id', ':created_by', ':status'];
    $values = [
        ':review_id' => $reviewId,
        ':created_by' => $apiAuthUser,
        ':status' => trim($body['status'] ?? 'Draft'),
    ];

    foreach ($fields as $field) {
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

    $sql = "INSERT INTO resource_reviews (" . implode(', ', $insertFields) . ") VALUES (" . implode(', ', $placeholders) . ")";
    $db->prepare($sql)->execute($values);

    getReview($reviewId);
}

function updateReview(?string $id): void
{
    global $db, $apiAuthUser;

    if (!$id) {
        apiError('Review id is required (?id=X)', 422);
    }

    $stmt = $db->prepare("SELECT created_by FROM resource_reviews WHERE review_id = :id");
    $stmt->execute([':id' => $id]);
    $review = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$review) {
        apiError('Review not found', 404);
    }

    if (!isSuperUser() && $review['created_by'] !== $apiAuthUser) {
        apiError('Access denied', 403);
    }

    $body = apiJsonBody();
    $allowedFields = [
        'status', 'resource_type', 'course_id', 'resource_name', 'resource_owner',
        'delivery_method', 'duration', 'audience', 'topic', 'learning_outcomes', 'notes',
        'measurable_outcomes', 'organizational_baseline', 'learning_metric', 'support_changing_skills',
        'principle_learner_centre', 'principle_learner_centre_support',
        'principle_business_priority', 'principle_business_priority_support',
        'principle_available_jit', 'principle_available_jit_support',
        'principle_empower_growth', 'principle_empower_growth_support',
        'principle_promote_connectedness', 'principle_promote_connectedness_support',
        'principle_anchor_content', 'principle_anchor_content_support',
        'principle_encourage_reflection', 'principle_encourage_reflection_support',
        'principle_overall_percent',
        'meets_accessibility', 'meets_accessibility_detail',
        'missing_content', 'missing_content_detail',
        'reduces_risk', 'reduces_risk_detail',
        'significant_reach', 'significant_reach_detail',
        'recommended_updates', 'recommended_updates_detail',
        'uncompleted_update_risk',
        'resource_redirect', 'resource_redirect_detail',
    ];
    $textFields = [
        'resource_name', 'resource_owner', 'learning_outcomes', 'notes',
        'measurable_outcomes', 'organizational_baseline', 'learning_metric', 'support_changing_skills',
        'principle_learner_centre_support', 'principle_business_priority_support',
        'principle_available_jit_support', 'principle_empower_growth_support',
        'principle_promote_connectedness_support', 'principle_anchor_content_support',
        'principle_encourage_reflection_support',
        'meets_accessibility_detail', 'missing_content_detail',
        'reduces_risk_detail', 'significant_reach_detail',
        'recommended_updates_detail', 'uncompleted_update_risk', 'resource_redirect_detail',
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
        apiError('No fields to update', 422);
    }

    $sets[] = "updated_at = datetime('now', 'localtime')";
    $sets[] = "updated_by = :_updated_by";
    $values[':_updated_by'] = $apiAuthUser;

    $sql = "UPDATE resource_reviews SET " . implode(', ', $sets) . " WHERE review_id = :id";
    $db->prepare($sql)->execute($values);

    getReview($id);
}

function deleteReview(?string $id): void
{
    global $db, $apiAuthUser;

    if (!$id) {
        apiError('Review id is required (?id=X)', 422);
    }

    $stmt = $db->prepare("SELECT created_by FROM resource_reviews WHERE review_id = :id");
    $stmt->execute([':id' => $id]);
    $review = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$review) {
        apiError('Review not found', 404);
    }

    if (!isSuperUser() && $review['created_by'] !== $apiAuthUser) {
        apiError('Access denied', 403);
    }

    $db->prepare("DELETE FROM resource_reviews WHERE review_id = :id")->execute([':id' => $id]);

    apiSuccess(['message' => 'Review deleted', 'review_id' => $id]);
}
