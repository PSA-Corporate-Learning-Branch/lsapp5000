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
    $courseId = !empty($_POST['course_id']) ? trim($_POST['course_id']) : null;
    $courseFallback = null;
    if ($courseId) {
        $stmt = $db->prepare("
            SELECT c.CourseName, c.Topics, c.Audience, c.Method, p.name as PartnerName
            FROM courses c
            LEFT JOIN partners p ON c.LearningHubPartner = p.id
            WHERE c.CourseID = ?
        ");
        $stmt->execute([$courseId]);
        $courseFallback = $stmt->fetch(PDO::FETCH_ASSOC);
    }

    $resourceName = trim($_POST['resource_name'] ?? '');
    if (!$resourceName && $courseFallback) {
        $resourceName = $courseFallback['CourseName'] ?? 'Untitled';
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
            ?, ?, datetime('now'), ?,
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
        trim($_POST['resource_type'] ?? 'Corporate catalog course'),
        $courseId,
        $resourceName,
        trim($_POST['resource_owner'] ?? '') ?: ($courseFallback['PartnerName'] ?? null),
        trim($_POST['delivery_method'] ?? '') ?: ($courseFallback['Method'] ?? null),
        trim($_POST['duration'] ?? '') ?: null,
        trim($_POST['audience'] ?? '') ?: ($courseFallback['Audience'] ?? null),
        trim($_POST['topic'] ?? '') ?: ($courseFallback['Topics'] ?? null),
        trim($_POST['learning_outcomes'] ?? '') ?: null,
        trim($_POST['notes'] ?? '') ?: null,
        trim($_POST['measurable_outcomes'] ?? '') ?: null,
        trim($_POST['organizational_baseline'] ?? '') ?: null,
        trim($_POST['learning_metric'] ?? '') ?: null,
        trim($_POST['support_changing_skills'] ?? '') ?: null,
        $_POST['principle_learner_centre'] ?? null,
        trim($_POST['principle_learner_centre_support'] ?? '') ?: null,
        $_POST['principle_business_priority'] ?? null,
        trim($_POST['principle_business_priority_support'] ?? '') ?: null,
        $_POST['principle_available_jit'] ?? null,
        trim($_POST['principle_available_jit_support'] ?? '') ?: null,
        $_POST['principle_empower_growth'] ?? null,
        trim($_POST['principle_empower_growth_support'] ?? '') ?: null,
        $_POST['principle_promote_connectedness'] ?? null,
        trim($_POST['principle_promote_connectedness_support'] ?? '') ?: null,
        $_POST['principle_anchor_content'] ?? null,
        trim($_POST['principle_anchor_content_support'] ?? '') ?: null,
        $_POST['principle_encourage_reflection'] ?? null,
        trim($_POST['principle_encourage_reflection_support'] ?? '') ?: null,
        !empty($_POST['principle_overall_percent']) ? (int)$_POST['principle_overall_percent'] : null,
        $_POST['meets_accessibility'] ?? null,
        trim($_POST['meets_accessibility_detail'] ?? '') ?: null,
        $_POST['missing_content'] ?? null,
        trim($_POST['missing_content_detail'] ?? '') ?: null,
        $_POST['reduces_risk'] ?? null,
        trim($_POST['reduces_risk_detail'] ?? '') ?: null,
        $_POST['significant_reach'] ?? null,
        trim($_POST['significant_reach_detail'] ?? '') ?: null,
        $_POST['recommended_updates'] ?? null,
        trim($_POST['recommended_updates_detail'] ?? '') ?: null,
        trim($_POST['uncompleted_update_risk'] ?? '') ?: null,
        $_POST['resource_redirect'] ?? null,
        trim($_POST['resource_redirect_detail'] ?? '') ?: null,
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
            status = ?, updated_at = datetime('now'), updated_by = ?,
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
        trim($_POST['resource_type'] ?? 'Corporate catalog course'),
        !empty($_POST['course_id']) ? trim($_POST['course_id']) : null,
        trim($_POST['resource_name'] ?? 'Untitled'),
        trim($_POST['resource_owner'] ?? '') ?: null,
        trim($_POST['delivery_method'] ?? '') ?: null,
        trim($_POST['duration'] ?? '') ?: null,
        trim($_POST['audience'] ?? '') ?: null,
        trim($_POST['topic'] ?? '') ?: null,
        trim($_POST['learning_outcomes'] ?? '') ?: null,
        trim($_POST['notes'] ?? '') ?: null,
        trim($_POST['measurable_outcomes'] ?? '') ?: null,
        trim($_POST['organizational_baseline'] ?? '') ?: null,
        trim($_POST['learning_metric'] ?? '') ?: null,
        trim($_POST['support_changing_skills'] ?? '') ?: null,
        $_POST['principle_learner_centre'] ?? null,
        trim($_POST['principle_learner_centre_support'] ?? '') ?: null,
        $_POST['principle_business_priority'] ?? null,
        trim($_POST['principle_business_priority_support'] ?? '') ?: null,
        $_POST['principle_available_jit'] ?? null,
        trim($_POST['principle_available_jit_support'] ?? '') ?: null,
        $_POST['principle_empower_growth'] ?? null,
        trim($_POST['principle_empower_growth_support'] ?? '') ?: null,
        $_POST['principle_promote_connectedness'] ?? null,
        trim($_POST['principle_promote_connectedness_support'] ?? '') ?: null,
        $_POST['principle_anchor_content'] ?? null,
        trim($_POST['principle_anchor_content_support'] ?? '') ?: null,
        $_POST['principle_encourage_reflection'] ?? null,
        trim($_POST['principle_encourage_reflection_support'] ?? '') ?: null,
        !empty($_POST['principle_overall_percent']) ? (int)$_POST['principle_overall_percent'] : null,
        $_POST['meets_accessibility'] ?? null,
        trim($_POST['meets_accessibility_detail'] ?? '') ?: null,
        $_POST['missing_content'] ?? null,
        trim($_POST['missing_content_detail'] ?? '') ?: null,
        $_POST['reduces_risk'] ?? null,
        trim($_POST['reduces_risk_detail'] ?? '') ?: null,
        $_POST['significant_reach'] ?? null,
        trim($_POST['significant_reach_detail'] ?? '') ?: null,
        $_POST['recommended_updates'] ?? null,
        trim($_POST['recommended_updates_detail'] ?? '') ?: null,
        trim($_POST['uncompleted_update_risk'] ?? '') ?: null,
        $_POST['resource_redirect'] ?? null,
        trim($_POST['resource_redirect_detail'] ?? '') ?: null,
        $reviewId,
    ]);

    header('Location: ' . $reviewBase . '/view.php?id=' . urlencode($reviewId) . '&updated=1');
    exit;
}

// Unknown action
header('Location: ' . $reviewBase . '/');
exit;
