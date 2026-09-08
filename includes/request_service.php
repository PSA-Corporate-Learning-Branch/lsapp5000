<?php

/**
 * Courses eligible for the Service Requests starting page.
 * @return list<array<string, mixed>>
 */
function getServiceRequestCourses(PDO $db): array
{
    return $db->query("
        SELECT c.course_id, c.course_name, dm.name AS method
        FROM courses c
        LEFT JOIN delivery_methods dm ON dm.id = c.delivery_method_id
        WHERE c.status = 'Active' AND c.platform = 'PSA Learning System'
        ORDER BY c.course_name
    ")->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Match the delivery methods supported by the existing new-offering selector.
 * @param array<string, mixed> $course
 */
function courseSupportsNewClassOffering(array $course): bool
{
    foreach (['Classroom', 'Webinar', 'Blended'] as $method) {
        if (str_starts_with($course['method'] ?? '', $method)) {
            return true;
        }
    }
    return false;
}

/**
 * Offer Active and Requested classes starting today or later, earliest first.
 * @return list<array<string, mixed>>
 */
function getServiceRequestClasses(PDO $db, string $courseId): array
{
    $stmt = $db->prepare("
        SELECT cl.class_id, cl.status, cl.start_date, cl.end_date, cl.item_code,
               cl.delivery_method, cl.webinar_link,
               c.course_name, v.venue_name, v.city
        FROM classes cl
        JOIN courses c ON c.course_id = cl.course_id
        LEFT JOIN venues v ON v.venue_id = cl.venue_id
        WHERE cl.course_id = :course_id AND cl.status IN ('Active', 'Requested')
          AND c.status = 'Active' AND c.platform = 'PSA Learning System'
          AND DATE(cl.start_date) >= :today
        ORDER BY DATE(cl.start_date), cl.class_id
    ");
    $stmt->execute([':course_id' => $courseId, ':today' => date('Y-m-d')]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
