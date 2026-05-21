<?php

/**
 * JSON endpoint: look up course details for form auto-fill.
 *
 * GET /resource-review/course-lookup.php?id=COURSEID
 *
 * Returns: { name, topic, audience, delivery_method, partner }
 * Progressive enhancement — the form works without this endpoint.
 */

require_once __DIR__ . '/includes/auth.php';
reviewRequireAuth();

header('Content-Type: application/json');

$courseId = $_GET['id'] ?? '';
if (!$courseId) {
    echo json_encode(['error' => 'Missing course ID']);
    exit;
}

$stmt = $db->prepare("
    SELECT c.course_name, t.name AS topic, a.name AS audience, dm.name AS method, p.name AS partner
    FROM _courses c
    LEFT JOIN partners p ON c.learninghub_partner_id = p.id
    LEFT JOIN delivery_methods dm ON dm.id = c.delivery_method_id
    LEFT JOIN audiences a ON a.id = c.audience_id
    LEFT JOIN topics t ON t.id = c.topic_id
    WHERE c.course_id = ?
");
$stmt->execute([$courseId]);
$course = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$course) {
    echo json_encode(['error' => 'Course not found']);
    exit;
}

echo json_encode([
    'name' => $course['course_name'] ?? '',
    'topic' => $course['topic'] ?? '',
    'audience' => $course['audience'] ?? '',
    'delivery_method' => $course['method'] ?? '',
    'partner' => $course['partner'] ?? '',
]);
