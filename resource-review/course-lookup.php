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
    SELECT c.CourseName, t.name AS Topics, a.name AS Audience, dm.name AS Method, p.name AS partner
    FROM courses c
    LEFT JOIN partners p ON c.LearningHubPartner = p.id
    LEFT JOIN delivery_methods dm ON dm.id = c.delivery_method_id
    LEFT JOIN audiences a ON a.id = c.audience_id
    LEFT JOIN topics t ON t.id = c.topic_id
    WHERE c.CourseID = ?
");
$stmt->execute([$courseId]);
$course = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$course) {
    echo json_encode(['error' => 'Course not found']);
    exit;
}

echo json_encode([
    'name' => $course['CourseName'] ?? '',
    'topic' => $course['Topics'] ?? '',
    'audience' => $course['Audience'] ?? '',
    'delivery_method' => $course['Method'] ?? '',
    'partner' => $course['partner'] ?? '',
]);
