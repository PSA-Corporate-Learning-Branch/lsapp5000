<?php

require_once __DIR__ . '/includes/auth.php';
reviewRequireAuth();
reviewRequireCSRF();

$reviewBase = RESOURCE_REVIEW_BASE_PATH;
$currentUser = reviewGetCurrentUser();
$action = $_POST['action'] ?? '';

if ($action === 'create') {
    $reviewId = 'review-' . $currentUser . '-' . date('Ymd-His');
    $status = ($_POST['submit_action'] ?? '') === 'complete' ? 'Completed' : 'Draft';

    // If a catalog course was selected, look up its details for fallbacks
    $courseId = !empty($_POST['course_id']) ? sanitizeText($_POST['course_id']) : null;
    $courseFallback = null;
    if ($courseId) {
        $stmt = $db->prepare("
            SELECT c.course_name, t.name AS topic, a.name AS audience, dm.name AS method, p.name as partner_name
            FROM _courses c
            LEFT JOIN partners p ON c.learninghub_partner_id = p.id
            LEFT JOIN delivery_methods dm ON dm.id = c.delivery_method_id
            LEFT JOIN audiences a ON a.id = c.audience_id
            LEFT JOIN topics t ON t.id = c.topic_id
            WHERE c.course_id = ?
        ");
        $stmt->execute([$courseId]);
        $courseFallback = $stmt->fetch(PDO::FETCH_ASSOC);
    }

    $resourceName = sanitizeText($_POST['resource_name'] ?? '');
    if (!$resourceName && $courseFallback) {
        $resourceName = $courseFallback['course_name'] ?? 'Untitled';
    }
    if (!$resourceName) {
        $_SESSION['review_error'] = 'Resource name is required.';
        header('Location: ' . $reviewBase . '/create.php');
        exit;
    }

    $stmt = $db->prepare("
        INSERT INTO resource_reviews (
            review_id, status, created_at, created_by,
            resource_type, course_id, resource_name, resource_owner,
            delivery_method, duration, audience, topic, learning_outcomes, notes,
            measurable_outcomes, organizational_baseline, learning_metric, support_changing_skills,
            principle_learner_centre, principle_learner_centre_support,
            principle_business_priority, principle_business_priority_support,
            principle_available_jit, principle_available_jit_support,
            principle_empower_growth, principle_empower_growth_support,
            principle_promote_connectedness, principle_promote_connectedness_support,
            principle_anchor_content, principle_anchor_content_support,
            principle_encourage_reflection, principle_encourage_reflection_support,
            principle_overall_percent,
            meets_accessibility, meets_accessibility_detail,
            missing_content, missing_content_detail,
            reduces_risk, reduces_risk_detail,
            significant_reach, significant_reach_detail,
            recommended_updates, recommended_updates_detail, uncompleted_update_risk,
            resource_redirect, resource_redirect_detail
        ) VALUES (
            ?, ?, datetime('now', 'localtime'), ?,
            ?, ?, ?, ?,
            ?, ?, ?, ?, ?, ?,
            ?, ?, ?, ?,
            ?, ?,
            ?, ?,
            ?, ?,
            ?, ?,
            ?, ?,
            ?, ?,
            ?, ?,
            ?,
            ?, ?,
            ?, ?,
            ?, ?,
            ?, ?,
            ?, ?, ?,
            ?, ?
        )
    ");

    $stmt->execute([
        $reviewId, $status, $currentUser,
        sanitizeText($_POST['resource_type'] ?? 'Corporate catalog course'),
        $courseId,
        $resourceName,
        sanitizeText($_POST['resource_owner'] ?? '') ?: ($courseFallback['partner_name'] ?? null),
        sanitizeText($_POST['delivery_method'] ?? '') ?: ($courseFallback['method'] ?? null),
        sanitizeText($_POST['duration'] ?? '') ?: null,
        sanitizeText($_POST['audience'] ?? '') ?: ($courseFallback['audience'] ?? null),
        sanitizeText($_POST['topic'] ?? '') ?: ($courseFallback['topic'] ?? null),
        sanitizeText($_POST['learning_outcomes'] ?? '') ?: null,
        sanitizeText($_POST['notes'] ?? '') ?: null,
        sanitizeText($_POST['measurable_outcomes'] ?? '') ?: null,
        sanitizeText($_POST['organizational_baseline'] ?? '') ?: null,
        sanitizeText($_POST['learning_metric'] ?? '') ?: null,
        sanitizeText($_POST['support_changing_skills'] ?? '') ?: null,
        $_POST['principle_learner_centre'] ?? null,
        sanitizeText($_POST['principle_learner_centre_support'] ?? '') ?: null,
        $_POST['principle_business_priority'] ?? null,
        sanitizeText($_POST['principle_business_priority_support'] ?? '') ?: null,
        $_POST['principle_available_jit'] ?? null,
        sanitizeText($_POST['principle_available_jit_support'] ?? '') ?: null,
        $_POST['principle_empower_growth'] ?? null,
        sanitizeText($_POST['principle_empower_growth_support'] ?? '') ?: null,
        $_POST['principle_promote_connectedness'] ?? null,
        sanitizeText($_POST['principle_promote_connectedness_support'] ?? '') ?: null,
        $_POST['principle_anchor_content'] ?? null,
        sanitizeText($_POST['principle_anchor_content_support'] ?? '') ?: null,
        $_POST['principle_encourage_reflection'] ?? null,
        sanitizeText($_POST['principle_encourage_reflection_support'] ?? '') ?: null,
        !empty($_POST['principle_overall_percent']) ? (int)$_POST['principle_overall_percent'] : null,
        $_POST['meets_accessibility'] ?? null,
        sanitizeText($_POST['meets_accessibility_detail'] ?? '') ?: null,
        $_POST['missing_content'] ?? null,
        sanitizeText($_POST['missing_content_detail'] ?? '') ?: null,
        $_POST['reduces_risk'] ?? null,
        sanitizeText($_POST['reduces_risk_detail'] ?? '') ?: null,
        $_POST['significant_reach'] ?? null,
        sanitizeText($_POST['significant_reach_detail'] ?? '') ?: null,
        $_POST['recommended_updates'] ?? null,
        sanitizeText($_POST['recommended_updates_detail'] ?? '') ?: null,
        sanitizeText($_POST['uncompleted_update_risk'] ?? '') ?: null,
        $_POST['resource_redirect'] ?? null,
        sanitizeText($_POST['resource_redirect_detail'] ?? '') ?: null,
    ]);

    header('Location: ' . $reviewBase . '/view.php?id=' . urlencode($reviewId) . '&created=1');
    exit;
}

if ($action === 'update') {
    $reviewId = $_POST['review_id'] ?? '';
    if (!$reviewId) {
        header('Location: ' . $reviewBase . '/');
        exit;
    }

    // Verify the review exists and user can edit it
    $stmt = $db->prepare("SELECT created_by FROM resource_reviews WHERE review_id = ?");
    $stmt->execute([$reviewId]);
    $existing = $stmt->fetch();

    if (!$existing || !reviewCanEdit($existing['created_by'])) {
        http_response_code(403);
        echo 'You do not have permission to edit this review.';
        exit;
    }

    $status = ($_POST['submit_action'] ?? '') === 'complete' ? 'Completed' : 'Draft';

    $stmt = $db->prepare("
        UPDATE resource_reviews SET
            status = ?, updated_at = datetime('now', 'localtime'), updated_by = ?,
            resource_type = ?, course_id = ?, resource_name = ?, resource_owner = ?,
            delivery_method = ?, duration = ?, audience = ?, topic = ?,
            learning_outcomes = ?, notes = ?,
            measurable_outcomes = ?, organizational_baseline = ?,
            learning_metric = ?, support_changing_skills = ?,
            principle_learner_centre = ?, principle_learner_centre_support = ?,
            principle_business_priority = ?, principle_business_priority_support = ?,
            principle_available_jit = ?, principle_available_jit_support = ?,
            principle_empower_growth = ?, principle_empower_growth_support = ?,
            principle_promote_connectedness = ?, principle_promote_connectedness_support = ?,
            principle_anchor_content = ?, principle_anchor_content_support = ?,
            principle_encourage_reflection = ?, principle_encourage_reflection_support = ?,
            principle_overall_percent = ?,
            meets_accessibility = ?, meets_accessibility_detail = ?,
            missing_content = ?, missing_content_detail = ?,
            reduces_risk = ?, reduces_risk_detail = ?,
            significant_reach = ?, significant_reach_detail = ?,
            recommended_updates = ?, recommended_updates_detail = ?, uncompleted_update_risk = ?,
            resource_redirect = ?, resource_redirect_detail = ?
        WHERE review_id = ?
    ");

    $stmt->execute([
        $status, $currentUser,
        sanitizeText($_POST['resource_type'] ?? 'Corporate catalog course'),
        !empty($_POST['course_id']) ? sanitizeText($_POST['course_id']) : null,
        sanitizeText($_POST['resource_name'] ?? 'Untitled'),
        sanitizeText($_POST['resource_owner'] ?? '') ?: null,
        sanitizeText($_POST['delivery_method'] ?? '') ?: null,
        sanitizeText($_POST['duration'] ?? '') ?: null,
        sanitizeText($_POST['audience'] ?? '') ?: null,
        sanitizeText($_POST['topic'] ?? '') ?: null,
        sanitizeText($_POST['learning_outcomes'] ?? '') ?: null,
        sanitizeText($_POST['notes'] ?? '') ?: null,
        sanitizeText($_POST['measurable_outcomes'] ?? '') ?: null,
        sanitizeText($_POST['organizational_baseline'] ?? '') ?: null,
        sanitizeText($_POST['learning_metric'] ?? '') ?: null,
        sanitizeText($_POST['support_changing_skills'] ?? '') ?: null,
        $_POST['principle_learner_centre'] ?? null,
        sanitizeText($_POST['principle_learner_centre_support'] ?? '') ?: null,
        $_POST['principle_business_priority'] ?? null,
        sanitizeText($_POST['principle_business_priority_support'] ?? '') ?: null,
        $_POST['principle_available_jit'] ?? null,
        sanitizeText($_POST['principle_available_jit_support'] ?? '') ?: null,
        $_POST['principle_empower_growth'] ?? null,
        sanitizeText($_POST['principle_empower_growth_support'] ?? '') ?: null,
        $_POST['principle_promote_connectedness'] ?? null,
        sanitizeText($_POST['principle_promote_connectedness_support'] ?? '') ?: null,
        $_POST['principle_anchor_content'] ?? null,
        sanitizeText($_POST['principle_anchor_content_support'] ?? '') ?: null,
        $_POST['principle_encourage_reflection'] ?? null,
        sanitizeText($_POST['principle_encourage_reflection_support'] ?? '') ?: null,
        !empty($_POST['principle_overall_percent']) ? (int)$_POST['principle_overall_percent'] : null,
        $_POST['meets_accessibility'] ?? null,
        sanitizeText($_POST['meets_accessibility_detail'] ?? '') ?: null,
        $_POST['missing_content'] ?? null,
        sanitizeText($_POST['missing_content_detail'] ?? '') ?: null,
        $_POST['reduces_risk'] ?? null,
        sanitizeText($_POST['reduces_risk_detail'] ?? '') ?: null,
        $_POST['significant_reach'] ?? null,
        sanitizeText($_POST['significant_reach_detail'] ?? '') ?: null,
        $_POST['recommended_updates'] ?? null,
        sanitizeText($_POST['recommended_updates_detail'] ?? '') ?: null,
        sanitizeText($_POST['uncompleted_update_risk'] ?? '') ?: null,
        $_POST['resource_redirect'] ?? null,
        sanitizeText($_POST['resource_redirect_detail'] ?? '') ?: null,
        $reviewId,
    ]);

    header('Location: ' . $reviewBase . '/view.php?id=' . urlencode($reviewId) . '&updated=1');
    exit;
}

// Unknown action
header('Location: ' . $reviewBase . '/');
exit;
